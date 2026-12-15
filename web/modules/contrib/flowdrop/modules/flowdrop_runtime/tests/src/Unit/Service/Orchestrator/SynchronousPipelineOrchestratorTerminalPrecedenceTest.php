<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Orchestrator;

use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Constants\PausedReason;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_pipeline\Service\JobGenerationService;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_runtime\Event\PipelineCompletedEvent;
use Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousPipelineOrchestrator;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeService;
use Drupal\flowdrop_runtime\Service\Storage\JobStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Pins the order in which a run's terminal status is decided.
 *
 * The post-loop chain is a precedence ladder, not a set of independent
 * checks, and the order is what makes each outcome meaningful:
 *
 * 1. An unhandled failure fails the run — FAILED, and everything that never
 *    got to run is marked SKIPPED so no job is left dangling in IDLE.
 * 2. Otherwise, ready jobs still remaining means the loop stopped on its
 *    budget: PAUSED *with* a stamped reason, which is what turns the pause
 *    into a resumable system Pause signal.
 * 3. Otherwise the run is COMPLETED, again marking the untaken branches
 *    SKIPPED.
 *
 * A routed failure (`error_routed`) is a handled failure and must NOT reach
 * arm 1 — an error handler taking over is not the run blowing up. A pause
 * that carries no reason is a human hold; only budget pauses stamp one.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(SynchronousPipelineOrchestrator::class)]
class SynchronousPipelineOrchestratorTerminalPrecedenceTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The orchestrator under test.
   */
  private SynchronousPipelineOrchestrator $orchestrator;

  /**
   * The mocked job generation service.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_pipeline\Service\JobGenerationService>
   */
  private $jobGeneration;

  /**
   * The execution context last written to the pipeline.
   *
   * @var array<string, mixed>
   */
  private array $storedContext = [];

  /**
   * Every PipelineCompletedEvent the orchestrator dispatched.
   *
   * @var list<\Drupal\flowdrop_runtime\Event\PipelineCompletedEvent>
   */
  private array $completedEvents = [];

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

    $pipelineStorage = $this->prophesize(PipelineStorageInterface::class);
    $pipelineStorage->save(Argument::any());
    // The loop re-reads the persisted row before each job and before its
    // final write; no row means nothing ended the run elsewhere.
    $pipelineStorage->resetCache(Argument::any());
    $pipelineStorage->load(Argument::any())->willReturn(NULL);
    $registry = $this->prophesize(PipelineStorageRegistryInterface::class);
    $registry->getStorage(Argument::any())->willReturn($pipelineStorage->reveal());

    $completedRef = &$this->completedEvents;
    $eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
    $eventDispatcher->dispatch(Argument::any(), Argument::any())->willReturnArgument(0);
    $eventDispatcher
      ->dispatch(Argument::type(PipelineCompletedEvent::class), PipelineCompletedEvent::NAME)
      ->will(function (array $args) use (&$completedRef) {
        $completedRef[] = $args[0];
        return $args[0];
      });

    $this->jobGeneration = $this->prophesize(JobGenerationService::class);

    $jobStorage = $this->prophesize(JobStorageInterface::class);
    $jobStorage->save(Argument::any());
    $jobStorage->resetCache();

    $this->orchestrator = new SynchronousPipelineOrchestrator(
      $registry->reveal(),
      $jobStorage->reveal(),
      $this->prophesize(NodeRuntimeService::class)->reveal(),
      $this->jobGeneration->reveal(),
      $eventDispatcher->reveal(),
      $logger->reveal(),
    );
  }

  /**
   * Builds a job that reports the given status and metadata.
   *
   * @param string $status
   *   The job status.
   * @param array<string, mixed> $metadata
   *   The job metadata.
   *
   * @return \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_job\FlowDropJobInterface>
   *   The job prophecy, so callers can assert on markAsSkipped().
   */
  private function job(string $status, array $metadata = []) {
    $job = $this->prophesize(FlowDropJobInterface::class);
    $job->id()->willReturn('job-' . $status);
    $job->getNodeId()->willReturn('node_' . $status);
    $job->getStatus()->willReturn($status);
    $job->getMetadata()->willReturn($metadata);
    $job->markAsSkipped()->willReturn($job);
    return $job;
  }

  /**
   * Builds a running pipeline over the given per-status job lists.
   *
   * @param array<string, list<\Drupal\flowdrop_job\FlowDropJobInterface>> $jobsByStatus
   *   Jobs keyed by job status.
   *
   * @return \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface>
   *   The pipeline prophecy.
   */
  private function pipeline(array $jobsByStatus = []) {
    $contextRef = &$this->storedContext;
    $pipeline = $this->prophesize(FlowDropPipelineRuntimeInterface::class);
    $pipeline->id()->willReturn('42');
    $pipeline->getStatus()->willReturn(PipelineStatus::Running->value);
    $pipeline->isReadyToStart()->willReturn(FALSE);
    $pipeline->isPaused()->willReturn(FALSE);
    $pipeline->isRunning()->willReturn(TRUE);
    $pipeline->hasInterruptedJobs()->willReturn(FALSE);
    $pipeline->getWorkflow()->willReturn(NULL);
    $pipeline->getJobs()->willReturn([]);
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
    return $pipeline;
  }

  /**
   * An unhandled failure fails the run and skips what never ran.
   *
   * Covers spec-registry: ORC-11 (first arm of the terminal-status
   * precedence chain: unhandled failure means FAILED, and the remaining
   * jobs are marked SKIPPED).
   */
  public function testUnhandledFailureFailsTheRunAndSkipsTheRest(): void {
    $idle = $this->job(JobStatus::Idle->value);
    $pending = $this->job(JobStatus::Pending->value);
    $pipeline = $this->pipeline([
      JobStatus::Failed->value => [$this->job(JobStatus::Failed->value)->reveal()],
      JobStatus::Idle->value => [$idle->reveal()],
      JobStatus::Pending->value => [$pending->reveal()],
    ]);
    $pipeline->markAsFailed(Argument::type('string'))->willReturn($pipeline)->shouldBeCalledOnce();
    $pipeline->markAsCompleted(Argument::any())->shouldNotBeCalled();
    $pipeline->pause()->shouldNotBeCalled();
    $this->jobGeneration->getReadyJobs(Argument::any())->willReturn([]);

    $response = $this->orchestrator->executePipeline($pipeline->reveal());

    $this->assertSame(WorkflowSnapshot::STATUS_FAILED, $response->getStatus());
    $idle->markAsSkipped()->shouldHaveBeenCalled();
    $pending->markAsSkipped()->shouldHaveBeenCalled();
    $this->assertArrayNotHasKey(PausedReason::CONTEXT_KEY, $this->storedContext);
  }

  /**
   * A failure outranks remaining ready work.
   *
   * Covers spec-registry: ORC-11 (precedence: the failure arm is evaluated
   * before the ready-remaining pause arm, so a budget stop with a failed job
   * reports FAILED rather than PAUSED).
   */
  public function testFailureOutranksRemainingReadyWork(): void {
    $pipeline = $this->pipeline([
      JobStatus::Failed->value => [$this->job(JobStatus::Failed->value)->reveal()],
    ]);
    $pipeline->markAsFailed(Argument::type('string'))->willReturn($pipeline)->shouldBeCalledOnce();
    $pipeline->pause()->shouldNotBeCalled();
    // Ready work remains, and the loop stopped on its iteration budget.
    $this->jobGeneration->getReadyJobs(Argument::any())
      ->willReturn([$this->job(JobStatus::Pending->value)->reveal()]);

    $response = $this->orchestrator->executePipeline($pipeline->reveal(), 0);

    $this->assertSame(WorkflowSnapshot::STATUS_FAILED, $response->getStatus());
    $this->assertArrayNotHasKey(PausedReason::CONTEXT_KEY, $this->storedContext);
  }

  /**
   * A routed failure is handled, so the run does not fail on it.
   *
   * Covers spec-registry: ORC-11 (only *unhandled* failures reach the first
   * arm; an `error_routed` job is a handled failure and the run completes).
   */
  public function testRoutedFailureDoesNotFailTheRun(): void {
    $pipeline = $this->pipeline([
      JobStatus::Failed->value => [
        $this->job(JobStatus::Failed->value, ['error_routed' => TRUE])->reveal(),
      ],
    ]);
    $pipeline->markAsCompleted(Argument::any())->willReturn($pipeline)->shouldBeCalledOnce();
    $pipeline->markAsFailed(Argument::any())->shouldNotBeCalled();
    $this->jobGeneration->getReadyJobs(Argument::any())->willReturn([]);

    $response = $this->orchestrator->executePipeline($pipeline->reveal());

    $this->assertSame(WorkflowSnapshot::STATUS_COMPLETED, $response->getStatus());
  }

  /**
   * Ready jobs left over pause the run with a stamped budget reason.
   *
   * Covers spec-registry: ORC-11 (second arm: ready-remaining means PAUSED
   * with a `paused_reason` stamped in the execution context).
   */
  public function testReadyJobsRemainingPauseWithBudgetReason(): void {
    $idle = $this->job(JobStatus::Idle->value);
    $pipeline = $this->pipeline([JobStatus::Idle->value => [$idle->reveal()]]);
    $pipeline->pause()->willReturn($pipeline)->shouldBeCalledOnce();
    $pipeline->markAsCompleted(Argument::any())->shouldNotBeCalled();
    $pipeline->markAsFailed(Argument::any())->shouldNotBeCalled();
    $this->jobGeneration->getReadyJobs(Argument::any())
      ->willReturn([$this->job(JobStatus::Pending->value)->reveal()]);

    $response = $this->orchestrator->executePipeline($pipeline->reveal(), 0);

    $this->assertSame(WorkflowSnapshot::STATUS_PAUSED, $response->getStatus());
    $this->assertSame(
      PausedReason::MAX_ITERATIONS,
      $this->storedContext[PausedReason::CONTEXT_KEY] ?? NULL,
    );
    // A pause is not an outcome: the un-run jobs stay schedulable.
    $idle->markAsSkipped()->shouldNotHaveBeenCalled();
  }

  /**
   * A run with a question still open pauses, with no reason, instead of ending.
   *
   * Covers spec-registry: ORC-11 (the interrupted arm: after the failure arm
   * and before the ready-remaining arms; no budget reason is stamped, since
   * absence of a reason is the human-hold marker).
   */
  public function testOpenQuestionPausesTheRunWithNoReason(): void {
    $pipeline = $this->pipeline();
    $pipeline->hasInterruptedJobs()->willReturn(TRUE);
    $pipeline->pause()->willReturn($pipeline)->shouldBeCalledOnce();
    $pipeline->markAsCompleted(Argument::any())->shouldNotBeCalled();
    $pipeline->markAsFailed(Argument::any())->shouldNotBeCalled();
    $this->jobGeneration->getReadyJobs(Argument::any())->willReturn([]);

    $response = $this->orchestrator->executePipeline($pipeline->reveal());

    $this->assertSame(WorkflowSnapshot::STATUS_PAUSED, $response->getStatus());
    $this->assertArrayNotHasKey(PausedReason::CONTEXT_KEY, $this->storedContext);
  }

  /**
   * A quiescent run completes and skips the branches never taken.
   *
   * Covers spec-registry: ORC-11 (final arm: no failure and no ready work
   * left means COMPLETED, with the remaining jobs marked SKIPPED and no
   * paused reason stamped).
   */
  public function testQuiescentRunCompletesAndSkipsTheRest(): void {
    $idle = $this->job(JobStatus::Idle->value);
    $pipeline = $this->pipeline([JobStatus::Idle->value => [$idle->reveal()]]);
    $pipeline->markAsCompleted(Argument::any())->willReturn($pipeline)->shouldBeCalledOnce();
    $pipeline->markAsFailed(Argument::any())->shouldNotBeCalled();
    $pipeline->pause()->shouldNotBeCalled();
    $this->jobGeneration->getReadyJobs(Argument::any())->willReturn([]);

    $response = $this->orchestrator->executePipeline($pipeline->reveal());

    $this->assertSame(WorkflowSnapshot::STATUS_COMPLETED, $response->getStatus());
    $idle->markAsSkipped()->shouldHaveBeenCalled();
    $this->assertArrayNotHasKey(PausedReason::CONTEXT_KEY, $this->storedContext);
    $this->assertCount(1, $this->completedEvents);
    $this->assertSame(WorkflowSnapshot::STATUS_COMPLETED, $this->completedEvents[0]->getStatus());
  }

}
