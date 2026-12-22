<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer_test\Plugin\AiProvider;

use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\Attribute\AiProvider;
use Drupal\ai\Base\AiProviderClientBase;
use Drupal\ai\OperationType\TextClassification\TextClassificationInput;
use Drupal\ai\OperationType\TextClassification\TextClassificationInterface;
use Drupal\ai\OperationType\TextClassification\TextClassificationItem;
use Drupal\ai\OperationType\TextClassification\TextClassificationOutput;

/**
 * Scores text against labels with fixed, unsorted scores.
 *
 * The first label scores 0.1, the second 0.7, the third 0.2 and any further
 * label 0.05, so a correct explorer has to sort them. Without labels the
 * model uses its own set: "other". The text "fail" throws, the text "empty"
 * gives no labels, and the text "partial" scores only the first label and
 * leaves the score of the second one out.
 */
#[AiProvider(
  id: 'ai_api_explorer_test_text_classification',
  label: new TranslatableMarkup('Test classifier'),
)]
final class TestTextClassificationProvider extends AiProviderClientBase implements TextClassificationInterface {

  /**
   * The scores of the labels, by position.
   */
  private const SCORES = [0.1, 0.7, 0.2];

  /**
   * {@inheritdoc}
   */
  public function getConfig(): ImmutableConfig {
    return $this->configFactory->get('system.site');
  }

  /**
   * {@inheritdoc}
   */
  public function getApiDefinition(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function getModelSettings(string $model_id, array $generalConfig = []): array {
    return $generalConfig;
  }

  /**
   * {@inheritdoc}
   */
  public function getConfiguredModels(?string $operation_type = NULL, array $capabilities = []): array {
    return ['scorer' => 'Scorer'];
  }

  /**
   * {@inheritdoc}
   */
  public function isUsable(?string $operation_type = NULL, array $capabilities = []): bool {
    return $operation_type === NULL || $operation_type === 'text_classification';
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedOperationTypes(): array {
    return ['text_classification'];
  }

  /**
   * {@inheritdoc}
   */
  public function setAuthentication(mixed $authentication): void {
  }

  /**
   * {@inheritdoc}
   */
  public function textClassification(string|TextClassificationInput $input, string $model_id, array $tags = []): TextClassificationOutput {
    $input = is_string($input) ? new TextClassificationInput($input) : $input;
    $text = $input->getText();
    if ($text === 'fail') {
      throw new \RuntimeException('The test classifier failed.');
    }
    $labels = $input->getLabels() ?: ['other'];
    $items = [];
    if ($text === 'partial') {
      $items[] = new TextClassificationItem((string) $labels[0], 0.6);
      if (isset($labels[1])) {
        $items[] = new TextClassificationItem((string) $labels[1]);
      }
    }
    elseif ($text !== 'empty') {
      foreach (array_values($labels) as $index => $label) {
        $items[] = new TextClassificationItem((string) $label, self::SCORES[$index] ?? 0.05);
      }
    }
    $raw = array_map(fn (TextClassificationItem $item) => [
      'label' => $item->getLabel(),
      'score' => $item->getConfidenceScore(),
    ], $items);
    return new TextClassificationOutput($items, $raw, []);
  }

}
