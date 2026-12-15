<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Event;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Fired after a person stopped a session's run.
 *
 * SessionRunControlInterface::stop() cancels the current pipeline (which
 * announces itself like every terminal outcome, PipelineCompletedEvent with
 * CANCELLED) and idles the session. That a person asked for it is only on
 * this event, which is also fired when the session had no current pipeline
 * to cancel. The Playground posts its "stopped" notice on it (#3592465).
 *
 * @internal Promoted to @api once a second consumer has used it unchanged
 *   for a minor.
 */
final class SessionStoppedEvent extends Event {

  /**
   * The event name.
   */
  public const string NAME = 'flowdrop_session.stopped';

  /**
   * Constructs a SessionStoppedEvent.
   *
   * @param string $sessionId
   *   The session that was stopped.
   * @param string|null $pipelineId
   *   The pipeline that was running, or NULL when none was recorded.
   */
  public function __construct(
    public readonly string $sessionId,
    public readonly ?string $pipelineId,
  ) {}

}
