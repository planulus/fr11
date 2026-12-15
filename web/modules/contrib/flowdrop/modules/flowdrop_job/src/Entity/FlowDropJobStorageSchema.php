<?php

declare(strict_types=1);

namespace Drupal\flowdrop_job\Entity;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorageSchema;
use Drupal\Core\Field\FieldStorageDefinitionInterface;

/**
 * Adds the retention index to the job table.
 *
 * `flowdrop_job__changed_status` — `(changed, status(32))`.
 *
 * Serves the retention surfaces, which are the only queries that walk the
 * whole table. The report asks, per entity type, for the age of the oldest row
 * (`SELECT MIN(changed)`) and for how many rows a candidate policy would
 * delete (`status IN (…terminal…) AND changed < :cutoff`); the sweep this
 * report sizes runs the same predicate to select what it deletes.
 *
 * `changed` leads, not `status`. Both shapes are a range on the age column,
 * and only an age-leading index turns that into one contiguous index range —
 * `MIN(changed)` becomes a single seek to the first entry, and the eligibility
 * count reads exactly the rows below the cutoff and filters `status` inside
 * the index. Leading on `status` instead makes the age comparison a separate
 * range inside each status group, so the count reads every terminal job ever
 * run.
 *
 * The trailing `status` does *not* make the `ORDER BY changed` of the sweep
 * free — it already was, because `changed` leads. What a status-leading index
 * cannot do is supply that order at all once the predicate lists more than one
 * status: an `IN` list is several disjoint ranges, and their concatenation is
 * not sorted by the trailing column, so the database sorts. Measured on the
 * dev database: `status IN (3 values) AND changed < ? ORDER BY changed`
 * filesorts on `(status, changed)` and does not on `(changed, status)`.
 *
 * `status` is `varchar(255)` but holds `JobStatus` values, none longer than
 * 16 characters, so a declared 32-character prefix is the whole value in
 * practice. It does not make the key smaller than the 191-character prefix
 * MySQL would apply on its own — InnoDB stores a varchar key at its actual
 * length — it only makes the prefix explicit; see prefixed(). `changed` is an
 * integer timestamp and takes no prefix.
 *
 * @internal
 */
final class FlowDropJobStorageSchema extends SqlContentEntityStorageSchema {

  /**
   * Index name for the retention report and sweep.
   */
  private const string CHANGED_STATUS_INDEX = 'flowdrop_job__changed_status';

  /**
   * Prefix length applied to the `status` column on MySQL.
   */
  private const int STATUS_PREFIX = 32;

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
   * Declares `status` NOT NULL. The column was created that way, but for the
   * wrong reason: `entity_keys` used to carry a bogus `published => status`,
   * and core stamps NOT NULL onto every column named by an entity key
   * (SqlContentEntityStorageSchema::getSharedTableFieldSchema()). The key is
   * gone (#3592456) because `status` is the lifecycle field and was never a
   * published flag — but the constraint it produced is the right one: the
   * field is required and every job has a status. Declaring it here keeps the
   * constraint true of the schema the handler computes, so dropping the key
   * needs no column change on the largest table this module owns.
   *
   * `pipeline_id` — the reference flowdrop_pipeline attaches through
   * hook_entity_base_field_info(), which every by-pipeline read of the job
   * history filters on (#3592398) — deliberately gets **no** branch here.
   * Core already indexes it: the parent call below adds
   * `flowdrop_job_field__pipeline_id__target_id` for every entity_reference
   * base field, as `uid`, `bundle` and `node_type_id` on this same table
   * show. A branch adding one under Drupal's other derived name would be a
   * second BTREE over the identical column, maintained on every write to the
   * largest table this module owns, answering no query the first cannot.
   * Nor does the StateGraph restore's `pipeline_id = :id ORDER BY id DESC`
   * page want anything composite: an InnoDB secondary index carries the
   * primary key, so the single-column index is physically
   * `(pipeline_id, id)` and supplies the ordering as well as the seek.
   * That is InnoDB; a PostgreSQL secondary index carries a heap pointer, not
   * the primary key, so there the `ORDER BY id DESC` is a sort over the
   * matched rows. The matched set is one pipeline's jobs, bounded by the
   * page's `id < :last` cursor, so that sort is small, and a composite index
   * for one driver's benefit would still be a second BTREE on every write.
   *
   * @return array<string, mixed>
   *   The Schema API definition for the field's columns in this table.
   */
  protected function getSharedTableFieldSchema(FieldStorageDefinitionInterface $storage_definition, $table_name, array $column_mapping): array {
    /** @var array<string, mixed> $schema */
    $schema = parent::getSharedTableFieldSchema($storage_definition, $table_name, $column_mapping);

    if ($storage_definition->getName() === 'status') {
      $column = $column_mapping['value'] ?? NULL;
      $fields = is_array($schema['fields'] ?? NULL) ? $schema['fields'] : [];
      if (is_string($column) && is_array($fields[$column] ?? NULL)) {
        $fields[$column]['not null'] = TRUE;
        $schema['fields'] = $fields;
      }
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
