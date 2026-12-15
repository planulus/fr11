<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type_test\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\HasSideEffectsInterface;

/**
 * Test processor carrying the side-effects capability marker.
 *
 * Exists to pin update-path behavior that keys off HasSideEffectsInterface —
 * notably the requires_confirmation grandfather, which must stamp an
 * explicit FALSE on pre-existing node types of side-effecting plugins so the
 * confirmation gate's fail-closed derived default does not change their
 * behavior on update. The process() body is deliberately empty: the marker
 * is the fixture.
 */
#[FlowDropNodeProcessor(
  id: "side_effect_probe",
  label: new TranslatableMarkup("Side Effect Probe"),
  description: "Carries HasSideEffectsInterface (test only)",
  version: "1.0.0"
)]
class SideEffectProbe extends AbstractFlowDropNodeProcessor implements HasSideEffectsInterface {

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
        "message" => ["type" => "string"],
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
        "done" => ["type" => "boolean"],
      ],
    ];
  }

}
