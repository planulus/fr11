<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityListBuilder;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Url;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\flowdrop\ListBuilder\FlowDropListBuilderTrait;
use Drupal\flowdrop\ListBuilder\ListCells;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineJobLookupInterface;
use Drupal\flowdrop_pipeline\Form\PipelineFilterForm;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Provides a list controller for the flowdrop pipeline entity type.
 *
 * Features sortable table headers with default sorting by changed date
 * (newest first). Displays workflow reference and execution status.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class FlowDropPipelineListBuilder extends EntityListBuilder {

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
   * Workflow id to scope the list to, or NULL for the global (all) list.
   *
   * When set, the list is filtered to this workflow and the Workflow column
   * and filter are hidden (they would be redundant).
   *
   * @var string|null
   */
  protected ?string $contextWorkflowId = NULL;

  /**
   * Scopes the list to a single workflow.
   *
   * @param string $workflow_id
   *   The workflow id.
   *
   * @return $this
   */
  public function setContextWorkflowId(string $workflow_id): static {
    $this->contextWorkflowId = $workflow_id;
    return $this;
  }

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
    return ["id", "label", "status", "workflow_id", "created", "changed"];
  }

  /**
   * {@inheritdoc}
   *
   * Consistent column order: Label, Status, Workflow, Owner, Created, Updated.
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
    ];

    // The Workflow column is redundant when the list is scoped to one workflow.
    if ($this->contextWorkflowId === NULL) {
      $header["workflow"] = [
        "data" => $this->t("Workflow"),
        "field" => "workflow_id",
        "specifier" => "workflow_id",
      ];
    }

    $header += [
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
   * Adds a Re-run operation for pipelines in a terminal state.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity the operations are for.
   * @param \Drupal\Core\Cache\CacheableMetadata|null $cacheability
   *   Cacheability metadata to add to when operations vary by context.
   *
   * @return array<string, mixed>
   *   Operation links keyed by operation name.
   */
  public function getDefaultOperations(EntityInterface $entity, ?CacheableMetadata $cacheability = NULL): array {
    /** @var array<string, mixed> $operations */
    $operations = parent::getDefaultOperations($entity, $cacheability);

    /** @var \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $entity */
    $terminalStatuses = [
      PipelineStatus::Completed->value,
      PipelineStatus::Failed->value,
      PipelineStatus::Cancelled->value,
    ];

    // One access check, with its cacheability, for both operations: a denial
    // is cached per permissions too.
    $updateAccess = $entity->access('update', NULL, TRUE);
    $cacheability?->addCacheableDependency($updateAccess);
    $canUpdate = $updateAccess->isAllowed();

    if (in_array($entity->getStatus(), $terminalStatuses, TRUE) && $canUpdate) {
      $operations['rerun'] = [
        'title' => $this->t('Re-run'),
        'url' => Url::fromRoute('flowdrop.pipeline.rerun', [
          'flowdrop_pipeline' => $entity->id(),
        ]),
        'weight' => 20,
      ];
    }

    // Generate/Clear jobs: both open a confirm form (the mutation is on its
    // token-protected POST). "Has jobs" reads the pipeline's own job_id
    // field, which loads with the entity: no job is loaded and no query runs
    // per row. Each route's own access is honoured and cached.
    if ($canUpdate) {
      $hasJobs = $entity instanceof FlowDropPipelineJobLookupInterface
        ? $entity->getJobIds() !== []
        : $entity->getJobs() !== [];
      $jobOperation = $hasJobs ? 'clear_jobs' : 'generate_jobs';
      $url = Url::fromRoute('flowdrop.pipeline.' . $jobOperation, [
        'flowdrop_pipeline' => $entity->id(),
      ]);
      $access = $url->access(NULL, TRUE);
      $cacheability?->addCacheableDependency($access);
      if ($access->isAllowed()) {
        $operations[$jobOperation] = [
          'title' => $hasJobs ? $this->t('Clear jobs') : $this->t('Generate jobs'),
          'url' => $url,
          'weight' => $hasJobs ? 31 : 30,
        ];
      }
    }

    return $operations;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   An array of row data for the entity.
   */
  public function buildRow(EntityInterface $entity): array {
    /** @var \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $entity */
    $row["label"] = $entity->toLink();
    $row["status"] = $this->cells->status($entity->getStatus());
    if ($this->contextWorkflowId === NULL) {
      $row["workflow"] = $this->cells->workflow($entity->getWorkflowId());
    }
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
   * Loads the workflows of the page's rows in one query.
   *
   * @return array<\Drupal\Core\Entity\EntityInterface>
   *   The entities of the current page.
   */
  public function load(): array {
    $entities = parent::load();
    $ids = [];
    foreach ($entities as $entity) {
      /** @var \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $entity */
      $ids[] = $entity->getWorkflowId();
    }
    $this->cells->preload('flowdrop_workflow', $ids);
    return $entities;
  }

  /**
   * {@inheritdoc}
   *
   * A scoped list always filters by its context workflow and ignores the
   * workflow query param.
   */
  protected function applyFilters(QueryInterface $query, Request $request): void {
    $workflow = $this->contextWorkflowId ?? $request->query->get('workflow', '');
    $status = $request->query->get('status', '');
    $dateFrom = $request->query->get('date_from', '');
    $dateTo = $request->query->get('date_to', '');

    if (!empty($workflow)) {
      $query->condition('workflow_id', $workflow);
    }
    if (!empty($status)) {
      $query->condition('status', $status);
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
   * In a workflow-scoped list the Workflow filter is hidden (the route fixes
   * it).
   *
   * @return array<string, mixed>
   *   The filter form.
   */
  protected function filterForm(): array {
    /** @var array<string, mixed> $form */
    $form = $this->formBuilder->getForm(
      PipelineFilterForm::class,
      $this->contextWorkflowId !== NULL,
    );
    return $form;
  }

}
