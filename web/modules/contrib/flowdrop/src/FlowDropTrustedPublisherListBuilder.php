<?php

declare(strict_types=1);

namespace Drupal\flowdrop;

use Drupal\Core\Config\Entity\ConfigEntityListBuilder;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\flowdrop\ListBuilder\ListCells;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a listing of trusted workflow-bundle publishers.
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
final class FlowDropTrustedPublisherListBuilder extends ConfigEntityListBuilder {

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
   *   The table header.
   */
  public function buildHeader(): array {
    $header['label'] = $this->t('Publisher');
    $header['id'] = $this->t('Key ID');
    $header['enabled'] = $this->t('Status');
    /** @var array<string, mixed> $parentHeader */
    $parentHeader = parent::buildHeader();
    return $header + $parentHeader;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The table row.
   */
  public function buildRow(EntityInterface $entity): array {
    /** @var \Drupal\flowdrop\FlowDropTrustedPublisherInterface $entity */
    $row['label'] = $entity->label();
    $row['id'] = $entity->id();
    $row['enabled'] = $this->cells->enabled($entity->isEnabled());
    /** @var array<string, mixed> $parentRow */
    $parentRow = parent::buildRow($entity);
    return $row + $parentRow;
  }

}
