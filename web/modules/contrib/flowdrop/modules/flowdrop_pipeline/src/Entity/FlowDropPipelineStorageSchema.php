<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Entity;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorageSchema;
use Drupal\Core\Field\FieldStorageDefinitionInterface;

/**
 * Shapes the pipeline table's indexes around the queries that actually run.
 *
 * Four composite indexes and one single-column index are added, and three
 * single-column field indexes are removed.
 *
 * `flowdrop_pipeline__changed_status` — `(changed, status(32))`. The retention
 * report and the sweep it sizes: `SELECT MIN(changed)` for the age of the
 * oldest row, and `status IN (…terminal…) AND changed < :cutoff` for what a
 * policy would delete. `changed` leads because both shapes are a range on the
 * age column: age-leading makes that one contiguous index range, with `status`
 * filtered inside the index, while status-leading turns it into a separate
 * range per status and reads every finished pipeline the site has ever run.
 *
 * `flowdrop_pipeline__completed_id` — `(completed, id)`. The orchestration
 * connector's poll page (`PollEventSubscriber::loadCompletedPage()`) asks for
 * `completed > :cursor AND status IN (…terminal…) ORDER BY completed, id`, and
 * immediately afterwards for the straddling tail group
 * `completed = :last AND status IN (…) AND id > :last_id ORDER BY id`.
 * `(completed, id)` is exactly the declared sort order of the first query and
 * an equality-plus-range of the second, so both read straight out of the index
 * with no sort. `status` is deliberately *not* in this index: putting it first
 * would break the ordering the cursor depends on (see below), and putting it
 * last would only save a row lookup the `LIMIT 50` already bounds.
 *
 * `flowdrop_pipeline__workflow_status` — `(workflow_id, status(32))`. The
 * trigger overlap policy (`OverlapPolicyHandler::loadActivePipelines()`) runs
 * `workflow_id = :id AND status IN ('pending','running','paused')` before
 * every triggered run. Here the *equality* on `workflow_id` leads, which is
 * correct: an equality prefix leaves the rest of the index usable.
 *
 * `flowdrop_pipeline__session_status` — `(session_id, status(32))`. The cron
 * stale-session recovery (`CronHooks`) asks, per stuck session,
 * `session_id = :id AND status IN ('pending','running')`.
 *
 * `flowdrop_pipeline__parent` — `(parent_pipeline_id)`. The pipeline page
 * lists the runs a pipeline started through Workflow Executor nodes,
 * `parent_pipeline_id = :id ORDER BY id LIMIT 50`, and counts them (#3592461).
 * An InnoDB secondary index carries the primary key, so this is physically
 * `(parent_pipeline_id, id)` and supplies the order. `parent_pipeline_id` is an
 * `integer` base field, not an entity reference, so core declares no index
 * for it. Filtering by the parent's session instead would ride the
 * `session_id` index, but it would miss children that do not share their
 * parent's session (an asynchronous dispatch opens its own).
 *
 * Why the age columns lead and the entity references do not: an `IN` list on
 * the leading column is several disjoint ranges, and their concatenation is
 * not sorted by the trailing column, so an `ORDER BY` on it costs a sort — and
 * a range (`< :cutoff`, `> :cursor`) on a *trailing* column can only be
 * applied inside each of those groups. A single-valued equality has neither
 * problem. Measured on the dev database: `status IN (3 values) AND changed < ?
 * ORDER BY changed` filesorts on `(status, changed)` and does not on
 * `(changed, status)`.
 *
 * `session_id` is a base field that flowdrop_session attaches through
 * hook_entity_base_field_info(), so the column only exists when that module is
 * installed and the index is declared only when the generated schema has it.
 * That is self-healing rather than a one-shot: when flowdrop_session is
 * installed later, core's `createSharedTableSchema()` recomputes the entity
 * schema and creates every index touching the new column
 * (SqlContentEntityStorageSchema::createSharedTableSchema()), so the index
 * appears with the column.
 *
 * Dropped field indexes:
 * - `job_priority_strategy` and `retry_strategy` are `list_string` base fields
 *   with a two- or three-value allowed list and a default that nearly every
 *   row carries, so each index has a cardinality of about one; no query in the
 *   codebase filters on either column, and both still cost a write per save.
 * - `workflow_id`'s single-column index is a strict prefix of
 *   `flowdrop_pipeline__workflow_status`, which answers every caller of it
 *   (`PipelineApiController`, the list builder's filter, the overlap policy)
 *   at least as well.
 *
 * `session_id`'s single-column index is deliberately *kept*:
 * `WorkflowExecutionService` asks `session_id = :id AND status NOT IN
 * (…terminal…) ORDER BY id DESC LIMIT 1`, and because an InnoDB secondary
 * index carries the primary key, `(session_id)` is physically `(session_id,
 * id)` and supplies that order. `(session_id, status)` cannot.
 *
 * `status` is `varchar(255)` holding `PipelineStatus` values of at most 16
 * characters, so a declared 32-character prefix covers the whole value. It
 * does not make the key smaller than the 191-character prefix MySQL would
 * apply on its own — InnoDB stores a varchar key at its actual length — it
 * only makes the prefix explicit; see prefixed(). `workflow_id`,
 * `session_id`, `changed`, `completed` and `id` are an ASCII entity-reference
 * target, an integer entity-reference target and three integers, and take no
 * prefix.
 *
 * @internal
 */
final class FlowDropPipelineStorageSchema extends SqlContentEntityStorageSchema {

  /**
   * Index name for the retention report and sweep.
   */
  private const string CHANGED_STATUS_INDEX = 'flowdrop_pipeline__changed_status';

  /**
   * Index name for the connector's completed-pipeline poll page.
   */
  private const string COMPLETED_ID_INDEX = 'flowdrop_pipeline__completed_id';

  /**
   * Index name for the trigger overlap policy lookup.
   */
  private const string WORKFLOW_STATUS_INDEX = 'flowdrop_pipeline__workflow_status';

  /**
   * Index name for the per-session active-pipeline lookup.
   */
  private const string SESSION_STATUS_INDEX = 'flowdrop_pipeline__session_status';

  /**
   * Index name for the sub-pipeline lookup on the pipeline page.
   */
  private const string PARENT_INDEX = 'flowdrop_pipeline__parent';

  /**
   * Prefix length applied to the `status` column on MySQL.
   */
  private const int STATUS_PREFIX = 32;

  /**
   * Base fields whose single-column auto-index is suppressed.
   *
   * Public because flowdrop_pipeline_update_10005() re-saves exactly these
   * field storage definitions to drop the indexes on an existing site.
   */
  public const array UNINDEXED_FIELDS = [
    'job_priority_strategy',
    'retry_strategy',
    'workflow_id',
  ];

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

    if ($base_table === NULL || !isset($schema[$base_table])) {
      return $schema;
    }

    $table = $schema[$base_table];
    $indexes = is_array($table['indexes'] ?? NULL) ? $table['indexes'] : [];
    $status = $this->prefixed('status', self::STATUS_PREFIX);

    $indexes += [
      self::CHANGED_STATUS_INDEX => ['changed', $status],
      self::COMPLETED_ID_INDEX => ['completed', 'id'],
      self::WORKFLOW_STATUS_INDEX => ['workflow_id', $status],
      self::PARENT_INDEX => ['parent_pipeline_id'],
    ];

    // session_id belongs to flowdrop_session, which may not be installed.
    $fields = is_array($table['fields'] ?? NULL) ? $table['fields'] : [];
    if (isset($fields['session_id'])) {
      $indexes += [
        self::SESSION_STATUS_INDEX => ['session_id', $status],
      ];
    }

    $table['indexes'] = $indexes;
    $schema[$base_table] = $table;

    return $schema;
  }

  /**
   * {@inheritdoc}
   *
   * Also declares `status` NOT NULL. The column was created that way, but for
   * the wrong reason: `entity_keys` used to carry a bogus `published =>
   * status`, and core stamps NOT NULL onto every column named by an entity key
   * (SqlContentEntityStorageSchema::getSharedTableFieldSchema()). The key is
   * gone (#3592456) because `status` is the lifecycle field and was never a
   * published flag — but the constraint it produced is the right one: the
   * field is required and every pipeline has a status. Declaring it here keeps
   * the constraint true of the schema the handler computes, so dropping the
   * key needs no column change on a table that can hold millions of rows.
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
