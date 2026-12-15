<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityListBuilder;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Link;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\flowdrop\ListBuilder\FlowDropListBuilderTrait;
use Drupal\flowdrop\ListBuilder\ListCells;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Form\SessionFilterForm;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Provides a list controller for session entities.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class FlowDropSessionListBuilder extends EntityListBuilder {

  use FlowDropListBuilderTrait {
    render as private renderList;
  }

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
   * Text shown when the list has no rows, or NULL for the default.
   *
   * @var \Drupal\Core\StringTranslation\TranslatableMarkup|string|null
   */
  protected TranslatableMarkup|string|null $emptyText = NULL;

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
   * Sets the text shown when the list has no rows.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|string $text
   *   The text.
   *
   * @return $this
   */
  public function setEmptyText(TranslatableMarkup|string $text): static {
    $this->emptyText = $text;
    return $this;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The render array for the list.
   */
  public function render(): array {
    $build = $this->renderList();
    if ($this->emptyText !== NULL && is_array($build['table'] ?? NULL)) {
      $build['table']['#empty'] = $this->emptyText;
    }
    return $build;
  }

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    $entity_type_manager = $container->get('entity_type.manager');
    $instance = new static(
      $entity_type,
      $entity_type_manager->getStorage($entity_type->id()),
    );
    $instance->cells = $container->get('flowdrop.list_cells');
    $instance->requestStack = $container->get('request_stack');
    $instance->formBuilder = $container->get('form_builder');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function getSortableFields(): array {
    return ['name', 'status', 'workflow_id', 'created', 'changed'];
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   An array of header columns.
   */
  public function buildHeader(): array {
    $header['name'] = [
      'data' => $this->t('Name'),
      'field' => 'name',
      'specifier' => 'name',
    ];
    // The Workflow column is redundant when the list is scoped to one workflow.
    if ($this->contextWorkflowId === NULL) {
      $header['workflow'] = [
        'data' => $this->t('Workflow'),
        'field' => 'workflow_id',
        'specifier' => 'workflow_id',
      ];
    }
    $header['status'] = [
      'data' => $this->t('Status'),
      'field' => 'status',
      'specifier' => 'status',
    ];
    $header['owner'] = [
      'data' => $this->t('Owner'),
    ];
    $header['created'] = [
      'data' => $this->t('Created'),
      'field' => 'created',
      'specifier' => 'created',
    ];
    $header['changed'] = [
      'data' => $this->t('Updated'),
      'field' => 'changed',
      'specifier' => 'changed',
      'sort' => 'desc',
    ];
    return $header + self::stringKeyed(parent::buildHeader());
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   A renderable array representing the row.
   */
  public function buildRow(EntityInterface $entity): array {
    if (!$entity instanceof FlowDropSessionInterface) {
      return self::stringKeyed(parent::buildRow($entity));
    }

    $owner = $entity->getOwner();

    // The session name is the primary link: it opens the session page. The
    // label carries the entity ID (e.g. "Calculator User #523") so the row is
    // unambiguous. Plain text when the user cannot view the session. Other
    // modules add their own ways in through hook_entity_operation().
    $label = $entity->getDisplayLabel();
    $url = $entity->toUrl();
    $row['name'] = $url->access()
      ? ['data' => Link::fromTextAndUrl($label, $url)->toRenderable()]
      : $label;
    if ($this->contextWorkflowId === NULL) {
      $row['workflow'] = $this->cells->workflow($entity->getWorkflowId());
    }
    $row['status'] = $this->cells->status($entity->getStatus());
    $row['owner'] = $owner !== NULL ? $owner->getDisplayName() : $this->t('Anonymous');
    $createdValue = $entity->get('created')->value;
    $row['created'] = $this->cells->date(is_numeric($createdValue) ? (int) $createdValue : 0);
    $row['changed'] = $this->cells->date((int) $entity->getChangedTime());

    return $row + self::stringKeyed(parent::buildRow($entity));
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
      if ($entity instanceof FlowDropSessionInterface) {
        $ids[] = $entity->getWorkflowId();
      }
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
      SessionFilterForm::class,
      $this->contextWorkflowId !== NULL,
    );
    return $form;
  }

  /**
   * Narrows a core-typed array to a string-keyed array.
   *
   * Byte-identical copy for well-formed input (numeric string keys are ints
   * in PHP either way); the core list builder methods are typed as plain
   * `array` only.
   *
   * @param array<mixed> $array
   *   The array to narrow.
   *
   * @return array<string, mixed>
   *   The string-keyed array.
   */
  private static function stringKeyed(array $array): array {
    $result = [];
    foreach ($array as $key => $value) {
      $result[(string) $key] = $value;
    }
    return $result;
  }

}
