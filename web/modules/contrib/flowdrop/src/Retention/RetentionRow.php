<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Retention;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * One entity type's line in the retention report.
 *
 * Every count is a measurement, never an instruction: `eligible*` says what
 * a policy *would* match if one ran, and in this release nothing runs.
 *
 * A NULL numeric means "not measured here" and is distinct from zero:
 * `bytes` is NULL off MySQL/MariaDB, `excludedRows` is NULL for a type with
 * no status field, and every number is NULL on a row whose computation
 * failed (then `error` carries why).
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class RetentionRow {

  /**
   * Constructs a RetentionRow object.
   *
   * @param string $entityTypeId
   *   The entity type id.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The human-readable store name.
   * @param string $kind
   *   One of the RetentionInfoInterface::KIND_* constants.
   * @param string $mode
   *   The configured retention mode: off or delete. Both behave as off in
   *   this release.
   * @param int|null $rows
   *   Total stored rows.
   * @param int|null $bytes
   *   Base table plus dedicated field tables, data and index length.
   * @param int|null $oldest
   *   Unix timestamp of the oldest row's age field, NULL when empty.
   * @param int|null $excludedRows
   *   Rows in a non-terminal status, which no policy could ever match.
   * @param int|null $eligibleSuccess
   *   Success-like terminal rows older than the success threshold. For the
   *   `ttl` kind there is no threshold and no status: this is the count of
   *   rows whose expiry stamp has already lapsed (`expires < now`).
   * @param int|null $eligibleFailure
   *   Failure-like terminal rows older than the failure threshold. NULL for
   *   any type with no status field, the `ttl` kind included.
   * @param int|null $eligibleBytesEstimate
   *   Bytes pro-rated across the eligible share of rows.
   * @param string|null $existingPolicy
   *   What already governs this store, for the types FlowDrop does not.
   * @param int $generated
   *   When the report this row belongs to was computed.
   * @param string|null $error
   *   Why this row could not be measured, when it could not.
   */
  public function __construct(
    public readonly string $entityTypeId,
    public readonly TranslatableMarkup $label,
    public readonly string $kind,
    public readonly string $mode,
    public readonly ?int $rows,
    public readonly ?int $bytes,
    public readonly ?int $oldest,
    public readonly ?int $excludedRows,
    public readonly ?int $eligibleSuccess,
    public readonly ?int $eligibleFailure,
    public readonly ?int $eligibleBytesEstimate,
    public readonly ?string $existingPolicy,
    public readonly int $generated,
    public readonly ?string $error = NULL,
  ) {}

}
