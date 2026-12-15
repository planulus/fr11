<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Lock\DatabaseLockBackend;
use Symfony\Component\DependencyInjection\Reference;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_runtime\Event\PipelineCompletedEvent;
use Drupal\flowdrop_runtime\Service\Orchestrator\AsynchronousOrchestrator;

/**
 * The queue worker and the per-run execution claim.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[RunTestsInSeparateProcesses]
class PipelineExecutionWorkerClaimTest extends WorkflowExecutionTestBase {

  /**
   * {@inheritdoc}
   *
   * The kernel `lock` service is a NullLockBackend that never refuses; the
   * claim needs a real one, with the "other process" modelled as a second
   * independent backend instance.
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('lock', DatabaseLockBackend::class)
      ->addArgument(new Reference('database'));
  }

  /**
   * An item for a run another process is executing is delayed, not consumed.
   *
   * Covers spec-registry: ORC-14 (a refused claim leaves the item in the
   * queue for a later pass; consuming it would strand a budget-paused run
   * whose continuation item was the only thing that would resume it).
   */
  public function testItemForClaimedRunIsDelayedNotConsumed(): void {
    $pipeline = $this->queuedPipeline('worker_claimed');
    $pipelineId = (string) $pipeline->id();

    $other = new DatabaseLockBackend($this->container->get('database'));
    $this->assertTrue($other->acquire(AsynchronousOrchestrator::CLAIM_PREFIX . $pipelineId, 120.0));

    $worker = $this->container->get('plugin.manager.queue_worker')
      ->createInstance('flowdrop_runtime_pipeline_execution');

    try {
      $worker->processItem(['pipeline_id' => $pipelineId, 'action' => 'execute']);
      $this->fail('A claimed run must delay the item, not consume it.');
    }
    catch (DelayedRequeueException $e) {
      $this->assertGreaterThan(0, $e->getDelay());
    }

    $after = $this->loadPipeline($pipelineId);
    $this->assertSame(PipelineStatus::Running->value, $after->getStatus(), $this->jobTrail($after));
    foreach ($after->getJobs() as $job) {
      $this->assertNotSame(JobStatus::Completed->value, $job->getStatus(), 'Nothing ran.');
    }
  }

  /**
   * A duplicate item for a run already finished does not finish it again.
   *
   * Covers spec-registry: INT-11 (a terminal run is not re-entered) and
   * ORC-15 (one completion announcement). The worker's copy of the run was
   * loaded while it was still running; the claim is only taken afterwards, so
   * what the worker must act on is the run as it is stored once it holds the
   * claim, not the copy it came in with.
   */
  public function testDuplicateItemForFinishedRunDoesNotCompleteItAgain(): void {
    $pipeline = $this->queuedPipeline('worker_duplicate');
    $pipelineId = (string) $pipeline->id();

    $trail = $this->jobTrail($pipeline);

    // This process's entity cache holds the run as it was while running.
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline');
    $storage->resetCache([$pipelineId]);
    $cached = $storage->load($pipelineId);
    $this->assertInstanceOf(FlowDropPipelineRuntimeInterface::class, $cached);
    $this->assertSame(PipelineStatus::Running->value, $cached->getStatus());

    // Another worker finished the run, written behind that cache.
    $this->container->get('database')->update('flowdrop_pipeline')
      ->fields(['status' => PipelineStatus::Completed->value])
      ->condition('id', $pipelineId)
      ->execute();

    $announced = [];
    $dispatcher = $this->container->get('event_dispatcher');
    $dispatcher->addListener('flowdrop.pipeline.completed', function () use (&$announced): void {
      $announced[] = 'flowdrop.pipeline.completed';
    });
    $dispatcher->addListener(PipelineCompletedEvent::NAME, function (PipelineCompletedEvent $event) use (&$announced): void {
      $announced[] = $event->getStatus();
    });

    $worker = $this->container->get('plugin.manager.queue_worker')
      ->createInstance('flowdrop_runtime_pipeline_execution');
    $worker->processItem(['pipeline_id' => $pipelineId, 'action' => 'execute']);

    $this->assertSame([], $announced, 'A finished run is not announced a second time.');
    $after = $this->loadPipeline($pipelineId);
    $this->assertSame(PipelineStatus::Completed->value, $after->getStatus());
    $this->assertSame(str_replace('pipeline=running', 'pipeline=completed', $trail), $this->jobTrail($after), 'Nothing was run or skipped against the finished run.');
  }

  /**
   * Queues a two-job async run and returns it.
   */
  protected function queuedPipeline(string $id): FlowDropPipelineRuntimeInterface {
    $workflow = $this->createWorkflow($id, [
      $this->loggerNode('first', 'one'),
      $this->loggerNode('second', 'two'),
    ], [
      $this->edge('first', 'trigger', 'second', 'trigger'),
    ]);

    $orchestrator = $this->container->get('flowdrop_runtime.asynchronous_orchestrator');
    $this->assertInstanceOf(AsynchronousOrchestrator::class, $orchestrator);
    $response = $orchestrator->orchestrate(new OrchestrationRequest(
      (string) $workflow->id(),
      OrchestrationRequest::generatePipelineId((string) $workflow->id()),
      [
        'id' => $workflow->id(),
        'label' => $workflow->getLabel(),
        'nodes' => $workflow->getNodes(),
        'edges' => $workflow->getEdges(),
        'metadata' => $workflow->getMetadata(),
      ],
      [],
      [],
    ));
    $pipelineId = $response->getResults()['pipeline_id'] ?? NULL;
    $this->assertIsScalar($pipelineId);
    return $this->loadPipeline((string) $pipelineId);
  }

}
