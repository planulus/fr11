<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline;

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
 * Defines a class to build a listing of flowdrop pipeline type entities.
 *
 * Features sortable table headers with default sorting by label alphabetically.
 * Supports pagination for large datasets.
 *
 * @internal This class is not part of the public API and may change without notice.
 *
 * @see \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineType
 */
final class FlowDropPipelineTypeListBuilder extends ConfigEntityListBuilder {

  use FlowDropConfigListBuilderTrait;

  /**
   * The number of entities to list per page.
   *
   * @var int
   */
  protected $limit = 50;

  /**
   * Constructs a new FlowDropPipelineTypeListBuilder object.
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
    return ['label'];
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, array<string, mixed>>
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
    ];
    /** @var array<string, array<string, mixed>> $parentHeader */
    $parentHeader = parent::buildHeader();
    return $header + $parentHeader;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   A render array structure of fields for this entity.
   */
  public function buildRow(EntityInterface $entity): array {
    $row["label"] = $this->cells->entityLink($entity);
    /** @var array<string, mixed> $parentRow */
    $parentRow = parent::buildRow($entity);
    return $row + $parentRow;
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

    $table = $this->sortableTable($build["table"] ?? []);
    $table["#empty"] = $this->t(
      'No flowdrop pipeline types available. <a href=":link">Add flowdrop pipeline type</a>.',
      [":link" => Url::fromRoute("flowdrop.structure.pipeline_type.add")->toString()],
    );
    $build["table"] = $table;

    return $build;
  }

}
