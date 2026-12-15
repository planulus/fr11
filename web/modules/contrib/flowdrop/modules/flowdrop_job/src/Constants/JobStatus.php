<?php

declare(strict_types=1);

namespace Drupal\flowdrop_job\Constants;

/**
 * The status vocabulary of the FlowDrop Job entity.
 *
 * Job status lifecycle:
 * - Idle: Initial state when job is created (not yet ready to run).
 * - Pending: Job is ready to run (all dependencies met).
 * - Running: Job is currently executing.
 * - Completed: Job finished successfully.
 * - Failed: Job execution failed.
 * - Cancelled: Job was explicitly cancelled.
 * - Skipped: Job was not executed because the workflow completed/failed
 *   before this job became ready to run.
 * - Interrupted: Job requires human input (human-in-the-loop). The job
 *   will be re-executed when the interrupt is resolved.
 *
 * The backing values are the persisted field values and the strings every
 * JSON/event payload carries, so `->value` is what crosses any boundary; the
 * cases themselves are for in-PHP comparison only.
 *
 * @internal
 */
enum JobStatus: string {

  case Idle = 'idle';

  case Pending = 'pending';

  case Running = 'running';

  case Completed = 'completed';

  case Failed = 'failed';

  case Cancelled = 'cancelled';

  case Skipped = 'skipped';

  case Interrupted = 'interrupted';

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
      self::Pending->value => 'Pending',
      self::Running->value => 'Running',
      self::Completed->value => 'Completed',
      self::Failed->value => 'Failed',
      self::Cancelled->value => 'Cancelled',
      self::Skipped->value => 'Skipped',
      self::Interrupted->value => 'Interrupted',
    ];
  }

  /**
   * Returns a zeroed status-count summary covering the whole vocabulary.
   *
   * This is the single shape of the `job_status_summary` / `status_summary`
   * key in the pipeline and job API payloads: a `total` counter plus one
   * counter per status in this enum, all starting at zero. Every code path
   * that emits a summary — including the "no jobs" and error fallbacks —
   * starts from this array, so consumers always see the same keys.
   *
   * @return array<string, int>
   *   Map of 'total' plus every status value to zero.
   */
  public static function emptySummary(): array {
    $summary = ['total' => 0];
    foreach (self::cases() as $case) {
      $summary[$case->value] = 0;
    }

    return $summary;
  }

  /**
   * The terminal statuses: a job in one of these is finished for good.
   *
   * Exactly the complement of {@see self::activeStatuses()} — every case of
   * this enum is in one list or the other, and in only one of them. A job in
   * a terminal state is never re-executed; a retry creates a new attempt on
   * the same job row, which leaves the status non-terminal until it settles.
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
      self::Cancelled->value,
      self::Skipped->value,
    ];
  }

  /**
   * Returns the non-terminal (active) statuses.
   *
   * Jobs in these states are considered "unfinished" and block pipeline
   * completion.
   *
   * @return string[]
   *   Array of non-terminal status values.
   */
  public static function activeStatuses(): array {
    return [
      self::Idle->value,
      self::Pending->value,
      self::Running->value,
      self::Interrupted->value,
    ];
  }

}
