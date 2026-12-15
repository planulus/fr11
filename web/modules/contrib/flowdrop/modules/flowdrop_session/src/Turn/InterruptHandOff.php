<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Turn;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationResponse;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_session\Constants\MessageStatus;
use Drupal\flowdrop_session\Constants\Origin;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Room\MessageDraft;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\flowdrop_session\Service\InterruptPresentationMetadata;
use Psr\Log\LoggerInterface;

/**
 * Hands an interrupted run over to the person: the question, the pause state.
 *
 * The one implementation, used when a turn's run stops on an interrupt and
 * when a resumed run stops on the next one (flowdrop_interrupt).
 *
 * @internal
 */
final class InterruptHandOff {

  /**
   * Constructs the hand-off.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\flowdrop_session\Room\RoomWriterInterface $roomWriter
   *   Posts the question.
   * @param \Drupal\flowdrop_session\Service\InterruptPresentationMetadata $presentationMetadata
   *   Builds the question's frontend metadata.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly RoomWriterInterface $roomWriter,
    private readonly InterruptPresentationMetadata $presentationMetadata,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Records that a run stopped on an interrupt (human-in-the-loop).
   *
   * - Posts the question as a pending interrupt row (not for a linked
   *   interrupt, which waits on another one rather than on the person).
   * - Sets the session to awaiting_input.
   * - Stamps the pending interrupt on the executing pipeline.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface|null $message
   *   The message that started the run, marked awaiting input; NULL for a
   *   child in its parent's room or a resumed run, whose pipeline carries
   *   the pending state alone.
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session entity.
   * @param \Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationResponse $response
   *   The orchestration response.
   */
  public function record(
    ?FlowDropSessionMessageInterface $message,
    FlowDropSessionInterface $session,
    OrchestrationResponse $response,
  ): void {
    $metadata = $response->getMetadata();
    $interruptData = $metadata['interrupt'] ?? [];
    $interrupt = is_array($interruptData) ? ($interruptData['interrupt'] ?? []) : [];
    if (!is_array($interrupt)) {
      $interrupt = [];
    }

    $interruptId = $interrupt['id'] ?? NULL;
    if (!is_string($interruptId)) {
      $interruptId = NULL;
    }
    $interruptType = $interrupt['type'] ?? 'unknown';
    if (!is_string($interruptType)) {
      $interruptType = 'unknown';
    }
    $interruptMessage = $interrupt['message'] ?? 'User input required';
    if (!is_string($interruptMessage)) {
      $interruptMessage = 'User input required';
    }
    $linkedInterruptId = $interrupt['linkedInterruptId'] ?? $interrupt['linked_interrupt_id'] ?? NULL;

    // Skip the interrupt_request message for linked interrupts: they're
    // gated on another interrupt's resolution (e.g. the parent's
    // WorkflowExecution placeholder linked to a sub-pipeline sentinel),
    // not on the user. The sub-workflow's own messages — including its
    // real HITL bubble — already land in the session stream and serve
    // the user-facing purpose. We still need to stamp pause state on the
    // pipeline / session / trigger message so cron, cancel, and a polling
    // frontend see the workflow as awaiting input — otherwise the parent
    // pipeline keeps a stale (resolved) pending_interrupt_id after a
    // cascade-driven re-pause and a fresh frontend poll never notices the
    // new interrupt.
    if (is_string($linkedInterruptId) && $linkedInterruptId !== '') {
      $executionId = $response->getExecutionId();
      if ($executionId !== NULL && $executionId !== '') {
        $pipeline = $this->entityTypeManager
          ->getStorage('flowdrop_pipeline')
          ->load($executionId);
        if ($pipeline instanceof FlowDropPipelineInterface) {
          $pipeline->setPendingInterruptId($interruptId);
          $pipeline->setPendingInterruptType($interruptType);
          $pipeline->save();
        }
      }
      $session->setStatus(SessionStatus::AwaitingInput->value)->save();
      $message?->setStatus(MessageStatus::AwaitingInput->value)->save();
      return;
    }

    // Build the message metadata the frontend library expects. The
    // consolidated `schema_form` type is translated into the frontend's
    // presentation vocabulary there; $interruptType stays untouched so the
    // pipeline below keeps stamping the authoritative entity type.
    $messageMetadata = $this->presentationMetadata->build(
      self::stringKeyed($interrupt),
      $response->getExecutionId(),
    );

    // Post the question. It states what it is: an interrupt row, pending
    // until the person answers. `metadata.type` stays only because the
    // frontend renders the bubble from it; it no longer decides the status.
    $this->roomWriter->post(
      $session,
      MessageDraft::system($interruptMessage)
        ->from(Origin::Interrupt)
        ->status(MessageStatus::Pending)
        ->meta($messageMetadata),
    );

    // Update session status to awaiting_input.
    $session->setStatus(SessionStatus::AwaitingInput->value);
    $session->save();

    // Stamp the pending-interrupt slot on the executing pipeline. Pipelines
    // carry their own pending state now so concurrent sub-pipelines in the
    // same session don't share one slot.
    $executionId = $response->getExecutionId();
    if ($executionId !== NULL && $executionId !== '') {
      $pipelineStorage = $this->entityTypeManager->getStorage('flowdrop_pipeline');
      $pipeline = $pipelineStorage->load($executionId);
      if ($pipeline instanceof FlowDropPipelineInterface) {
        $pipeline->setPendingInterruptId($interruptId);
        $pipeline->setPendingInterruptType($interruptType);
        $pipeline->save();
      }
      else {
        $this->logger->warning('Cannot stamp pending state — pipeline @id not found for session @session', [
          '@id' => $executionId,
          '@session' => $session->id(),
        ]);
      }
    }

    // Update message status to awaiting_input.
    $message?->setStatus(MessageStatus::AwaitingInput->value)->save();

    $this->logger->info('Workflow interrupted for session @session, interrupt @interrupt', [
      '@session' => $session->id(),
      '@interrupt' => $interruptId,
    ]);
  }

  /**
   * Narrows a decoded value to a string-keyed array.
   *
   * @param mixed $value
   *   The value to narrow.
   *
   * @return array<string, mixed>
   *   The string-keyed array, or [] when not an array.
   */
  private static function stringKeyed(mixed $value): array {
    if (!is_array($value)) {
      return [];
    }
    $result = [];
    foreach ($value as $key => $item) {
      $result[(string) $key] = $item;
    }
    return $result;
  }

}
