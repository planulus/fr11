<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Migration;

/**
 * The result of a single (or batched) workflow migration operation.
 *
 * All-or-nothing by construction: `Applied` is the only outcome under which
 * anything was mutated and saved. `Refused` and `Noop` both leave the stored
 * workflow byte-identical to before the call.
 *
 * @api
 */
final readonly class MigrationReport {

  /**
   * Constructs a MigrationReport.
   *
   * Prefer the {@see self::applied()}, {@see self::refused()} and
   * {@see self::noop()} factories over calling this directly.
   *
   * @param \Drupal\flowdrop_workflow\Migration\MigrationOutcome $outcome
   *   The outcome.
   * @param list<string> $changes
   *   Human-readable summaries of the mutations applied (empty unless
   *   $outcome is Applied).
   * @param list<\Drupal\flowdrop_workflow\Migration\MigrationRefusal> $refusals
   *   The refusal reasons (empty unless $outcome is Refused).
   * @param list<\Drupal\flowdrop\DTO\ValidationError> $validatorErrors
   *   The full-validator errors, present only when the refusal was caused by
   *   post-mutation validation failing (refusal code `validation_failed`).
   */
  public function __construct(
    public MigrationOutcome $outcome,
    public array $changes = [],
    public array $refusals = [],
    public array $validatorErrors = [],
  ) {}

  /**
   * Builds an "applied" report.
   *
   * @param list<string> $changes
   *   Human-readable summaries of the mutations applied, in apply order.
   *
   * @return self
   *   The report.
   */
  public static function applied(array $changes): self {
    return new self(MigrationOutcome::Applied, changes: $changes);
  }

  /**
   * Builds a "refused" report.
   *
   * @param list<\Drupal\flowdrop_workflow\Migration\MigrationRefusal> $refusals
   *   The refusal reasons; never empty for a refused report.
   * @param list<\Drupal\flowdrop\DTO\ValidationError> $validatorErrors
   *   The full-validator errors, when the refusal followed a failed
   *   post-mutation validation; empty for a preflight refusal.
   *
   * @return self
   *   The report.
   */
  public static function refused(array $refusals, array $validatorErrors = []): self {
    return new self(MigrationOutcome::Refused, refusals: $refusals, validatorErrors: $validatorErrors);
  }

  /**
   * Builds a "noop" report: the workflow was already in the target state.
   *
   * @return self
   *   The report.
   */
  public static function noop(): self {
    return new self(MigrationOutcome::Noop);
  }

  /**
   * Whether the migration mutated and saved the workflow.
   *
   * @return bool
   *   TRUE when the outcome is Applied.
   */
  public function isApplied(): bool {
    return $this->outcome === MigrationOutcome::Applied;
  }

  /**
   * Whether the migration was refused.
   *
   * @return bool
   *   TRUE when the outcome is Refused.
   */
  public function isRefused(): bool {
    return $this->outcome === MigrationOutcome::Refused;
  }

  /**
   * Whether the migration found nothing to do.
   *
   * @return bool
   *   TRUE when the outcome is Noop.
   */
  public function isNoop(): bool {
    return $this->outcome === MigrationOutcome::Noop;
  }

  /**
   * Returns the refusal codes, in order.
   *
   * @return list<string>
   *   The stable machine codes of every refusal reason.
   */
  public function refusalCodes(): array {
    return array_map(static fn (MigrationRefusal $refusal): string => $refusal->code, $this->refusals);
  }

}
