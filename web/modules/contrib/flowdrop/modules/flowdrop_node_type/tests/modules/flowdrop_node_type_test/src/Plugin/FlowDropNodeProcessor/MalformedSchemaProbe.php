<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type_test\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;

/**
 * Test processor whose parameter schema loads but has no properties map.
 *
 * The degraded sibling of ThrowingProbe: nothing throws, yet the schema is
 * unusable for classifying stored parameter rows — a parameterless plugin
 * declares `properties: []`, so an ABSENT map is a broken plugin, not an
 * empty one. Exists to pin that the node-type form treats it exactly like a
 * schema that failed to load (SCH-33).
 */
#[FlowDropNodeProcessor(
  id: "malformed_schema_probe",
  label: new TranslatableMarkup("Malformed Schema Probe"),
  description: "Loads a schema without a properties map (test only)",
  version: "1.0.0"
)]
class MalformedSchemaProbe extends AbstractFlowDropNodeProcessor {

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
    // @phpstan-ignore-next-line return.type — deliberately violating the schema shape; the missing properties map IS the probe.
    return [
      "type" => "object",
    ];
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
