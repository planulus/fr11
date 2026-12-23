<?php

namespace Drupal\search_api\Event;

use Drupal\Component\EventDispatcher\Event;
use Drupal\search_api\Query\QueryInterface;

/**
 * Wraps a query pre-execute event.
 *
 * @see \Drupal\search_api\Event\SearchApiEvents::QUERY_PRE_EXECUTE
 */
final class QueryPreExecuteEvent extends Event {

  /**
   * Constructs a new class instance.
   *
   * @param QueryInterface $query
   *   The query about to be executed.
   */
  public function __construct(protected QueryInterface $query) {
  }

  /**
   * Retrieves the created query.
   *
   * @return QueryInterface
   *   The query about to be executed.
   */
  public function getQuery(): QueryInterface {
    return $this->query;
  }

}
