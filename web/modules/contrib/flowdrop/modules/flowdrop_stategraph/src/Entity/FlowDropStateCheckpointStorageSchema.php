<?php

declare(strict_types=1);

namespace Drupal\flowdrop_stategraph\Entity;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorageSchema;

/**
 * Adds the checkpoint lookup indexes to the state checkpoint table.
 *
 * The table ships with no index on either column the checkpointer queries, so
 * every checkpoint read was a full scan of a table that grows by one row per
 * graph step.
 *
 * `state_checkpoint__checkpoint_id` — `(checkpoint_id(64))`. Every
 * `EntityCheckpointer` entry point resolves the DTO's own id through
 * `loadByProperties(['checkpoint_id' => …])` — `get()`, `put()` (both for the
 * update case and for the parent lookup) and `delete()`. It is a near-unique
 * lookup returning at most one row, and it runs on every graph resume and
 * every checkpoint write.
 *
 * It is a plain index, not a unique key, even though the value is unique by
 * construction. On MySQL the column is indexed on a character prefix, and a
 * *unique* key over a prefix constrains the prefix rather than the value — a
 * constraint the other drivers, which index the column in full, would not
 * impose. A uniqueness rule that means something different per driver is worse
 * than none, so uniqueness stays where it is enforceable and testable: in PHP,
 * on the field's `UniqueField` constraint.
 *
 * `state_checkpoint__thread_created` — `(thread_id(64), created, id)`.
 * `EntityCheckpointer::list()`, and `getLatest()` through it, asks
 * `thread_id = :id ORDER BY created DESC, id DESC LIMIT :n`. The equality on
 * `thread_id` leads, which leaves `created` and the declared `id` tiebreaker
 * usable, so the whole ordering is read from the index with no sort.
 *
 * `checkpoint_id` and `thread_id` are `varchar(255)` columns that in practice
 * hold a generated id or a 36-character UUID, so a declared 64-character
 * prefix indexes the whole value. It does not make the keys smaller than the
 * 191-character prefix MySQL would apply on its own — InnoDB stores a varchar
 * key at its actual length — it only makes the prefix explicit; see
 * prefixed(). `created` and `id` are integers and take no prefix.
 *
 * @internal
 */
final class FlowDropStateCheckpointStorageSchema extends SqlContentEntityStorageSchema {

  /**
   * Index name for the checkpoint id lookup.
   */
  private const string CHECKPOINT_ID_INDEX = 'state_checkpoint__checkpoint_id';

  /**
   * Index name for the newest-first per-thread checkpoint listing.
   */
  private const string THREAD_CREATED_INDEX = 'state_checkpoint__thread_created';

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
        self::CHECKPOINT_ID_INDEX => [
          $this->prefixed('checkpoint_id', self::ID_PREFIX),
        ],
        self::THREAD_CREATED_INDEX => [
          $this->prefixed('thread_id', self::ID_PREFIX),
          'created',
          'id',
        ],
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
