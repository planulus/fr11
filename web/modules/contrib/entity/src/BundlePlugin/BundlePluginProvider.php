<?php

namespace Drupal\entity\BundlePlugin;

use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Provides entity types that have a bundle plugin handler.
 */
class BundlePluginProvider {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {

  }

  /**
   * Gets the entity types which use bundle plugins.
   *
   * @return \Drupal\Core\Entity\EntityTypeInterface[]
   *   The entity types.
   */
  public function getBundlePluginEntityTypes(): array {
    $entity_types = $this->entityTypeManager->getDefinitions();
    $entity_types = array_filter($entity_types, function (EntityTypeInterface $entity_type) {
      return $entity_type->hasHandlerClass('bundle_plugin');
    });

    return $entity_types;
  }

}
