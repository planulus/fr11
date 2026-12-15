<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type_test\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;

/**
 * Test processor declaring its own `loop_back` input parameter.
 *
 * Exists to pin that the reserved loopback-input injection in
 * NodeMetadataResolver is skipped when the plugin already declares a
 * `loop_back` parameter. This is the shape ForEach, Reason and MemoryRead
 * ship — and it matters most for ForEach, whose declared port carries live
 * semantics (the value doubles as `item_result`, SG-5). The declared port must
 * survive untouched, never replaced or duplicated by the reserved one.
 */
#[FlowDropNodeProcessor(
  id: "declared_loop_back_probe",
  label: new TranslatableMarkup("Declared Loop Back Probe"),
  description: "Declares its own loop_back input parameter (test only)",
  version: "1.0.0"
)]
class DeclaredLoopBackProbe extends AbstractFlowDropNodeProcessor {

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
        "loop_back" => [
          "x-data-type" => "trigger",
          "title" => "Custom Loop Back",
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
