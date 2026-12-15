<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type_test\Plugin\PortShape;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop_node_type\Attribute\PortShape;
use Drupal\flowdrop_node_type\Plugin\PortShape\PortShapePluginBase;
use Drupal\flowdrop_node_type_test\Plugin\Derivative\NodeTypeBackedShapeDeriver;

/**
 * One shape per node type entity, minted by a deriver.
 *
 * Stands in for the case the plugin type exists to serve: a contrib module
 * whose shapes are backed by entities it already owns — one per commerce order
 * type, one per content entity type, one per remote contract. The source of
 * truth is the entities, so nobody could have typed these into a form: they
 * appear and disappear as the entities do.
 *
 * The schema is COMPUTED rather than declared, which is the other half of the
 * same point.
 */
#[PortShape(
  id: 'node_type_backed',
  label: new TranslatableMarkup('Node type backed'),
  deriver: NodeTypeBackedShapeDeriver::class,
)]
final class NodeTypeBackedShape extends PortShapePluginBase {

  /**
   * {@inheritdoc}
   */
  public function schema(): array {
    $label = $this->values()['node_type_label'] ?? '';

    return [
      'type' => 'object',
      'title' => is_string($label) ? $label : '',
      'required' => ['node_type'],
      'properties' => [
        'node_type' => ['type' => 'string'],
      ],
    ];
  }

}
