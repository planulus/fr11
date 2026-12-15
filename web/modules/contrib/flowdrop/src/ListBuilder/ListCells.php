<?php

declare(strict_types=1);

namespace Drupal\flowdrop\ListBuilder;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\flowdrop\Utility\RunPresenter;

/**
 * Renders the table cells every FlowDrop admin list shares.
 *
 * One status chip, one workflow link, one date format and one empty marker,
 * so a pipeline's status, a session's workflow and a job's date look the same
 * on every list. Each method returns a table cell (an array with "data").
 *
 * The service is not shared: every list builder or form gets its own instance,
 * so the memo of loaded entities lives only as long as one list render.
 *
 * @internal
 */
final class ListCells {

  use StringTranslationTrait;

  /**
   * The route a workflow name links to.
   */
  public const string WORKFLOW_ROUTE = 'flowdrop.workflow.editor';

  /**
   * Loaded entities, keyed by entity type and id; FALSE when missing.
   *
   * @var array<string, array<string, \Drupal\Core\Entity\EntityInterface|false>>
   */
  private array $loaded = [];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * A status chip for a run, session, snapshot or interrupt status.
   *
   * @param string $status
   *   The stored status, such as "completed" or "awaiting_input".
   *
   * @return array<string, mixed>
   *   The table cell.
   */
  public function status(string $status): array {
    if ($status === '') {
      return $this->empty();
    }
    $badge = RunPresenter::statusBadge($status);
    return ['data' => $this->pill($badge['label'], $badge['variant'])];
  }

  /**
   * An on/off chip, such as Enabled/Disabled.
   *
   * @param bool $on
   *   Whether the thing is on.
   * @param string|null $onLabel
   *   The label when on; "Enabled" when NULL.
   * @param string|null $offLabel
   *   The label when off; "Disabled" when NULL.
   *
   * @return array<string, mixed>
   *   The table cell.
   */
  public function enabled(bool $on, ?string $onLabel = NULL, ?string $offLabel = NULL): array {
    $label = $on
      ? ($onLabel ?? (string) $this->t('Enabled'))
      : ($offLabel ?? (string) $this->t('Disabled'));
    return ['data' => $this->pill($label, $on ? 'success' : 'neutral')];
  }

  /**
   * A workflow's label, linked to its visual editor.
   *
   * Linked only when the viewer may update the workflow (the editor needs
   * it); a plain label otherwise. An empty id prints the empty marker; an id
   * whose workflow is gone prints a "Deleted" chip and the id.
   *
   * @param string $workflowId
   *   The workflow id.
   *
   * @return array<string, mixed>
   *   The table cell.
   */
  public function workflow(string $workflowId): array {
    return $this->entityRef('flowdrop_workflow', $workflowId, self::WORKFLOW_ROUTE);
  }

  /**
   * A referenced entity's label, linked when the viewer may update it.
   *
   * @param string $entityTypeId
   *   The referenced entity type.
   * @param string $id
   *   The referenced entity id.
   * @param string|null $routeName
   *   The route to link to, taking the entity as its one parameter (named
   *   after the entity type). NULL links to the entity's edit form.
   *
   * @return array<string, mixed>
   *   The table cell.
   */
  public function entityRef(string $entityTypeId, string $id, ?string $routeName = NULL): array {
    if ($id === '') {
      return $this->empty();
    }

    $entity = $this->entity($entityTypeId, $id);
    if ($entity === NULL) {
      return [
        'data' => [
          'pill' => $this->pill((string) $this->t('Deleted'), 'error'),
          'id' => [
            '#type' => 'html_tag',
            '#tag' => 'code',
            '#value' => $id,
            '#prefix' => ' ',
          ],
          // A workflow saved under this id later must clear the cell.
          '#cache' => ['tags' => [$entityTypeId . '_list']],
        ],
      ];
    }

    return $this->entityLink($entity, $routeName);
  }

  /**
   * An already loaded entity's label, linked when the viewer may update it.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity.
   * @param string|null $routeName
   *   The route to link to, taking the entity as its one parameter (named
   *   after the entity type). NULL links to the entity's edit form.
   *
   * @return array<string, mixed>
   *   The table cell.
   */
  public function entityLink(EntityInterface $entity, ?string $routeName = NULL): array {
    $entityTypeId = $entity->getEntityTypeId();
    $access = $entity->access('update', NULL, TRUE);
    $cacheability = CacheableMetadata::createFromObject($access)->addCacheableDependency($entity);
    $url = $routeName !== NULL
      ? Url::fromRoute($routeName, [$entityTypeId => $entity->id()])
      : ($entity->hasLinkTemplate('edit-form') ? $entity->toUrl('edit-form') : NULL);

    $data = $access->isAllowed() && $url !== NULL
      ? ['#type' => 'link', '#title' => $entity->label(), '#url' => $url]
      : ['#plain_text' => (string) $entity->label()];
    $cacheability->applyTo($data);
    return ['data' => $data];
  }

  /**
   * A timestamp in the site's short format and the viewer's time zone.
   *
   * @param int|string|null $timestamp
   *   The timestamp; NULL, 0 and non-numeric values print the empty marker.
   *
   * @return array<string, mixed>
   *   The table cell.
   */
  public function date(int|string|null $timestamp): array {
    if (!is_numeric($timestamp) || (int) $timestamp <= 0) {
      return $this->empty();
    }
    return [
      'data' => [
        '#markup' => $this->dateFormatter->format((int) $timestamp, 'short'),
        // Formatted in the viewer's time zone.
        '#cache' => ['contexts' => ['timezone']],
      ],
    ];
  }

  /**
   * The marker for a cell with nothing in it.
   *
   * @return array<string, mixed>
   *   The table cell.
   */
  public function empty(): array {
    return ['data' => ['#markup' => '—']];
  }

  /**
   * Loads referenced entities in one query ahead of the rows that need them.
   *
   * @param string $entityTypeId
   *   The entity type.
   * @param array<int|string> $ids
   *   The ids; empty ones are skipped.
   */
  public function preload(string $entityTypeId, array $ids): void {
    $ids = array_values(array_unique(array_filter(array_map('strval', $ids), static fn (string $id): bool => $id !== '')));
    $missing = array_values(array_diff($ids, array_keys($this->loaded[$entityTypeId] ?? [])));
    if ($missing === [] || !$this->entityTypeManager->hasDefinition($entityTypeId)) {
      return;
    }
    $entities = $this->entityTypeManager->getStorage($entityTypeId)->loadMultiple($missing);
    foreach ($missing as $id) {
      $this->loaded[$entityTypeId][$id] = $entities[$id] ?? FALSE;
    }
  }

  /**
   * Loads one referenced entity through this instance's memo.
   *
   * @param string $entityTypeId
   *   The entity type.
   * @param string $id
   *   The id.
   *
   * @return \Drupal\Core\Entity\EntityInterface|null
   *   The entity, or NULL when it does not exist.
   */
  public function entity(string $entityTypeId, string $id): ?EntityInterface {
    $this->preload($entityTypeId, [$id]);
    $entity = $this->loaded[$entityTypeId][$id] ?? FALSE;
    return $entity === FALSE ? NULL : $entity;
  }

  /**
   * The small soft pill every list uses.
   *
   * @param string $label
   *   The label.
   * @param string $variant
   *   The pill variant.
   *
   * @return array<string, mixed>
   *   The component render array.
   */
  private function pill(string $label, string $variant): array {
    return [
      '#type' => 'component',
      '#component' => 'flowdrop_ui_components:pill',
      '#props' => [
        'label' => $label,
        'variant' => $variant,
        'style' => 'soft',
        'size' => 'sm',
      ],
    ];
  }

}
