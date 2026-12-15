<?php

declare(strict_types=1);

namespace Drupal\flowdrop_playground\EventSubscriber;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop_session\Constants\Origin;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Event\SessionTurnCompletedEvent;
use Drupal\flowdrop_session\Event\SessionTurnFailedEvent;
use Drupal\flowdrop_session\Event\SessionTurnResultsEvent;
use Drupal\flowdrop_session\Room\MessageDraft;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Posts the Playground's failure rows into the session.
 *
 * The session module writes no row when a turn fails (#3592467); it announces
 * the failure and the Playground console says so, with Origin::Playground
 * and the content, role and metadata the session wrote before the move:
 * - "Execution failed" for a failed top-level turn (a failed
 *   SessionTurnResultsEvent that is neither nested nor resumed): `level`,
 *   `error_type`, `user_message_id`, `workflow_id`. A nested run's failure
 *   is its parent's to report;
 * - "Execution failed" for a resumed run that returned a failed status
 *   (`type: execution_error`);
 * - "Execution failed" for a resume that threw (SessionTurnFailedEvent,
 *   REASON_RESUME_ERROR; `type: resume_error`, `interrupt_id`);
 * - the recovery notice when cron releases a stuck session
 *   (SessionTurnFailedEvent, REASON_STUCK; `type: session_recovery`).
 *
 * None of these is filtered by `notice_level` or `persist_job_logs`: they
 * are how a viewer learns that a turn was lost, at every setting.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class TurnFailureObserver implements EventSubscriberInterface {

  /**
   * The failure row's content.
   */
  public const string EXECUTION_FAILED = 'Execution failed';

  /**
   * Constructs a TurnFailureObserver.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   Loads the session.
   * @param \Drupal\flowdrop_session\Room\RoomWriterInterface $roomWriter
   *   Posts the rows.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly RoomWriterInterface $roomWriter,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      SessionTurnResultsEvent::NAME => 'onTurnResults',
      SessionTurnFailedEvent::NAME => 'onTurnFailed',
    ];
  }

  /**
   * Posts "Execution failed" for a failed stop of a turn or a resumed run.
   */
  public function onTurnResults(SessionTurnResultsEvent $event): void {
    if ($event->status !== SessionTurnCompletedEvent::STATUS_FAILED) {
      return;
    }
    if ($event->resumed) {
      $metadata = ['level' => 'error', 'type' => 'execution_error'];
    }
    elseif ($event->nested || $event->turnId === NULL) {
      return;
    }
    else {
      $metadata = ['level' => 'error'];
      if ($event->errorType !== NULL) {
        $metadata['error_type'] = $event->errorType;
      }
      $metadata['user_message_id'] = $event->turnId;
      $metadata['workflow_id'] = (string) $event->workflow->id();
    }
    $this->post($event->sessionId, self::EXECUTION_FAILED, $metadata);
  }

  /**
   * Posts the row for a resume that threw or a session cron released.
   */
  public function onTurnFailed(SessionTurnFailedEvent $event): void {
    match ($event->reason) {
      SessionTurnFailedEvent::REASON_RESUME_ERROR => $this->post($event->sessionId, self::EXECUTION_FAILED, [
        'level' => 'error',
        'type' => 'resume_error',
        'interrupt_id' => $event->interruptId,
      ]),
      SessionTurnFailedEvent::REASON_STUCK => $this->post(
        $event->sessionId,
        "Session recovered from stuck '{$event->previousStatus}' state by cron.",
        ['level' => 'warning', 'type' => 'session_recovery'],
      ),
      default => NULL,
    };
  }

  /**
   * Posts one system row from the Playground.
   *
   * @param string $sessionId
   *   The session.
   * @param string $content
   *   The row's text.
   * @param array<string, mixed> $metadata
   *   The row's metadata.
   */
  private function post(string $sessionId, string $content, array $metadata): void {
    $session = $this->entityTypeManager->getStorage('flowdrop_session')->load($sessionId);
    if (!$session instanceof FlowDropSessionInterface) {
      return;
    }
    $this->roomWriter->post($session, MessageDraft::system($content)->from(Origin::Playground)->meta($metadata));
  }

}
