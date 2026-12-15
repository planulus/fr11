<?php

declare(strict_types=1);

namespace Drupal\flowdrop_playground\EventSubscriber;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_runtime\Event\SessionContext;
use Drupal\flowdrop_session\Constants\Display;
use Drupal\flowdrop_session\Constants\MessageAnnotation;
use Drupal\flowdrop_session\Constants\Origin;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Event\SessionResetEvent;
use Drupal\flowdrop_session\Event\SessionStoppedEvent;
use Drupal\flowdrop_session\Event\SessionTurnCompletedEvent;
use Drupal\flowdrop_session\Event\SessionTurnFailedEvent;
use Drupal\flowdrop_session\Event\SessionTurnResultsEvent;
use Drupal\flowdrop_session\Event\SessionTurnStartedEvent;
use Drupal\flowdrop_session\Room\MessageDraft;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\flowdrop_playground\Settings\ReportingSettings;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Posts the Playground's turn notices into the session.
 *
 * The session service runs turns and changes state; it says nothing to a
 * viewer. These notices are the Playground console's (#3592465), posted
 * with Origin::Playground on the session events:
 * - "started", when a top-level turn starts;
 * - "Workflow execution completed with no output.", when a first stop
 *   (not a resume) that did not fail or wait for a person returned no
 *   results at all;
 * - "Execution stopped by user.", on a stop;
 * - the reset notice, on a reset;
 * - the timeout notice, when cron gives up on a turn.
 *
 * The wording and shape are the ones flowdrop_session wrote before the
 * move. A site without the Playground gets none of these rows.
 *
 * `notice_level` in flowdrop_playground.settings filters them: `full`
 * posts all, `outcome_only` all but "started", `none` none
 * (see \Drupal\flowdrop_playground\Constants\NoticeLevel). The timeout
 * notice is the exception: it reports an error, and error rows are never
 * filtered (the rule TurnFailureObserver's rows follow).
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class SessionNoticeObserver implements EventSubscriberInterface {

  /**
   * Constructs a SessionNoticeObserver.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   Loads the session and the turn's pipeline.
   * @param \Drupal\flowdrop_session\Room\RoomWriterInterface $roomWriter
   *   Posts the notices.
   * @param \Drupal\flowdrop_playground\Settings\ReportingSettings $reportingSettings
   *   Decides which notices are posted.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly RoomWriterInterface $roomWriter,
    private readonly ReportingSettings $reportingSettings,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      SessionTurnStartedEvent::NAME => 'onTurnStarted',
      SessionTurnResultsEvent::NAME => 'onTurnResults',
      SessionStoppedEvent::NAME => 'onStopped',
      SessionResetEvent::NAME => 'onReset',
      SessionTurnFailedEvent::NAME => 'onTurnFailed',
    ];
  }

  /**
   * Posts the "started" notice of a top-level turn.
   */
  public function onTurnStarted(SessionTurnStartedEvent $event): void {
    if (!$this->reportingSettings->noticeLevel()->keepsProgress()) {
      return;
    }
    $session = $this->loadSession($event->sessionId);
    if ($session === NULL) {
      return;
    }

    $metadata = ['level' => 'info'];
    $attributed = $this->attributedWorkflowId($session, $event->workflowId);
    if ($attributed !== NULL) {
      $metadata['workflow_id'] = $attributed;
    }
    // The trail the turn runs under, as the session stamped it on the
    // pipeline for every observer.
    $pipeline = $this->entityTypeManager->getStorage('flowdrop_pipeline')->load($event->pipelineId);
    $hierarchy = $pipeline instanceof FlowDropPipelineInterface
      ? (SessionContext::fromPipelineContext($pipeline->getExecutionContext())?->getHierarchy() ?? [])
      : [];
    if ($hierarchy !== []) {
      $metadata[MessageAnnotation::METADATA_KEY_HIERARCHY] = $hierarchy;
    }

    $this->roomWriter->post(
      $session,
      MessageDraft::system('started')
        ->from(Origin::Playground)
        ->display(Display::Notice)
        ->execution($event->pipelineId)
        ->meta($metadata),
    );
  }

  /**
   * Posts "no output" for a finished first stop that returned nothing.
   *
   * Not for a failure (the error row says what happened), not while a
   * person is being asked something, and not for a resumed run's stop.
   */
  public function onTurnResults(SessionTurnResultsEvent $event): void {
    if (!$this->reportingSettings->noticeLevel()->keepsOutcomes()) {
      return;
    }
    if ($event->resumed || $event->results !== []) {
      return;
    }
    if ($event->status !== SessionTurnCompletedEvent::STATUS_COMPLETED
      && $event->status !== SessionTurnCompletedEvent::STATUS_PAUSED) {
      return;
    }
    $session = $this->loadSession($event->sessionId);
    if ($session === NULL) {
      return;
    }

    $metadata = ['level' => 'info'];
    $attributed = $this->attributedWorkflowId($session, (string) $event->workflow->id());
    if ($attributed !== NULL) {
      $metadata['workflow_id'] = $attributed;
    }
    $this->roomWriter->post(
      $session,
      MessageDraft::system('Workflow execution completed with no output.')
        ->from(Origin::Playground)
        ->meta($metadata),
    );
  }

  /**
   * Posts the "stopped" notice.
   */
  public function onStopped(SessionStoppedEvent $event): void {
    if (!$this->reportingSettings->noticeLevel()->keepsOutcomes()) {
      return;
    }
    $session = $this->loadSession($event->sessionId);
    if ($session !== NULL) {
      $this->roomWriter->post($session, MessageDraft::system('Execution stopped by user.')->from(Origin::Playground));
    }
  }

  /**
   * Posts the reset notice.
   */
  public function onReset(SessionResetEvent $event): void {
    if (!$this->reportingSettings->noticeLevel()->keepsOutcomes()) {
      return;
    }
    $session = $this->loadSession($event->sessionId);
    if ($session === NULL) {
      return;
    }
    $notice = $event->cancelledCount > 0
      ? "Session reset: {$event->cancelledCount} pending message(s) cancelled. You can continue the conversation."
      : 'Session reset to idle state. You can continue the conversation.';
    $this->roomWriter->post(
      $session,
      MessageDraft::system($notice)->from(Origin::Playground)->meta(['level' => 'info', 'type' => 'session_reset']),
    );
  }

  /**
   * Posts the timeout notice when cron gives up on a turn.
   *
   * An error row, so `notice_level` never filters it.
   */
  public function onTurnFailed(SessionTurnFailedEvent $event): void {
    if ($event->reason !== SessionTurnFailedEvent::REASON_TIMEOUT) {
      return;
    }
    $session = $this->loadSession($event->sessionId);
    if ($session === NULL) {
      return;
    }
    $this->roomWriter->post(
      $session,
      MessageDraft::system("Message processing timeout after {$event->retryCount} retries")
        ->from(Origin::Playground)
        ->meta(['level' => 'error', 'user_message_id' => $event->turnId]),
    );
  }

  /**
   * The workflow to attribute a row to, when it is not the session's own.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   * @param string $workflowId
   *   The workflow that ran.
   *
   * @return string|null
   *   The workflow id, or NULL when it is the session's workflow.
   */
  private function attributedWorkflowId(FlowDropSessionInterface $session, string $workflowId): ?string {
    return $session->getWorkflowId() === $workflowId ? NULL : $workflowId;
  }

  /**
   * Loads a session.
   *
   * @param string $sessionId
   *   The session id.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionInterface|null
   *   The session, or NULL when it is gone.
   */
  private function loadSession(string $sessionId): ?FlowDropSessionInterface {
    $session = $this->entityTypeManager->getStorage('flowdrop_session')->load($sessionId);
    return $session instanceof FlowDropSessionInterface ? $session : NULL;
  }

}
