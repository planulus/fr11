<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Retention;

/**
 * Declares what FlowDrop stores per run and how long it could be kept.
 *
 * The declaration is descriptive only: it names the age field, the status
 * vocabulary and the payload columns of every runtime entity type FlowDrop
 * writes. Nothing in this release acts on it — no row is deleted, nulled or
 * rewritten. It exists so the retention report can be an honest dry run, and
 * so a later release has one place to read the rules from instead of
 * re-deriving them per sweeper.
 *
 * @phpstan-type RetentionDeclaration array{
 *   entity_type: string,
 *   label: \Drupal\Core\StringTranslation\TranslatableMarkup,
 *   kind: 'policy'|'existing_cleanup'|'ttl',
 *   age_field: string,
 *   expiry_field: string|null,
 *   status_field: string|null,
 *   status_enum: string|null,
 *   terminal_statuses: array<int, string>,
 *   non_terminal_statuses: array<int, string>,
 *   failure_statuses: array<int, string>,
 *   payload_fields: array<int, string>,
 *   config_key: string|null,
 * }
 *
 * @internal This class is not part of the public API and may change without notice.
 */
interface RetentionInfoInterface {

  /**
   * A type FlowDrop would sweep under its own retention policy.
   */
  public const KIND_POLICY = 'policy';

  /**
   * A type another module's cron already sweeps; reported, never governed.
   */
  public const KIND_EXISTING_CLEANUP = 'existing_cleanup';

  /**
   * A type whose lifetime is an expiry stamp, not a policy.
   */
  public const KIND_TTL = 'ttl';

  /**
   * The retention declarations, keyed by entity type id.
   *
   * Filtered to entity types that are actually installed, then passed
   * through hook_flowdrop_retention_info_alter().
   *
   * The two status lists are resolved from `status_enum` *after* the alter
   * runs, and only for entries that do not already carry them: a hook can
   * therefore either repoint `status_enum` at a different vocabulary or set
   * `terminal_statuses` / `non_terminal_statuses` outright, and both take
   * effect.
   *
   * Every declaration this module ships matches RetentionDeclaration, and a
   * hook implementation is expected to keep that shape — but a hook can
   * write anything into the array, so the return type stays open and every
   * consumer narrows what it reads. RetentionDeclaration is the contract to
   * write against, not a guarantee about what comes back.
   *
   * @return array<string, array<string, mixed>>
   *   The declarations. Each value is expected to match
   *   RetentionDeclaration.
   */
  public function getDeclarations(): array;

}
