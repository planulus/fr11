<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Event;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Fired after a session was reset to idle.
 *
 * SessionRunControlInterface::reset() only changes state: it cancels the
 * rows still waiting, clears pending-interrupt slots and idles the session.
 * Telling a viewer so is a console's business; the Playground posts its
 * reset notice on this event (#3592465).
 *
 * @internal Promoted to @api once a second consumer has used it unchanged
 *   for a minor.
 */
final class SessionResetEvent extends Event {

  /**
   * The event name.
   */
  public const string NAME = 'flowdrop_session.reset';

  /**
   * Constructs a SessionResetEvent.
   *
   * @param string $sessionId
   *   The session that was reset.
   * @param int $cancelledCount
   *   How many rows still waiting to be processed the reset cancelled.
   */
  public function __construct(
    public readonly string $sessionId,
    public readonly int $cancelledCount,
  ) {}

}
