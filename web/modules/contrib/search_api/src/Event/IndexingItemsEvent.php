<?php

namespace Drupal\search_api\Event;

use Drupal\Component\EventDispatcher\Event;
use Drupal\search_api\IndexInterface;

/**
 * Wraps an indexing items event.
 *
 * @see \Drupal\search_api\Event\SearchApiEvents::INDEXING_ITEMS
 */
final class IndexingItemsEvent extends Event {

  /**
   * Constructs a new class instance.
   *
   * @param IndexInterface $index
   *   The index on which items will be indexed.
   * @param \Drupal\search_api\Item\ItemInterface[] $items
   *   The items that will be indexed.
   */
  public function __construct(
    protected IndexInterface $index,
    protected array $items,
  ) {
  }

  /**
   * Retrieves the index on which items will be indexed.
   *
   * @return IndexInterface
   *   The index on which items will be indexed.
   */
  public function getIndex(): IndexInterface {
    return $this->index;
  }

  /**
   * Retrieves the items that will be indexed.
   *
   * @return \Drupal\search_api\Item\ItemInterface[]
   *   The items that will be indexed.
   */
  public function getItems(): array {
    return $this->items;
  }

  /**
   * Sets the items that will be indexed.
   *
   * @param \Drupal\search_api\Item\ItemInterface[] $items
   *   The new items that will be indexed.
   */
  public function setItems(array $items): void {
    $this->items = $items;
  }

}
