<?php

declare(strict_types=1);

namespace Drupal\webprofiler_entity_handler_test\Entity;

use Drupal\Core\Config\Entity\ConfigEntityBase;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\webprofiler_entity_handler_test\NarrowTestStorage;
use Drupal\webprofiler_entity_handler_test\TypedTestViewBuilder;

/**
 * Defines the Narrow handlers test entity type.
 */
#[ConfigEntityType(
  id: 'webprofiler_narrow_test',
  label: new TranslatableMarkup('Narrow handlers test'),
  config_prefix: 'narrow',
  entity_keys: [
    'id' => 'id',
    'label' => 'label',
  ],
  handlers: [
    'storage' => NarrowTestStorage::class,
    'view_builder' => TypedTestViewBuilder::class,
  ],
  config_export: [
    'id',
    'label',
  ],
)]
class NarrowEntity extends ConfigEntityBase {

  /**
   * The ID.
   */
  protected string $id;

  /**
   * The label.
   */
  protected string $label;

}
