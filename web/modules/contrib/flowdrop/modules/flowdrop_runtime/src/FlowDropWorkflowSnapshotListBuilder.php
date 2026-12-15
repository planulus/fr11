<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityListBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Url;
use Drupal\flowdrop\ListBuilder\FlowDropListBuilderTrait;
use Drupal\flowdrop\ListBuilder\ListCells;
use Drupal\flowdrop_orchestration\DTO\Snapshot\NodeSnapshot;
use Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface;
use Drupal\flowdrop_runtime\Form\WorkflowSnapshotFilterForm;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * List builder for FlowDrop Workflow Snapshot entities.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class FlowDropWorkflowSnapshotListBuilder extends EntityListBuilder {

  use FlowDropListBuilderTrait {
    render as traitRender;
  }

  /**
   * Snapshots per page.
   *
   * @var int
   */
  protected $limit = 50;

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
   * Constructs a new FlowDropWorkflowSnapshotListBuilder.
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface $entity_type
   *   The entity type definition.
   * @param \Drupal\Core\Entity\EntityStorageInterface $storage
   *   The entity storage.
   * @param \Drupal\flowdrop\ListBuilder\ListCells $cells
   *   The shared table cell renderers.
   */
  public function __construct(
    EntityTypeInterface $entity_type,
    EntityStorageInterface $storage,
    ListCells $cells,
  ) {
    parent::__construct($entity_type, $storage);
    $this->cells = $cells;
  }

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    $instance = new static(
      $entity_type,
      $container->get('entity_type.manager')->getStorage($entity_type->id()),
      $container->get('flowdrop.list_cells'),
    );
    $instance->formBuilder = $container->get('form_builder');
    $instance->requestStack = $container->get('request_stack');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function getSortableFields(): array {
    return ['id', 'workflow_id', 'snapshot_status', 'thread_id', 'created', 'changed'];
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   An array of header definitions.
   */
  public function buildHeader(): array {
    $header = [
      'id' => [
        'data' => $this->t('ID'),
        'field' => 'id',
        'specifier' => 'id',
      ],
      'workflow_id' => [
        'data' => $this->t('Workflow'),
        'field' => 'workflow_id',
        'specifier' => 'workflow_id',
      ],
      'status' => [
        'data' => $this->t('Status'),
        'field' => 'snapshot_status',
        'specifier' => 'snapshot_status',
      ],
      'thread_id' => [
        'data' => $this->t('Thread'),
        'field' => 'thread_id',
        'specifier' => 'thread_id',
      ],
      'nodes' => ['data' => $this->t('Nodes')],
      'created' => [
        'data' => $this->t('Created'),
        'field' => 'created',
        'specifier' => 'created',
        'sort' => 'desc',
      ],
      'changed' => [
        'data' => $this->t('Updated'),
        'field' => 'changed',
        'specifier' => 'changed',
      ],
    ];
    return $header + self::stringKeyed(parent::buildHeader());
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   An array of row values.
   */
  public function buildRow(EntityInterface $entity): array {
    if (!$entity instanceof FlowDropWorkflowSnapshotInterface) {
      return self::stringKeyed(parent::buildRow($entity));
    }

    // Count node states.
    $nodeStates = $entity->getNodeStates();
    $completed = 0;
    $total = count($nodeStates);
    foreach ($nodeStates as $nodeState) {
      if (($nodeState['status'] ?? '') === NodeSnapshot::STATUS_COMPLETED) {
        $completed++;
      }
    }

    $row = [
      'id' => $this->idCell($entity),
      'workflow_id' => $this->cells->workflow($entity->getWorkflowId()),
      'status' => $this->cells->status($entity->getSnapshotStatus()),
      'thread_id' => (string) $entity->getThreadId() !== '' ? $entity->getThreadId() : $this->cells->empty(),
      'nodes' => $this->t('@completed/@total completed', [
        '@completed' => $completed,
        '@total' => $total,
      ]),
      'created' => $this->cells->date(is_numeric($entity->get('created')->value) ? (int) $entity->get('created')->value : 0),
      'changed' => $this->cells->date((int) $entity->getChangedTime()),
    ];

    return $row + self::stringKeyed(parent::buildRow($entity));
  }

  /**
   * The ID cell: a link to the snapshot page when the viewer may open it.
   *
   * @param \Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface $entity
   *   The snapshot.
   *
   * @return array<string, mixed>
   *   The table cell.
   */
  private function idCell(FlowDropWorkflowSnapshotInterface $entity): array {
    $access = $entity->access('view', NULL, TRUE);
    $data = $access->isAllowed()
      ? $entity->toLink((string) $entity->id())->toRenderable()
      : ['#plain_text' => (string) $entity->id()];
    CacheableMetadata::createFromObject($access)->applyTo($data);
    return ['data' => $data];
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
      if ($entity instanceof FlowDropWorkflowSnapshotInterface) {
        $ids[] = $entity->getWorkflowId();
      }
    }
    $this->cells->preload('flowdrop_workflow', $ids);
    return $entities;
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
   *   An array of operation link definitions.
   */
  protected function getDefaultOperations(EntityInterface $entity, ?CacheableMetadata $cacheability = NULL): array {
    $operations = self::stringKeyed(parent::getDefaultOperations($entity, $cacheability));

    // Add view operation.
    $operations['view'] = [
      'title' => $this->t('View'),
      'weight' => -10,
      'url' => $entity->toUrl('canonical'),
    ];

    return $operations;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function render(): array {
    $build = self::stringKeyed($this->traitRender());
    if (is_array($build['filter_form'] ?? NULL)) {
      $build['filter_form']['#weight'] = -15;
    }

    // Add summary information.
    $build['summary'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['snapshot-summary']],
      '#cache' => ['contexts' => ['url.query_args']],
      '#weight' => -10,
    ];

    // The route's permission is "administer flowdrop_workflow_snapshot", and
    // the access handler allows every operation on every snapshot to its
    // holders, so the entity access check hides no row from anyone who sees
    // this list. The total is counted the same way as the list.
    $query = $this->getStorage()->getQuery()->accessCheck($this->checkEntityAccess());
    $total = $query->count()->execute();
    $total = is_numeric($total) ? (int) $total : 0;

    $request = $this->currentRequest();
    // Active exactly when applyFilters() applies at least one condition.
    $filtered = !empty($this->effectiveWorkflowId($request));
    foreach (['status', 'date_from', 'date_to'] as $key) {
      $filtered = $filtered || !empty($request->query->get($key));
    }
    $line = $filtered
      ? $this->formatPlural($total, '@shown of 1 snapshot', '@shown of @count snapshots', ['@shown' => $this->countFiltered()])
      : $this->t('Total snapshots: @count', ['@count' => $total]);

    $build['summary']['total'] = [
      '#markup' => '<p>' . $line . '</p>',
    ];

    // Add cleanup link.
    $build['actions'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['snapshot-actions']],
      '#weight' => -5,
    ];

    $build['actions']['cleanup'] = [
      '#type' => 'link',
      '#title' => $this->t('Cleanup old snapshots'),
      '#url' => Url::fromRoute('flowdrop_runtime.snapshot_cleanup'),
      '#attributes' => [
        'class' => ['button'],
      ],
    ];

    return $build;
  }

  /**
   * The workflow id the filter applies, from the current query.
   *
   * `workflow_id` is read until 3.0 so old links keep working.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return string
   *   The workflow id; empty when no workflow filter applies.
   */
  private function effectiveWorkflowId(Request $request): string {
    $value = $request->query->get('workflow', $request->query->get('workflow_id', ''));
    return is_scalar($value) ? (string) $value : '';
  }

  /**
   * {@inheritdoc}
   */
  protected function applyFilters(QueryInterface $query, Request $request): void {
    $workflowId = $this->effectiveWorkflowId($request);
    $status = $request->query->get('status', '');
    $dateFrom = $request->query->get('date_from', '');
    $dateTo = $request->query->get('date_to', '');

    if (!empty($workflowId)) {
      $query->condition('workflow_id', $workflowId);
    }
    if (!empty($status)) {
      $query->condition('snapshot_status', $status);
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
    $form = $this->formBuilder->getForm(WorkflowSnapshotFilterForm::class);
    return $form;
  }

  /**
   * Re-keys an array with string keys.
   *
   * Header, row, operation and render arrays are string-keyed by
   * construction; this exists to state that shape over the untyped arrays
   * the parent list builder returns.
   *
   * @param array<mixed> $values
   *   The raw array.
   *
   * @return array<string, mixed>
   *   The same array, typed with string keys.
   */
  private static function stringKeyed(array $values): array {
    $result = [];
    foreach ($values as $key => $item) {
      $result[(string) $key] = $item;
    }
    return $result;
  }

}
