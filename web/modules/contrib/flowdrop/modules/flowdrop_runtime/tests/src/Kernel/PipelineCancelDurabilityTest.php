<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_interrupt\Event\InterruptCreatedEvent;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_runtime\Event\JobCompletedEvent;
use Drupal\flowdrop_runtime\Event\JobInterruptCaughtEvent;
use Drupal\flowdrop_runtime\Event\PipelineCompletedEvent;
use Drupal\flowdrop_runtime\Service\Runtime\PipelineCancellationAnnouncer;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * A cancel written on the pipeline entity survives the loop that is running.
 *
 * Session Stop, the admin Cancel, an overlap Terminate and the expiry reaper
 * write `cancelled` straight onto the pipeline entity and announce it; the
 * running loop only polls signal rows. Without a re-read the loop carries on
 * with its in-memory copy and ends by saving `completed` over the cancel, and
 * the run is announced twice.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[RunTestsInSeparateProcesses]
class PipelineCancelDurabilityTest extends WorkflowExecutionTestBase {

  /**
   * Statuses announced through PipelineCompletedEvent, in order.
   *
   * @var list<string>
   */
  protected array $announced = [];

  /**
   * An entity-level cancel stops the sync loop and is not overwritten.
   *
   * Covers spec-registry: INT-5 (cancel is durable), INT-11 (a terminal run
   * is not driven further) and ORC-15 (a cancellation is announced exactly
   * once).
   */
  public function testEntityCancelDuringTheRunStopsTheLoopAndSticks(): void {
    $workflow = $this->createWorkflow('cancel_durable', [
      $this->loggerNode('first', 'one'),
      $this->loggerNode('second', 'two'),
      $this->loggerNode('third', 'three'),
    ], [
      $this->edge('first', 'trigger', 'second', 'trigger'),
      $this->edge('second', 'trigger', 'third', 'trigger'),
    ], ['type' => OrchestratorHelperInterface::SYNCHRONOUS_PIPELINE]);

    $dispatcher = $this->container->get('event_dispatcher');
    $dispatcher->addListener(PipelineCompletedEvent::NAME, function (PipelineCompletedEvent $event): void {
      $this->announced[] = $event->getStatus();
    }, -1000);
    $cancelled = FALSE;
    $dispatcher->addListener(JobCompletedEvent::NAME, function (JobCompletedEvent $event) use (&$cancelled): void {
      if ($cancelled) {
        return;
      }
      $cancelled = TRUE;
      // What SessionRunControl does: its own copy of the entity, written and
      // announced while the loop holds another.
      $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline');
      $copy = $storage->loadUnchanged((string) $event->getJob()->getPipelineId());
      $this->assertInstanceOf(FlowDropPipelineInterface::class, $copy);
      $copy->markAsCancelled();
      $copy->save();
      $this->container->get(PipelineCancellationAnnouncer::class)->announce($copy);
    });

    $result = $this->launchAndWait($workflow);

    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Cancelled->value, $pipeline->getStatus(),
      'The loop must not overwrite a persisted cancel: ' . $this->jobTrail($pipeline));
    $this->assertNotSame(JobStatus::Completed->value, $this->jobStatusForNode($pipeline, 'third'),
      'No job starts after the cancel is persisted.');
    $this->assertSame([PipelineStatus::Cancelled->value], $this->announced,
      'The run is announced once, as cancelled.');
  }

  /**
   * An interrupt raised after an entity-level cancel does not pause the run.
   *
   * Covers spec-registry: INT-11 (a terminal run is not driven further) and
   * ORC-15 (a cancellation is announced exactly once).
   */
  public function testInterruptCatchDoesNotOverwriteThePersistedCancel(): void {
    $workflow = $this->createWorkflow('cancel_interrupt', [
      $this->loggerNode('src', 'ready'),
      $this->confirmationNode('confirm', 'Proceed?'),
    ], [
      $this->edge('src', 'message', 'confirm', 'message'),
    ], ['type' => OrchestratorHelperInterface::SYNCHRONOUS_PIPELINE]);

    $this->trackAnnouncements();
    $cancelled = FALSE;
    $this->container->get('event_dispatcher')->addListener(InterruptCreatedEvent::NAME, function () use (&$cancelled): void {
      if (!$cancelled) {
        $cancelled = TRUE;
        $this->cancelOnTheEntity();
      }
    });

    try {
      $this->launchAndWait($workflow);
    }
    catch (\Throwable) {
      // Either outcome is acceptable; what is stored and announced is not.
    }

    $pipeline = $this->onlyPipeline();
    $this->assertSame(PipelineStatus::Cancelled->value, $pipeline->getStatus(),
      'The interrupt catch must not pause over a persisted cancel: ' . $this->jobTrail($pipeline));
    $this->assertSame([PipelineStatus::Cancelled->value], $this->announced);
  }

  /**
   * The question a job raises on a run cancelled meanwhile is not left open.
   *
   * Covers spec-registry: INT-11 (a terminal run is not driven further, and
   * holds no question a person could still answer).
   */
  public function testQuestionRaisedOnCancelledRunIsCancelled(): void {
    $workflow = $this->createWorkflow('cancel_question', [
      $this->loggerNode('src', 'ready'),
      $this->confirmationNode('confirm', 'Proceed?'),
    ], [
      $this->edge('src', 'message', 'confirm', 'message'),
    ], ['type' => OrchestratorHelperInterface::SYNCHRONOUS_PIPELINE]);

    // The cancel lands after the job raised its question but before the
    // question is stored, so the announcement's reaper finds nothing to
    // cancel yet.
    $cancelled = FALSE;
    $this->container->get('event_dispatcher')->addListener(JobInterruptCaughtEvent::NAME, function () use (&$cancelled): void {
      if (!$cancelled) {
        $cancelled = TRUE;
        $this->cancelOnTheEntity();
      }
    }, 1000);

    try {
      $this->launchAndWait($workflow);
    }
    catch (\Throwable) {
      // Either outcome is acceptable; what is stored is not.
    }

    $pipeline = $this->onlyPipeline();
    $this->assertSame(PipelineStatus::Cancelled->value, $pipeline->getStatus(), $this->jobTrail($pipeline));
    $this->assertSame([], $this->container->get('flowdrop_interrupt.manager')
      ->getPendingInterruptsForPipeline((string) $pipeline->id()),
      'No question stays answerable on a cancelled run.');
    $this->assertSame(JobStatus::Cancelled->value, $this->jobStatusForNode($pipeline, 'confirm'), $this->jobTrail($pipeline));
  }

  /**
   * A failure after an entity-level cancel does not fail the run.
   *
   * Covers spec-registry: INT-11 and ORC-15, as above.
   */
  public function testFailureCatchDoesNotOverwriteThePersistedCancel(): void {
    $workflow = $this->createWorkflow('cancel_failure', [
      $this->loggerNode('first', 'one'),
      $this->loggerNode('second', 'two'),
    ], [
      $this->edge('first', 'trigger', 'second', 'trigger'),
    ], ['type' => OrchestratorHelperInterface::SYNCHRONOUS_PIPELINE]);

    $this->trackAnnouncements();
    $fired = FALSE;
    $this->container->get('event_dispatcher')->addListener(JobCompletedEvent::NAME, function () use (&$fired): void {
      if (!$fired) {
        $fired = TRUE;
        $this->cancelOnTheEntity();
        throw new \RuntimeException('boom after the cancel');
      }
    });

    try {
      $this->launchAndWait($workflow);
    }
    catch (\Throwable) {
      // Either outcome is acceptable; what is stored and announced is not.
    }

    $pipeline = $this->onlyPipeline();
    $this->assertSame(PipelineStatus::Cancelled->value, $pipeline->getStatus(),
      'The failure catch must not fail a persisted cancel: ' . $this->jobTrail($pipeline));
    $this->assertSame([PipelineStatus::Cancelled->value], $this->announced);
  }

  /**
   * An error after the sync loop's own terminal save is not "ended elsewhere".
   *
   * Covers spec-registry: ORC-15 (a persisted terminal status is neither
   * overwritten nor announced twice). A listener that throws on the
   * announcement comes after the loop saved `completed` itself; the catch
   * that asks whether another process ended the run found that very status
   * and answered with an empty "ended elsewhere" response. The run is
   * complete, and the response says so, with its results.
   */
  public function testSyncErrorAfterItsOwnTerminalSaveKeepsItsOwnOutcome(): void {
    $workflow = $this->createWorkflow('own_end_sync', $this->twoNodes(), $this->twoEdges(), [
      'type' => OrchestratorHelperInterface::SYNCHRONOUS_PIPELINE,
    ]);
    $pipeline = $this->queuedPipeline($workflow);
    $this->trackAnnouncements();
    $this->throwOnCompletedAnnouncement();

    $sync = $this->container->get('flowdrop_runtime.synchronous_pipeline_orchestrator');
    $response = $sync->executePipeline($pipeline);

    $this->assertArrayNotHasKey('ended_elsewhere', $response->getMetadata(),
      'The loop ended this run itself: ' . $this->jobTrail($this->loadPipeline((string) $pipeline->id())));
    $this->assertSame(PipelineStatus::Completed->value, $response->getStatus());
    $this->assertNotEmpty($response->getResults(), 'The response carries the run\'s results.');
    $this->assertSame(PipelineStatus::Completed->value, $this->loadPipeline((string) $pipeline->id())->getStatus());
    $this->assertSame([PipelineStatus::Completed->value], $this->announced, 'Announced once, not again as failed.');
  }

  /**
   * The same for the StateGraph engine's executePipeline().
   *
   * Covers spec-registry: ORC-15.
   */
  public function testStateGraphErrorAfterItsOwnTerminalSaveKeepsItsOwnOutcome(): void {
    $workflow = $this->createStateGraphWorkflow('own_end_sg', $this->twoNodes(), $this->twoEdges());
    $pipeline = $this->queuedPipeline($workflow);
    $this->trackAnnouncements();
    $this->throwOnCompletedAnnouncement();

    $engine = $this->container->get('flowdrop_stategraph.orchestrator');
    $response = $engine->executePipeline($pipeline);

    $this->assertArrayNotHasKey('ended_elsewhere', $response->getMetadata());
    $this->assertSame(PipelineStatus::Completed->value, $response->getStatus());
    $this->assertSame(PipelineStatus::Completed->value, $this->loadPipeline((string) $pipeline->id())->getStatus());
    $this->assertSame([PipelineStatus::Completed->value], $this->announced);
  }

  /**
   * The same for the StateGraph engine's orchestrate().
   *
   * Covers spec-registry: ORC-15.
   */
  public function testStateGraphOrchestrateErrorAfterItsOwnTerminalSaveKeepsItsOwnOutcome(): void {
    $workflow = $this->createStateGraphWorkflow('own_end_sg_orch', $this->twoNodes(), $this->twoEdges());
    $this->trackAnnouncements();
    $this->throwOnCompletedAnnouncement();

    $response = $this->container->get('flowdrop_stategraph.orchestrator')->orchestrate(new OrchestrationRequest(
      workflowId: (string) $workflow->id(),
      pipelineId: '',
      workflow: $this->workflowArray($workflow),
      initialData: [],
      options: [],
    ));

    $this->assertArrayNotHasKey('ended_elsewhere', $response->getMetadata());
    $this->assertSame(PipelineStatus::Completed->value, $response->getStatus());
    $this->assertSame(PipelineStatus::Completed->value, $this->onlyPipeline()->getStatus());
    $this->assertSame([PipelineStatus::Completed->value], $this->announced);
  }

  /**
   * Throws from the completed-run announcement, after the engine saved.
   *
   * Runs after the announcement tracker, so what was announced is recorded.
   */
  protected function throwOnCompletedAnnouncement(): void {
    $this->container->get('event_dispatcher')->addListener(PipelineCompletedEvent::NAME, function (PipelineCompletedEvent $event): void {
      if ($event->getStatus() === PipelineStatus::Completed->value) {
        throw new \RuntimeException('listener failed after the run was saved');
      }
    }, -2000);
  }

  /**
   * Two chained logger nodes.
   *
   * @return array<int, array<string, mixed>>
   *   The nodes.
   */
  protected function twoNodes(): array {
    return [$this->loggerNode('first', 'one'), $this->loggerNode('second', 'two')];
  }

  /**
   * The edge joining twoNodes().
   *
   * @return array<int, array<string, mixed>>
   *   The edges.
   */
  protected function twoEdges(): array {
    return [$this->edge('first', 'trigger', 'second', 'trigger')];
  }

  /**
   * The workflow in the array shape an orchestration request carries.
   *
   * @return array<string, mixed>
   *   The workflow.
   */
  protected function workflowArray(WorkflowDefinitionInterface $workflow): array {
    return [
      'id' => $workflow->id(),
      'label' => $workflow->getLabel(),
      'nodes' => $workflow->getNodes(),
      'edges' => $workflow->getEdges(),
      'metadata' => $workflow->getMetadata(),
    ];
  }

  /**
   * Creates a pipeline with its jobs, started but not run.
   */
  protected function queuedPipeline(WorkflowDefinitionInterface $workflow): FlowDropPipelineRuntimeInterface {
    $response = $this->container->get('flowdrop_runtime.asynchronous_orchestrator')->orchestrate(new OrchestrationRequest(
      (string) $workflow->id(),
      OrchestrationRequest::generatePipelineId((string) $workflow->id()),
      $this->workflowArray($workflow),
      [],
      [],
    ));
    $pipelineId = $response->getResults()['pipeline_id'] ?? NULL;
    $this->assertIsScalar($pipelineId);
    return $this->loadPipeline((string) $pipelineId);
  }

  /**
   * Records every PipelineCompletedEvent status.
   */
  protected function trackAnnouncements(): void {
    $this->container->get('event_dispatcher')->addListener(PipelineCompletedEvent::NAME, function (PipelineCompletedEvent $event): void {
      $this->announced[] = $event->getStatus();
    }, -1000);
  }

  /**
   * Cancels and announces the only pipeline through its own entity copy.
   */
  protected function cancelOnTheEntity(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline');
    $ids = $storage->getQuery()->accessCheck(FALSE)->execute();
    $copy = $storage->loadUnchanged((string) reset($ids));
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $copy);
    $copy->markAsCancelled();
    $copy->save();
    $this->container->get(PipelineCancellationAnnouncer::class)->announce($copy);
  }

  /**
   * Loads the only pipeline fresh.
   */
  protected function onlyPipeline(): FlowDropPipelineRuntimeInterface {
    $ids = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline')
      ->getQuery()->accessCheck(FALSE)->execute();
    $this->assertCount(1, $ids);
    return $this->loadPipeline((string) reset($ids));
  }

}
