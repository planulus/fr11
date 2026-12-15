<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Hook;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Repairs the entity-cache window a session write inside a transaction opens.
 *
 * Core invalidates an entity's persistent cache entry in `postSave()` /
 * `postDelete()`, which run *inside* whatever transaction the writer opened.
 * A concurrent reader — the playground polls a running session every couple
 * of seconds — can read the pre-commit snapshot, be invalidated past, and
 * then write that stale snapshot into the cache. The entry outlives the
 * commit and is only cleared by the *next* write to the same entity; on the
 * last message of a run there is no next write, so a finished session serves
 * "running" until something else touches it (#3592435).
 *
 * Re-invalidating once the root transaction has actually committed closes
 * the window: anything the poll wrote during it is dropped. The callback
 * only runs on success — a rolled-back transaction changed no row, so the
 * cached values are still the truth.
 *
 * Scoped to `flowdrop_session`, the one runtime entity type that still uses
 * the persistent entity cache: it is read on every poll and written once per
 * message, so the cache earns its keep there. Session messages were guarded
 * here too until #3592449 turned their persistent cache off, which closes
 * this window for them at the source — there is no entry left to repair.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class EntityCacheHooks {

  /**
   * The entity types whose post-commit cache state is repaired here.
   */
  private const GUARDED_ENTITY_TYPES = [
    'flowdrop_session',
  ];

  /**
   * Entity ids already scheduled for a post-commit reset, keyed "type:id".
   *
   * A two-minute turn writes the session once per message; without this,
   * each write would queue its own identical callback.
   *
   * @var array<string, true>
   */
  private array $scheduled = [];

  /**
   * Constructs a new EntityCacheHooks object.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection whose root transaction is being tracked.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Implements hook_entity_update().
   */
  #[Hook('entity_update')]
  public function entityUpdate(EntityInterface $entity): void {
    $this->scheduleCacheReset($entity);
  }

  /**
   * Implements hook_entity_delete().
   */
  #[Hook('entity_delete')]
  public function entityDelete(EntityInterface $entity): void {
    $this->scheduleCacheReset($entity);
  }

  /**
   * Queues a cache reset for after the root transaction commits.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity that was just written.
   */
  private function scheduleCacheReset(EntityInterface $entity): void {
    $entity_type_id = $entity->getEntityTypeId();
    if (!in_array($entity_type_id, self::GUARDED_ENTITY_TYPES, TRUE)) {
      return;
    }

    $id = $entity->id();
    // Outside a transaction core's own invalidation is already the last
    // word: there is no pre-commit snapshot for a reader to have cached.
    if ($id === NULL || !$this->database->inTransaction()) {
      return;
    }

    $key = $entity_type_id . ':' . $id;
    if (isset($this->scheduled[$key])) {
      return;
    }
    $this->scheduled[$key] = TRUE;

    $this->database->transactionManager()->addPostTransactionCallback(
      function (bool $success) use ($entity_type_id, $id, $key): void {
        unset($this->scheduled[$key]);
        if (!$success) {
          return;
        }
        $this->entityTypeManager
          ->getStorage($entity_type_id)
          ->resetCache([$id]);
      }
    );
  }

}
