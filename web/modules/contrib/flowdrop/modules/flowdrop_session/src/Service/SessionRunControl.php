<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_runtime\Service\Runtime\PipelineCancellationAnnouncer;
use Drupal\flowdrop_session\Constants\MessageStatus;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Event\SessionResetEvent;
use Drupal\flowdrop_session\Event\SessionStoppedEvent;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Stop and reset for a session's run.
 *
 * State transitions only: it writes nothing into the room. It announces
 * what it did (SessionStoppedEvent, SessionResetEvent; a cancelled pipeline
 * also announces itself), and a console that wants to tell its viewers
 * posts the notice (the Playground does).
 *
 * @internal This class is not part of the public API and may change without
 *   notice. Depend on SessionRunControlInterface.
 */
final class SessionRunControl implements SessionRunControlInterface {

  /**
   * Constructs a SessionRunControl.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Symfony\Contracts\EventDispatcher\EventDispatcherInterface $eventDispatcher
   *   Announces the stop and the reset.
   * @param \Drupal\flowdrop_runtime\Service\Runtime\PipelineCancellationAnnouncer $cancellationAnnouncer
   *   Announces the cancelled pipeline.
   * @param \Psr\Log\LoggerInterface $logger
   *   The flowdrop_session logger channel.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EventDispatcherInterface $eventDispatcher,
    private readonly PipelineCancellationAnnouncer $cancellationAnnouncer,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function isStoppable(FlowDropSessionInterface $room): bool {
    return in_array($room->getStatus(), [
      SessionStatus::Running->value,
      SessionStatus::AwaitingInput->value,
    ], TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function stop(FlowDropSessionInterface $room): void {
    if (!$this->isStoppable($room)) {
      throw new \RuntimeException('No execution is running or waiting for this session.');
    }
    $wasAwaitingInput = $room->getStatus() === SessionStatus::AwaitingInput->value;

    // The pipelines to end: the current one, and every unfinished pipeline
    // bound to the session. A waiting session usually has no current
    // pipeline (the hand-off to awaiting_input does not set one) and its run
    // can be several pipelines deep (a parent paused on a sub-workflow that
    // is itself paused on the human prompt), so the session's own pipelines
    // are what is found. Ascending ids: parents before their children.
    $pipelineId = $room->getCurrentPipelineId();
    $toCancel = $pipelineId !== NULL ? [$pipelineId] : [];
    try {
      $ids = $this->entityTypeManager->getStorage('flowdrop_pipeline')->getQuery()
        ->condition('session_id', $room->id())
        ->condition('status', [
          PipelineStatus::Pending->value,
          PipelineStatus::Running->value,
          PipelineStatus::Paused->value,
        ], 'IN')
        ->sort('id', 'ASC')
        ->accessCheck(FALSE)
        ->execute();
      foreach (is_array($ids) ? $ids : [] as $id) {
        $toCancel[] = (int) $id;
      }
    }
    catch (\Exception $e) {
      $this->logger->warning('Failed to find the pipelines of session @id: @message', [
        '@id' => $room->id(),
        '@message' => $e->getMessage(),
      ]);
    }
    $toCancel = array_values(array_unique($toCancel));
    $pipelineId ??= $toCancel[0] ?? NULL;
    foreach ($toCancel as $id) {
      $this->cancelPipeline($id);
    }

    // A turn that was waiting for input is answered by no one now: its
    // message would otherwise stay `awaiting_input` against an idle room.
    if ($wasAwaitingInput) {
      $this->cancelAwaitingMessages($room);
    }

    $room->setStatus(SessionStatus::Idle->value);
    $room->setCurrentPipelineId(NULL);
    $room->save();

    $this->eventDispatcher->dispatch(
      new SessionStoppedEvent((string) $room->id(), $pipelineId !== NULL ? (string) $pipelineId : NULL),
      SessionStoppedEvent::NAME,
    );

    $this->logger->info('Stopped execution for session @id', [
      '@id' => $room->id(),
    ]);
  }

  /**
   * Cancels one pipeline and announces it.
   *
   * A paused run's pending-interrupt slot is a resume key; the run is over,
   * so the slot goes with it. The announced cancellation
   * (PipelineCompletedEvent, CANCELLED) is also what ends the run's pending
   * interrupts: the flowdrop_interrupt TerminalPipelineSignalReaper cancels
   * every pending outward interrupt of the pipeline (a PipelineCompletion
   * sentinel is exempt) and every pending inward signal.
   */
  private function cancelPipeline(int|string $pipelineId): void {
    try {
      $pipeline = $this->entityTypeManager->getStorage('flowdrop_pipeline')->load($pipelineId);
      if (!$pipeline instanceof FlowDropPipelineInterface
        || in_array($pipeline->getStatus(), PipelineStatus::terminalStatuses(), TRUE)) {
        return;
      }
      $pipeline->markAsCancelled();
      $pipeline->setPendingInterruptId(NULL);
      $pipeline->setPendingInterruptType(NULL);
      $pipeline->save();
      $this->cancellationAnnouncer->announce($pipeline);
    }
    catch (\Exception $e) {
      $this->logger->warning('Failed to cancel pipeline @id: @message', [
        '@id' => $pipelineId,
        '@message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Cancels the session's rows that wait for input.
   */
  private function cancelAwaitingMessages(FlowDropSessionInterface $room): void {
    try {
      $storage = $this->entityTypeManager->getStorage('flowdrop_session_message');
      $ids = $storage->getQuery()
        ->condition('session_id', $room->id())
        ->condition('status', MessageStatus::AwaitingInput->value)
        ->accessCheck(FALSE)
        ->execute();
      if (is_array($ids) && $ids !== []) {
        foreach ($storage->loadMultiple($ids) as $message) {
          if ($message instanceof FlowDropSessionMessageInterface) {
            $message->setStatus(MessageStatus::Cancelled->value)->save();
          }
        }
      }
    }
    catch (\Exception $e) {
      $this->logger->warning('Failed to cancel awaiting rows of session @id: @message', [
        '@id' => $room->id(),
        '@message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function reset(FlowDropSessionInterface $room): int {
    $roomId = $room->id();
    if ($roomId === NULL) {
      return 0;
    }

    $messageStorage = $this->entityTypeManager->getStorage('flowdrop_session_message');
    // Access is decided on the room.
    $messageIds = $messageStorage->getQuery()
      ->condition('session_id', $roomId)
      ->condition('status', [
        MessageStatus::Pending->value,
        MessageStatus::Processing->value,
        MessageStatus::AwaitingInput->value,
      ], 'IN')
      ->accessCheck(FALSE)
      ->execute();

    $resetCount = 0;
    if (is_array($messageIds) && $messageIds !== []) {
      foreach ($messageStorage->loadMultiple($messageIds) as $message) {
        if ($message instanceof FlowDropSessionMessageInterface) {
          $message->setStatus(MessageStatus::Cancelled->value)->save();
          $resetCount++;
        }
      }
    }

    $room->setStatus(SessionStatus::Idle->value);
    $room->setCurrentPipelineId(NULL);
    $room->save();

    // Clear pending-interrupt slots on every pipeline bound to this session.
    // Pipelines own their pending state.
    $pipelineStorage = $this->entityTypeManager->getStorage('flowdrop_pipeline');
    $pipelineIds = $pipelineStorage->getQuery()
      ->condition('session_id', $roomId)
      ->condition('pending_interrupt_id', NULL, 'IS NOT NULL')
      ->accessCheck(FALSE)
      ->execute();
    if (is_array($pipelineIds) && $pipelineIds !== []) {
      foreach ($pipelineStorage->loadMultiple($pipelineIds) as $pipeline) {
        if ($pipeline instanceof FlowDropPipelineInterface) {
          $pipeline->setPendingInterruptId(NULL);
          $pipeline->setPendingInterruptType(NULL);
          $pipeline->save();
        }
      }
    }

    $this->eventDispatcher->dispatch(new SessionResetEvent((string) $roomId, $resetCount), SessionResetEvent::NAME);

    $this->logger->info('Reset session @id, cancelled @count messages', [
      '@id' => $roomId,
      '@count' => $resetCount,
    ]);

    return $resetCount;
  }

}
