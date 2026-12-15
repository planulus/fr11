<?php

declare(strict_types=1);

namespace Drupal\webprofiler\Entity;

/**
 * Defines the EntitiesCollectionDecoratorInterface interface.
 *
 * @package Drupal\webprofiler\Entity
 */
interface EntitiesCollectionDecoratorInterface {

  /**
   * Return the entities managed by services decorated with this decorator.
   *
   * @return array<int|string, \Drupal\Core\Entity\EntityInterface|null>
   *   The entities managed by services decorated with this decorator.
   */
  public function getEntities(): array;

}
