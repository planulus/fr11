<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Plugin\QueueWorker;

use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_runtime\Plugin\QueueWorker\PipelineExecutionWorker;
use Drupal\flowdrop_runtime\Service\Orchestrator\AsynchronousOrchestrator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Pins the failure policy of the pipeline execution queue worker.
 *
 * A failing item must never take the queue down with it: broken items are
 * consumed, database failures are retried a bounded number of times, and
 * every terminal failure marks the pipeline FAILED instead of leaving it
 * in RUNNING. SuspendQueueException and RequeueException must never
 * escape processItem().
 *
 * @group flowdrop_runtime
 */
#[CoversClass(PipelineExecutionWorker::class)]
class PipelineExecutionWorkerTest extends UnitTestCase {

  /**
   * The mocked orchestrator.
   */
  private AsynchronousOrchestrator&MockObject $orchestrator;

  /**
   * The mocked queue this worker re-queues retryable items into.
   */
  private QueueInterface&MockObject $queue;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->orchestrator = $this->createMock(AsynchronousOrchestrator::class);
    $this->queue = $this->createMock(QueueInterface::class);
  }

  /**
   * Creates a pipeline double.
   */
  private function createPipeline(): FlowDropPipelineInterface&MockObject {
    $pipeline = $this->createMock(FlowDropPipelineInterface::class);
    $pipeline->method('id')->willReturn('42');
    $pipeline->method('markAsFailed')->willReturnSelf();
    return $pipeline;
  }

  /**
   * Builds a worker whose pipeline storage resolves id "42" to $pipeline.
   */
  private function createWorker(?FlowDropPipelineInterface $pipeline): PipelineExecutionWorker {
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->willReturnCallback(
      static fn($id) => $id === '42' ? $pipeline : NULL,
    );

    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')
      ->with('flowdrop_pipeline')
      ->willReturn($storage);

    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggerFactory->method('get')
      ->willReturn($this->createMock(LoggerChannelInterface::class));

    $queueFactory = $this->createMock(QueueFactory::class);
    $queueFactory->method('get')
      ->with('flowdrop_runtime_pipeline_execution')
      ->willReturn($this->queue);

    return new PipelineExecutionWorker(
      [],
      'flowdrop_runtime_pipeline_execution',
      [],
      $this->orchestrator,
      $entityTypeManager,
      $loggerFactory,
      $queueFactory,
    );
  }

  /**
   * A payload without a pipeline id is consumed, not retried.
   */
  public function testMalformedItemIsConsumed(): void {
    $worker = $this->createWorker(NULL);
    $this->orchestrator->expects($this->never())->method('executePipeline');
    $this->queue->expects($this->never())->method('createItem');

    $worker->processItem(['action' => 'execute']);
    $worker->processItem('not-an-array');
  }

  /**
   * An item for a deleted pipeline is consumed, not retried.
   */
  public function testMissingPipelineIsConsumed(): void {
    $worker = $this->createWorker(NULL);
    $this->orchestrator->expects($this->never())->method('executePipeline');
    $this->queue->expects($this->never())->method('createItem');

    $worker->processItem(['pipeline_id' => 'gone']);
  }

  /**
   * An unknown action is consumed without touching the orchestrator.
   */
  public function testUnknownActionIsConsumed(): void {
    $pipeline = $this->createPipeline();
    $worker = $this->createWorker($pipeline);
    $this->orchestrator->expects($this->never())->method('executePipeline');
    $this->orchestrator->expects($this->never())->method('startPipeline');
    $pipeline->expects($this->never())->method('markAsFailed');

    $worker->processItem(['pipeline_id' => '42', 'action' => 'explode']);
  }

  /**
   * The execute and start actions dispatch to the orchestrator.
   */
  public function testActionsDispatchToOrchestrator(): void {
    $pipeline = $this->createPipeline();
    $worker = $this->createWorker($pipeline);

    $this->orchestrator->expects($this->exactly(2))
      ->method('executePipeline')
      ->with($pipeline);
    $this->orchestrator->expects($this->once())
      ->method('startPipeline')
      ->with($pipeline);

    $worker->processItem(['pipeline_id' => '42', 'action' => 'execute']);
    $worker->processItem(['pipeline_id' => '42', 'action' => 'reevaluate']);
    $worker->processItem(['pipeline_id' => '42', 'action' => 'start']);
  }

  /**
   * A database failure re-queues the item with an incremented counter.
   */
  public function testDatabaseFailureRequeuesWithAttemptCounter(): void {
    $pipeline = $this->createPipeline();
    $worker = $this->createWorker($pipeline);
    $this->orchestrator->method('executePipeline')
      ->willThrowException(new DatabaseExceptionWrapper('deadlock detected'));

    $this->queue->expects($this->once())
      ->method('createItem')
      ->with([
        'pipeline_id' => '42',
        'action' => 'execute',
        'attempts' => 1,
      ]);
    $pipeline->expects($this->never())->method('markAsFailed');

    $worker->processItem(['pipeline_id' => '42', 'action' => 'execute']);
  }

  /**
   * A retried resume item keeps the answer it carries.
   *
   * The interrupt and job ids are what let the resume reset the answered
   * job; a re-created item without them would find the job still
   * interrupted and leave the run paused for good.
   */
  public function testDatabaseFailureKeepsTheResumePayload(): void {
    $pipeline = $this->createPipeline();
    $worker = $this->createWorker($pipeline);
    $this->orchestrator->method('resumePipeline')
      ->willThrowException(new DatabaseExceptionWrapper('deadlock detected'));

    $this->queue->expects($this->once())
      ->method('createItem')
      ->with([
        'attempts' => 1,
        'pipeline_id' => '42',
        'action' => 'resume',
        'interrupt_id' => 'int-1',
        'job_id' => 7,
      ]);
    $pipeline->expects($this->never())->method('markAsFailed');

    $worker->processItem([
      'pipeline_id' => '42',
      'action' => 'resume',
      'interrupt_id' => 'int-1',
      'job_id' => 7,
    ]);
  }

  /**
   * A database failure past the attempt cap marks the pipeline FAILED.
   */
  public function testDatabaseFailurePastCapFailsPipeline(): void {
    $pipeline = $this->createPipeline();
    $worker = $this->createWorker($pipeline);
    $this->orchestrator->method('executePipeline')
      ->willThrowException(new DatabaseExceptionWrapper('deadlock detected'));

    $this->queue->expects($this->never())->method('createItem');
    $pipeline->expects($this->once())->method('markAsFailed');
    $pipeline->expects($this->once())->method('save');

    $worker->processItem([
      'pipeline_id' => '42',
      'action' => 'execute',
      'attempts' => PipelineExecutionWorker::MAX_ATTEMPTS - 1,
    ]);
  }

  /**
   * An unexpected throwable marks the pipeline FAILED and consumes the item.
   *
   * The engine's own error handling happens inside the orchestrator; the
   * worker must record a terminal state instead of suspending the queue
   * or requeueing — a \RuntimeException here previously suspended the
   * whole queue for every other pipeline.
   */
  public function testUnexpectedThrowableFailsPipeline(): void {
    $pipeline = $this->createPipeline();
    $worker = $this->createWorker($pipeline);
    $this->orchestrator->method('executePipeline')
      ->willThrowException(new \RuntimeException('connection timeout while locked'));

    $this->queue->expects($this->never())->method('createItem');
    $pipeline->expects($this->once())
      ->method('markAsFailed')
      ->with($this->stringContains('connection timeout while locked'));
    $pipeline->expects($this->once())->method('save');

    $worker->processItem(['pipeline_id' => '42', 'action' => 'execute']);
  }

  /**
   * PHP engine errors (TypeError etc.) are handled like any failure.
   */
  public function testEngineErrorFailsPipeline(): void {
    $pipeline = $this->createPipeline();
    $worker = $this->createWorker($pipeline);
    $this->orchestrator->method('executePipeline')
      ->willThrowException(new \TypeError('null given'));

    $pipeline->expects($this->once())->method('markAsFailed');
    $pipeline->expects($this->once())->method('save');

    $worker->processItem(['pipeline_id' => '42', 'action' => 'execute']);
  }

}
