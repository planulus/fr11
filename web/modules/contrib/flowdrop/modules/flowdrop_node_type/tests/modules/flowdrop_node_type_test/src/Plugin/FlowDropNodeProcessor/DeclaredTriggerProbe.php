<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type_test\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;

/**
 * Test processor declaring its own `trigger` input parameter.
 *
 * Exists to pin that the reserved trigger-input injection in
 * NodeMetadataResolver is skipped when the plugin already declares a `trigger`
 * parameter: the declared port must survive untouched (its own title, no
 * injected `x-port-order`) instead of being replaced or duplicated by the
 * reserved one.
 */
#[FlowDropNodeProcessor(
  id: "declared_trigger_probe",
  label: new TranslatableMarkup("Declared Trigger Probe"),
  description: "Declares its own trigger input parameter (test only)",
  version: "1.0.0"
)]
class DeclaredTriggerProbe extends AbstractFlowDropNodeProcessor {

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
    return [
      "type" => "object",
      "properties" => [
        "trigger" => [
          "x-data-type" => "trigger",
          "title" => "Custom Trigger",
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    return [
      "type" => "object",
      "properties" => [
        "result" => ["type" => "string"],
      ],
    ];
  }

}
