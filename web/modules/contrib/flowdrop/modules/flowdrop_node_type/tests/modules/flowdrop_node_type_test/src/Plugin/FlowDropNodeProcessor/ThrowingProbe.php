<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type_test\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;

/**
 * Test processor whose schema discovery always throws.
 *
 * Exists to pin that NodeMetadataResolver swallows a metadata build failure:
 * the exception is logged, buildForNodeType() returns NULL, and the enrich
 * path serves the stored node unchanged instead of failing the request.
 */
#[FlowDropNodeProcessor(
  id: "throwing_probe",
  label: new TranslatableMarkup("Throwing Probe"),
  description: "Throws on schema discovery (test only)",
  version: "1.0.0"
)]
class ThrowingProbe extends AbstractFlowDropNodeProcessor {

  /**
   * {@inheritdoc}
   */
  public function process(ParameterBagInterface $params): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    throw new \RuntimeException('Schema discovery failure (test only).');
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    return [
      "type" => "object",
      "properties" => [],
    ];
  }

}
