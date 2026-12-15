<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop_node_category\FlowDropNodeCategoryInterface;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;

/**
 * Service for managing flowdrop node types.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class FlowDropNodeTypeManager implements FlowDropNodeTypeManagerInterface {

  /**
   * Constructs a FlowDropNodeTypeManager.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\flowdrop_node_type\Service\NodeMetadataResolver $metadataResolver
   *   Resolves the authoritative metadata of a node type.
   */
  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly NodeMetadataResolver $metadataResolver,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getAllNodeTypes(): array {
    $nodeTypes = [];
    $entities = $this->entityTypeManager->getStorage('flowdrop_node_type')->loadMultiple();

    foreach ($entities as $entity) {
      if (!$entity instanceof FlowDropNodeTypeInterface || !$entity->isEnabled()) {
        continue;
      }
      $metadata = $this->metadataResolver->buildForNodeType($entity);
      if ($metadata !== NULL) {
        $nodeTypes[] = $metadata->toArray();
      }
    }

    return $nodeTypes;
  }

  /**
   * {@inheritdoc}
   */
  public function getAvailableVisualTypes(): array {
    $options = [];
    $config = $this->configFactory->get("flowdrop_node_type.settings");
    $visualTypes = $config->get("visual_types");

    if (is_array($visualTypes)) {
      foreach ($visualTypes as $key => $typeConfig) {
        $label = is_array($typeConfig) ? ($typeConfig["label"] ?? NULL) : NULL;
        $options[(string) $key] = is_string($label) ? $label : (string) $key;
      }
    }

    // Provide default if no types are configured.
    if (empty($options)) {
      $options = [
        "default" => "Default",
        "gateway" => "Gateway",
        "simple" => "Simple",
        "square" => "Square",
      ];
    }

    return $options;
  }

  /**
   * {@inheritdoc}
   */
  public function getAvailableCategories(): array {
    $categories = [];

    try {
      $category_storage = $this->entityTypeManager->getStorage('flowdrop_node_category');
      $category_entities = $category_storage->loadMultiple();

      foreach ($category_entities as $category) {
        if ($category instanceof FlowDropNodeCategoryInterface && $category->status()) {
          $categories[(string) $category->id()] = (string) $category->label();
        }
      }
    }
    catch (\Exception $e) {
      // Fallback to category from node types if category module
      // is not available.
      $node_type_entities = $this->entityTypeManager->getStorage('flowdrop_node_type')->loadMultiple();

      foreach ($node_type_entities as $entity) {
        if (!$entity instanceof FlowDropNodeTypeInterface) {
          continue;
        }
        $category = $entity->getCategory();
        if (!in_array($category, $categories)) {
          $categories[$category] = $category;
        }
      }
    }

    asort($categories);
    return $categories;
  }

}
