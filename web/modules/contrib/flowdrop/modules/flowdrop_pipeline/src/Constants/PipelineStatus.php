<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Constants;

/**
 * The status vocabulary of the FlowDrop Pipeline entity.
 *
 * Pipeline status lifecycle:
 * - Pending: Initial state when pipeline is created (not yet started).
 * - Running: Pipeline is currently executing jobs.
 * - Completed: All jobs finished successfully.
 * - Failed: Pipeline execution failed.
 * - Cancelled: Pipeline was explicitly cancelled.
 * - Paused: Pipeline execution is paused.
 *
 * The backing values are the persisted field values and the strings every
 * JSON/event payload carries, so `->value` is what crosses any boundary; the
 * cases themselves are for in-PHP comparison only.
 *
 * @internal
 */
enum PipelineStatus: string {

  case Pending = 'pending';

  case Running = 'running';

  case Completed = 'completed';

  case Failed = 'failed';

  case Cancelled = 'cancelled';

  case Paused = 'paused';

  /**
   * The terminal statuses: a pipeline in one of these is finished for good.
   *
   * A terminal pipeline is never re-entered by an orchestrator — restarting
   * a finished (or cancelled) run would re-fire side-effecting nodes and
   * make cancellation non-durable. Re-running always means creating a NEW
   * pipeline ({@see \Drupal\flowdrop_pipeline\Service\PipelineRerunService}).
   *
   * @return array<int, string>
   *   The terminal status values.
   */
  public static function terminalStatuses(): array {
    return [
      self::Completed->value,
      self::Failed->value,
      self::Cancelled->value,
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
      self::Pending->value => 'Pending',
      self::Running->value => 'Running',
      self::Completed->value => 'Completed',
      self::Failed->value => 'Failed',
      self::Cancelled->value => 'Cancelled',
      self::Paused->value => 'Paused',
    ];
  }

}
