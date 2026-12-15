<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Constants;

/**
 * Which component posted a session message.
 *
 * One of the three axes every message carries, beside `role` (who spoke,
 * conversationally) and the display hint (how a viewer should render it).
 * The writer sets it; conversation buffers read it to include or exclude
 * rows (a buffer wants what people and workflows said, not what the engine
 * or a console reported), and viewers read it for badges and grouping.
 *
 * - User: a person typed it.
 * - Workflow: the workflow produced it (a reply).
 * - Engine: the run machinery wrote it (trigger rows; before #3592465 and
 *   #3592467 also the reporting, failure and recovery rows).
 * - Playground: a console observer wrote it for its own viewers.
 * - Interrupt: the interrupt system posted a question into the room.
 *
 * The backing values are the persisted `origin` column and the strings the
 * session API's `origin` wire field carries.
 *
 * @internal
 */
enum Origin: string {

  case User = 'user';

  case Workflow = 'workflow';

  case Engine = 'engine';

  case Playground = 'playground';

  case Interrupt = 'interrupt';

  /**
   * The legacy metadata marker that made a system row an interrupt request.
   */
  public const string LEGACY_INTERRUPT_TYPE = 'interrupt_request';

  /**
   * The legacy metadata marker the workflow executor stamps on trigger rows.
   */
  public const string LEGACY_EXECUTOR_TRIGGER = 'workflow_executor';

  /**
   * The origin a row gets when its writer named none: by role alone.
   *
   * @param string $role
   *   A MessageRole value.
   *
   * @return self
   *   User for user rows, Workflow for assistant rows, Engine otherwise.
   */
  public static function defaultForRole(string $role): self {
    return match ($role) {
      MessageRole::USER => self::User,
      MessageRole::ASSISTANT => self::Workflow,
      default => self::Engine,
    };
  }

  /**
   * Infers the origin of a row written before origin existed.
   *
   * Used by the backfill, by the entity for a row saved without one, by the
   * read side for a row the backfill has not reached yet, and by the
   * deprecated role verbs, which receive the old metadata markers. The rules,
   * first match wins:
   *
   * 1. `metadata.type = 'interrupt_request'` → Interrupt.
   * 2. `metadata.triggered_by = 'workflow_executor'` → Engine (the synthetic
   *    "Execute workflow" trigger rows, user-role ones included: no person
   *    typed them).
   * 3. Otherwise by role: see self::defaultForRole().
   *
   * What is guessed: the reporting rows flowdrop_session used to write itself
   * ("started", "no output", job log rows, stop/reset/recovery notices,
   * failure rows) all become Engine. Since #3592465 and #3592467 the
   * Playground's observers write those rows, failures and cron's recovery
   * notice included, and stamp Playground on them; rows stored before are
   * not reclassified.
   *
   * @param string $role
   *   A MessageRole value.
   * @param array<string, mixed> $metadata
   *   The row's decoded metadata.
   *
   * @return self
   *   The inferred origin.
   */
  public static function infer(string $role, array $metadata): self {
    if (($metadata['type'] ?? NULL) === self::LEGACY_INTERRUPT_TYPE) {
      return self::Interrupt;
    }
    if (($metadata['triggered_by'] ?? NULL) === self::LEGACY_EXECUTOR_TRIGGER) {
      return self::Engine;
    }
    return self::defaultForRole($role);
  }

}
