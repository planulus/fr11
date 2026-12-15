<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Entity;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorageSchema;

/**
 * Adds the snapshot lookup indexes to the workflow snapshot table.
 *
 * The table carries no index on any of the three columns the runtime queries,
 * so every snapshot read and the cron cleanup alike scanned it in full, while
 * it grows by a row per suspended execution.
 *
 * `flowdrop_workflow_snapshot__execution` — `(execution_id(64))`. The
 * per-execution load, save and existence checks
 * (`EntitySnapshotStorage::exists()` and the delete-by-execution path) address
 * a snapshot by the execution it belongs to. It resolves at most one row and
 * runs on every suspend and every resume.
 *
 * `flowdrop_workflow_snapshot__thread_created` — `(thread_id(64), created)`.
 * `EntitySnapshotStorage::loadLatestByThread()` — the resume path — and
 * `listByThread()` both ask `thread_id = :id ORDER BY created DESC`, the
 * former with `LIMIT 1`. The equality on `thread_id` leads, so the trailing
 * `created` supplies the order and the single row is read off the end of the
 * range.
 *
 * `flowdrop_workflow_snapshot__created_status` — `(created, snapshot_status)`.
 * The cron cleanup sweep (`RuntimeHooks` and
 * `EntitySnapshotStorage::cleanup()`) asks `created < :cutoff`, optionally
 * narrowed by `snapshot_status IN (…)` — and the status list comes from
 * configuration, so it is legitimately empty on a site that sweeps by age
 * alone. `created` leads for both reasons: it is the only predicate that is
 * always present, so the age-only shape is served at all; and where the status
 * list *is* configured, an `IN` list is several disjoint ranges, so a
 * status-leading index would apply the age comparison separately inside each
 * one instead of reading a single contiguous range.
 *
 * `execution_id` and `thread_id` are `varchar(255)` columns holding a
 * generated id or a 36-character UUID, so a declared 64-character prefix is
 * the whole value in practice. It does not make the keys smaller than the
 * 191-character prefix MySQL would apply on its own — InnoDB stores a varchar
 * key at its actual length — it only makes the prefix explicit; see
 * prefixed(). `snapshot_status` is already `varchar(32)`, short enough that
 * MySQL leaves it alone, so it needs no prefix; `created` is an integer
 * timestamp.
 *
 * @internal
 */
final class FlowDropWorkflowSnapshotStorageSchema extends SqlContentEntityStorageSchema {

  /**
   * Index name for the per-execution snapshot lookup.
   */
  private const string EXECUTION_INDEX = 'flowdrop_workflow_snapshot__execution';

  /**
   * Index name for the newest-first per-thread snapshot lookup.
   */
  private const string THREAD_CREATED_INDEX = 'flowdrop_workflow_snapshot__thread_created';

  /**
   * Index name for the cron cleanup sweep.
   */
  private const string CREATED_STATUS_INDEX = 'flowdrop_workflow_snapshot__created_status';

  /**
   * Prefix length applied to the id columns on MySQL.
   */
  private const int ID_PREFIX = 64;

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
        self::EXECUTION_INDEX => [
          $this->prefixed('execution_id', self::ID_PREFIX),
        ],
        self::THREAD_CREATED_INDEX => [
          $this->prefixed('thread_id', self::ID_PREFIX),
          'created',
        ],
        self::CREATED_STATUS_INDEX => ['created', 'snapshot_status'],
      ];
      $schema[$base_table] = $table;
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
