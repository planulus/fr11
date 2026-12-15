<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptStatus;
use Drupal\flowdrop_interrupt\Event\InterruptResolvedEvent;
use Drupal\flowdrop_interrupt\EventSubscriber\InterruptResolvedSubscriber;
use Drupal\flowdrop_interrupt\Service\InterruptManagerInterface;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationResponse;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousPipelineOrchestrator;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * Pins the whole HITL round trip: pause on interrupt, resume on resolution.
 *
 * Two halves that the rest of the interrupt suites only touch obliquely:
 *
 * 1. The **pause report**. A node interrupt is not just a stopped job — the
 *    caller gets a complete, self-describing answer: the job is INTERRUPTED
 *    and carries the `interrupt_id` it is waiting on, the pipeline is PAUSED
 *    so a resume subscriber can find it, and the response names the interrupt
 *    and hands back everything already produced. Losing any one of those
 *    breaks a different consumer (inbox, resume, chat UI), so they are
 *    asserted together on one run.
 *
 * 2. The **resolution chain**. Resolving the interrupt locates the job
 *    directly by its stamped `job_id`, resets it to PENDING, and only then —
 *    and only for a PAUSED pipeline — re-enters execution. A run that never
 *    had a pipeline (stateless orchestrator) has nothing to resume and is
 *    skipped rather than erroring.
 *
 * @group flowdrop_interrupt
 */
#[Group('flowdrop_interrupt')]
#[RunTestsInSeparateProcesses]
class InterruptPauseAndResolutionContractTest extends WorkflowExecutionTestBase {

  /**
   * One interrupt pauses the run and the response reports the whole state.
   *
   * Covers spec-registry: INT-1 (job INTERRUPTED + `interrupt_id`, pipeline
   * PAUSED, response carries `interrupt.*` plus the partial results).
   */
  public function testNodeInterruptMarksJobPipelineAndResponseTogether(): void {
    $workflow = $this->hitlWorkflow('int1_report');
    $response = $this->orchestrateSyncPipeline($workflow);

    // The response is an interrupt report, not a failure.
    $this->assertSame(WorkflowSnapshot::STATUS_INTERRUPTED, $response->getStatus());

    // Partial results: the node that ran before the interrupt is handed back.
    $results = $response->getResults();
    $this->assertArrayHasKey('log_before', $results);
    $this->assertArrayNotHasKey('log_after', $results);

    // The interrupt identity travels on the response metadata, under the
    // `interrupt` key that SessionExecutionService and the chat UI read.
    $metadata = $response->getMetadata();
    $this->assertArrayHasKey('interrupt', $metadata);
    $this->assertIsArray($metadata['interrupt']);
    $this->assertIsArray($metadata['interrupt']['interrupt']);
    $reported = $metadata['interrupt']['interrupt'];

    $interrupt = $this->loadSingleInterrupt();
    $this->assertSame((string) $interrupt->uuid(), $reported['id']);
    $this->assertSame('confirm', $reported['nodeId']);
    $this->assertSame(InterruptStatus::Pending->value, $reported['status']);

    // The pipeline is PAUSED — the state the resume subscribers look for.
    $pipelineId = $metadata['pipeline_id'] ?? NULL;
    $this->assertIsString($pipelineId);
    $pipeline = $this->loadPipeline($pipelineId);
    $this->assertSame(PipelineStatus::Paused->value, $pipeline->getStatus(), $this->jobTrail($pipeline));

    // The interrupted job carries the interrupt id it is waiting on, so the
    // resume path can re-offer the same question instead of asking again.
    $job = $this->jobForNode($pipelineId, 'confirm');
    $this->assertSame(JobStatus::Interrupted->value, $job->getStatus());
    $this->assertSame((string) $interrupt->uuid(), $job->getMetadata()['interrupt_id'] ?? NULL);
    $this->assertSame((int) $job->id(), $interrupt->getJobId());
  }

  /**
   * Resolution finds the job by its stamped id, even with a stale node id.
   *
   * The interrupt's `job_id` is the O(1) lookup; the legacy pipeline scan
   * matches on node id instead. Blanking the interrupt's node id disables
   * the scan, so a job that still resets proves the direct-id path ran.
   *
   * Covers spec-registry: INT-3 (find job by `job_id`, reset PENDING, resume
   * the PAUSED pipeline).
   */
  public function testResolutionFindsTheJobByStampedIdAndResumes(): void {
    $workflow = $this->hitlWorkflow('int3_by_job_id');
    $response = $this->orchestrateSyncPipeline($workflow);
    $pipelineId = $response->getMetadata()['pipeline_id'] ?? NULL;
    $this->assertIsString($pipelineId);

    $interrupt = $this->loadSingleInterrupt();
    $this->assertSame((int) $this->jobForNode($pipelineId, 'confirm')->id(), $interrupt->getJobId());

    // Make the legacy node-id scan unable to match anything.
    $interrupt->set('node_id', 'no_such_node');
    $interrupt->save();

    $this->interruptManager()->resolveInterrupt((string) $interrupt->uuid(), TRUE);

    // The job was found, reset, and re-executed; the run finished.
    $pipeline = $this->loadPipeline($pipelineId);
    $this->assertSame(PipelineStatus::Completed->value, $pipeline->getStatus(), $this->jobTrail($pipeline));
    $this->assertSame(JobStatus::Completed->value, $this->jobStatusForNode($pipeline, 'confirm'));
    $this->assertSame(JobStatus::Completed->value, $this->jobStatusForNode($pipeline, 'log_after'));
  }

  /**
   * A non-PAUSED pipeline is never resumed — but the job is still reset.
   *
   * The reset and the resume are separate steps in that order: the job goes
   * back to PENDING unconditionally, and only a PAUSED pipeline is re-entered.
   * A running pipeline is left alone so two executors never race on it.
   *
   * Covers spec-registry: INT-3 (reset PENDING; resume only if the pipeline
   * is PAUSED).
   */
  public function testResolutionSkipsResumeWhenThePipelineIsNotPaused(): void {
    $workflow = $this->hitlWorkflow('int3_not_paused');
    $response = $this->orchestrateSyncPipeline($workflow);
    $pipelineId = $response->getMetadata()['pipeline_id'] ?? NULL;
    $this->assertIsString($pipelineId);

    // Take the pipeline out of PAUSED, as a concurrently-running executor
    // would have.
    $pipeline = $this->loadPipeline($pipelineId);
    $pipeline->setStatus(PipelineStatus::Running->value);
    $pipeline->save();

    $interrupt = $this->loadSingleInterrupt();
    $interrupt->setStatus(InterruptStatus::Resolved);
    $interrupt->setResponseData(TRUE);
    $interrupt->save();

    $this->resolvedSubscriber()->onInterruptResolved(
      new InterruptResolvedEvent($interrupt, TRUE, NULL),
    );

    $pipeline = $this->loadPipeline($pipelineId);
    $this->assertSame(PipelineStatus::Running->value, $pipeline->getStatus(), $this->jobTrail($pipeline));

    // Reset happened; execution did not — the downstream job was never even
    // scheduled, so it still sits at its generated IDLE status.
    $this->assertSame(JobStatus::Pending->value, $this->jobStatusForNode($pipeline, 'confirm'));
    $this->assertSame(JobStatus::Idle->value, $this->jobStatusForNode($pipeline, 'log_after'));
  }

  /**
   * An interrupt with no pipeline is skipped, not treated as an error.
   *
   * A stateless orchestrator has no pipeline to re-enter; resolving its
   * interrupt must be a quiet no-op.
   *
   * Covers spec-registry: INT-3 (stateless run → no resume).
   */
  public function testStatelessInterruptResolutionResumesNothing(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_interrupt');
    $interrupt = $storage->create([
      'workflow_id' => 'stateless_wf',
      'node_id' => 'confirm',
      'type' => 'hitl',
      'message' => 'Continue?',
      'status' => InterruptStatus::Resolved->value,
    ]);
    $this->assertInstanceOf(FlowDropInterruptInterface::class, $interrupt);
    $interrupt->save();
    $this->assertNull($interrupt->getEffectivePipelineId());

    $this->resolvedSubscriber()->onInterruptResolved(
      new InterruptResolvedEvent($interrupt, TRUE, NULL),
    );

    // No pipeline was created by the subscriber, and nothing threw.
    $pipelines = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_pipeline')
      ->loadMultiple();
    $this->assertSame([], $pipelines);
  }

  /**
   * Builds the HITL fixture: one node, then a confirmation, then one node.
   *
   * @param string $id
   *   The workflow entity id.
   *
   * @return \Drupal\flowdrop_workflow\WorkflowDefinitionInterface
   *   The saved workflow.
   */
  protected function hitlWorkflow(string $id): WorkflowDefinitionInterface {
    return $this->createWorkflow($id, [
      $this->loggerNode('log_before', 'before'),
      $this->confirmationNode('confirm'),
      $this->loggerNode('log_after', 'after'),
    ], [
      $this->edge('log_before', 'trigger', 'confirm', 'trigger'),
      $this->edge('confirm', 'trigger', 'log_after', 'trigger'),
    ]);
  }

  /**
   * Runs a workflow through the synchronous pipeline orchestrator.
   *
   * Called directly rather than through the launcher because the launch
   * handle deliberately omits run output, and the interrupt report lives on
   * the orchestration response.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow to run.
   *
   * @return \Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationResponse
   *   The orchestration response.
   */
  protected function orchestrateSyncPipeline(WorkflowDefinitionInterface $workflow): OrchestrationResponse {
    $request = OrchestrationRequest::create((string) $workflow->id(), [
      'id' => $workflow->id(),
      'label' => $workflow->getLabel(),
      'nodes' => $workflow->getNodes(),
      'edges' => $workflow->getEdges(),
      'metadata' => $workflow->getMetadata(),
    ]);

    $orchestrator = $this->container->get('flowdrop_runtime.synchronous_pipeline_orchestrator');
    $this->assertInstanceOf(SynchronousPipelineOrchestrator::class, $orchestrator);
    return $orchestrator->orchestrate($request);
  }

  /**
   * Returns the interrupt manager service.
   *
   * @return \Drupal\flowdrop_interrupt\Service\InterruptManagerInterface
   *   The interrupt manager.
   */
  protected function interruptManager(): InterruptManagerInterface {
    $manager = $this->container->get('flowdrop_interrupt.manager');
    $this->assertInstanceOf(InterruptManagerInterface::class, $manager);
    return $manager;
  }

  /**
   * Returns the generic interrupt-resolution subscriber.
   *
   * @return \Drupal\flowdrop_interrupt\EventSubscriber\InterruptResolvedSubscriber
   *   The subscriber.
   */
  protected function resolvedSubscriber(): InterruptResolvedSubscriber {
    $subscriber = $this->container->get('flowdrop_interrupt.interrupt_resolved_subscriber');
    $this->assertInstanceOf(InterruptResolvedSubscriber::class, $subscriber);
    return $subscriber;
  }

  /**
   * Loads the single interrupt the fixture is expected to have created.
   *
   * @return \Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface
   *   The interrupt.
   */
  protected function loadSingleInterrupt(): FlowDropInterruptInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_interrupt');
    $ids = $storage->getQuery()->accessCheck(FALSE)->execute();
    $storage->resetCache($ids);
    $interrupts = array_values($storage->loadMultiple($ids));
    $this->assertCount(1, $interrupts, 'Exactly one interrupt must exist.');
    $interrupt = $interrupts[0];
    $this->assertInstanceOf(FlowDropInterruptInterface::class, $interrupt);
    return $interrupt;
  }

  /**
   * Loads the job for a node from a freshly-read pipeline.
   *
   * @param string $pipelineId
   *   The pipeline id.
   * @param string $nodeId
   *   The node id.
   *
   * @return \Drupal\flowdrop_job\FlowDropJobInterface
   *   The job.
   */
  protected function jobForNode(string $pipelineId, string $nodeId): FlowDropJobInterface {
    foreach ($this->loadPipeline($pipelineId)->getJobs() as $job) {
      if ($job->getNodeId() === $nodeId) {
        return $job;
      }
    }
    $this->fail("No job found for node {$nodeId}.");
  }

}
