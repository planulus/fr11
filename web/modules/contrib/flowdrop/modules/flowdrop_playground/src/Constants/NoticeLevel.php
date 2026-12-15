<?php

declare(strict_types=1);

namespace Drupal\flowdrop_playground\Constants;

/**
 * How many of the Playground's notices go into a session.
 *
 * Stored as `notice_level` in `flowdrop_playground.settings`. Two kinds of
 * notice exist:
 * - progress: the "started" notice of a turn;
 * - outcome: how a run or an operator action ended, i.e. the run outcome
 *   notice or card (completed, failed, paused, cancelled), "Workflow
 *   execution completed with no output.", "Execution stopped by user.",
 *   the reset notice.
 *
 * Error rows are never filtered: the cron timeout notice, "Execution
 * failed" and cron's stuck-session recovery notice are posted at every
 * level.
 *
 * Job log rows are not notices; `persist_job_logs` decides those.
 *
 * @internal This enum is not part of the public API and may change without notice.
 */
enum NoticeLevel: string {

  // Every notice: progress and outcome. The behaviour before the key.
  case Full = 'full';

  // Outcome notices only; no "started".
  case OutcomeOnly = 'outcome_only';

  // No notices at all.
  case None = 'none';

  /**
   * Reads a stored value, falling back to Full for a missing or unknown one.
   *
   * @param mixed $value
   *   The stored `notice_level`.
   *
   * @return self
   *   The level.
   */
  public static function fromConfig(mixed $value): self {
    return is_string($value) ? (self::tryFrom($value) ?? self::Full) : self::Full;
  }

  /**
   * Whether progress notices ("started") are posted.
   */
  public function keepsProgress(): bool {
    return $this === self::Full;
  }

  /**
   * Whether outcome notices are posted.
   */
  public function keepsOutcomes(): bool {
    return $this !== self::None;
  }

}
