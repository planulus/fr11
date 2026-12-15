<?php

declare(strict_types=1);

namespace Drupal\webprofiler_entity_handler_test\Entity;

use Drupal\Core\Config\Entity\ConfigEntityBase;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\webprofiler_entity_handler_test\FinalTestStorage;

/**
 * Defines the Final storage test entity type.
 */
#[ConfigEntityType(
  id: 'webprofiler_final_test',
  label: new TranslatableMarkup('Final storage test'),
  config_prefix: 'final',
  entity_keys: [
    'id' => 'id',
    'label' => 'label',
  ],
  handlers: [
    'storage' => FinalTestStorage::class,
  ],
  config_export: [
    'id',
    'label',
  ],
)]
class FinalStorageEntity extends ConfigEntityBase {

  /**
   * The ID.
   */
  protected string $id;

  /**
   * The label.
   */
  protected string $label;

}
