<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Api;

/**
 * The `error_code` vocabulary owned by the session-turn condition, not a door.
 *
 * A code names the condition an exception represents, and the exception is
 * the one place that condition is known — {@see
 * \Drupal\flowdrop_session\Exception\ConcurrentTurnException} and {@see
 * \Drupal\flowdrop_session\Exception\MissingWorkflowException} both
 * implement {@see \Drupal\flowdrop\Exception\RefusalCodeInterface} and
 * return these constants from `getErrorCode()`. Every door that catches
 * either exception — the canonical session-turn route and the playground's
 * `sendMessage()` alike — relays whatever the exception publishes rather
 * than minting its own spelling, so the same underlying condition reads the
 * same on the wire no matter which door reached it.
 *
 * @internal
 */
final class SessionErrorCode {

  /**
   * Refused because the session is already running a turn.
   *
   * The remedy is to wait for `session.turn.completed` and retry — unlike a
   * generic resource conflict, this one resolves itself.
   */
  public const TURN_IN_PROGRESS = 'TURN_IN_PROGRESS';

  /**
   * Refused because the session has no associated workflow to run a turn.
   *
   * A state problem on the session, not a malformed request. The remedy is
   * to attach a workflow first.
   */
  public const NO_ASSOCIATED_WORKFLOW = 'NO_ASSOCIATED_WORKFLOW';

  /**
   * Refused because the turn sent a message to a workflow that takes none.
   *
   * The workflow's interface declares chat turn ports but no `message`
   * input (a form-only workflow). The remedy is to declare one, or to send
   * only `inputs`.
   */
  public const MESSAGE_NOT_ACCEPTED = 'MESSAGE_NOT_ACCEPTED';

  /**
   * Refused because there is no running execution to stop.
   *
   * The remedy ("nothing to stop") is specific to this action, unlike
   * NOT_FOUND/ACCESS_DENIED which mean the same thing on every door. First
   * published by the Playground's stop route, which is now an alias of the
   * session stop route; the wire value is unchanged.
   */
  public const EXECUTION_NOT_RUNNING = 'EXECUTION_NOT_RUNNING';

  /**
   * Not instantiable: a constant holder, not a service.
   */
  private function __construct() {}

}
