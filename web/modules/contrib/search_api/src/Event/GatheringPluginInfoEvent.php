<?php

namespace Drupal\search_api\Event;

use Drupal\Component\EventDispatcher\Event;

/**
 * Wraps a gathering of plugin information event.
 *
 * @see \Drupal\search_api\Event\SearchApiEvents::GATHERING_BACKENDS
 * @see \Drupal\search_api\Event\SearchApiEvents::GATHERING_DATA_SOURCES
 * @see \Drupal\search_api\Event\SearchApiEvents::GATHERING_DATA_TYPES
 * @see \Drupal\search_api\Event\SearchApiEvents::GATHERING_DISPLAYS
 * @see \Drupal\search_api\Event\SearchApiEvents::GATHERING_PARSE_MODES
 * @see \Drupal\search_api\Event\SearchApiEvents::GATHERING_PROCESSORS
 * @see \Drupal\search_api\Event\SearchApiEvents::GATHERING_TRACKERS
 */
final class GatheringPluginInfoEvent extends Event {

  /**
   * Constructs a new class instance.
   *
   * @param array<string, mixed> $definitions
   *   The plugin definitions collected so far, keyed by plugin ID.
   */
  public function __construct(protected array &$definitions) {
    $this->definitions = &$definitions;
  }

  /**
   * Retrieves the plugin definitions collected so far.
   *
   * @return array<string, mixed>
   *   The plugin definitions collected so far, keyed by plugin ID.
   */
  public function &getDefinitions(): array {
    return $this->definitions;
  }

}
