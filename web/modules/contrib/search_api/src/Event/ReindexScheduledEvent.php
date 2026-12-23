<?php

namespace Drupal\search_api\Event;

use Drupal\Component\EventDispatcher\Event;
use Drupal\search_api\IndexInterface;

/**
 * Wraps a reindex scheduled event.
 *
 * @see \Drupal\search_api\Event\SearchApiEvents::REINDEX_SCHEDULED
 */
final class ReindexScheduledEvent extends Event {

  /**
   * Constructs a new class instance.
   *
   * @param IndexInterface $index
   *   The index scheduled for reindexing.
   * @param bool $clear
   *   Boolean indicating whether the index was also cleared.
   */
  public function __construct(
    protected IndexInterface $index,
    protected bool $clear,
  ) {
  }

  /**
   * Retrieves the index scheduled for reindexing.
   *
   * @return IndexInterface
   *   The index scheduled for reindexing.
   */
  public function getIndex(): IndexInterface {
    return $this->index;
  }

  /**
   * Retrieves a boolean indicating whether the index was also cleared.
   *
   * @return bool
   *   TRUE if the index was also cleared as part of the reindexing, FALSE
   *   otherwise.
   */
  public function isClear(): bool {
    return $this->clear;
  }

}
