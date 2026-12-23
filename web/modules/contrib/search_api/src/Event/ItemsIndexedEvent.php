<?php

namespace Drupal\search_api\Event;

use Drupal\Component\EventDispatcher\Event;
use Drupal\search_api\IndexInterface;

/**
 * Wraps an items indexed event.
 *
 * @see \Drupal\search_api\Event\SearchApiEvents::ITEMS_INDEXED
 */
final class ItemsIndexedEvent extends Event {

  /**
   * Constructs a new class instance.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index that indexed the items.
   * @param int[] $processedIds
   *   The processed IDs.
   */
  public function __construct(
    protected IndexInterface $index,
    protected array $processedIds,
  ) {
  }

  /**
   * Retrieves the index that indexed the items.
   *
   * @return IndexInterface
   *   The used index.
   */
  public function getIndex(): IndexInterface {
    return $this->index;
  }

  /**
   * Retrieves the processed IDs.
   *
   * @return int[]
   *   An array containing the successfully indexed items' IDs.
   */
  public function getProcessedIds(): array {
    return $this->processedIds;
  }

}
