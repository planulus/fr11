<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session_test\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;

/**
 * Test-only node: always throws, failing the run that reaches it.
 *
 * Exists to exercise the failure exits of the session execution service —
 * specifically that its `finally` releases per-run request state (job
 * observers, tool-artifact collection) even when the turn blows up mid-run.
 *
 * @internal Test fixture only.
 */
#[FlowDropNodeProcessor(
  id: "exploding_node",
  label: new TranslatableMarkup("Exploding Node (test)"),
  description: "Always throws (test only)",
  version: "1.0.0",
)]
class ExplodingNode extends AbstractFlowDropNodeProcessor {

  /**
   * {@inheritdoc}
   */
  public function process(ParameterBagInterface $params): array {
    throw new \RuntimeException('exploding_node always fails');
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      'type' => 'object',
      'properties' => [],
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
