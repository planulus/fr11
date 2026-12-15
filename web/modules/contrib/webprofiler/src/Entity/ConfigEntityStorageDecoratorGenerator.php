<?php

declare(strict_types=1);

namespace Drupal\webprofiler\Entity;

/**
 * Generate decorators for config entity storage classes.
 */
class ConfigEntityStorageDecoratorGenerator extends EntityHandlerDecoratorGeneratorBase {

  /**
   * {@inheritdoc}
   */
  protected function getHandlerClasses(): array {
    $classes = [];
    foreach ($this->entityTypeManager->getDefinitions() as $entity_type_id => $definition) {
      $classes[$entity_type_id] = $definition->getStorageClass();
    }

    return $classes;
  }

  /**
   * {@inheritdoc}
   */
  protected function getHandlerBaseClass(): string {
    return 'ConfigEntityStorage';
  }

  /**
   * {@inheritdoc}
   */
  protected function getDecoratorTrait(): string {
    return EntityStorageDecoratorTrait::class;
  }

  /**
   * {@inheritdoc}
   */
  protected function getCacheId(): string {
    return 'webprofiler:config_entity_storage_classes';
  }

  /**
   * {@inheritdoc}
   */
  protected function getStorageName(string $entity_type_id): string {
    return $entity_type_id;
  }

}
