<?php

declare(strict_types=1);

namespace Drupal\webprofiler_entity_handler_test;

use Drupal\Core\Config\Entity\ConfigEntityStorage;
use Drupal\Core\Entity\EntityInterface;

/**
 * A storage whose load methods declare return types, as Simple XML Sitemap's.
 */
class TypedTestStorage extends ConfigEntityStorage {

  /**
   * {@inheritdoc}
   */
  public function load($id): ?EntityInterface {
    return parent::load($id);
  }

  /**
   * {@inheritdoc}
   *
   * @return array<int|string, \Drupal\Core\Entity\EntityInterface>
   *   An array of entity objects indexed by their IDs.
   */
  public function loadMultiple(?array $ids = NULL): array {
    return parent::loadMultiple($ids);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $values
   *   (optional) An associative array where the keys are the property names
   *   and the values are the values those properties must have.
   *
   * @return array<int|string, \Drupal\Core\Entity\EntityInterface>
   *   An array of entity objects indexed by their IDs.
   */
  public function loadByProperties(array $values = []): array {
    return parent::loadByProperties($values);
  }

}
