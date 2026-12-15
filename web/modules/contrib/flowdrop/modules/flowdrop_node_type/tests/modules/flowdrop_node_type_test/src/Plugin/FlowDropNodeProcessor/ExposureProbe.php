<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type_test\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;

/**
 * Test processor declaring mixed `x-exposed-by-default` suggestions.
 *
 * Exists to pin that NodeTypeGenerator materializes the plugin's form-time
 * `x-exposed-by-default` suggestion into config (`exposed_by_default`) for
 * connectable inputs and exposed outputs — divergent-only, matching the
 * shipped-config convention. Without that, execution (which reads config only)
 * would silently expose a port the plugin marked hidden.
 */
#[FlowDropNodeProcessor(
  id: "exposure_probe",
  label: new TranslatableMarkup("Exposure Probe"),
  description: "Declares mixed default port exposure (test only)",
  version: "1.0.0"
)]
class ExposureProbe extends AbstractFlowDropNodeProcessor {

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
        // No suggestion: exposed by default.
        "visible_in" => ["type" => "string"],
        // Suggests hidden: the generator must freeze this into config.
        "hidden_in" => ["type" => "string", "x-exposed-by-default" => FALSE],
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
        "visible_out" => ["type" => "string"],
        "hidden_out" => ["type" => "string", "x-exposed-by-default" => FALSE],
      ],
    ];
  }

}
