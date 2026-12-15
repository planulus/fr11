<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type_test\Plugin\PortShape;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop_node_type\Attribute\PortShape;
use Drupal\flowdrop_node_type\Plugin\PortShape\PortShapePluginBase;

/**
 * The target of OrderProbeShape's declared widening.
 */
#[PortShape(
  id: 'invoice_draft_probe',
  label: new TranslatableMarkup('Draft Invoice (probe)'),
  description: 'An invoice that has not been issued yet.',
)]
final class InvoiceDraftProbeShape extends PortShapePluginBase {}
