<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_stategraph\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_interrupt\Event\InterruptCreatedEvent;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_runtime\Event\JobCompletedEvent;
use Drupal\flowdrop_runtime\Event\JobInterruptCaughtEvent;
use Drupal\flowdrop_runtime\Event\PipelineCompletedEvent;
use Drupal\flowdrop_runtime\Service\Runtime\PipelineCancellationAnnouncer;

/**
 * A cancel written on the pipeline entity survives the StateGraph loop.
 *
 * The same contract as the synchronous engine's: Session Stop, the admin
 * Cancel, an overlap Terminate and the expiry reaper write `cancelled`
 * straight onto the entity and announce it, and the loop that is running
 * must neither carry on nor save `completed` over it.
 *
 * @group flowdrop_stategraph
 */
#[Group('flowdrop_stategraph')]
#[RunTestsInSeparateProcesses]
class StateGraphCancelDurabilityTest extends WorkflowExecutionTestBase {

  /**
   * Statuses announced through PipelineCompletedEvent, in order.
   *
   * @var list<string>
   */
  protected array $announced = [];

  /**
   * An entity-level cancel stops the loop and is not overwritten.
   *
   * Covers spec-registry: INT-5 (cancel is durable), INT-11 (a terminal run
   * is not driven further) and ORC-15 (a cancellation is announced exactly
   * once).
   */
  public function testEntityCancelDuringTheRunStopsTheLoopAndSticks(): void {
    $workflow = $this->createStateGraphWorkflow('sg_cancel_durable', [
      $this->loggerNode('first', 'one'),
      $this->loggerNode('second', 'two'),
      $this->loggerNode('third', 'three'),
    ], [
      $this->edge('first', 'trigger', 'second', 'trigger'),
      $this->edge('second', 'trigger', 'third', 'trigger'),
    ]);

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
    $workflow = $this->createStateGraphWorkflow('sg_cancel_interrupt', [
      $this->loggerNode('src', 'ready'),
      $this->confirmationNode('confirm', 'Proceed?'),
    ], [
      $this->edge('src', 'message', 'confirm', 'message'),
    ]);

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
    $workflow = $this->createStateGraphWorkflow('sg_cancel_question', [
      $this->loggerNode('src', 'ready'),
      $this->confirmationNode('confirm', 'Proceed?'),
    ], [
      $this->edge('src', 'message', 'confirm', 'message'),
    ]);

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
    $workflow = $this->createStateGraphWorkflow('sg_cancel_failure', [
      $this->loggerNode('first', 'one'),
      $this->loggerNode('second', 'two'),
    ], [
      $this->edge('first', 'trigger', 'second', 'trigger'),
    ]);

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
