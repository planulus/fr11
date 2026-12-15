<?php

declare(strict_types=1);

namespace Drupal\flowdrop_job;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityListBuilder;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\flowdrop\ListBuilder\FlowDropListBuilderTrait;
use Drupal\flowdrop\ListBuilder\ListCells;
use Drupal\flowdrop_job\Form\JobFilterForm;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Provides a list controller for the flowdrop job entity type.
 *
 * Features sortable table headers with default sorting by changed date
 * (newest first). Displays node type reference and execution status.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class FlowDropJobListBuilder extends EntityListBuilder {

  use FlowDropListBuilderTrait;

  /**
   * The shared table cell renderers.
   *
   * @var \Drupal\flowdrop\ListBuilder\ListCells
   */
  protected ListCells $cells;

  /**
   * The form builder.
   *
   * @var \Drupal\Core\Form\FormBuilderInterface
   */
  protected FormBuilderInterface $formBuilder;

  /**
   * {@inheritdoc}
   */
  public static function createInstance(
    ContainerInterface $container,
    EntityTypeInterface $entity_type,
  ): static {
    $instance = new static(
      $entity_type,
      $container->get("entity_type.manager")->getStorage($entity_type->id()),
    );
    $instance->cells = $container->get("flowdrop.list_cells");
    $instance->requestStack = $container->get("request_stack");
    $instance->formBuilder = $container->get("form_builder");
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function getSortableFields(): array {
    return ["id", "label", "status", "node_type_id", "priority", "created", "changed"];
  }

  /**
   * {@inheritdoc}
   *
   * Consistent column order: Label, Status, Node type, Priority, Owner,
   * Created, Updated.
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
      ],
      "status" => [
        "data" => $this->t("Status"),
        "field" => "status",
        "specifier" => "status",
      ],
      "node_type" => [
        "data" => $this->t("Node type"),
        "field" => "node_type_id",
        "specifier" => "node_type_id",
      ],
      "priority" => [
        "data" => $this->t("Priority"),
        "field" => "priority",
        "specifier" => "priority",
      ],
      "uid" => ["data" => $this->t("Owner")],
      "created" => [
        "data" => $this->t("Created"),
        "field" => "created",
        "specifier" => "created",
      ],
      "changed" => [
        "data" => $this->t("Updated"),
        "field" => "changed",
        "specifier" => "changed",
        "sort" => "desc",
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
   *   An array of row data for the entity.
   */
  public function buildRow(EntityInterface $entity): array {
    /** @var \Drupal\flowdrop_job\FlowDropJobInterface $entity */
    $row["label"] = $entity->toLink();
    $row["status"] = $this->cells->status($entity->getStatus());
    $row["node_type"] = $this->cells->entityRef("flowdrop_node_type", (string) ($entity->get("node_type_id")->target_id ?? ""));
    $row["priority"] = $entity->getPriority();
    $usernameOptions = [
      "label" => "hidden",
    ];
    $row["uid"] = ["data" => $entity->get("uid")->view($usernameOptions)];
    $row["created"] = $this->cells->date($this->timestamp($entity, "created"));
    $row["changed"] = $this->cells->date($this->timestamp($entity, "changed"));
    /** @var array<string, mixed> $parentRow */
    $parentRow = parent::buildRow($entity);
    return $row + $parentRow;
  }

  /**
   * Reads a timestamp field as an integer.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity.
   * @param string $field
   *   The timestamp field name.
   *
   * @return int
   *   The timestamp, or 0 when unset.
   */
  private function timestamp(EntityInterface $entity, string $field): int {
    $value = $entity instanceof FieldableEntityInterface ? $entity->get($field)->value : NULL;
    return is_numeric($value) ? (int) $value : 0;
  }

  /**
   * {@inheritdoc}
   *
   * Loads the node types of the page's rows in one query.
   *
   * @return array<\Drupal\Core\Entity\EntityInterface>
   *   The entities of the current page.
   */
  public function load(): array {
    $entities = parent::load();
    $ids = [];
    foreach ($entities as $entity) {
      if ($entity instanceof FlowDropJobInterface) {
        $ids[] = (string) ($entity->get("node_type_id")->target_id ?? "");
      }
    }
    $this->cells->preload('flowdrop_node_type', $ids);
    return $entities;
  }

  /**
   * {@inheritdoc}
   */
  protected function applyFilters(QueryInterface $query, Request $request): void {
    $nodeType = $request->query->get('node_type', '');
    $status = $request->query->get('status', '');
    $dateFrom = $request->query->get('date_from', '');
    $dateTo = $request->query->get('date_to', '');

    if (!empty($status)) {
      $query->condition('status', $status);
    }
    if (!empty($nodeType)) {
      $query->condition('node_type_id', $nodeType);
    }
    if (!empty($dateFrom)) {
      $query->condition('created', strtotime($dateFrom), '>=');
    }
    if (!empty($dateTo)) {
      $query->condition('created', strtotime($dateTo . ' 23:59:59'), '<=');
    }
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The filter form.
   */
  protected function filterForm(): array {
    /** @var array<string, mixed> $form */
    $form = $this->formBuilder->getForm(JobFilterForm::class);
    return $form;
  }

}
