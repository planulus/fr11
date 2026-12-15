<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Migration;

/**
 * Internal signal that a batched migration op refused, aborting the batch.
 *
 * Thrown only from within `WorkflowMigrationService`'s batch mode (i.e. from
 * inside the callable passed to `migrate()`) and caught
 * only by `migrate()` itself, which restores the pre-batch snapshot and
 * returns the carried refusal report. A primitive called outside batch mode
 * never throws this — it returns the refusal report directly instead.
 *
 * @internal
 */
final class MigrationAbortException extends \RuntimeException {

  /**
   * Constructs a MigrationAbortException.
   *
   * @param \Drupal\flowdrop_workflow\Migration\MigrationReport $report
   *   The refusal report to surface once the batch is unwound.
   */
  public function __construct(
    public readonly MigrationReport $report,
  ) {
    parent::__construct('Workflow migration batch aborted: ' . implode(', ', $report->refusalCodes()));
  }

}
