<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Orchestrator;

use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueInterface;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_pipeline\Service\JobGenerationService;
use Drupal\flowdrop_runtime\Service\Orchestrator\AsynchronousOrchestrator;
use Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousPipelineOrchestrator;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeServiceInterface;
use Drupal\flowdrop_runtime\Service\Storage\JobStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * The async strategy hands the run to a queue and returns immediately.
 *
 * "Asynchronous" is a promise about the *request*: the caller gets a
 * `queued` acknowledgement and nothing in the graph runs before the response
 * is written. A single node executed in-request would break the promise —
 * a slow model call would block the trigger's originating page load, and a
 * fatal there would take the save with it.
 *
 * The remaining tests cover the other half: the handover is claimed. A
 * per-run lock spans the readiness check, the status write and the enqueue,
 * and spans the whole of `executePipeline()`, so a second worker either
 * enqueues nothing or executes nothing rather than running the pipeline
 * alongside the first. The claim is also what serialises the unlocked
 * promote-and-save in `JobGenerationService::getReadyJobs()` on the queue
 * path, since every call to it on that path happens inside the claim.
 *
 * A genuinely concurrent double-claim is not reproducible in a
 * single-process test, so what is asserted here is the contract the claim
 * is built on: acquire refused means no work, acquire granted means the
 * claim is released again afterwards.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(AsynchronousOrchestrator::class)]
class AsynchronousOrchestratorQueuedResponseTest extends UnitTestCase {

  /**
   * The orchestrator under test.
   */
  private AsynchronousOrchestrator $orchestrator;

  /**
   * The mocked execution queue.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Queue\QueueInterface
   */
  private QueueInterface $queue;

  /**
   * The mocked node runtime — the thing that must NOT run in-request.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeServiceInterface
   */
  private NodeRuntimeServiceInterface $nodeRuntime;

  /**
   * The mocked sync pipeline engine the queue worker would delegate to.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousPipelineOrchestrator
   */
  private SynchronousPipelineOrchestrator $syncOrchestrator;

  /**
   * The pre-created pipeline the orchestrator reuses.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface
   */
  private FlowDropPipelineRuntimeInterface $pipeline;

  /**
   * The mocked pipeline storage registry.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface
   */
  private PipelineStorageRegistryInterface $registry;

  /**
   * The mocked queue factory.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Queue\QueueFactory
   */
  private QueueFactory $queueFactory;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $job = $this->createMock(FlowDropJobInterface::class);

    $this->pipeline = $this->createMock(FlowDropPipelineRuntimeInterface::class);
    $this->pipeline->method('id')->willReturn('7');
    $this->pipeline->method('isReadyToStart')->willReturn(TRUE);
    $this->pipeline->method('getStatus')->willReturn(PipelineStatus::Running->value);
    $this->pipeline->method('getJobs')->willReturn([$job]);
    $this->pipeline->method('calculateJobCounts')->willReturn(['total' => 1]);
    $this->pipeline->method('getExecutionContext')->willReturn([]);

    $pipelineStorage = $this->createMock(PipelineStorageInterface::class);
    $pipelineStorage->method('load')->willReturn($this->pipeline);
    $registry = $this->createMock(PipelineStorageRegistryInterface::class);
    $registry->method('getStorage')->willReturn($pipelineStorage);

    $this->queue = $this->createMock(QueueInterface::class);
    $queueFactory = $this->createMock(QueueFactory::class);
    $queueFactory->method('get')->willReturn($this->queue);

    $this->nodeRuntime = $this->createMock(NodeRuntimeServiceInterface::class);
    $this->syncOrchestrator = $this->createMock(SynchronousPipelineOrchestrator::class);

    $this->registry = $registry;
    $this->queueFactory = $queueFactory;

    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $this->orchestrator = $this->orchestratorWithLock($lock);
  }

  /**
   * Builds the orchestrator over a given lock backend.
   *
   * The lock is ORC-14's claim, so a test that is about the claim supplies
   * its own; everything else runs against one that always grants.
   *
   * @param \Drupal\Core\Lock\LockBackendInterface $lock
   *   The lock backend to build against.
   *
   * @return \Drupal\flowdrop_runtime\Service\Orchestrator\AsynchronousOrchestrator
   *   The orchestrator.
   */
  private function orchestratorWithLock(LockBackendInterface $lock): AsynchronousOrchestrator {
    return new AsynchronousOrchestrator(
      $this->registry,
      $this->createMock(JobStorageInterface::class),
      $this->nodeRuntime,
      $this->createMock(JobGenerationService::class),
      $this->createMock(EventDispatcherInterface::class),
      $this->createMock(LoggerInterface::class),
      $this->queueFactory,
      $this->syncOrchestrator,
      $lock,
    );
  }

  /**
   * Orchestration returns "queued" and executes nothing in-request.
   *
   * Covers spec-registry: ORC-12 (async returns `"queued"` immediately, with
   * no in-request execution — the pipeline is handed to the queue instead).
   */
  public function testOrchestrateReturnsQueuedWithoutExecuting(): void {
    $this->nodeRuntime->expects($this->never())->method('executeNode');
    $this->syncOrchestrator->expects($this->never())->method('executePipeline');
    $this->queue->expects($this->once())
      ->method('createItem')
      ->with($this->callback(static function (mixed $item): bool {
        return is_array($item)
          && $item['pipeline_id'] === '7'
          && $item['action'] === 'execute';
      }));

    $response = $this->orchestrator->orchestrate(new OrchestrationRequest(
      workflowId: 'wf',
      pipelineId: 'exec-1',
      workflow: ['id' => 'wf', 'nodes' => [], 'edges' => []],
      initialData: [],
      options: ['pipeline_entity_id' => '7'],
    ));

    $this->assertSame('queued', $response->getStatus());
    $this->assertSame('exec-1', $response->getExecutionId());
    $this->assertSame('7', $response->getResults()['pipeline_id']);
    $this->assertSame(0, $response->getResults()['injected_jobs']);
    $this->assertSame(0.0, $response->getExecutionTime());
    $this->assertFalse($response->getMetadata()['has_preloaded_state']);
  }

  /**
   * Two starters race; one claims the run, and it is enqueued once.
   *
   * Covers spec-registry: ORC-14 (the handover is atomic — the readiness
   * check, the status write and the enqueue happen under one claim, so the
   * loser of the race enqueues nothing rather than delivering the run a
   * second time).
   *
   * The lock grants the first `acquire()` and refuses the second, which is
   * what a second worker sees while the first holds the claim. Without the
   * claim both callers passed `isReadyToStart()` and both enqueued.
   */
  public function testOnlyTheClaimantEnqueuesTheRun(): void {
    $items = [];
    $this->queue->expects($this->once())
      ->method('createItem')
      ->willReturnCallback(static function (mixed $item) use (&$items): bool {
        $items[] = is_array($item) ? $item : [];
        return TRUE;
      });

    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturnOnConsecutiveCalls(TRUE, FALSE);
    $lock->expects($this->once())
      ->method('release')
      ->with('flowdrop_pipeline_execution_7');
    $orchestrator = $this->orchestratorWithLock($lock);

    $this->assertTrue($orchestrator->startPipeline($this->pipeline));
    // The loser reports failure rather than starting a second handover, and
    // releases nothing — releasing a claim it never held would hand the run
    // to a third caller while the first is still working.
    $this->assertFalse($orchestrator->startPipeline($this->pipeline));

    $this->assertCount(1, $items);
    $this->assertSame('7', $items[0]['pipeline_id']);
    $this->assertSame('execute', $items[0]['action']);
  }

  /**
   * A worker that cannot claim the run executes nothing.
   *
   * Covers spec-registry: ORC-14 (no unit of work is executed twice because
   * two workers claimed it concurrently). A duplicate queue item is
   * therefore harmless: the second worker finds the claim held and hands the
   * item back with a delay instead of running the pipeline alongside the first.
   */
  public function testRefusedClaimExecutesNothing(): void {
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(FALSE);
    $lock->expects($this->never())->method('release');

    $this->syncOrchestrator->expects($this->never())->method('executePipeline');
    $this->nodeRuntime->expects($this->never())->method('executeNode');

    $this->expectException(DelayedRequeueException::class);
    $this->orchestratorWithLock($lock)->executePipeline($this->pipeline);
  }

  /**
   * The claim is released once the run has been handed over.
   *
   * Covers spec-registry: ORC-14. A claim that outlived its holder would
   * block the run until the lock's own lifetime expired, turning a
   * correctness fix into a stall.
   */
  public function testTheClaimIsReleasedAfterTheHandover(): void {
    $this->queue->method('createItem')->willReturn(TRUE);

    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $lock->expects($this->once())
      ->method('release')
      ->with('flowdrop_pipeline_execution_7');

    $this->assertTrue($this->orchestratorWithLock($lock)->startPipeline($this->pipeline));
  }

}
