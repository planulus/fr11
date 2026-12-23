<?php

namespace Drupal\search_api\Event;

use Drupal\Component\EventDispatcher\Event;
use Drupal\search_api\ServerInterface;

/**
 * Wraps a determining server features event.
 *
 * @see \Drupal\search_api\Event\SearchApiEvents::DETERMINING_SERVER_FEATURES
 */
final class DeterminingServerFeaturesEvent extends Event {

  /**
   * Constructs a new class instance.
   *
   * @param string[] $features
   *   Reference to the features supported by the server's backend.
   * @param ServerInterface $server
   *   The search server in question.
   */
  public function __construct(
    protected array &$features,
    protected ServerInterface $server,
  ) {
  }

  /**
   * Retrieves a reference to the features supported by the server's backend.
   *
   * @return string[]
   *   Reference to the features supported by the server's backend.
   */
  public function &getFeatures(): array {
    return $this->features;
  }

  /**
   * Retrieves the search server in question.
   *
   * @return ServerInterface
   *   The search server in question.
   */
  public function getServer(): ServerInterface {
    return $this->server;
  }

}
