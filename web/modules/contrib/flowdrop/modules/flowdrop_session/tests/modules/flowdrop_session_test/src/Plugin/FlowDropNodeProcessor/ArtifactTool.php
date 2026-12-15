<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session_test\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;

/**
 * Test-only tool node: echoes its `artifacts` config verbatim into output.
 *
 * Exists solely to exercise the typed-tool-artifacts feature end to end
 * (ScopedToolInvoker lifting {@see ReservedName::ARTIFACTS} out of a real
 * executed tool node's output) without needing an actual side-effecting
 * tool or an LLM in the loop — the node's config IS the tool's "result".
 *
 * @internal Test fixture only.
 */
#[FlowDropNodeProcessor(
  id: "artifact_tool",
  label: new TranslatableMarkup("Artifact Tool (test)"),
  description: "Echoes its configured artifacts into output (test only)",
  version: "1.0.0",
)]
class ArtifactTool extends AbstractFlowDropNodeProcessor {

  /**
   * {@inheritdoc}
   */
  public function process(ParameterBagInterface $params): array {
    return [
      'ok' => TRUE,
      ReservedName::ARTIFACTS => $params->getArray(ReservedName::ARTIFACTS, []),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        ReservedName::ARTIFACTS => [
          'type' => 'array',
          'title' => 'Artifacts',
          'description' => 'The artifacts ({type, payload}) this test tool emits verbatim.',
          'default' => [],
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
        'ok' => ['type' => 'boolean'],
      ],
    ];
  }

}
