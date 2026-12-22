<?php

declare(strict_types=1);

namespace Drupal\webprofiler_entity_handler_test;

use Drupal\Core\Config\Entity\ConfigEntityStorage;
use Drupal\webprofiler_entity_handler_test\Entity\NarrowEntity;

/**
 * A storage whose load() returns its own entity class.
 */
class NarrowTestStorage extends ConfigEntityStorage {

  /**
   * {@inheritdoc}
   */
  public function load($id): ?NarrowEntity {
    $entity = parent::load($id);
    \assert($entity === NULL || $entity instanceof NarrowEntity);

    return $entity;
  }

}
