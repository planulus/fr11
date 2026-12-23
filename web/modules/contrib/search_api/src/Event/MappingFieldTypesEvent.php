<?php

namespace Drupal\search_api\Event;

use Drupal\Component\EventDispatcher\Event;

/**
 * Wraps a field types mapped event.
 *
 * @see \Drupal\search_api\Event\SearchApiEvents::MAPPING_FIELD_TYPES
 */
final class MappingFieldTypesEvent extends Event {

  /**
   * Constructs a new class instance.
   *
   * @param array<string, string|false> $fieldTypeMapping
   *   Reference to the field type mapping.
   */
  public function __construct(protected array &$fieldTypeMapping) {
  }

  /**
   * Retrieves a reference to the field type mapping.
   *
   * @return array<string, string|false>
   *   An array mapping all known (and supported) Drupal data types to their
   *   corresponding Search API data types. A value of FALSE means that fields
   *   of that type should be ignored by the Search API.
   */
  public function &getFieldTypeMapping(): array {
    return $this->fieldTypeMapping;
  }

}
