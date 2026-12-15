<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_interrupt\DTO\ExecutionStamp;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptDirection;
use Drupal\flowdrop_interrupt\Enum\InterruptStatus;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_interrupt\Message\InwardSignalMessage;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_runtime\Event\PipelineSignalPollEvent;

/**
 * A run that waits on a person is never completed over the open question.
 *
 * Pause then Resume on a run that is already waiting for an answer re-enters
 * the engine with nothing ready: the question's job is interrupted, not
 * pending. The end-of-run ladder must read that as "still waiting" and pause,
 * not as "nothing left to do" and complete.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[RunTestsInSeparateProcesses]
class SynchronousPipelineOpenQuestionTest extends WorkflowExecutionTestBase {

  /**
   * Resuming a paused run with an interrupted job leaves it paused.
   *
   * Covers spec-registry: ORC-11 (an interrupted job pauses the run; it is
   * never completed over it).
   */
  public function testResumeWithAnOpenQuestionKeepsTheRunPaused(): void {
    $workflow = $this->createWorkflow('open_question', [
      $this->loggerNode('src', 'ready'),
      $this->confirmationNode('confirm', 'Proceed?'),
    ], [
      $this->edge('src', 'message', 'confirm', 'message'),
    ], ['type' => OrchestratorHelperInterface::SYNCHRONOUS_PIPELINE]);

    $result = $this->launchAndWait($workflow);
    $pipelineId = $result->pipelineId;
    $pipeline = $this->loadPipeline($pipelineId);
    $this->assertSame(PipelineStatus::Paused->value, $pipeline->getStatus(), $this->jobTrail($pipeline));
    $this->assertSame(JobStatus::Interrupted->value, $this->jobStatusForNode($pipeline, 'confirm'));

    // Pause, then Resume: the operator's Pause signal, answered from the inbox.
    $signal = $this->container->get('flowdrop_interrupt.message_bus')->dispatch(
      new InwardSignalMessage(
        type: InterruptType::Pause,
        message: 'hold on',
        targetPipelineId: $pipelineId,
        initiatorUid: 7,
        reason: 'hold',
      ),
      new ExecutionStamp(
        workflowId: (string) $workflow->id(),
        nodeId: 'signal:pause',
        direction: InterruptDirection::Inward,
      ),
    );
    $this->container->get('flowdrop_interrupt.manager')
      ->resolveInterrupt((string) $signal->uuid(), [], 7);

    $after = $this->loadPipeline($pipelineId);
    $this->assertSame(PipelineStatus::Paused->value, $after->getStatus(),
      'The open question keeps the run paused: ' . $this->jobTrail($after));
    $this->assertSame(JobStatus::Interrupted->value, $this->jobStatusForNode($after, 'confirm'));

    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_interrupt');
    $pending = array_filter(
      $storage->loadByProperties(['status' => InterruptStatus::Pending->value]),
      static fn($interrupt): bool => $interrupt instanceof FlowDropInterruptInterface
        && $interrupt->getDirection() === InterruptDirection::Outward,
    );
    $this->assertCount(1, $pending, 'The question is still open.');
  }

  /**
   * An answer that lands while a resume re-enters the loop is seen.
   *
   * Covers spec-registry: ORC-11. The loop never refreshed the job cache, so
   * a job another process reset to pending behind it was still read as
   * interrupted: the end-of-run check paused the run as a human hold with
   * nothing open and a pending job nobody would run.
   */
  public function testAnAnswerGivenDuringTheReEntryIsNotReadAsAnOpenQuestion(): void {
    $workflow = $this->createWorkflow('answered_behind_cache', [
      $this->loggerNode('only', 'one'),
    ], [], ['type' => OrchestratorHelperInterface::SYNCHRONOUS_PIPELINE]);
    $response = $this->container->get('flowdrop_runtime.asynchronous_orchestrator')->orchestrate(new OrchestrationRequest(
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
    $createdId = $response->getResults()['pipeline_id'] ?? NULL;
    $this->assertIsScalar($createdId);
    $pipelineId = (string) $createdId;
    $pipeline = $this->loadPipeline($pipelineId);

    // The run is paused on a question that has since been answered.
    $job = $pipeline->getJobs()[0];
    $job->markAsInterrupted('answered-elsewhere');
    $job->save();
    $pipeline->pause();
    $pipeline->save();
    // This process has read the job as interrupted.
    $this->assertSame(JobStatus::Interrupted->value, $pipeline->getJobs()[0]->getStatus());

    // The answer lands in another process, behind this one's cache, as the
    // re-entry begins.
    $answered = FALSE;
    $this->container->get('event_dispatcher')->addListener(PipelineSignalPollEvent::NAME, function () use (&$answered, $job): void {
      if ($answered) {
        return;
      }
      $answered = TRUE;
      $this->container->get('database')->update('flowdrop_job')
        ->fields(['status' => JobStatus::Pending->value])
        ->condition('id', $job->id())
        ->execute();
    }, 1000);

    $this->container->get('flowdrop_runtime.synchronous_pipeline_orchestrator')->executePipeline($pipeline);

    $after = $this->loadPipeline($pipelineId);
    $this->assertSame(PipelineStatus::Completed->value, $after->getStatus(),
      'The answered job runs; the run is not left paused with nothing open: ' . $this->jobTrail($after));
  }

}
