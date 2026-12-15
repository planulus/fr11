<?php

declare(strict_types=1);

namespace Drupal\flowdrop_stategraph;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityListBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\flowdrop\ListBuilder\FlowDropListBuilderTrait;
use Drupal\flowdrop\ListBuilder\ListCells;
use Drupal\flowdrop_stategraph\Entity\FlowDropStateCheckpointInterface;
use Drupal\flowdrop_stategraph\Form\CheckpointFilterForm;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * List builder for StateGraph checkpoints.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class StateCheckpointListBuilder extends EntityListBuilder {

  use FlowDropListBuilderTrait;

  /**
   * Checkpoints per page.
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
   * Constructs a new StateCheckpointListBuilder.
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
    return ['id', 'thread_id', 'node_id', 'created'];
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
      'thread_id' => [
        'data' => $this->t('Thread'),
        'field' => 'thread_id',
        'specifier' => 'thread_id',
      ],
      'node_id' => [
        'data' => $this->t('Node'),
        'field' => 'node_id',
        'specifier' => 'node_id',
      ],
      'created' => [
        'data' => $this->t('Created'),
        'field' => 'created',
        'specifier' => 'created',
        'sort' => 'desc',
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
    if (!$entity instanceof FlowDropStateCheckpointInterface) {
      return self::stringKeyed(parent::buildRow($entity));
    }

    $threadId = $entity->getThreadId();
    $nodeId = $entity->getNodeId();
    $row = [
      'id' => [
        'data' => Link::createFromRoute((string) $entity->id(), 'flowdrop_stategraph.checkpoint_view', [
          'checkpoint_id' => $entity->id(),
        ])->toRenderable(),
      ],
      'thread_id' => $threadId !== '' ? $threadId : $this->cells->empty(),
      'node_id' => $nodeId !== '' ? $nodeId : $this->cells->empty(),
      'created' => $this->cells->date($entity->getCreatedTime()),
    ];
    return $row + self::stringKeyed(parent::buildRow($entity));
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
    $operations['view'] = [
      'title' => $this->t('View'),
      'weight' => -10,
      'url' => Url::fromRoute('flowdrop_stategraph.checkpoint_view', [
        'checkpoint_id' => $entity->id(),
      ]),
    ];
    return $operations;
  }

  /**
   * {@inheritdoc}
   */
  protected function applyFilters(QueryInterface $query, Request $request): void {
    $thread = $request->query->get('thread', '');
    if (is_string($thread) && $thread !== '') {
      $query->condition('thread_id', $thread);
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
    $form = $this->formBuilder->getForm(CheckpointFilterForm::class);
    return $form;
  }

  /**
   * Re-keys an array with string keys.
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
