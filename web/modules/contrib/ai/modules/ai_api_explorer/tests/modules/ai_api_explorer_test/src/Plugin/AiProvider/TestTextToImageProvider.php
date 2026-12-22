<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer_test\Plugin\AiProvider;

use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\Attribute\AiProvider;
use Drupal\ai\Base\AiProviderClientBase;
use Drupal\ai\OperationType\GenericType\ImageFile;
use Drupal\ai\OperationType\TextToImage\TextToImageInput;
use Drupal\ai\OperationType\TextToImage\TextToImageInterface;
use Drupal\ai\OperationType\TextToImage\TextToImageOutput;

/**
 * Draws plain images in the requested format, at 1/32 of the size.
 *
 * The models offer the same settings as OpenAI's provider: n, size, quality
 * and output_format, plus background, which the explorer leaves in the
 * provider configuration. Some prompts do something else: "fail" throws,
 * "empty" gives no images and "mislabeled" gives JPEG data that claims to be
 * a PNG file.
 */
#[AiProvider(
  id: 'ai_api_explorer_test_text_to_image',
  label: new TranslatableMarkup('Test image generator'),
)]
final class TestTextToImageProvider extends AiProviderClientBase implements TextToImageInterface {

  /**
   * The MIME types and file extensions of the output formats.
   */
  private const FORMATS = [
    'png' => ['image/png', 'png'],
    'jpeg' => ['image/jpeg', 'jpg'],
    'webp' => ['image/webp', 'webp'],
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
    return [
      'text_to_image' => [
        'configuration' => [
          'n' => [
            'label' => 'Number of Images',
            'type' => 'integer',
            'default' => 1,
            'constraints' => ['min' => 1, 'max' => 4],
          ],
          'size' => [
            'label' => 'Size',
            'type' => 'string',
            'default' => '1024x1024',
            'constraints' => [
              'options' => ['1024x1024', '1024x1536', '1536x1024', '1024x1792', '1792x1024'],
            ],
          ],
          'quality' => [
            'label' => 'Quality',
            'type' => 'string',
            'default' => 'auto',
            'required' => TRUE,
            'constraints' => ['options' => ['auto', 'low', 'medium', 'high']],
          ],
          'output_format' => [
            'label' => 'Output Format',
            'type' => 'string',
            'default' => 'png',
            'constraints' => ['options' => array_keys(self::FORMATS)],
          ],
          'background' => [
            'label' => 'Background',
            'type' => 'string',
            'default' => 'auto',
            'constraints' => ['options' => ['auto', 'opaque', 'transparent']],
          ],
        ],
      ],
    ];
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
    return [
      'painter' => 'Painter',
      'gpt-image-1' => 'GPT Image 1',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function isUsable(?string $operation_type = NULL, array $capabilities = []): bool {
    return $operation_type === NULL || $operation_type === 'text_to_image';
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedOperationTypes(): array {
    return ['text_to_image'];
  }

  /**
   * {@inheritdoc}
   */
  public function setAuthentication(mixed $authentication): void {
  }

  /**
   * {@inheritdoc}
   */
  public function textToImage(string|TextToImageInput $input, string $model_id, array $tags = []): TextToImageOutput {
    $prompt = $input instanceof TextToImageInput ? $input->getText() : $input;
    if ($prompt === 'fail') {
      throw new \RuntimeException('The test image generator failed.');
    }
    $config = $this->configuration;
    if ($prompt === 'empty') {
      return new TextToImageOutput([], ['data' => [], 'config' => $config], []);
    }
    $format = isset(self::FORMATS[$config['output_format'] ?? '']) ? $config['output_format'] : 'png';
    if ($prompt === 'mislabeled') {
      $format = 'jpeg';
    }
    preg_match('/^(\d+)x(\d+)$/', (string) ($config['size'] ?? ''), $match);
    $width = (int) ($match[1] ?? 1024);
    $height = (int) ($match[2] ?? 1024);
    // Stands for a model that lists the tall and wide sizes but makes the
    // nearest size it can. OpenAI's own GPT Image models refuse those sizes
    // with an "Invalid size" error instead.
    if ($model_id === 'gpt-image-1') {
      [$width, $height] = match (TRUE) {
        $width > $height => [1536, 1024],
        $width < $height => [1024, 1536],
        default => [1024, 1024],
      };
    }
    $images = [];
    for ($i = 0; $i < max(1, (int) ($config['n'] ?? 1)); $i++) {
      $binary = $this->draw(intdiv($width, 32), intdiv($height, 32), $format, $i);
      [$mime, $extension] = $prompt === 'mislabeled' ? self::FORMATS['png'] : self::FORMATS[$format];
      $images[] = new ImageFile($binary, $mime, 'test-' . $i . '.' . $extension);
    }
    return new TextToImageOutput($images, ['data' => count($images), 'config' => $config], []);
  }

  /**
   * Draws a plain image.
   *
   * @param int $width
   *   The width in pixels.
   * @param int $height
   *   The height in pixels.
   * @param string $format
   *   One of png, jpeg and webp.
   * @param int $index
   *   The position of the image, which picks its color.
   *
   * @return string
   *   The image data.
   */
  private function draw(int $width, int $height, string $format, int $index): string {
    $image = imagecreatetruecolor(max(1, $width), max(1, $height));
    imagefill($image, 0, 0, (int) imagecolorallocate($image, 40 + 60 * $index, 90, 160));
    ob_start();
    match ($format) {
      'jpeg' => imagejpeg($image),
      'webp' => imagewebp($image),
      default => imagepng($image),
    };
    return (string) ob_get_clean();
  }

}
