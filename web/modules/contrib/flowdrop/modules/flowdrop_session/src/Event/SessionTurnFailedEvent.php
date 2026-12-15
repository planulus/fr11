<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Event;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Fired when a turn is given up on outside its run.
 *
 * A turn that runs and fails ends with SessionTurnCompletedEvent and
 * STATUS_FAILED (and a failed SessionTurnResultsEvent). This event is for
 * the other ways a turn is lost, none of which writes a row in the room
 * (#3592465, #3592467); the Playground posts its notices on it:
 * - REASON_TIMEOUT: the run never reported back, and cron gave up on the
 *   trigger row after its retries ($turnId, $retryCount). The row is marked
 *   failed.
 * - REASON_RESUME_ERROR: resuming the run after an interrupt was answered
 *   threw ($interruptId). The session is released.
 * - REASON_STUCK: cron released a session stuck in running or
 *   awaiting_input with no active run ($previousStatus). No turn is named.
 *
 * @internal Promoted to @api once a second consumer has used it unchanged
 *   for a minor.
 */
final class SessionTurnFailedEvent extends Event {

  /**
   * The event name.
   */
  public const string NAME = 'flowdrop_session.turn.failed';

  /**
   * Cron gave up on a row stuck in processing.
   */
  public const string REASON_TIMEOUT = 'timeout';

  /**
   * Resuming a run after an answered interrupt threw.
   */
  public const string REASON_RESUME_ERROR = 'resume_error';

  /**
   * Cron released a session stuck without an active run.
   */
  public const string REASON_STUCK = 'stuck';

  /**
   * Constructs a SessionTurnFailedEvent.
   *
   * @param string $sessionId
   *   The session.
   * @param string|null $turnId
   *   The id of the message whose processing was given up on; NULL when
   *   the reason names no turn (REASON_RESUME_ERROR, REASON_STUCK).
   * @param string $reason
   *   One of the REASON_* constants.
   * @param int $retryCount
   *   How many times the row had been retried (REASON_TIMEOUT).
   * @param string|null $interruptId
   *   The uuid of the answered interrupt whose resume threw
   *   (REASON_RESUME_ERROR).
   * @param string|null $previousStatus
   *   The SessionStatus the session was stuck in (REASON_STUCK).
   */
  public function __construct(
    public readonly string $sessionId,
    public readonly ?string $turnId,
    public readonly string $reason,
    public readonly int $retryCount = 0,
    public readonly ?string $interruptId = NULL,
    public readonly ?string $previousStatus = NULL,
  ) {}

}
