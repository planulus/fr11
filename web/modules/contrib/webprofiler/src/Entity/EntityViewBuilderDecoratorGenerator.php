<?php

declare(strict_types=1);

namespace Drupal\webprofiler\Entity;

/**
 * Generate decorators for entity view builder classes.
 */
class EntityViewBuilderDecoratorGenerator extends EntityHandlerDecoratorGeneratorBase {

  /**
   * {@inheritdoc}
   */
  protected function getHandlerClasses(): array {
    $classes = [];
    foreach ($this->entityTypeManager->getDefinitions() as $entity_type_id => $definition) {
      if ($definition->hasViewBuilderClass()) {
        $classes[$entity_type_id] = $definition->getViewBuilderClass();
      }
    }

    return $classes;
  }

  /**
   * {@inheritdoc}
   */
  protected function getHandlerBaseClass(): string {
    return 'EntityViewBuilder';
  }

  /**
   * {@inheritdoc}
   */
  protected function getDecoratorTrait(): string {
    return EntityViewBuilderDecoratorTrait::class;
  }

  /**
   * {@inheritdoc}
   */
  protected function getCacheId(): string {
    return 'webprofiler:entity_view_builder_classes';
  }

  /**
   * {@inheritdoc}
   *
   * The view builder decorators have their own names, because a config entity
   * type can have both a storage and a view builder decorator.
   */
  protected function getStorageName(string $entity_type_id): string {
    return 'view_builder.' . $entity_type_id;
  }

}
