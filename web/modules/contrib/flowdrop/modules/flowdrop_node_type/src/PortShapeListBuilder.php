<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type;

use Drupal\Core\Config\Entity\ConfigEntityListBuilder;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\flowdrop\ListBuilder\ListCells;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lists the declared port shapes.
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
final class PortShapeListBuilder extends ConfigEntityListBuilder {

  /**
   * The shared table cell renderers.
   *
   * @var \Drupal\flowdrop\ListBuilder\ListCells
   */
  protected ListCells $cells;

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    $instance = parent::createInstance($container, $entity_type);
    $instance->cells = $container->get('flowdrop.list_cells');
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The header row.
   */
  public function buildHeader(): array {
    /** @var array<string, mixed> $header */
    $header = parent::buildHeader();

    return [
      'label' => $this->t('Shape'),
      'id' => $this->t('Lane id'),
      'category' => $this->t('Category'),
      'schema' => $this->t('Declares'),
      'widens' => $this->t('Widens into'),
      'enabled' => $this->t('Offered'),
    ] + $header;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The table row.
   */
  public function buildRow(EntityInterface $entity): array {
    /** @var array<string, mixed> $operations */
    $operations = parent::buildRow($entity);
    if (!$entity instanceof PortShapeInterface) {
      return $operations;
    }

    $schema = $entity->getSchema();
    $type = $schema['type'] ?? NULL;
    $properties = $schema['properties'] ?? NULL;
    $fieldCount = is_array($properties) ? count($properties) : 0;

    // The lane id is what an author writes in `x-data-type`, so it earns a
    // column of its own rather than living in a tooltip.
    $row = [
      'label' => $entity->label(),
      'id' => ['#markup' => '<code>' . $entity->id() . '</code>'],
      'category' => $entity->getCategory() !== '' ? $entity->getCategory() : $this->t('inherited'),
      'schema' => match (TRUE) {
        !is_string($type) => $this->t('nothing — names the lane only'),
        $fieldCount > 0 => $this->t('@type, @count field(s)', [
          '@type' => $type,
          '@count' => $fieldCount,
        ]),
        default => $type,
      },
      // The derived widenings (json, mixed) are not listed: every shape has
      // them, so printing them on every row says nothing about the row.
      'widens' => implode(', ', array_column($entity->getCompatibility(), 'to')) ?: $this->t('derived only'),
      'enabled' => $this->cells->enabled($entity->isEnabled(), (string) $this->t('Offered'), (string) $this->t('Not offered')),
    ];

    return $row + $operations;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The render array.
   */
  public function render(): array {
    /** @var array<string, mixed> $build */
    $build = parent::render();
    $build['description'] = [
      '#weight' => -10,
      '#markup' => '<p>' . $this->t('A port shape names a data type a port may carry — an <code>Order</code>, a <code>User</code> — and decides what may be wired into it. A port declares one by naming the lane id in its <code>x-data-type</code>. Compatibility is by NAME, never by comparing schemas: a shape accepts its own lane, and widens one way into <code>json</code> and <code>mixed</code> so consumers that predate it keep working. Nothing validates a value against the schema yet.') . '</p>',
    ];
    return $build;
  }

}
