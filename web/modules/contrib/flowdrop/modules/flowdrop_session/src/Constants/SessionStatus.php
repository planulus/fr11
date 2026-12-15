<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Constants;

/**
 * The status vocabulary of the FlowDrop Session entity.
 *
 * Session status lifecycle:
 * - Idle: Created, never executed. Nothing has run in this session yet.
 * - Running: A turn is currently executing.
 * - AwaitingInput: Waiting for user input (human-in-the-loop).
 * - Completed: The turn is over and the session is released — it accepts a
 *   fresh message. A conversation cycles Running → Completed per turn; this is
 *   not a statement about the conversation being finished.
 * - Failed: Reserved for a session-level failure; a failed *turn* still
 *   releases the session, with the failure carried by the message status.
 *
 * Idle used to double as the released state, so session rows written before
 * 2.x carry `idle` meaning "turn finished". Readers that treat the released
 * state as completion must accept both values — see
 * `WorkflowExecutionService::getSessionStatus()`, which keeps that mapping.
 *
 * The backing values are the persisted field values and the strings every
 * JSON/event payload carries, so `->value` is what crosses any boundary; the
 * cases themselves are for in-PHP comparison only.
 *
 * @internal
 */
enum SessionStatus: string {

  case Idle = 'idle';

  case Running = 'running';

  case AwaitingInput = 'awaiting_input';

  case Completed = 'completed';

  case Failed = 'failed';

  /**
   * The terminal statuses for retention purposes.
   *
   * Only Completed and Failed count. Idle, Running and AwaitingInput are all
   * states a session can still be resumed from, so a row in one of them is
   * live and must never be considered finished.
   *
   * Idle is the deliberate exclusion. As the class docblock records, session
   * rows written before 2.x use `idle` to mean "released after a turn", so
   * some idle rows really are finished. There is no stored marker that tells
   * the two readings apart, so retention takes the conservative one: an idle
   * session is reported as excluded (held), never as eligible. Over-keeping a
   * row is recoverable; treating a resumable session as finished is not.
   *
   * @return array<int, string>
   *   The terminal status values.
   *
   * @internal This method is not part of the public API and may change without notice.
   */
  public static function terminalStatuses(): array {
    return [
      self::Completed->value,
      self::Failed->value,
    ];
  }

  /**
   * Returns all allowed values keyed by machine name.
   *
   * Suitable for use in Drupal base field 'allowed_values' settings.
   *
   * @return array<string, string>
   *   Map of machine name to human-readable label.
   */
  public static function allowedValues(): array {
    return [
      self::Idle->value => 'Idle',
      self::Running->value => 'Running',
      self::AwaitingInput->value => 'Awaiting Input',
      self::Completed->value => 'Completed',
      self::Failed->value => 'Failed',
    ];
  }

}
