<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Constants;

/**
 * The status vocabulary of the FlowDrop Session Message entity.
 *
 * Message status lifecycle:
 * - Pending: Message created, waiting to be processed.
 * - Processing: Message is currently being processed.
 * - AwaitingInput: Waiting for user input (human-in-the-loop).
 * - Completed: Message processing finished successfully.
 * - Failed: Message processing failed.
 * - Cancelled: Message processing was explicitly cancelled.
 *
 * The backing values are the persisted field values and the strings every
 * JSON/event payload carries, so `->value` is what crosses any boundary; the
 * cases themselves are for in-PHP comparison only.
 *
 * @internal
 */
enum MessageStatus: string {

  case Pending = 'pending';

  case Processing = 'processing';

  case AwaitingInput = 'awaiting_input';

  case Completed = 'completed';

  case Failed = 'failed';

  case Cancelled = 'cancelled';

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
      self::Pending->value => 'Pending',
      self::Processing->value => 'Processing',
      self::AwaitingInput->value => 'Awaiting Input',
      self::Completed->value => 'Completed',
      self::Failed->value => 'Failed',
      self::Cancelled->value => 'Cancelled',
    ];
  }

  /**
   * Returns terminal statuses.
   *
   * Messages in these states are considered finished and will not be
   * processed further.
   *
   * @return string[]
   *   Array of terminal status values.
   */
  public static function terminalStatuses(): array {
    return [
      self::Completed->value,
      self::Failed->value,
      self::Cancelled->value,
    ];
  }

}
