<?php

declare(strict_types=1);

namespace Drupal\modeler_api\Entity;

use Drupal\Core\Config\Entity\ConfigEntityBase;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines the model entity type.
 */
#[ConfigEntityType(
  id: 'modeler_api_data_model',
  label: new TranslatableMarkup('Data Model'),
  label_collection: new TranslatableMarkup('Data Models'),
  label_singular: new TranslatableMarkup('data model'),
  label_plural: new TranslatableMarkup('data models'),
  config_prefix: 'data_model',
  entity_keys: [
    'id' => 'id',
  ],
  admin_permission: 'administer modeler_api_data_model',
  label_count: [
    'singular' => '@count data model',
    'plural' => '@count data models',
  ],
  config_export: [
    'id',
    'data',
  ],
)]
final class DataModel extends ConfigEntityBase {

  /**
   * The example ID.
   */
  protected string $id;

  /**
   * The example label.
   */
  protected string $data;

}
