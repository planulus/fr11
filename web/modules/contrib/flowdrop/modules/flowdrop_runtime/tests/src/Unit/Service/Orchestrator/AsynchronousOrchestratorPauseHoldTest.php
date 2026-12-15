<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Orchestrator;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationResponse;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_pipeline\Constants\PausedReason;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_pipeline\Service\JobGenerationService;
use Drupal\flowdrop_runtime\Service\Orchestrator\AsynchronousOrchestrator;
use Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousPipelineOrchestrator;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeServiceInterface;
use Drupal\flowdrop_runtime\Service\Storage\JobStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * A human pause holds on the async engine; only budget pauses auto-resume.
 *
 * The async queue worker used to resume ANY paused pipeline it dequeued,
 * which made a human-in-the-loop pause (HITL interrupt, operator Pause
 * signal) silently un-pause itself. The auto-resume and the re-queue are
 * both gated on a stamped budget reason: async chunking depends on
 * budget-pause -> re-queue -> resume, while a pause without a budget
 * reason is a human hold that only an explicit resume may lift.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(AsynchronousOrchestrator::class)]
class AsynchronousOrchestratorPauseHoldTest extends UnitTestCase {

  /**
   * The orchestrator under test.
   */
  private AsynchronousOrchestrator $orchestrator;

  /**
   * The mocked sync pipeline orchestrator the worker delegates to.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousPipelineOrchestrator
   */
  private SynchronousPipelineOrchestrator $syncOrchestrator;

  /**
   * The mocked execution queue.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Queue\QueueInterface
   */
  private QueueInterface $queue;

  /**
   * The mocked pipeline storage.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\flowdrop_runtime\Service\Storage\PipelineStorageInterface
   */
  private PipelineStorageInterface $pipelineStorage;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->pipelineStorage = $this->createMock(PipelineStorageInterface::class);
    $registry = $this->createMock(PipelineStorageRegistryInterface::class);
    $registry->method('getStorage')->willReturn($this->pipelineStorage);

    $this->queue = $this->createMock(QueueInterface::class);
    $queueFactory = $this->createMock(QueueFactory::class);
    $queueFactory->method('get')->willReturn($this->queue);

    $this->syncOrchestrator = $this->createMock(SynchronousPipelineOrchestrator::class);

    $this->orchestrator = new AsynchronousOrchestrator(
      $registry,
      $this->createMock(JobStorageInterface::class),
      $this->createMock(NodeRuntimeServiceInterface::class),
      $this->createMock(JobGenerationService::class),
      $this->createMock(EventDispatcherInterface::class),
      $this->createMock(LoggerInterface::class),
      $queueFactory,
      $this->syncOrchestrator,
      $this->grantingLock(),
    );
  }

  /**
   * A lock that always grants the claim.
   *
   * These tests are about what happens once a worker holds the execution
   * claim (ORC-14); the claim's own refusal arm is asserted in
   * AsynchronousOrchestratorQueuedResponseTest.
   *
   * @return \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Lock\LockBackendInterface
   *   The lock mock.
   */
  private function grantingLock(): LockBackendInterface {
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    return $lock;
  }

  /**
   * Builds a pipeline mock with the given pause state and context.
   *
   * @param bool $paused
   *   Whether the pipeline reports itself paused.
   * @param bool $running
   *   Whether the pipeline reports itself running.
   * @param array<string, mixed> $context
   *   The execution context (may carry a paused reason).
   *
   * @return \PHPUnit\Framework\MockObject\MockObject&\Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface
   *   The pipeline mock.
   */
  private function buildPipeline(bool $paused, bool $running, array $context): FlowDropPipelineRuntimeInterface {
    $pipeline = $this->createMock(FlowDropPipelineRuntimeInterface::class);
    $pipeline->method('id')->willReturn('7');
    $pipeline->method('isPaused')->willReturn($paused);
    $pipeline->method('isRunning')->willReturn($running);
    $pipeline->method('getExecutionContext')->willReturn($context);
    return $pipeline;
  }

  /**
   * A pause without a budget reason holds: no resume, no execution.
   *
   * Covers spec-registry: INT-12 (a HITL/operator pause carries no budget
   * reason and holds on the async engine until an explicit resume).
   */
  public function testHumanPauseIsHeldNotAutoResumed(): void {
    $pipeline = $this->buildPipeline(paused: TRUE, running: FALSE, context: []);
    $pipeline->expects($this->never())->method('resume');
    $this->syncOrchestrator->expects($this->never())->method('executePipeline');
    $this->queue->expects($this->never())->method('createItem');
    $this->pipelineStorage->expects($this->never())->method('save');

    $this->orchestrator->executePipeline($pipeline);
  }

  /**
   * A budget pause auto-resumes and re-enters execution.
   *
   * Covers spec-registry: INT-12 (budget pauses keep auto-resuming —
   * async chunking depends on budget-pause -> re-queue -> resume).
   */
  public function testBudgetPauseAutoResumes(): void {
    $pipeline = $this->buildPipeline(paused: TRUE, running: TRUE, context: [
      PausedReason::CONTEXT_KEY => PausedReason::TIME_BUDGET,
    ]);
    $pipeline->expects($this->once())->method('resume');

    $this->syncOrchestrator->expects($this->once())
      ->method('executePipeline')
      ->willReturn(new OrchestrationResponse('7', WorkflowSnapshot::STATUS_FAILED, [], 0.1, []));

    $this->orchestrator->executePipeline($pipeline);
  }

  /**
   * A run that pauses on its budget is re-queued for continuation.
   *
   * Covers spec-registry: INT-12 (budget pause -> re-queue).
   */
  public function testBudgetPauseOutcomeIsRequeued(): void {
    $pipeline = $this->buildPipeline(paused: FALSE, running: TRUE, context: [
      PausedReason::CONTEXT_KEY => PausedReason::MAX_ITERATIONS,
    ]);

    $this->syncOrchestrator->method('executePipeline')
      ->willReturn(new OrchestrationResponse('7', WorkflowSnapshot::STATUS_PAUSED, [], 0.1, []));
    $this->queue->expects($this->once())->method('createItem');

    $this->orchestrator->executePipeline($pipeline);
  }

  /**
   * A run paused by a human mid-run is NOT re-queued.
   *
   * Covers spec-registry: INT-12 (a pause without a budget reason is a
   * human hold; the worker must not schedule its own resume).
   */
  public function testHumanPauseOutcomeIsNotRequeued(): void {
    $pipeline = $this->buildPipeline(paused: FALSE, running: TRUE, context: []);

    $this->syncOrchestrator->method('executePipeline')
      ->willReturn(new OrchestrationResponse('7', WorkflowSnapshot::STATUS_PAUSED, [], 0.1, []));
    $this->queue->expects($this->never())->method('createItem');

    $this->orchestrator->executePipeline($pipeline);
  }

}
