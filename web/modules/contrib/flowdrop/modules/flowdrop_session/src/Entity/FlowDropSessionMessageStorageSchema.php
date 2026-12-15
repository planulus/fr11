<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Entity;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorageSchema;
use Drupal\Core\Field\FieldStorageDefinitionInterface;

/**
 * Adds the transcript lookup indexes to the session message table.
 *
 * This is the hottest table the module owns: it grows by several rows per
 * turn and is read on every poll of an open conversation. Core indexes
 * `session_id`, `role` and `status` as three independent single-column keys,
 * none of which can order or range-scan, so every transcript read sorted or
 * filtered in the query layer.
 *
 * `flowdrop_session_message__session_sequence` — `(session_id,
 * sequence_number)`. The transcript page itself
 * (`RoomReader::read()`, the `/messages` poll): `session_id = :id` with an
 * optional `sequence_number > :after` or `< :before`, ordered by
 * `sequence_number` (then `id`, which InnoDB appends to every secondary
 * key). Also `RoomReader::count()`, which the poll's `hasOlder` flag asks
 * the same range question with.
 *
 * `flowdrop_session_message__session_execution` — `(session_id,
 * execution_id(64))`. The carrier-message lookups
 * (`ToolArtifactParking::carrier()` and the turn's reply lookup, a
 * `RoomReader::read()` narrowed by `execution()`) resolve which messages a
 * given run wrote back.
 *
 * `flowdrop_session_message__session_role_timestamp` — `(session_id,
 * role(16), timestamp)`. `SessionInterruptResolvedSubscriber` walks a
 * session's system messages newest-first on every resolved interrupt:
 * `session_id = :id AND role = 'system' ORDER BY timestamp DESC`.
 *
 * All three lead on the *equality* `session_id`, which is correct: an equality
 * prefix leaves the rest of the index usable for the range and the sort.
 *
 * The next two are the same predicate read from opposite ends, and both are
 * kept because neither order serves the other:
 *
 * `flowdrop_session_message__timestamp_status` — `(timestamp, status(32))`.
 * The retention report and the sweep it sizes: `SELECT MIN(timestamp)`, and
 * `status IN (…terminal…) AND timestamp < :cutoff`. An `IN` list on a leading
 * column is several disjoint ranges, so the age comparison can only be applied
 * inside each group and the concatenation is not sorted by the trailing
 * column; age-leading makes it one contiguous range instead.
 *
 * `flowdrop_session_message__status_timestamp` — `(status(32), timestamp)`.
 * The cron stale-message sweep (`CronHooks::findStaleMessages()`) asks
 * `status = 'processing' AND timestamp < :now_minus_300`. That cutoff is five
 * minutes ago, so it matches all but the newest sliver of the table: read
 * age-first it is a near-full scan, read status-first it is a few rows. A
 * *single-valued* status is an equality prefix and has none of the `IN`-list
 * problem, so this is the one shape where status leads.
 *
 * Dropped: the single-column field index on `session_id`, a strict prefix of
 * the three `session_id`-leading composites above. Its only caller that filters
 * on `session_id` alone is `RoomRepository::delete()`, which has no
 * `ORDER BY`; every composite answers it at least as well. One caller does
 * change shape: `SessionApiNormalizer::executionsFor()` asks
 * `session_id = :id AND role = :r ORDER BY id`, which used to read the
 * `(session_id)` index in primary-key order and now sorts instead — but it
 * sorts a set already narrowed by `role` through
 * `(session_id, role, timestamp)`, so the work is smaller, not larger.
 *
 * Prefixes: `status` and `role` are `varchar(255)` columns holding
 * `MessageStatus` / `MessageRole` values of at most 16 characters, and
 * `execution_id` is a `varchar(255)` holding a pipeline id or a 36-character
 * UUID. Declared prefixes of 32, 16 and 64 *characters* respectively are the
 * whole value in practice. They do not make the keys smaller than the
 * 191-character prefix MySQL would apply on its own — InnoDB stores a varchar
 * key at its actual length — they only make the prefix explicit; see
 * prefixed(). `session_id` (an integer
 * entity-reference target), `sequence_number` and `timestamp` take no
 * prefix.
 *
 * @internal
 */
final class FlowDropSessionMessageStorageSchema extends SqlContentEntityStorageSchema {

  /**
   * Index name for the transcript page and hasMessagesBefore().
   */
  private const string SESSION_SEQUENCE_INDEX = 'flowdrop_session_message__session_sequence';

  /**
   * Index name for the per-execution carrier message lookups.
   */
  private const string SESSION_EXECUTION_INDEX = 'flowdrop_session_message__session_execution';

  /**
   * Index name for the newest-first per-role transcript walk.
   */
  private const string SESSION_ROLE_TIMESTAMP_INDEX = 'flowdrop_session_message__session_role_timestamp';

  /**
   * Index name for the retention report and sweep.
   */
  private const string TIMESTAMP_STATUS_INDEX = 'flowdrop_session_message__timestamp_status';

  /**
   * Index name for the cron stale-message sweep.
   */
  private const string STATUS_TIMESTAMP_INDEX = 'flowdrop_session_message__status_timestamp';

  /**
   * Prefix length applied to the `status` column on MySQL.
   */
  private const int STATUS_PREFIX = 32;

  /**
   * Prefix length applied to the `role` column on MySQL.
   */
  private const int ROLE_PREFIX = 16;

  /**
   * Prefix length applied to the `execution_id` column on MySQL.
   */
  private const int EXECUTION_ID_PREFIX = 64;

  /**
   * Base fields whose single-column auto-index is suppressed.
   *
   * Public because flowdrop_session_update_10005() re-saves exactly these
   * field storage definitions to drop the indexes on an existing site.
   */
  public const array UNINDEXED_FIELDS = ['session_id'];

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
      $status = $this->prefixed('status', self::STATUS_PREFIX);
      $table['indexes'] = $indexes + [
        self::SESSION_SEQUENCE_INDEX => ['session_id', 'sequence_number'],
        self::SESSION_EXECUTION_INDEX => [
          'session_id',
          $this->prefixed('execution_id', self::EXECUTION_ID_PREFIX),
        ],
        self::SESSION_ROLE_TIMESTAMP_INDEX => [
          'session_id',
          $this->prefixed('role', self::ROLE_PREFIX),
          'timestamp',
        ],
        self::TIMESTAMP_STATUS_INDEX => ['timestamp', $status],
        self::STATUS_TIMESTAMP_INDEX => [$status, 'timestamp'],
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
