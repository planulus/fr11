<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_stategraph\Unit\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Constants\PausedReason;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_pipeline\Service\JobGenerationService;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeService;
use Drupal\flowdrop_runtime\Service\Storage\JobStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface;
use Drupal\flowdrop_stategraph\Checkpointer\MemoryCheckpointer;
use Drupal\flowdrop_stategraph\Service\CheckpointerFactory;
use Drupal\flowdrop_stategraph\Service\StateGraphOrchestrator;
use Drupal\flowdrop_stategraph\Service\StateManager;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * The stategraph engine's terminal-status ladder, interrupted arm included.
 *
 * The stategraph chain carries one arm the sync-pipeline chain does not: a
 * pipeline holding INTERRUPTED jobs pauses *without* a stamped reason. That
 * distinction is load-bearing — the stamped reason is what turns a pause
 * into an auto-resumable budget pause, so a human-in-the-loop hold must
 * leave it unset or the run would resume itself behind the human's back.
 * A failure still outranks the interrupt: a run that both failed and is
 * waiting for input is a failed run.
 *
 * @group flowdrop_stategraph
 */
#[Group('flowdrop_stategraph')]
#[CoversClass(StateGraphOrchestrator::class)]
class StateGraphTerminalPrecedenceTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The orchestrator under test.
   */
  private StateGraphOrchestrator $orchestrator;

  /**
   * The mocked job generation service.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_pipeline\Service\JobGenerationService>
   */
  private $jobGeneration;

  /**
   * The in-memory checkpointer the engine writes through.
   */
  private MemoryCheckpointer $checkpointer;

  /**
   * The mocked pipeline storage, so the pipeline can reload as itself.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_runtime\Service\Storage\PipelineStorageInterface>
   */
  private $pipelineStorage;

  /**
   * The execution context last written to the pipeline.
   *
   * @var array<string, mixed>
   */
  private array $storedContext = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $logger = $this->prophesize(LoggerInterface::class);
    $logger->info(Argument::cetera());
    $logger->debug(Argument::cetera());
    $logger->error(Argument::cetera());
    $logger->warning(Argument::cetera());

    $config = $this->prophesize(ImmutableConfig::class);
    $config->get('max_iterations')->willReturn(100);
    $configFactory = $this->prophesize(ConfigFactoryInterface::class);
    $configFactory->get('flowdrop_stategraph.settings')->willReturn($config->reveal());

    $this->checkpointer = new MemoryCheckpointer($logger->reveal());
    $this->checkpointer->clear();
    $checkpointerFactory = $this->prophesize(CheckpointerFactory::class);
    $checkpointerFactory->create(Argument::any())->willReturn($this->checkpointer);

    $pipelineStorage = $this->prophesize(PipelineStorageInterface::class);
    $pipelineStorage->save(Argument::any());
    $pipelineStorage->resetCache(Argument::any());
    $this->pipelineStorage = $pipelineStorage;
    $registry = $this->prophesize(PipelineStorageRegistryInterface::class);
    $registry->getStorage(Argument::any())->willReturn($pipelineStorage->reveal());

    $jobStorage = $this->prophesize(JobStorageInterface::class);
    $jobStorage->save(Argument::any());
    $jobStorage->resetCache();

    $this->jobGeneration = $this->prophesize(JobGenerationService::class);
    $this->jobGeneration->getReadyJobs(Argument::any())->willReturn([]);
    // Clause 2 of the staleness barrier runs beside readiness in the same
    // pass; no fixture here models a loop, so it never reaches a verdict.
    $this->jobGeneration->getUnsatisfiableJobs(Argument::any())->willReturn([]);

    $eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
    $eventDispatcher->dispatch(Argument::any(), Argument::any())->willReturnArgument(0);

    $this->orchestrator = new StateGraphOrchestrator(
      $registry->reveal(),
      $jobStorage->reveal(),
      $this->prophesize(NodeRuntimeService::class)->reveal(),
      $this->jobGeneration->reveal(),
      $eventDispatcher->reveal(),
      $logger->reveal(),
      new StateManager($logger->reveal(), $configFactory->reveal()),
      $checkpointerFactory->reveal(),
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->checkpointer->clear();
    parent::tearDown();
  }

  /**
   * Builds a running pipeline over the given per-status job lists.
   *
   * @param bool $interrupted
   *   Whether the pipeline reports interrupted jobs.
   * @param array<string, list<\Drupal\flowdrop_job\FlowDropJobInterface>> $jobsByStatus
   *   Jobs keyed by job status.
   *
   * @return \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface>
   *   The pipeline prophecy.
   */
  private function pipeline(bool $interrupted, array $jobsByStatus = []) {
    $contextRef = &$this->storedContext;
    $pipeline = $this->prophesize(FlowDropPipelineRuntimeInterface::class);
    $pipeline->id()->willReturn('42');
    $pipeline->getStatus()->willReturn(PipelineStatus::Running->value);
    $pipeline->isReadyToStart()->willReturn(FALSE);
    $pipeline->isPaused()->willReturn(FALSE);
    $pipeline->isRunning()->willReturn(TRUE);
    $pipeline->getWorkflow()->willReturn(NULL);
    $pipeline->getJobs()->willReturn([]);
    $pipeline->getInputData()->willReturn([]);
    $pipeline->hasInterruptedJobs()->willReturn($interrupted);
    $pipeline->getExecutionContext()->willReturn([]);
    $pipeline->setExecutionContext(Argument::type('array'))
      ->will(function (array $args) use (&$contextRef, $pipeline) {
        $contextRef = $args[0];
        return $pipeline;
      });
    foreach ([JobStatus::Failed, JobStatus::Idle, JobStatus::Pending] as $status) {
      $pipeline->getJobsByStatus($status->value)
        ->willReturn($jobsByStatus[$status->value] ?? []);
    }
    $this->pipelineStorage->load('42')->willReturn($pipeline->reveal());
    return $pipeline;
  }

  /**
   * Builds a job reporting the given status and metadata.
   *
   * @param string $status
   *   The job status.
   * @param array<string, mixed> $metadata
   *   The job metadata.
   *
   * @return \Drupal\flowdrop_job\FlowDropJobInterface
   *   The revealed job.
   */
  private function job(string $status, array $metadata = []): FlowDropJobInterface {
    $job = $this->prophesize(FlowDropJobInterface::class);
    $job->id()->willReturn('job-' . $status);
    $job->getNodeId()->willReturn('node_' . $status);
    $job->getStatus()->willReturn($status);
    $job->getMetadata()->willReturn($metadata);
    $job->markAsSkipped()->willReturn($job);
    return $job->reveal();
  }

  /**
   * An interrupted pipeline pauses, and carries no paused reason.
   *
   * Covers spec-registry: ORC-11 (interrupted means PAUSED with NO stamped
   * reason — the reason is what gates the automatic Pause-signal creation,
   * so a HITL hold must leave it unset).
   */
  public function testInterruptedJobsPauseWithoutBudgetReason(): void {
    $pipeline = $this->pipeline(interrupted: TRUE);
    $pipeline->pause()->willReturn($pipeline)->shouldBeCalledOnce();
    $pipeline->markAsCompleted(Argument::any())->shouldNotBeCalled();
    $pipeline->markAsFailed(Argument::any())->shouldNotBeCalled();

    $response = $this->orchestrator->executePipeline($pipeline->reveal());

    $this->assertSame(PipelineStatus::Paused->value, $response->getStatus());
    $this->assertArrayNotHasKey(PausedReason::CONTEXT_KEY, $this->storedContext);
  }

  /**
   * An unhandled failure outranks the interrupt.
   *
   * Covers spec-registry: ORC-11 (the failure arm precedes the interrupted
   * arm: a run that failed AND holds an interrupt reports FAILED).
   */
  public function testFailureOutranksInterrupt(): void {
    $pipeline = $this->pipeline(interrupted: TRUE, jobsByStatus: [
      JobStatus::Failed->value => [$this->job(JobStatus::Failed->value)],
    ]);
    $pipeline->markAsFailed(Argument::type('string'))->willReturn($pipeline)->shouldBeCalledOnce();
    $pipeline->pause()->shouldNotBeCalled();

    $response = $this->orchestrator->executePipeline($pipeline->reveal());

    $this->assertSame(PipelineStatus::Failed->value, $response->getStatus());
  }

  /**
   * With nothing pending, interrupted or failed, the run completes.
   *
   * Covers spec-registry: ORC-11 (final arm on the stategraph engine too:
   * COMPLETED, with the remaining jobs marked SKIPPED).
   */
  public function testQuiescentRunCompletes(): void {
    $pipeline = $this->pipeline(interrupted: FALSE);
    $pipeline->markAsCompleted(Argument::any())->willReturn($pipeline)->shouldBeCalledOnce();
    $pipeline->pause()->shouldNotBeCalled();
    $pipeline->markAsFailed(Argument::any())->shouldNotBeCalled();

    $response = $this->orchestrator->executePipeline($pipeline->reveal());

    $this->assertSame(PipelineStatus::Completed->value, $response->getStatus());
    $this->assertArrayNotHasKey(PausedReason::CONTEXT_KEY, $this->storedContext);
  }

}
