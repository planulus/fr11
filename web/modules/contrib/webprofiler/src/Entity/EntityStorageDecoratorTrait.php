<?php

declare(strict_types=1);

namespace Drupal\webprofiler\Entity;

use Drupal\Core\Entity\EntityInterface;

/**
 * Records the entities an entity storage loads.
 *
 * A class that uses this trait extends an entity storage class.
 */
trait EntityStorageDecoratorTrait {

  /**
   * The entities this storage loaded, keyed by entity ID.
   *
   * @var array<int|string, \Drupal\Core\Entity\EntityInterface|null>
   */
  protected array $webprofilerEntities = [];

  /**
   * Return the entities this storage loaded.
   *
   * @return array<int|string, \Drupal\Core\Entity\EntityInterface|null>
   *   The entities this storage loaded, keyed by entity ID.
   */
  public function getEntities(): array {
    return $this->webprofilerEntities;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<int|string, \Drupal\Core\Entity\EntityInterface>
   *   An array of entity objects indexed by their IDs.
   */
  public function loadMultiple(?array $ids = NULL): array {
    $entities = parent::loadMultiple($ids);

    $this->webprofilerEntities = \array_merge($this->webprofilerEntities, $entities);

    return $entities;
  }

  /**
   * {@inheritdoc}
   *
   * @return \Drupal\Core\Entity\EntityInterface|null
   *   An entity object. NULL if no matching entity is found.
   */
  public function load($id): ?EntityInterface {
    $entity = parent::load($id);

    $this->webprofilerEntities[$id] = $entity;

    return $entity;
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
    $entities = parent::loadByProperties($values);

    $this->webprofilerEntities = \array_merge($this->webprofilerEntities, $entities);

    return $entities;
  }

}
