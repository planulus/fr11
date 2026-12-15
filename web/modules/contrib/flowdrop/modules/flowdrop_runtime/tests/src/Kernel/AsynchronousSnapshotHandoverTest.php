<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_runtime\Service\Orchestrator\AsynchronousOrchestrator;

/**
 * Handing a snapshot to the async engine pre-completes its jobs.
 *
 * The async engine cannot replay work, so a resumable snapshot has to be
 * expressed in the only currency the queue worker understands: job rows.
 * Each node the snapshot already completed becomes a COMPLETED job carrying
 * the snapshot's output and an `injected` marker, so the worker schedules
 * only what is genuinely left and nobody mistakes the seeded rows for work
 * this run performed.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[RunTestsInSeparateProcesses]
class AsynchronousSnapshotHandoverTest extends WorkflowExecutionTestBase {

  /**
   * The queued run starts with the snapshot's nodes already completed.
   *
   * Covers spec-registry: INT-10 (async handover seeds pre-completed
   * `injected` jobs from the snapshot).
   */
  public function testSnapshotSeedsPreCompletedInjectedJobs(): void {
    $workflow = $this->createWorkflow('int10_handover', [
      $this->loggerNode('first', 'one'),
      $this->loggerNode('second', 'two'),
      $this->loggerNode('third', 'three'),
    ], [
      $this->edge('first', 'trigger', 'second', 'trigger'),
      $this->edge('second', 'trigger', 'third', 'trigger'),
    ]);

    // A sync run got as far as `second`; hand that over to the queue.
    $snapshot = WorkflowSnapshot::create('int10_handover', 'abcd1234abcd1234')
      ->withStatus(WorkflowSnapshot::STATUS_PAUSED)
      ->withNodeCompleted('first', ['message' => 'one'], 1)
      ->withNodeCompleted('second', ['message' => 'two'], 2);

    $request = OrchestrationRequest::fromSnapshot($snapshot, [
      'id' => $workflow->id(),
      'label' => $workflow->getLabel(),
      'nodes' => $workflow->getNodes(),
      'edges' => $workflow->getEdges(),
      'metadata' => $workflow->getMetadata(),
    ]);

    $orchestrator = $this->container->get('flowdrop_runtime.asynchronous_orchestrator');
    $this->assertInstanceOf(AsynchronousOrchestrator::class, $orchestrator);
    $response = $orchestrator->orchestrate($request);

    // Async never runs inline: the answer is "queued", with the seeded count.
    $this->assertSame('queued', $response->getStatus());
    $results = $response->getResults();
    $this->assertSame(2, $results['injected_jobs']);
    $this->assertSame(2, $response->getMetadata()['injected_node_count']);
    $this->assertTrue($response->getMetadata()['has_preloaded_state']);

    $pipelineId = $results['pipeline_id'] ?? NULL;
    $this->assertIsScalar($pipelineId);
    $pipeline = $this->loadPipeline((string) $pipelineId);
    $this->assertSame(PipelineStatus::Running->value, $pipeline->getStatus(), $this->jobTrail($pipeline));

    // The two snapshot nodes are COMPLETED and marked injected, carrying the
    // snapshot's output and provenance — not re-executed by this run.
    foreach (['first' => 'one', 'second' => 'two'] as $nodeId => $message) {
      $job = $this->jobForNode($pipeline, $nodeId);
      $metadata = $job->getMetadata();
      $this->assertSame(JobStatus::Completed->value, $job->getStatus(), $nodeId);
      $this->assertTrue($metadata['injected'] ?? NULL, "{$nodeId} carries the injected marker.");
      $this->assertSame($snapshot->executionId, $metadata['injected_from_snapshot'] ?? NULL);
      $this->assertIsInt($metadata['injected_at'] ?? NULL);
      $this->assertSame(['message' => $message], $job->getOutputData());
    }

    // The node the snapshot never reached is untouched: no injected marker,
    // real work still waiting for the worker.
    $remaining = $this->jobForNode($pipeline, 'third');
    $this->assertNotSame(JobStatus::Completed->value, $remaining->getStatus());
    $this->assertArrayNotHasKey('injected', $remaining->getMetadata());
  }

  /**
   * A snapshot naming a node the workflow no longer has seeds nothing for it.
   *
   * Covers spec-registry: INT-10 (only nodes with a matching job are seeded).
   */
  public function testSnapshotNodeWithoutMatchingJobIsSkipped(): void {
    $workflow = $this->createWorkflow('int10_stale_node', [
      $this->loggerNode('first', 'one'),
    ], []);

    $snapshot = WorkflowSnapshot::create('int10_stale_node', 'abcd1234abcd1234')
      ->withStatus(WorkflowSnapshot::STATUS_PAUSED)
      ->withNodeCompleted('first', ['message' => 'one'], 1)
      ->withNodeCompleted('deleted_since', ['message' => 'gone'], 2);

    $request = OrchestrationRequest::fromSnapshot($snapshot, [
      'id' => $workflow->id(),
      'label' => $workflow->getLabel(),
      'nodes' => $workflow->getNodes(),
      'edges' => $workflow->getEdges(),
      'metadata' => $workflow->getMetadata(),
    ]);

    $orchestrator = $this->container->get('flowdrop_runtime.asynchronous_orchestrator');
    $this->assertInstanceOf(AsynchronousOrchestrator::class, $orchestrator);
    $response = $orchestrator->orchestrate($request);

    $this->assertSame(1, $response->getResults()['injected_jobs']);

    $pipelineId = $response->getResults()['pipeline_id'] ?? NULL;
    $this->assertIsScalar($pipelineId);
    $pipeline = $this->loadPipeline((string) $pipelineId);
    $this->assertTrue($this->jobForNode($pipeline, 'first')->getMetadata()['injected'] ?? NULL);
  }

  /**
   * Returns the job for a node.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline.
   * @param string $nodeId
   *   The node id.
   *
   * @return \Drupal\flowdrop_job\FlowDropJobInterface
   *   The job.
   */
  protected function jobForNode(FlowDropPipelineRuntimeInterface $pipeline, string $nodeId): FlowDropJobInterface {
    foreach ($pipeline->getJobs() as $job) {
      if ($job->getNodeId() === $nodeId) {
        return $job;
      }
    }
    $this->fail("No job found for node {$nodeId}.");
  }

}
