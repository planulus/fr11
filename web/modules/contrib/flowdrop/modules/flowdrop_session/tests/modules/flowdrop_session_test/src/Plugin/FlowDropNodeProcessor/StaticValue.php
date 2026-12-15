<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session_test\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;

/**
 * Test-only node: outputs its configured `value` verbatim.
 *
 * A source for a fixture that needs to feed a data edge with a static,
 * config-defined value into a not-configurable-but-connectable input port
 * (e.g. `tool_invoke`'s `tool_calls`) without an upstream reasoning/LLM node.
 *
 * @internal Test fixture only.
 */
#[FlowDropNodeProcessor(
  id: "static_value",
  label: new TranslatableMarkup("Static Value (test)"),
  description: "Outputs its configured value verbatim (test only)",
  version: "1.0.0",
)]
class StaticValue extends AbstractFlowDropNodeProcessor {

  /**
   * {@inheritdoc}
   */
  public function process(ParameterBagInterface $params): array {
    return ['value' => $params->get('value')];
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'value' => [
          'x-data-type' => 'mixed',
          'title' => 'Value',
          'description' => 'The value to output verbatim.',
          'required' => FALSE,
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'value' => ['x-data-type' => 'mixed'],
      ],
    ];
  }

}
