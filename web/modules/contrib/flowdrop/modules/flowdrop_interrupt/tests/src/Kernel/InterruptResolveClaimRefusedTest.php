<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\Core\Queue\QueueInterface;
use Drupal\Core\Queue\QueueWorkerInterface;
use Symfony\Component\DependencyInjection\Reference;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_runtime\Service\Orchestrator\AsynchronousOrchestrator;

/**
 * An answer given while another executor holds the run is not lost.
 *
 * The person's resolve succeeds whoever holds the run's execution claim.
 * When the claim is held, the resolver cannot run the run, so it queues a
 * `resume` item: the worker takes the claim, resets the answered job, and
 * runs the run. Until then the job stays interrupted, so the holder never
 * sees a half-resumed run.
 *
 * @group flowdrop_interrupt
 */
#[Group('flowdrop_interrupt')]
#[RunTestsInSeparateProcesses]
class InterruptResolveClaimRefusedTest extends WorkflowExecutionTestBase {

  /**
   * {@inheritdoc}
   *
   * The kernel `lock` service never refuses; the claim needs a real one,
   * with the other executor modelled as a second backend instance.
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('lock', DatabaseLockBackend::class)
      ->addArgument(new Reference('database'));
  }

  /**
   * An answered question on a claimed run is queued, then run by the worker.
   *
   * Covers spec-registry: ORC-14 (one executor per run; the resolve takes the
   * claim) and INT-3 (the answered job is reset and the run resumed).
   */
  public function testAnswerOnClaimedRunIsQueuedForTheWorker(): void {
    $pipelineId = $this->pausedOnQuestion('k3_claimed');
    $interrupt = $this->pendingQuestion($pipelineId);
    $queue = $this->executionQueue();

    $other = new DatabaseLockBackend($this->container->get('database'));
    $this->assertTrue($other->acquire(AsynchronousOrchestrator::CLAIM_PREFIX . $pipelineId, 120.0));

    $resolved = $this->container->get('flowdrop_interrupt.manager')
      ->resolveInterrupt((string) $interrupt->uuid(), TRUE, 1);
    $this->assertNotNull($resolved, 'The resolve succeeds while the run is claimed.');

    $after = $this->loadPipeline($pipelineId);
    $this->assertSame(PipelineStatus::Paused->value, $after->getStatus(), $this->jobTrail($after));
    $this->assertSame(JobStatus::Interrupted->value, $this->jobStatusForNode($after, 'confirm'),
      'The job stays interrupted until the resume holds the claim.');
    $this->assertSame(1, $queue->numberOfItems(), 'The resolve queues the resume.');

    $other->release(AsynchronousOrchestrator::CLAIM_PREFIX . $pipelineId);
    $data = $this->claimItemData($queue);
    $this->assertSame('resume', $data['action'] ?? NULL);
    $this->worker()->processItem($data);

    $after = $this->loadPipeline($pipelineId);
    $this->assertSame(PipelineStatus::Completed->value, $after->getStatus(), $this->jobTrail($after));
    $this->assertSame(JobStatus::Completed->value, $this->jobStatusForNode($after, 'log_after'));
  }

  /**
   * A resume item for a run whose question is still open leaves it paused.
   *
   * Covers spec-registry: ORC-11 (an interrupted job pauses the run) and
   * INT-12 (a human hold is lifted only by its answer).
   */
  public function testResumeItemDoesNotRunOverAnOpenQuestion(): void {
    $pipelineId = $this->pausedOnQuestion('k3_open');

    $this->worker()->processItem([
      'pipeline_id' => $pipelineId,
      'action' => 'resume',
      'interrupt_id' => 'some-other-interrupt',
    ]);

    $after = $this->loadPipeline($pipelineId);
    $this->assertSame(PipelineStatus::Paused->value, $after->getStatus(), $this->jobTrail($after));
    $this->assertSame(JobStatus::Interrupted->value, $this->jobStatusForNode($after, 'confirm'));
    $this->assertSame(JobStatus::Idle->value, $this->jobStatusForNode($after, 'log_after'), $this->jobTrail($after));
  }

  /**
   * Launches a run that pauses on a confirmation question.
   */
  protected function pausedOnQuestion(string $id): string {
    $workflow = $this->createWorkflow($id, [
      $this->loggerNode('log_before', 'before'),
      $this->confirmationNode('confirm'),
      $this->loggerNode('log_after', 'after'),
    ], [
      $this->edge('log_before', 'trigger', 'confirm', 'trigger'),
      $this->edge('confirm', 'trigger', 'log_after', 'trigger'),
    ], ['type' => OrchestratorHelperInterface::SYNCHRONOUS_PIPELINE]);

    $pipelineId = $this->launchAndWait($workflow)->pipelineId;
    $pipeline = $this->loadPipeline($pipelineId);
    $this->assertSame(PipelineStatus::Paused->value, $pipeline->getStatus(), $this->jobTrail($pipeline));
    $this->assertSame(JobStatus::Interrupted->value, $this->jobStatusForNode($pipeline, 'confirm'));
    $this->executionQueue()->deleteQueue();
    return $pipelineId;
  }

  /**
   * Returns the run's one pending question.
   */
  protected function pendingQuestion(string $pipelineId): FlowDropInterruptInterface {
    $pending = $this->container->get('flowdrop_interrupt.manager')->getPendingInterruptsForPipeline($pipelineId);
    $this->assertCount(1, $pending);
    $interrupt = reset($pending);
    $this->assertInstanceOf(FlowDropInterruptInterface::class, $interrupt);
    return $interrupt;
  }

  /**
   * Returns the pipeline execution queue.
   */
  protected function executionQueue(): QueueInterface {
    return $this->container->get('queue')->get('flowdrop_runtime_pipeline_execution');
  }

  /**
   * Claims the next queue item and returns its payload.
   *
   * @return array<mixed>
   *   The item payload.
   */
  protected function claimItemData(QueueInterface $queue): array {
    $item = $queue->claimItem();
    $this->assertIsObject($item);
    $data = $item->data ?? NULL;
    $this->assertIsArray($data);
    $queue->deleteItem($item);
    return $data;
  }

  /**
   * Returns the pipeline execution queue worker.
   */
  protected function worker(): QueueWorkerInterface {
    $worker = $this->container->get('plugin.manager.queue_worker')
      ->createInstance('flowdrop_runtime_pipeline_execution');
    $this->assertInstanceOf(QueueWorkerInterface::class, $worker);
    return $worker;
  }

}
