<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime_test\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;

/**
 * Test-only node: always fails, with a message the test controls.
 *
 * `message` is the failure text. `cut_bytes`, when positive, truncates that
 * text to so many BYTES before throwing — the way a byte cap splits a
 * multibyte character — so a test can produce an exception message that is
 * not valid UTF-8 without storing invalid bytes in workflow config.
 *
 * @internal Test fixture only.
 */
#[FlowDropNodeProcessor(
  id: "failing_node",
  label: new TranslatableMarkup("Failing Node (test)"),
  description: "Always throws with a configured message (test only)",
  version: "1.0.0",
)]
class FailingNode extends AbstractFlowDropNodeProcessor {

  /**
   * {@inheritdoc}
   */
  public function process(ParameterBagInterface $params): array {
    $message = $params->getString('message', 'failing_node always fails');
    $cutBytes = $params->getInt('cut_bytes', 0);
    if ($cutBytes > 0 && strlen($message) > $cutBytes) {
      $message = substr($message, 0, $cutBytes);
    }
    throw new \RuntimeException($message);
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'message' => ['type' => 'string'],
        'cut_bytes' => ['type' => 'integer'],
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
