<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Entity;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorageSchema;
use Drupal\Core\Field\FieldStorageDefinitionInterface;

/**
 * Shapes the session table's indexes around the queries that actually run.
 *
 * `flowdrop_session__changed_status` — `(changed, status(32))`. The retention
 * report and the sweep it sizes: `SELECT MIN(changed)` for the age of the
 * oldest session, and `status IN (…terminal…) AND changed < :cutoff` for what
 * a policy would delete. `changed` leads because both shapes are a range on
 * the age column, and only an age-leading index makes that one contiguous
 * index range with `status` filtered inside it; leading on `status` turns the
 * age comparison into a separate range per status and reads every idle session
 * the site has ever opened. Measured on the dev database:
 * `status IN (2 values) AND changed < ? ORDER BY changed` filesorts on
 * `(status, changed)` and does not on `(changed, status)`.
 *
 * Dropped: the auto-generated field index on `execution_mode`. It is a
 * `list_string` base field with a short allowed list and a default that all
 * but a handful of rows carry, so its cardinality is effectively one; nothing
 * in the codebase filters sessions by it, and it still costs a write on every
 * session save.
 *
 * The single-column index on `workflow_id` is deliberately kept:
 * `RoomRepository::find()` asks
 * `workflow_id = :id ORDER BY created DESC`, and no composite declared here
 * leads on `workflow_id`.
 *
 * `status` is `varchar(255)` holding `SessionStatus` values of at most 16
 * characters, so a declared 32-character prefix covers the whole value. It
 * does not make the key smaller than the 191-character prefix MySQL would
 * apply on its own — InnoDB stores a varchar key at its actual length — it
 * only makes the prefix explicit; see prefixed(). `changed` is an integer
 * timestamp and takes no prefix.
 *
 * @internal
 */
final class FlowDropSessionStorageSchema extends SqlContentEntityStorageSchema {

  /**
   * Index name for the retention report and sweep.
   */
  private const string CHANGED_STATUS_INDEX = 'flowdrop_session__changed_status';

  /**
   * Prefix length applied to the `status` column on MySQL.
   */
  private const int STATUS_PREFIX = 32;

  /**
   * Base fields whose single-column auto-index is suppressed.
   *
   * Public because flowdrop_session_update_10005() re-saves exactly these
   * field storage definitions to drop the indexes on an existing site.
   */
  public const array UNINDEXED_FIELDS = ['execution_mode'];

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
        self::CHANGED_STATUS_INDEX => [
          'changed',
          $this->prefixed('status', self::STATUS_PREFIX),
        ],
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
