<?php

declare(strict_types=1);

namespace Drupal\webprofiler_entity_handler_test\Entity;

use Drupal\Core\Config\Entity\ConfigEntityBase;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\webprofiler_entity_handler_test\HandlerTestStorage;
use Drupal\webprofiler_entity_handler_test\HandlerTestViewBuilder;

/**
 * Defines the Handler test entity type.
 */
#[ConfigEntityType(
  id: 'webprofiler_handler_test',
  label: new TranslatableMarkup('Handler test'),
  config_prefix: 'handler',
  entity_keys: [
    'id' => 'id',
    'label' => 'label',
  ],
  handlers: [
    'storage' => HandlerTestStorage::class,
    'view_builder' => HandlerTestViewBuilder::class,
  ],
  config_export: [
    'id',
    'label',
  ],
)]
class HandlerEntity extends ConfigEntityBase {

  /**
   * The ID.
   */
  protected string $id;

  /**
   * The label.
   */
  protected string $label;

}
