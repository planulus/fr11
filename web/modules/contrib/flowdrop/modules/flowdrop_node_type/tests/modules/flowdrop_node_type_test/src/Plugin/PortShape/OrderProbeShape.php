<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type_test\Plugin\PortShape;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop_node_type\Attribute\PortShape;
use Drupal\flowdrop_node_type\Plugin\PortShape\PortShapePluginBase;

/**
 * A code-declared domain shape, standing in for a contrib module's own.
 *
 * The plain case: everything is in the attribute and the class is empty.
 */
#[PortShape(
  id: 'order_probe',
  label: new TranslatableMarkup('Order (probe)'),
  description: 'A placed order with its line items.',
  schema: [
    'type' => 'object',
    'required' => ['id', 'total'],
    'properties' => [
      'id' => ['type' => 'string'],
      'total' => ['type' => 'number'],
    ],
  ],
  color: 'var(--fd-node-amber)',
  category: 'complex',
  compatibility: [
    [
      'to' => 'invoice_draft_probe',
      'reason' => 'An order is accepted where a draft invoice is expected; the consumer re-reads the overlapping fields.',
    ],
  ],
)]
final class OrderProbeShape extends PortShapePluginBase {}
