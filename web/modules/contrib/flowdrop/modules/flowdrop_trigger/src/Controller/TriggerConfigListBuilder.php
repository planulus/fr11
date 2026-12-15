<?php

declare(strict_types=1);

namespace Drupal\flowdrop_trigger\Controller;

use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\Entity\ConfigEntityListBuilder;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Pager\PagerManagerInterface;
use Drupal\Core\Url;
use Drupal\flowdrop\ListBuilder\FlowDropConfigListBuilderTrait;
use Drupal\flowdrop\ListBuilder\ListCells;
use Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface;
use Drupal\flowdrop_trigger\Form\TriggerConfigFilterForm;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * List builder for FlowDrop Trigger Configuration entities.
 *
 * Provides an admin list of all trigger configurations with status,
 * event type, workflow reference, and action links.
 * Features sortable table headers with default sorting by weight.
 * Supports pagination for large datasets.
 *
 * @internal This class is not part of the public API and may change without notice.
 *
 * @phpstan-import-type TriggerConditionsArray from \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface
 */
class TriggerConfigListBuilder extends ConfigEntityListBuilder {

  use FlowDropConfigListBuilderTrait {
    load as traitLoad;
    sortValue as traitSortValue;
  }

  /**
   * The number of entities to list per page.
   *
   * @var int
   */
  protected $limit = 50;

  /**
   * Constructs a new TriggerConfigListBuilder object.
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface $entity_type
   *   The entity type definition.
   * @param \Drupal\Core\Entity\EntityStorageInterface $storage
   *   The entity storage class.
   * @param \Drupal\flowdrop\ListBuilder\ListCells $cells
   *   The shared table cell renderers.
   * @param \Drupal\Core\Pager\PagerManagerInterface $pagerManager
   *   The pager manager service.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   * @param \Drupal\Core\Form\FormBuilderInterface $formBuilder
   *   The form builder.
   */
  public function __construct(
    EntityTypeInterface $entity_type,
    EntityStorageInterface $storage,
    protected ListCells $cells,
    protected PagerManagerInterface $pagerManager,
    protected RequestStack $requestStack,
    protected FormBuilderInterface $formBuilder,
  ) {
    parent::__construct($entity_type, $storage);
  }

  /**
   * {@inheritdoc}
   */
  public static function createInstance(
    ContainerInterface $container,
    EntityTypeInterface $entity_type,
  ): static {
    return new static(
      $entity_type,
      $container->get("entity_type.manager")->getStorage($entity_type->id()),
      $container->get("flowdrop.list_cells"),
      $container->get("pager.manager"),
      $container->get("request_stack"),
      $container->get("form_builder"),
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function getSortableFields(): array {
    return ['label', 'status', 'event_type', 'workflow', 'conditions', 'weight'];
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
    $workflowFilter = $request->query->get('workflow', '');
    $statusFilter = $request->query->get('status', '');

    if ($searchFilter !== '') {
      $entities = array_filter($entities, static function ($e) use ($searchFilter): bool {
        /** @var \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface $e */
        return self::matchesSearch($searchFilter, [
          (string) $e->label(),
          (string) $e->id(),
          $e->getDescription(),
          $e->getEventType(),
        ]);
      });
    }
    if (!empty($workflowFilter)) {
      $entities = array_filter($entities, static function ($e) use ($workflowFilter): bool {
        /** @var \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface $e */
        return $e->getWorkflowId() === $workflowFilter;
      });
    }
    if ($statusFilter === 'enabled') {
      $entities = array_filter($entities, static function ($e): bool {
        /** @var \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface $e */
        return (bool) $e->status();
      });
    }
    elseif ($statusFilter === 'disabled') {
      $entities = array_filter($entities, static function ($e): bool {
        /** @var \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface $e */
        return !$e->status();
      });
    }
    return $entities;
  }

  /**
   * {@inheritdoc}
   */
  protected function sortValue(EntityInterface $entity, string $field): mixed {
    if (!$entity instanceof FlowDropTriggerConfigInterface) {
      return $this->traitSortValue($entity, $field);
    }
    return match ($field) {
      'event_type' => mb_strtolower($entity->getEventType()),
      'workflow' => mb_strtolower($entity->getWorkflowId()),
      'conditions' => count($entity->getConditions()),
      'status' => $entity->status() ? 1 : 0,
      'weight' => $entity->getWeight(),
      default => $this->traitSortValue($entity, $field),
    };
  }

  /**
   * {@inheritdoc}
   *
   * @return array<int|string, \Drupal\Core\Entity\EntityInterface>
   *   The entities of the current page.
   */
  public function load(): array {
    $page = $this->traitLoad();
    $this->cells->preload('flowdrop_workflow', array_map(static fn (EntityInterface $e): string => $e instanceof FlowDropTriggerConfigInterface ? $e->getWorkflowId() : '', $page));
    return $page;
  }

  /**
   * {@inheritdoc}
   *
   * Consistent column order: Label, Status, Event type, Workflow,
   * Conditions, Weight.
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
      "event_type" => [
        "data" => $this->t("Event type"),
        "field" => "event_type",
        "specifier" => "event_type",
      ],
      "workflow" => [
        "data" => $this->t("Workflow"),
        "field" => "workflow",
        "specifier" => "workflow",
      ],
      "conditions" => [
        "data" => $this->t("Conditions"),
        "field" => "conditions",
        "specifier" => "conditions",
      ],
      "weight" => [
        "data" => $this->t("Weight"),
        "field" => "weight",
        "specifier" => "weight",
        "sort" => "asc",
      ],
    ];

    /** @var array<string, array<string, mixed>> $base */
    $base = parent::buildHeader();
    return $header + $base;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   A renderable array representing the row.
   */
  public function buildRow(EntityInterface $entity): array {
    if (!$entity instanceof FlowDropTriggerConfigInterface) {
      /** @var array<string, mixed> $row */
      $row = parent::buildRow($entity);
      return $row;
    }

    // Format conditions summary.
    $conditionsSummary = $this->formatConditions($entity->getConditions());

    $row = [
      "label" => $this->labelCell($entity),
      "status" => $this->cells->enabled((bool) $entity->status()),
      "event_type" => [
        "data" => [
          "#markup" => sprintf("<code>%s</code>", Html::escape($entity->getEventType())),
        ],
      ],
      "workflow" => $this->cells->workflow($entity->getWorkflowId()),
      "conditions" => [
        "data" => [
          "#markup" => Html::escape($conditionsSummary),
        ],
      ],
      "weight" => $entity->getWeight(),
    ];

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

    $build["filter_form"] = $this->formBuilder->getForm(TriggerConfigFilterForm::class);
    $build["filter_form"]["#weight"] = -15;

    // Add description.
    $build["description"] = [
      "#markup" => "<p>" . $this->t(
        "Trigger configurations define when workflows are executed in response to system events. Each trigger is linked to a specific node in a workflow."
      ) . "</p>",
      "#weight" => -10,
    ];

    // Add empty message.
    if (empty($this->load())) {
      $build["empty"] = [
        "#markup" => "<p>" . $this->t(
          "No trigger configurations found. Triggers are created automatically when you add a Trigger node to a workflow in the visual editor."
        ) . "</p>",
      ];
    }

    return $build;
  }

  /**
   * Builds the label cell, linked to the trigger's page when viewable.
   *
   * @param \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface $entity
   *   The trigger configuration.
   *
   * @return array<string, mixed>
   *   The table cell.
   */
  protected function labelCell(FlowDropTriggerConfigInterface $entity): array {
    $url = Url::fromRoute("flowdrop.trigger.view", [
      "flowdrop_trigger_config" => $entity->id(),
    ]);
    $access = $url->access(NULL, TRUE);
    $data = $access->isAllowed()
      ? ["#type" => "link", "#title" => (string) $entity->label(), "#url" => $url]
      : ["#plain_text" => (string) $entity->label()];
    CacheableMetadata::createFromObject($access)->applyTo($data);
    return ["data" => $data];
  }

  /**
   * Format conditions as a summary string.
   *
   * @param TriggerConditionsArray $conditions
   *   The conditions array.
   *
   * @return string
   *   Formatted summary.
   */
  protected function formatConditions(array $conditions): string {
    $parts = [];

    $entityTypes = $conditions["entity_types"] ?? [];
    if (!empty($entityTypes)) {
      $parts[] = sprintf("Types: %s", implode(", ", $entityTypes));
    }

    $bundles = $conditions["bundles"] ?? [];
    if (!empty($bundles)) {
      $parts[] = sprintf("Bundles: %s", implode(", ", $bundles));
    }

    $roles = $conditions["roles"] ?? [];
    if (!empty($roles)) {
      $parts[] = sprintf("Roles: %s", implode(", ", $roles));
    }

    if (empty($parts)) {
      return (string) $this->t("All");
    }

    return implode("; ", $parts);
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
   *   The array of operations.
   */
  public function getDefaultOperations(EntityInterface $entity, ?CacheableMetadata $cacheability = NULL): array {
    /** @var array<string, mixed> $operations */
    $operations = parent::getDefaultOperations($entity, $cacheability);

    // Add view operation using the custom route.
    $operations["view"] = [
      "title" => $this->t("View"),
      "url" => Url::fromRoute("flowdrop.trigger.view", [
        "flowdrop_trigger_config" => $entity->id(),
      ]),
      "weight" => -10,
    ];

    return $operations;
  }

}
