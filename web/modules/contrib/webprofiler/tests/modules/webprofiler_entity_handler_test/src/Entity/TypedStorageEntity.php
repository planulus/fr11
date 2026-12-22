<?php

declare(strict_types=1);

namespace Drupal\webprofiler_entity_handler_test\Entity;

use Drupal\Core\Config\Entity\ConfigEntityBase;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\webprofiler_entity_handler_test\TypedTestStorage;

/**
 * Defines the Typed storage test entity type.
 */
#[ConfigEntityType(
  id: 'webprofiler_typed_test',
  label: new TranslatableMarkup('Typed storage test'),
  config_prefix: 'typed',
  entity_keys: [
    'id' => 'id',
    'label' => 'label',
  ],
  handlers: [
    'storage' => TypedTestStorage::class,
  ],
  config_export: [
    'id',
    'label',
  ],
)]
class TypedStorageEntity extends ConfigEntityBase {

  /**
   * The ID.
   */
  protected string $id;

  /**
   * The label.
   */
  protected string $label;

}
