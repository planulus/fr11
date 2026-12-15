<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\Entity\ConfigEntityListBuilder;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Pager\PagerManagerInterface;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop\ListBuilder\FlowDropConfigListBuilderTrait;
use Drupal\flowdrop\ListBuilder\ListCells;
use Drupal\flowdrop_node_type\Form\NodeTypeFilterForm;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Provides a listing of flowdrop node types.
 *
 * Features sortable table headers with default sorting by label alphabetically.
 * Supports pagination for large datasets.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class FlowDropNodeTypeListBuilder extends ConfigEntityListBuilder {

  use FlowDropConfigListBuilderTrait {
    sortValue as traitSortValue;
  }

  /**
   * The number of entities to list per page.
   *
   * @var int
   */
  protected $limit = 50;

  /**
   * A cache of category labels keyed by category ID.
   *
   * @var array<string, string>
   */
  protected array $categoryLabels = [];

  /**
   * Constructs a new FlowDropNodeTypeListBuilder object.
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface $entity_type
   *   The entity type definition.
   * @param \Drupal\Core\Entity\EntityStorageInterface $storage
   *   The entity storage class.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Pager\PagerManagerInterface $pagerManager
   *   The pager manager service.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   * @param \Drupal\Core\Form\FormBuilderInterface $formBuilder
   *   The form builder.
   * @param \Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager $nodeProcessorPluginManager
   *   The node processor plugin manager.
   * @param \Drupal\flowdrop\ListBuilder\ListCells $cells
   *   The shared table cell renderers.
   */
  public function __construct(
    EntityTypeInterface $entity_type,
    EntityStorageInterface $storage,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected PagerManagerInterface $pagerManager,
    protected RequestStack $requestStack,
    protected FormBuilderInterface $formBuilder,
    protected FlowDropNodeProcessorPluginManager $nodeProcessorPluginManager,
    protected ListCells $cells,
  ) {
    parent::__construct($entity_type, $storage);
  }

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    return new static(
      $entity_type,
      $container->get("entity_type.manager")->getStorage($entity_type->id()),
      $container->get("entity_type.manager"),
      $container->get("pager.manager"),
      $container->get("request_stack"),
      $container->get("form_builder"),
      $container->get("flowdrop.node_processor_plugin_manager"),
      $container->get("flowdrop.list_cells"),
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function getSortableFields(): array {
    return ['label', 'enabled', 'category', 'executor_plugin', 'plugin_version'];
  }

  /**
   * {@inheritdoc}
   *
   * @param array<int|string, \Drupal\Core\Entity\EntityInterface> $entities
   *   All entities.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request carrying the filter parameters.
   *
   * @return array<int|string, \Drupal\Core\Entity\EntityInterface>
   *   The entities that pass.
   */
  protected function filterEntities(array $entities, Request $request): array {
    $searchFilter = trim((string) $request->query->get('search', ''));
    $categoryFilter = $request->query->get('category', '');
    $statusFilter = $request->query->get('status', '');

    if ($searchFilter !== '') {
      $entities = array_filter($entities, static function ($e) use ($searchFilter): bool {
        /** @var \Drupal\flowdrop_node_type\FlowDropNodeTypeInterface $e */
        return self::matchesSearch($searchFilter, [$e->getLabel(), (string) $e->id(), $e->getDescription()]);
      });
    }
    if (!empty($categoryFilter)) {
      $entities = array_filter($entities, static function ($e) use ($categoryFilter): bool {
        /** @var \Drupal\flowdrop_node_type\FlowDropNodeTypeInterface $e */
        return $e->getCategory() === $categoryFilter;
      });
    }
    if ($statusFilter === 'enabled') {
      $entities = array_filter($entities, static function ($e): bool {
        /** @var \Drupal\flowdrop_node_type\FlowDropNodeTypeInterface $e */
        return $e->isEnabled();
      });
    }
    elseif ($statusFilter === 'disabled') {
      $entities = array_filter($entities, static function ($e): bool {
        /** @var \Drupal\flowdrop_node_type\FlowDropNodeTypeInterface $e */
        return !$e->isEnabled();
      });
    }
    return $entities;
  }

  /**
   * {@inheritdoc}
   */
  protected function sortValue(EntityInterface $entity, string $field): mixed {
    if (!$entity instanceof FlowDropNodeTypeInterface) {
      return $this->traitSortValue($entity, $field);
    }
    return match ($field) {
      'category' => mb_strtolower($entity->getCategory()),
      'plugin_version' => mb_strtolower($entity->getPluginVersion()),
      'enabled' => $entity->isEnabled() ? 1 : 0,
      'executor_plugin' => mb_strtolower($entity->getExecutorPlugin()),
      default => $this->traitSortValue($entity, $field),
    };
  }

  /**
   * {@inheritdoc}
   *
   * Consistent column order: Label, Status, Category, Executor Plugin, Version.
   *
   * @return array<string, mixed>
   *   An array of sortable header definitions.
   */
  public function buildHeader(): array {
    $header = [
      "label" => [
        "data" => $this->t("Label"),
        "field" => "label",
        "specifier" => "label",
        "sort" => "asc",
      ],
      "enabled" => [
        "data" => $this->t("Status"),
        "field" => "enabled",
        "specifier" => "enabled",
      ],
      "category" => [
        "data" => $this->t("Category"),
        "field" => "category",
        "specifier" => "category",
      ],
      "executor_plugin" => [
        "data" => $this->t("Executor"),
        "field" => "executor_plugin",
        "specifier" => "executor_plugin",
      ],
      "capabilities" => [
        "data" => $this->t("Capabilities"),
      ],
      "plugin_version" => [
        "data" => $this->t("Version"),
        "field" => "plugin_version",
        "specifier" => "plugin_version",
      ],
    ];
    /** @var array<string, mixed> $base */
    $base = parent::buildHeader();
    return $header + $base;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   An array of row data for the entity.
   */
  public function buildRow(EntityInterface $entity): array {
    /** @var \Drupal\flowdrop_node_type\FlowDropNodeTypeInterface $entity */
    $row["label"] = $this->cells->entityLink($entity);
    $row["enabled"] = $this->cells->enabled($entity->isEnabled());
    $row["category"] = $this->getCategoryLabel($entity->getCategory());
    $row["executor_plugin"] = $entity->getExecutorPlugin() ?: $this->cells->empty();
    $row["capabilities"] = $this->buildCapabilityCell($entity->getExecutorPlugin());
    $row["plugin_version"] = $entity->getPluginVersion() ?: $this->cells->empty();
    /** @var array<string, mixed> $base */
    $base = parent::buildRow($entity);
    return $row + $base;
  }

  /**
   * Gets the human-readable label for a category.
   *
   * Looks up the category entity and returns its label. Falls back to
   * transforming the category ID to a human-readable format if the
   * category entity doesn't exist.
   *
   * @param string $categoryId
   *   The category ID (machine name).
   *
   * @return string
   *   The human-readable category label.
   */
  protected function getCategoryLabel(string $categoryId): string {
    // Return from cache if available.
    if (isset($this->categoryLabels[$categoryId])) {
      return $this->categoryLabels[$categoryId];
    }

    // Try to load the category entity.
    try {
      $categoryEntity = $this->entityTypeManager
        ->getStorage("flowdrop_node_category")
        ->load($categoryId);

      if ($categoryEntity !== NULL) {
        $label = $categoryEntity->label();
        if (is_string($label) && $label !== "") {
          $this->categoryLabels[$categoryId] = $label;
          return $label;
        }
      }
    }
    catch (\Exception) {
      // If category entity storage doesn't exist, fall through to fallback.
    }

    // Fallback: transform snake_case to human-readable format.
    // E.g., "human_in_loop_interrupts" becomes "Human In Loop Interrupts".
    $label = ucwords(str_replace("_", " ", $categoryId));
    $this->categoryLabels[$categoryId] = $label;
    return $label;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The render array for the list.
   */
  public function render(): array {
    /** @var array<string, mixed> $build */
    $build = parent::render();

    $build["table"] = $this->sortableTable($build["table"] ?? []);

    $build["filter_form"] = $this->formBuilder->getForm(NodeTypeFilterForm::class);
    $build["filter_form"]["#weight"] = -10;

    return $build;
  }

  /**
   * Builds a table cell with capability pills for a node type's plugin.
   *
   * @param string $pluginId
   *   The executor plugin ID.
   *
   * @return array<string, mixed>
   *   A table cell render array with one pill per capability, or empty.
   */
  private function buildCapabilityCell(string $pluginId): array {
    $tags = $pluginId === ""
      ? []
      : $this->nodeProcessorPluginManager->getCapabilityTags($pluginId);

    if ($tags === []) {
      return ["data" => ["#markup" => ""]];
    }

    // Match the picker's color semantics: side effects warns, the rest are
    // neutral/informational.
    $variants = [
      "gateway" => "neutral",
      "trigger" => "info",
      "side-effects" => "warning",
    ];

    $pills = [
      "#type" => "container",
      "#attributes" => ["class" => ["fd-node-type-capabilities"]],
    ];
    foreach ($tags as $index => $tag) {
      $pills[$index] = [
        "#type" => "component",
        "#component" => "flowdrop_ui_components:pill",
        "#props" => [
          "label" => $tag["label"],
          "variant" => $variants[$tag["key"]] ?? "neutral",
          "style" => "soft",
          "size" => "sm",
        ],
      ];
    }

    return ["data" => $pills];
  }

  /**
   * {@inheritdoc}
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity the operations are for.
   * @param \Drupal\Core\Cache\CacheableMetadata|null $cacheability
   *   Cacheability metadata to add to when operations vary by context.
   *
   * @return array<string, array<string, mixed>>
   *   The entity operations.
   */
  public function getDefaultOperations(EntityInterface $entity, ?CacheableMetadata $cacheability = NULL): array {
    $operations = [];

    // Edit operation.
    $entityId = $entity->id();
    if (is_string($entityId)) {
      $operations["edit"] = [
        "title" => $this->t("Edit"),
        "url" => $entity->toUrl("edit-form"),
        "weight" => 10,
      ];

      // Delete operation.
      $operations["delete"] = [
        "title" => $this->t("Delete"),
        "url" => $entity->toUrl("delete-form"),
        "weight" => 100,
      ];
    }

    return $operations;
  }

}
