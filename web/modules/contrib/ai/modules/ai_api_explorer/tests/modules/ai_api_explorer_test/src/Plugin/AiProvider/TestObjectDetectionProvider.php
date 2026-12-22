<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer_test\Plugin\AiProvider;

use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\Attribute\AiProvider;
use Drupal\ai\Base\AiProviderClientBase;
use Drupal\ai\OperationType\ObjectDetection\ObjectDetectionInput;
use Drupal\ai\OperationType\ObjectDetection\ObjectDetectionInterface;
use Drupal\ai\OperationType\ObjectDetection\ObjectDetectionItem;
use Drupal\ai\OperationType\ObjectDetection\ObjectDetectionOutput;

/**
 * Finds the same objects in every image, measured in its pixels.
 *
 * The file name picks other answers: "fail" throws, "empty" finds nothing,
 * "relative" returns boxes between 0 and 1, "list" returns boxes as lists
 * "markup" returns a label with markup and "xss" labels with markup that
 * runs script.
 */
#[AiProvider(
  id: 'ai_api_explorer_test_object_detection',
  label: new TranslatableMarkup('Test object detector'),
)]
final class TestObjectDetectionProvider extends AiProviderClientBase implements ObjectDetectionInterface {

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
    return ['detector' => 'Detector'];
  }

  /**
   * {@inheritdoc}
   */
  public function isUsable(?string $operation_type = NULL, array $capabilities = []): bool {
    return $operation_type === NULL || $operation_type === 'object_detection';
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedOperationTypes(): array {
    return ['object_detection'];
  }

  /**
   * {@inheritdoc}
   */
  public function setAuthentication(mixed $authentication): void {
  }

  /**
   * {@inheritdoc}
   */
  public function objectDetection(string|array|ObjectDetectionInput $input, string $model_id, array $tags = []): ObjectDetectionOutput {
    if (!$input instanceof ObjectDetectionInput) {
      throw new \InvalidArgumentException('The test detector takes an ObjectDetectionInput.');
    }
    $file = $input->getImageFile();
    $name = $file->getFilename();
    if (str_contains($name, 'fail')) {
      throw new \RuntimeException('The test detector could not read the image.');
    }
    if (str_contains($name, 'empty')) {
      return new ObjectDetectionOutput([], [], []);
    }
    $size = getimagesizefromstring($file->getBinary());
    $width = $size ? (int) $size[0] : 100;
    $height = $size ? (int) $size[1] : 100;

    // Label, score and the box in fractions of the image.
    $found = [
      [str_contains($name, 'markup') ? '<b>cat</b>' : 'person', 0.97, 0.1, 0.2, 0.5, 0.9],
      ['bicycle', 0.85, 0.4, 0.5, 0.95, 0.95],
      ['person', 0.42, 0.6, 0.1, 0.8, 0.4],
    ];
    if (str_contains($name, 'xss')) {
      $found[0][0] = '<script>alert(1)</script>';
      $found[1][0] = '<img src=x onerror=alert(1)>';
      $found[2][0] = '"><svg onload=alert(1)>';
    }
    $items = [];
    $raw = [];
    foreach ($found as [$label, $score, $x1, $y1, $x2, $y2]) {
      if (str_contains($name, 'relative')) {
        $box = ['xmin' => $x1, 'ymin' => $y1, 'xmax' => $x2, 'ymax' => $y2];
      }
      else {
        $box = [
          'xmin' => (int) round($x1 * $width),
          'ymin' => (int) round($y1 * $height),
          'xmax' => (int) round($x2 * $width),
          'ymax' => (int) round($y2 * $height),
        ];
      }
      if (str_contains($name, 'list')) {
        $box = array_values($box);
      }
      $items[] = new ObjectDetectionItem($label, $box, $score);
      $raw[] = ['label' => $label, 'score' => $score, 'box' => $box];
    }
    return new ObjectDetectionOutput($items, $raw, []);
  }

}
