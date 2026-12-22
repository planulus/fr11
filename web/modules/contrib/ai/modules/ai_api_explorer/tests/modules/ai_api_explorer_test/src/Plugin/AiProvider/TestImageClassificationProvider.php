<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer_test\Plugin\AiProvider;

use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\Attribute\AiProvider;
use Drupal\ai\Base\AiProviderClientBase;
use Drupal\ai\OperationType\ImageClassification\ImageClassificationInput;
use Drupal\ai\OperationType\ImageClassification\ImageClassificationInterface;
use Drupal\ai\OperationType\ImageClassification\ImageClassificationItem;
use Drupal\ai\OperationType\ImageClassification\ImageClassificationOutput;

/**
 * Scores an image against labels with fixed, unsorted scores.
 *
 * The first label scores 0.06, the second 0.9134, the third 0.02 and any
 * further label 0.01, so a correct explorer has to sort and round them.
 * Without labels the model uses its own set, also unsorted. Some labels do
 * something else: "fail" throws, "empty" gives no labels, "ignore" makes the
 * model use its own set anyway, "partial" scores only itself and leaves the
 * score of the next label out, and "file" gives the MIME type and the file
 * name of the image as labels.
 */
#[AiProvider(
  id: 'ai_api_explorer_test_image_classification',
  label: new TranslatableMarkup('Test image classifier'),
)]
final class TestImageClassificationProvider extends AiProviderClientBase implements ImageClassificationInterface {

  /**
   * The scores of the labels, by position.
   */
  private const SCORES = [0.06, 0.9134, 0.02];

  /**
   * The labels of the model, with their scores, unsorted.
   */
  private const OWN_LABELS = [
    'cup' => 0.08,
    'coffee mug' => 0.8712,
    'teapot' => 0.01,
    'espresso' => 0.02,
  ];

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
    return ['tagger' => 'Tagger'];
  }

  /**
   * {@inheritdoc}
   */
  public function isUsable(?string $operation_type = NULL, array $capabilities = []): bool {
    return $operation_type === NULL || $operation_type === 'image_classification';
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedOperationTypes(): array {
    return ['image_classification'];
  }

  /**
   * {@inheritdoc}
   */
  public function setAuthentication(mixed $authentication): void {
  }

  /**
   * {@inheritdoc}
   */
  public function imageClassification(string|array|ImageClassificationInput $input, string $model_id, array $tags = []): ImageClassificationOutput {
    if (!$input instanceof ImageClassificationInput) {
      throw new \InvalidArgumentException('The test image classifier only takes an ImageClassificationInput.');
    }
    $labels = array_values($input->getLabels());
    $items = [];
    if (in_array('fail', $labels, TRUE)) {
      throw new \RuntimeException('The test image classifier failed.');
    }
    if (in_array('file', $labels, TRUE)) {
      $file = $input->getImageFile();
      $items[] = new ImageClassificationItem($file->getMimeType(), 0.5);
      $items[] = new ImageClassificationItem($file->getFilename(), 0.4);
    }
    elseif (in_array('partial', $labels, TRUE)) {
      $index = array_search('partial', $labels, TRUE);
      $items[] = new ImageClassificationItem('partial', 0.6);
      if (isset($labels[$index + 1])) {
        $items[] = new ImageClassificationItem((string) $labels[$index + 1]);
      }
    }
    elseif (!$labels || in_array('ignore', $labels, TRUE)) {
      foreach (self::OWN_LABELS as $label => $score) {
        $items[] = new ImageClassificationItem($label, $score);
      }
    }
    elseif (!in_array('empty', $labels, TRUE)) {
      foreach ($labels as $index => $label) {
        $items[] = new ImageClassificationItem((string) $label, self::SCORES[$index] ?? 0.01);
      }
    }
    $raw = array_map(fn (ImageClassificationItem $item) => [
      'label' => $item->getLabel(),
      'score' => $item->getConfidenceScore(),
    ], $items);
    return new ImageClassificationOutput($items, $raw, []);
  }

}
