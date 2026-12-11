<?php

declare(strict_types=1);

namespace Drupal\modeler_api_test\Entity;

use Drupal\Core\Config\Entity\ConfigEntityBase;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines a model config entity for testing.
 *
 * This mirrors what a real model owner provides: a config entity carrying the
 * modeler API third-party settings, so that those settings can be exercised
 * against real config storage rather than a test double.
 */
#[ConfigEntityType(
  id: 'modeler_api_test_model',
  label: new TranslatableMarkup('Test Model'),
  config_prefix: 'model',
  entity_keys: [
    'id' => 'id',
    'label' => 'label',
    'status' => 'status',
  ],
  config_export: [
    'id',
    'label',
    'components',
  ],
)]
final class TestModel extends ConfigEntityBase {

  /**
   * The model ID.
   */
  protected string $id;

  /**
   * The model label.
   */
  protected string $label;

  /**
   * The components of the model, in the order they were added.
   *
   * @var array<int, array{id: string, type: int}>
   */
  protected array $components = [];

}
