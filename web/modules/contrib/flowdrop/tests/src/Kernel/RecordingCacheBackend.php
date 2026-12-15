<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Kernel;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;

/**
 * A cache bin that records every id written or deleted through it.
 *
 * Stands in for `cache.entity` so a test can say which entity types touched
 * the persistent entity cache during a save. Everything is passed through
 * to the real backend; only the bookkeeping is added.
 */
final class RecordingCacheBackend implements CacheBackendInterface, CacheTagsInvalidatorInterface {

  /**
   * Every cache id passed to set(), setMultiple(), delete*() or invalidate*().
   *
   * @var list<string>
   */
  public array $written = [];

  /**
   * Every cache id passed to get() or getMultiple().
   *
   * @var list<string>
   */
  public array $read = [];

  public function __construct(
    private readonly CacheBackendInterface&CacheTagsInvalidatorInterface $inner,
  ) {}

  /**
   * The recorded ids for one entity type, written or read.
   *
   * @param string $entityTypeId
   *   The entity type id.
   *
   * @return array{written: list<string>, read: list<string>}
   *   The ids of that type's entries touched so far.
   */
  public function touched(string $entityTypeId): array {
    $prefix = 'values:' . $entityTypeId . ':';
    $result = ['written' => [], 'read' => []];
    foreach (['written', 'read'] as $kind) {
      foreach ($this->{$kind} as $id) {
        if (str_starts_with($id, $prefix)) {
          $result[$kind][] = $id;
        }
      }
    }
    return $result;
  }

  /**
   * {@inheritdoc}
   *
   * @phpstan-param string $cid
   * @phpstan-param bool $allow_invalid
   * @phpstan-return object|false
   */
  public function get($cid, $allow_invalid = FALSE) {
    $this->read[] = (string) $cid;
    return $this->inner->get($cid, $allow_invalid);
  }

  /**
   * {@inheritdoc}
   *
   * @phpstan-param string[] $cids
   * @phpstan-param bool $allow_invalid
   * @phpstan-return object[]
   */
  public function getMultiple(&$cids, $allow_invalid = FALSE) {
    foreach ($cids as $cid) {
      $this->read[] = (string) $cid;
    }
    return $this->inner->getMultiple($cids, $allow_invalid);
  }

  /**
   * {@inheritdoc}
   *
   * @phpstan-param string $cid
   * @phpstan-param mixed $data
   * @phpstan-param int $expire
   * @phpstan-param array<int, string> $tags
   * @phpstan-return void
   */
  public function set($cid, $data, $expire = CacheBackendInterface::CACHE_PERMANENT, array $tags = []) {
    $this->written[] = (string) $cid;
    $this->inner->set($cid, $data, $expire, $tags);
  }

  /**
   * {@inheritdoc}
   *
   * @phpstan-param array<string, array{data: mixed, expire?: int, tags?: array<int, string>}> $items
   * @phpstan-return void
   */
  public function setMultiple(array $items) {
    foreach (array_keys($items) as $cid) {
      $this->written[] = (string) $cid;
    }
    $this->inner->setMultiple($items);
  }

  /**
   * {@inheritdoc}
   *
   * @phpstan-param string $cid
   * @phpstan-return void
   */
  public function delete($cid) {
    $this->written[] = (string) $cid;
    $this->inner->delete($cid);
  }

  /**
   * {@inheritdoc}
   *
   * @phpstan-param array<int, string> $cids
   * @phpstan-return void
   */
  public function deleteMultiple(array $cids) {
    foreach ($cids as $cid) {
      $this->written[] = (string) $cid;
    }
    $this->inner->deleteMultiple($cids);
  }

  /**
   * {@inheritdoc}
   *
   * @phpstan-return void
   */
  public function deleteAll() {
    $this->inner->deleteAll();
  }

  /**
   * {@inheritdoc}
   *
   * @phpstan-param string $cid
   * @phpstan-return void
   */
  public function invalidate($cid) {
    $this->written[] = (string) $cid;
    $this->inner->invalidate($cid);
  }

  /**
   * {@inheritdoc}
   *
   * @phpstan-param array<int, string> $cids
   * @phpstan-return void
   */
  public function invalidateMultiple(array $cids) {
    foreach ($cids as $cid) {
      $this->written[] = (string) $cid;
    }
    $this->inner->invalidateMultiple($cids);
  }

  /**
   * {@inheritdoc}
   *
   * @phpstan-return void
   */
  public function invalidateAll() {
    $this->inner->invalidateAll();
  }

  /**
   * {@inheritdoc}
   *
   * @phpstan-param array<int, string> $tags
   * @phpstan-return void
   */
  public function invalidateTags(array $tags) {
    $this->inner->invalidateTags($tags);
  }

  /**
   * {@inheritdoc}
   *
   * @phpstan-return void
   */
  public function garbageCollection() {
    $this->inner->garbageCollection();
  }

  /**
   * {@inheritdoc}
   *
   * @phpstan-return void
   */
  public function removeBin() {
    $this->inner->removeBin();
  }

}
