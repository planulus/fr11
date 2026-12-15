<?php

declare(strict_types=1);

namespace Drupal\flowdrop_interrupt\Entity;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorageSchema;
use Drupal\Core\Field\FieldStorageDefinitionInterface;

/**
 * Shapes the interrupt table's indexes around the queries that actually run.
 *
 * `flowdrop_interrupt__inward_signal` —
 * `(target_pipeline_id(64), direction, status)`.
 * `InterruptManager::findPendingInwardSignal()` filters on those three columns
 * and runs on **every** pipeline cancel, pause and resume request, plus once
 * per 100 ms per running pipeline from the orchestrator's poll subscriber.
 * Only `direction` carries an index by default, and it is the least useful of
 * the three — a two-value column. Without this index MySQL scans every
 * `direction = 'inward'` row, resolved and cancelled history included, and
 * filters the rest in the query. That set grows without bound as signals
 * accumulate, while the answer is at most one row. `target_pipeline_id` leads
 * because it is by far the most selective.
 *
 * `flowdrop_interrupt__pipeline_status_created` —
 * `(pipeline_id(64), status, created)`. `pipeline_id` carries no index of its
 * own at all, yet it is the column the orchestrator asks about most:
 * `getPendingInterruptsForPipeline()` and `hasPendingInterruptsForPipeline()`
 * run `pipeline_id = :id AND status = 'pending' ORDER BY created`, and
 * `getResolvedInterruptForNode()` runs the resolved counterpart on every node
 * resume.
 *
 * `flowdrop_interrupt__session_status` — `(session_id, status, created)`.
 * `getPendingInterruptsForSession()` asks
 * `session_id = :id AND status = 'pending' ORDER BY created`, and
 * `hasPendingInterruptsForSession()` counts the same set.
 *
 * `flowdrop_interrupt__uid_status` — `(uid, status, created)`. The inbox badge
 * counts `uid = :uid AND status = 'pending'` on every admin page render, and
 * `getPendingInterruptsForUser()` lists the same set ordered by `created`.
 *
 * `flowdrop_interrupt__status_scheduled_type` —
 * `(status, scheduled_at, type)`. `ScheduledInterruptSweeper` runs on every
 * cron tick: `status = 'pending' AND type IN (…) AND scheduled_at > 0 AND
 * scheduled_at <= :now ORDER BY scheduled_at`. `status` leads because it is a
 * single-valued equality, which leaves the rest of the index usable — but
 * `scheduled_at` must come *before* `type`, not after it. An `IN` list in the
 * middle of a key splits the scan into one range per listed value, and the
 * concatenation of those ranges is not sorted by anything that follows.
 * Measured on the dev database against that exact query:
 * `(status, type, scheduled_at)` gives `Using where; Using index; Using
 * filesort`, `(status, scheduled_at, type)` gives `Using where; Using index`
 * with no sort, and with both present the optimizer picks the latter.
 *
 * `flowdrop_interrupt__changed_status` — `(changed, status)`.
 * `cleanupOldInterrupts()` asks `status <> 'pending' AND changed < :cutoff
 * ORDER BY changed`, and the retention report asks `SELECT MIN(changed)` plus
 * the same eligibility count. `changed` leads: `<>` is two open-ended ranges
 * on `status`, so a status-leading index would apply the age comparison
 * separately inside each and could not supply the `ORDER BY` at all, while
 * age-leading reads one contiguous range in order with `status` filtered
 * inside the index.
 *
 * Dropped: the single-column field indexes on `session_id` and `uid`, each a
 * strict prefix of the composite above it, so every caller of either is served
 * by the composite that leads on the same column. Almost all of them also
 * constrain `status`; the exception is
 * `InterruptInboxForm::idsForSession()`, which selects on `session_id` alone
 * with no `ORDER BY` — a leading-column ref lookup either way. The inbox's own
 * listing is ordered `created DESC` by default on top of `uid =` and
 * `status =`, which `(uid, status, created)` supplies exactly; only the
 * non-default tablesort columns are left unordered, as they were before.
 *
 * `flowdrop_interrupt.status` and `.type` are already `varchar(32)`, short
 * enough that MySQL leaves them alone, so neither needs a prefix;
 * `session_id`, `uid`, `created`, `changed` and `scheduled_at` are integers.
 * `target_pipeline_id` and `pipeline_id` are `varchar(255)` holding either a
 * numeric entity id or a 36-character UUID, so a declared 64-character prefix
 * is always the whole value in practice. It does not make the key smaller
 * than the 191-character prefix MySQL would apply on its own — InnoDB stores
 * a varchar key at its actual length — it only makes the prefix explicit; see
 * prefixed().
 *
 * @internal
 */
class FlowDropInterruptStorageSchema extends SqlContentEntityStorageSchema {

  /**
   * Index name for the inward-signal lookup.
   *
   * Public because the historical flowdrop_interrupt_update_10005() names it
   * when it adds the index with the raw Schema API; the newer index names are
   * private, as nothing outside this class needs them.
   */
  public const string INWARD_SIGNAL_INDEX = 'flowdrop_interrupt__inward_signal';

  /**
   * Index name for the per-pipeline pending / resolved interrupt lookups.
   */
  private const string PIPELINE_STATUS_CREATED_INDEX = 'flowdrop_interrupt__pipeline_status_created';

  /**
   * Index name for the per-session pending interrupt lookups.
   */
  private const string SESSION_STATUS_INDEX = 'flowdrop_interrupt__session_status';

  /**
   * Index name for the per-user inbox badge count and listing.
   */
  private const string UID_STATUS_INDEX = 'flowdrop_interrupt__uid_status';

  /**
   * Index name for the scheduled-interrupt cron sweeper.
   */
  private const string STATUS_SCHEDULED_TYPE_INDEX = 'flowdrop_interrupt__status_scheduled_type';

  /**
   * Index name for the old-interrupt cleanup and the retention report.
   */
  private const string CHANGED_STATUS_INDEX = 'flowdrop_interrupt__changed_status';

  /**
   * Prefix length applied to the pipeline id columns on MySQL.
   *
   * Public under its historical name because
   * flowdrop_interrupt_update_10005() passes it to the raw Schema API.
   */
  public const int TARGET_PIPELINE_ID_PREFIX = 64;

  /**
   * Base fields whose single-column auto-index is suppressed.
   *
   * Public because flowdrop_interrupt_update_10008() re-saves exactly these
   * field storage definitions to drop the indexes on an existing site.
   */
  public const array UNINDEXED_FIELDS = ['session_id', 'uid'];

  /**
   * {@inheritdoc}
   *
   * @return array<string, array<string, mixed>>
   *   The entity schema, keyed by table name.
   */
  protected function getEntitySchema(ContentEntityTypeInterface $entity_type, $reset = FALSE): array {
    /** @var array<string, array<string, mixed>> $schema */
    $schema = parent::getEntitySchema($entity_type, $reset);
    $base_table = $entity_type->getBaseTable();

    if ($base_table !== NULL && isset($schema[$base_table])) {
      $table = $schema[$base_table];
      $indexes = is_array($table['indexes'] ?? NULL) ? $table['indexes'] : [];
      $table['indexes'] = $indexes + [
        self::INWARD_SIGNAL_INDEX => [
          $this->prefixed('target_pipeline_id', self::TARGET_PIPELINE_ID_PREFIX),
          'direction',
          'status',
        ],
        self::PIPELINE_STATUS_CREATED_INDEX => [
          $this->prefixed('pipeline_id', self::TARGET_PIPELINE_ID_PREFIX),
          'status',
          'created',
        ],
        self::SESSION_STATUS_INDEX => ['session_id', 'status', 'created'],
        self::UID_STATUS_INDEX => ['uid', 'status', 'created'],
        self::STATUS_SCHEDULED_TYPE_INDEX => ['status', 'scheduled_at', 'type'],
        self::CHANGED_STATUS_INDEX => ['changed', 'status'],
      ];
      $schema[$base_table] = $table;
    }

    return $schema;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The Schema API definition for the field's columns in this table.
   */
  protected function getSharedTableFieldSchema(FieldStorageDefinitionInterface $storage_definition, $table_name, array $column_mapping): array {
    /** @var array<string, mixed> $schema */
    $schema = parent::getSharedTableFieldSchema($storage_definition, $table_name, $column_mapping);

    if (in_array($storage_definition->getName(), self::UNINDEXED_FIELDS, TRUE)) {
      unset($schema['indexes']);
    }

    return $schema;
  }

  /**
   * Renders a column specifier, applying a key prefix only where it works.
   *
   * A `[column, length]` specifier is a MySQL key prefix, measured in
   * characters, and only MySQL treats it as one. SQLite ignores the length
   * outright, and PostgreSQL renders it as a `substr(column, 1, length)`
   * *functional* index (pgsql Schema::_createKeySql()), which no entity query
   * can ever use — the index would be built, maintained on every write, and
   * never read.
   *
   * On MySQL the prefix is not what keeps the key legal either. The driver
   * already shortens any utf8mb4 string column declared longer than 191
   * characters to 191 on its own (mysql Schema::getNormalizedIndexes()), so an
   * unprefixed `varchar(255)` never reaches InnoDB's limit. Nor does a shorter
   * declared prefix make the index smaller: InnoDB stores a varchar key at the
   * value's actual length, so a 9-character `completed` occupies the same
   * bytes under a 32-character prefix as under the automatic 191. What the
   * explicit prefix does is make the choice visible in the schema and pin it
   * to a length the column's values are known to fit, so a later driver
   * change cannot silently widen or drop it; that is all it buys. Both are
   * prefix indexes, so neither can serve a covering read (`Using index`) on
   * the prefixed column — MySQL always re-checks the row. The one change that
   * would buy a covering index is shortening the *column* to fit its values
   * (`varchar(32)`, as `flowdrop_interrupt.status` already is), which is an
   * ALTER on a large table and a separate change. Every other driver indexes
   * the full column.
   *
   * This helper is duplicated verbatim in each storage schema class rather
   * than shared through a trait, so that every class reads completely in
   * isolation; keep the copies byte-identical.
   *
   * @param string $column
   *   The column name.
   * @param int $length
   *   The prefix length, in characters, to use on MySQL.
   *
   * @return string|array{string, int}
   *   A Schema API index column specifier.
   */
  private function prefixed(string $column, int $length): string|array {
    return in_array($this->database->driver(), ['mysql', 'mysqli'], TRUE)
      ? [$column, $length]
      : $column;
  }

}
