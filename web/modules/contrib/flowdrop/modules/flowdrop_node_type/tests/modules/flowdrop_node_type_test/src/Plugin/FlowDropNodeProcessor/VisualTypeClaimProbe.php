<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type_test\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;

/**
 * Test processor that declares its own reserved `nodeType` config parameter.
 *
 * Exists to pin that the visual-type selector NodeMetadataResolver injects for
 * a multi-type node type is written unconditionally: it overwrites whatever a
 * plugin declared under the same reserved key.
 */
#[FlowDropNodeProcessor(
  id: "visual_type_claim_probe",
  label: new TranslatableMarkup("Visual Type Claim Probe"),
  description: "Declares its own nodeType config param (test only)",
  version: "1.0.0"
)]
class VisualTypeClaimProbe extends AbstractFlowDropNodeProcessor {

  /**
   * The title the probe puts on its own `nodeType` property.
   */
  public const CLAIMED_TITLE = 'Plugin-declared visual type';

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
        "nodeType" => [
          "type" => "string",
          "title" => self::CLAIMED_TITLE,
          "enum" => ["plugin_only"],
          "default" => "plugin_only",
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
      "properties" => [],
    ];
  }

}
