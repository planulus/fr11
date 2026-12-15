<?php

declare(strict_types=1);

namespace Drupal\flowdrop_memory;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorageSchema;

/**
 * Defines the storage schema for FlowDrop memory records.
 *
 * `memory_scope_lookup` — `(scope(191), scope_id(191), memory_key(191))`.
 * Serves both shapes the memory backend asks for: the exact key lookup
 * `scope = :s AND scope_id = :id AND memory_key = :k`, and listing every key
 * in a scope, `scope = :s AND scope_id = :id`. The second is an equality
 * prefix of the first, so one index answers both.
 *
 * `memory_expiry_index` — `(expires)`. The TTL expiry sweep
 * (`flowdrop_memory` `CronHooks::cron()`), `expires < :now AND expires IS NOT
 * NULL`.
 *
 * There used to be a third declaration, `memory_scope_index` on
 * `(scope, scope_id)`. It was a strict leading prefix of `memory_scope_lookup`
 * and could never be preferred for anything that index does not already
 * answer, while costing a write per memory record save. Because the class
 * never took effect on an upgraded site — the handler is resolved from the
 * last-installed entity type definition, and `SqlContentEntityStorage`
 * assigns that in its constructor
 * (`$this->entityType = $this->entityTypeManager->getActiveDefinition(…)`) —
 * no upgraded site ever had it; removing it only means fresh installs get one
 * index fewer.
 *
 * `memory_key` uses a 191-character prefix on MySQL because it is defined as
 * `varchar(512)`, which exceeds the safe single-column index limit for utf8mb4
 * under COMPACT row format; `scope` and `scope_id` are `varchar(255)` and the
 * MySQL driver would apply the same 191 prefix itself, so it is declared
 * rather than left implicit. The declaration changes nothing about the key's
 * size — InnoDB stores a varchar key at its actual length — it pins the
 * prefix in the schema; see prefixed(). On PostgreSQL a `[column, length]`
 * specifier becomes a `substr()` functional index that no entity query can
 * use, and SQLite ignores the length, so every non-MySQL driver indexes the
 * full column.
 *
 * @internal
 */
class MemoryRecordStorageSchema extends SqlContentEntityStorageSchema {

  /**
   * Index name for the exact-key and per-scope listing lookups.
   */
  private const string SCOPE_LOOKUP_INDEX = 'memory_scope_lookup';

  /**
   * Index name for the TTL expiry sweep.
   */
  private const string EXPIRY_INDEX = 'memory_expiry_index';

  /**
   * Prefix length applied to the scope and key columns on MySQL.
   */
  private const int KEY_PREFIX = 191;

  /**
   * {@inheritdoc}
   *
   * @return array<string, array<string, mixed>>
   *   A Schema API array describing the entity schema, excluding dedicated
   *   field tables.
   */
  protected function getEntitySchema(ContentEntityTypeInterface $entity_type, $reset = FALSE): array {
    /** @var array<string, array<string, mixed>> $schema */
    $schema = parent::getEntitySchema($entity_type, $reset);
    $base_table = $entity_type->getBaseTable();

    if ($base_table !== NULL && isset($schema[$base_table])) {
      $table = $schema[$base_table];
      $indexes = is_array($table['indexes'] ?? NULL) ? $table['indexes'] : [];
      $table['indexes'] = $indexes + [
        self::SCOPE_LOOKUP_INDEX => [
          $this->prefixed('scope', self::KEY_PREFIX),
          $this->prefixed('scope_id', self::KEY_PREFIX),
          $this->prefixed('memory_key', self::KEY_PREFIX),
        ],
        self::EXPIRY_INDEX => ['expires'],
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
