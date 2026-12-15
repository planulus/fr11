<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Constants;

/**
 * Role constants for the FlowDrop Session Message entity.
 *
 * Roles identify the author of a message in a session:
 * - USER: Message from the end user.
 * - ASSISTANT: Message from the AI/assistant or workflow output.
 * - SYSTEM: System-generated message (notices, errors, interrupt requests).
 * - LOG: Per-node execution log entry.
 *
 * There is no `tool` role: it was declared and never written (tool calls
 * live in the run's memory buckets and job records, not in the room), so it
 * was removed. A role is added together with its first writer.
 *
 * @internal
 */
final class MessageRole {

  public const USER = 'user';

  public const ASSISTANT = 'assistant';

  public const SYSTEM = 'system';

  public const LOG = 'log';

  /**
   * Every role a message is written with.
   */
  public const ALL = [
    self::USER,
    self::ASSISTANT,
    self::SYSTEM,
    self::LOG,
  ];

  /**
   * Whether a string is one of the roles a message is written with.
   *
   * @param string $role
   *   The candidate role.
   *
   * @return bool
   *   TRUE for a value in self::ALL.
   */
  public static function isKnown(string $role): bool {
    return in_array($role, self::ALL, TRUE);
  }

}
