<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_category;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\Entity\ConfigEntityListBuilder;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Pager\PagerManagerInterface;
use Drupal\Core\Url;
use Drupal\flowdrop\ListBuilder\FlowDropConfigListBuilderTrait;
use Drupal\flowdrop\ListBuilder\ListCells;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Provides a listing of flowdrop node categories.
 *
 * Features sortable table headers with default sorting by label alphabetically.
 * Supports pagination for large datasets.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class FlowDropNodeCategoryListBuilder extends ConfigEntityListBuilder {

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
   * Constructs a new FlowDropNodeCategoryListBuilder object.
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface $entity_type
   *   The entity type definition.
   * @param \Drupal\Core\Entity\EntityStorageInterface $storage
   *   The entity storage class.
   * @param \Drupal\Core\Pager\PagerManagerInterface $pagerManager
   *   The pager manager service.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   * @param \Drupal\flowdrop\ListBuilder\ListCells $cells
   *   The shared table cell renderers.
   */
  public function __construct(
    EntityTypeInterface $entity_type,
    EntityStorageInterface $storage,
    protected PagerManagerInterface $pagerManager,
    protected RequestStack $requestStack,
    protected ListCells $cells,
  ) {
    parent::__construct($entity_type, $storage);
  }

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    $entity_type_manager = $container->get('entity_type.manager');
    return new static(
      $entity_type,
      $entity_type_manager->getStorage($entity_type->id()),
      $container->get('pager.manager'),
      $container->get('request_stack'),
      $container->get('flowdrop.list_cells'),
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function getSortableFields(): array {
    return ['label', 'status', 'id'];
  }

  /**
   * {@inheritdoc}
   */
  protected function sortValue(EntityInterface $entity, string $field): mixed {
    return match ($field) {
      'id' => mb_strtolower((string) $entity->id()),
      'status' => $entity instanceof FlowDropNodeCategoryInterface && $entity->status() ? 1 : 0,
      default => $this->traitSortValue($entity, $field),
    };
  }

  /**
   * {@inheritdoc}
   *
   * Consistent column order: Label, Status, Machine name.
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
      "status" => [
        "data" => $this->t("Status"),
        "field" => "status",
        "specifier" => "status",
      ],
      "id" => [
        "data" => $this->t("Machine name"),
        "field" => "id",
        "specifier" => "id",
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
    /** @var \Drupal\flowdrop_node_category\FlowDropNodeCategoryInterface $entity */
    $row["label"] = $this->cells->entityLink($entity);
    $row["status"] = $this->cells->enabled((bool) $entity->status());
    $row["id"] = $entity->id();
    /** @var array<string, mixed> $base */
    $base = parent::buildRow($entity);
    return $row + $base;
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

    return $build;
  }

  /**
   * {@inheritdoc}
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity the operations are for.
   * @param \Drupal\Core\Cache\CacheableMetadata|null $cacheability
   *   Cacheability metadata to add to when operations vary by context.
   *
   * @return array<string, mixed>
   *   The entity operations, keyed by operation id.
   */
  public function getDefaultOperations(EntityInterface $entity, ?CacheableMetadata $cacheability = NULL): array {
    $operations = [];

    $entityId = $entity->id();
    if (is_string($entityId)) {
      // Edit operation.
      $operations["edit"] = [
        "title" => $this->t("Edit"),
        "url" => Url::fromRoute("entity.flowdrop_node_category.edit_form", [
          "flowdrop_node_category" => $entityId,
        ]),
        "weight" => 10,
      ];

      // Delete operation.
      $operations["delete"] = [
        "title" => $this->t("Delete"),
        "url" => Url::fromRoute("entity.flowdrop_node_category.delete_form", [
          "flowdrop_node_category" => $entityId,
        ]),
        "weight" => 100,
      ];
    }

    return $operations;
  }

}
