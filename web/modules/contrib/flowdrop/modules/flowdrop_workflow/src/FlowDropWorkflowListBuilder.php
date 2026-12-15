<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\Entity\ConfigEntityListBuilder;
use Drupal\Core\Entity\EntityAccessControlHandlerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Pager\PagerManagerInterface;
use Drupal\Core\Url;
use Drupal\flowdrop\ListBuilder\FlowDropConfigListBuilderTrait;
use Drupal\flowdrop\ListBuilder\ListCells;
use Drupal\flowdrop_workflow\Form\WorkflowFilterForm;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Provides a listing of FlowDropWorkflow entities.
 *
 * Features sortable table headers with default sorting by changed date
 * (newest first). Supports pagination for large datasets.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class FlowDropWorkflowListBuilder extends ConfigEntityListBuilder {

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
   * Constructs a new FlowDropWorkflowListBuilder object.
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface $entity_type
   *   The entity type definition.
   * @param \Drupal\Core\Entity\EntityStorageInterface $storage
   *   The entity storage class.
   * @param \Drupal\Core\Pager\PagerManagerInterface $pagerManager
   *   The pager manager service.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler service.
   * @param \Drupal\Core\Form\FormBuilderInterface $formBuilder
   *   The form builder.
   * @param \Drupal\Core\Entity\EntityAccessControlHandlerInterface $accessHandler
   *   The workflow access control handler, used for create access checks.
   * @param \Drupal\flowdrop\ListBuilder\ListCells $cells
   *   The shared table cell renderers.
   */
  public function __construct(
    EntityTypeInterface $entity_type,
    EntityStorageInterface $storage,
    protected PagerManagerInterface $pagerManager,
    protected RequestStack $requestStack,
    ModuleHandlerInterface $moduleHandler,
    protected FormBuilderInterface $formBuilder,
    protected EntityAccessControlHandlerInterface $accessHandler,
    protected ListCells $cells,
  ) {
    parent::__construct($entity_type, $storage);
    $this->moduleHandler = $moduleHandler;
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
      $container->get('module_handler'),
      $container->get('form_builder'),
      $entity_type_manager->getAccessControlHandler($entity_type->id()),
      $container->get('flowdrop.list_cells'),
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function getSortableFields(): array {
    return ['label', 'status', 'description', 'nodes', 'created', 'changed'];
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
    if ($searchFilter !== '') {
      $entities = array_filter($entities, static function ($e) use ($searchFilter): bool {
        /** @var \Drupal\flowdrop_workflow\FlowDropWorkflowInterface $e */
        return self::matchesSearch($searchFilter, [$e->getLabel(), (string) $e->id(), $e->getDescription()]);
      });
    }

    $statusFilter = $request->query->get('status', '');
    if ($statusFilter === 'enabled') {
      $entities = array_filter($entities, static function ($e): bool {
        /** @var \Drupal\flowdrop_workflow\FlowDropWorkflowInterface $e */
        return (bool) $e->status();
      });
    }
    elseif ($statusFilter === 'disabled') {
      $entities = array_filter($entities, static function ($e): bool {
        /** @var \Drupal\flowdrop_workflow\FlowDropWorkflowInterface $e */
        return !$e->status();
      });
    }
    return $entities;
  }

  /**
   * {@inheritdoc}
   */
  protected function sortValue(EntityInterface $entity, string $field): mixed {
    /** @var \Drupal\flowdrop_workflow\FlowDropWorkflowInterface $entity */
    return match ($field) {
      'description' => mb_strtolower($entity->getDescription()),
      'nodes' => count($entity->getNodes()),
      'status' => $entity->status() ? 1 : 0,
      'created' => $entity->getCreated(),
      'changed' => $entity->getChanged(),
      default => $this->traitSortValue($entity, $field),
    };
  }

  /**
   * {@inheritdoc}
   *
   * Consistent column order: Label, Status, Description, Nodes, Created,
   * Updated.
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
      "description" => [
        "data" => $this->t("Description"),
        "field" => "description",
        "specifier" => "description",
      ],
      "nodes" => [
        "data" => $this->t("Nodes"),
        "field" => "nodes",
        "specifier" => "nodes",
      ],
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
    /** @var array<string, array<string, mixed>> $parent_header */
    $parent_header = parent::buildHeader();
    return $header + $parent_header;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   An array of row data for the entity.
   */
  public function buildRow(EntityInterface $entity): array {
    /** @var \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow $entity */
    $row["label"] = $this->cells->entityLink($entity, ListCells::WORKFLOW_ROUTE);
    $row["status"] = $this->cells->enabled((bool) $entity->status());
    $row["description"] = $entity->getDescription() !== '' ? $entity->getDescription() : $this->cells->empty();
    $row["nodes"] = count($entity->getNodes());
    $row["created"] = $this->cells->date($entity->getCreated());
    $row["changed"] = $this->cells->date($entity->getChanged());
    /** @var array<string, mixed> $parent_row */
    $parent_row = parent::buildRow($entity);
    return $row + $parent_row;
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

    $filter_form = $this->formBuilder->getForm(WorkflowFilterForm::class);
    $filter_form["#weight"] = -10;
    $build["filter_form"] = $filter_form;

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
   * @return array<string, array<string, mixed>>
   *   An array of operation definitions.
   */
  public function getDefaultOperations(EntityInterface $entity, ?CacheableMetadata $cacheability = NULL): array {
    /** @var array<string, array<string, mixed>> $operations */
    $operations = parent::getDefaultOperations($entity, $cacheability);

    // Clarify the default entity edit link: it opens the settings form, as
    // opposed to the visual "FlowDrop Editor" canvas.
    if (isset($operations['edit'])) {
      $operations['edit']['title'] = $this->t('Edit settings');
      $operations['edit']['weight'] = 0;
    }

    // Add Editor link. The visual editor is an edit surface, so it follows
    // update access like the parent-provided edit operation.
    if ($entity->access('update')) {
      $operations['editor'] = [
        'title' => $this->t('FlowDrop Editor'),
        'weight' => -10,
        'url' => Url::fromRoute('flowdrop.workflow.editor', [
          'flowdrop_workflow' => $entity->id(),
        ]),
      ];
    }

    // Add Duplicate link, after Edit settings (0) and before Delete (100).
    // Duplicating reads the source graph and creates a new workflow, so it
    // mirrors the duplicate route's view + create requirement.
    if ($entity->access('view') && $this->accessHandler->createAccess()) {
      $operations['duplicate'] = [
        'title' => $this->t('Duplicate'),
        'weight' => 15,
        'url' => Url::fromRoute('flowdrop.workflow.duplicate', [
          'flowdrop_workflow' => $entity->id(),
        ]),
      ];
    }

    // Add Doctor link. The doctor diagnoses and repairs the stored workflow,
    // so it follows update access like the editor and the settings form.
    if ($entity->access('update')) {
      $operations['doctor'] = [
        'title' => $this->t('Doctor'),
        'weight' => 20,
        'url' => Url::fromRoute('flowdrop.workflow.doctor', [
          'flowdrop_workflow' => $entity->id(),
        ]),
      ];
    }

    // Add Pipelines link (only if the pipeline module is enabled). The route
    // is permission-gated on pipeline view access, which is independent of
    // workflow access, so defer to the URL's own access check rather than
    // re-deriving it here.
    if ($this->moduleHandler->moduleExists('flowdrop_pipeline')) {
      $pipelinesUrl = Url::fromRoute('flowdrop.workflow.pipelines', [
        'flowdrop_workflow' => $entity->id(),
      ]);
      $pipelinesAccess = $pipelinesUrl->access(NULL, TRUE);
      $cacheability?->addCacheableDependency($pipelinesAccess);
      if ($pipelinesAccess->isAllowed()) {
        $operations['pipelines'] = [
          'title' => $this->t('Show Pipelines'),
          'weight' => 6,
          'url' => $pipelinesUrl,
        ];
      }
    }

    // Add Playground link (only if the playground module is enabled).
    if ($this->moduleHandler->moduleExists('flowdrop_playground')) {
      $operations['playground'] = [
        'title' => $this->t('Playground Sessions'),
        'weight' => 5,
        'url' => Url::fromRoute('flowdrop_playground.workflow.sessions', [
          'flowdrop_workflow' => $entity->id(),
        ]),
      ];
    }

    return $operations;
  }

}
