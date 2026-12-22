<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer_test\Plugin\AiProvider;

use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\Attribute\AiProvider;
use Drupal\ai\Base\AiProviderClientBase;
use Drupal\ai\OperationType\GenericType\ImageFile;
use Drupal\ai\OperationType\ImageToImage\ImageToImageInput;
use Drupal\ai\OperationType\ImageToImage\ImageToImageInterface;
use Drupal\ai\OperationType\ImageToImage\ImageToImageOutput;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Returns a greyscale copy of the image.
 *
 * Models:
 * - greyscale: prompt and mask optional. A transparent background clears the
 *   top left quarter; the output format follows the configuration.
 * - inpainter: prompt and mask required.
 * - upscaler: no prompt or mask, scales the image by the configured scale.
 *
 * The prompt "fail" throws, "empty" returns no image and "<svg" returns SVG
 * with script that claims to be an image. The quality "broken" makes
 * setConfiguration() throw. What the provider got is kept in the
 * ai_api_explorer_test.image_to_image state, for tests.
 */
#[AiProvider(
  id: 'ai_api_explorer_test_image_to_image',
  label: new TranslatableMarkup('Test image editor'),
)]
final class TestImageToImageProvider extends AiProviderClientBase implements ImageToImageInterface {

  /**
   * The state service.
   */
  protected StateInterface $state;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->state = $container->get('state');
    return $instance;
  }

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
    return match ($model_id) {
      'greyscale' => [
        'background' => [
          'label' => 'Background',
          'type' => 'string',
          'constraints' => ['options' => ['auto', 'transparent', 'opaque']],
        ],
        'output_format' => [
          'label' => 'Output format',
          'type' => 'string',
          'constraints' => ['options' => ['png', 'webp', 'jpeg']],
        ],
        'input_fidelity' => [
          'label' => 'Input fidelity',
          'type' => 'string',
          'constraints' => ['options' => ['low', 'high']],
        ],
        'quality' => [
          'label' => 'Quality',
          'type' => 'string',
          'constraints' => ['options' => ['low', 'high', 'broken']],
        ],
      ],
      'upscaler' => [
        'scale' => [
          'label' => 'Scale',
          'type' => 'integer',
          'default' => 2,
          'constraints' => ['options' => [2, 4]],
        ],
        'creativity' => [
          'label' => 'Creativity',
          'type' => 'float',
          'default' => 0.3,
          'constraints' => ['min' => 0, 'max' => 0.5],
        ],
      ],
      default => [],
    };
  }

  /**
   * {@inheritdoc}
   */
  public function getConfiguredModels(?string $operation_type = NULL, array $capabilities = []): array {
    return [
      'greyscale' => 'Greyscale',
      'inpainter' => 'Inpainter',
      'upscaler' => 'Upscaler',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function isUsable(?string $operation_type = NULL, array $capabilities = []): bool {
    return $operation_type === NULL || $operation_type === 'image_to_image';
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedOperationTypes(): array {
    return ['image_to_image'];
  }

  /**
   * {@inheritdoc}
   */
  public function setAuthentication(mixed $authentication): void {
  }

  /**
   * {@inheritdoc}
   */
  public function setConfiguration(array $configuration): void {
    if (($configuration['quality'] ?? '') === 'broken') {
      throw new \InvalidArgumentException('The test editor does not know the quality "broken".');
    }
    parent::setConfiguration($configuration);
  }

  /**
   * {@inheritdoc}
   */
  public function requiresImageToImageMask(string $model_id): bool {
    return $model_id === 'inpainter';
  }

  /**
   * {@inheritdoc}
   */
  public function hasImageToImageMask(string $model_id): bool {
    return $model_id !== 'upscaler';
  }

  /**
   * {@inheritdoc}
   */
  public function requiresImageToImagePrompt(string $model_id): bool {
    return $model_id === 'inpainter';
  }

  /**
   * {@inheritdoc}
   */
  public function hasImageToImagePrompt(string $model_id): bool {
    return $model_id !== 'upscaler';
  }

  /**
   * {@inheritdoc}
   */
  public function imageToImage(string|array|ImageToImageInput $input, string $model_id, array $tags = []): ImageToImageOutput {
    if (!$input instanceof ImageToImageInput) {
      throw new \InvalidArgumentException('The test editor takes an ImageToImageInput.');
    }
    $source = $input->getImageFile();
    $mask = $input->getMask();
    $prompt = (string) $input->getPrompt();
    $mask_size = $mask ? getimagesizefromstring($mask->getBinary()) : FALSE;
    $this->state->set('ai_api_explorer_test.image_to_image', [
      'model' => $model_id,
      'prompt' => $input->getPrompt(),
      'image' => [
        'filename' => $source->getFilename(),
        'mime' => $source->getMimeType(),
        'transparent' => self::hasTransparentPixel($source->getBinary()),
      ],
      'mask' => $mask ? [
        'filename' => $mask->getFilename(),
        'mime' => $mask->getMimeType(),
        'width' => $mask_size ? $mask_size[0] : 0,
        'height' => $mask_size ? $mask_size[1] : 0,
      ] : NULL,
      'config' => $this->configuration,
    ]);
    if (str_contains($prompt, 'fail')) {
      throw new \RuntimeException('The test editor could not change the image.');
    }
    if (str_contains($prompt, 'empty')) {
      return new ImageToImageOutput([], [], []);
    }
    if (str_contains($prompt, '<svg')) {
      $svg = '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(1)</script></svg>';
      return new ImageToImageOutput([new ImageFile($svg, 'image/svg+xml', 'edited.svg')], [], []);
    }

    $image = imagecreatefromstring($source->getBinary());
    if (!$image) {
      throw new \RuntimeException('The test editor could not read the image.');
    }
    if (!imageistruecolor($image)) {
      imagepalettetotruecolor($image);
    }
    imagefilter($image, IMG_FILTER_GRAYSCALE);
    if ($model_id === 'upscaler') {
      $scale = (int) ($this->configuration['scale'] ?? 2);
      $image = imagescale($image, imagesx($image) * $scale, imagesy($image) * $scale) ?: $image;
    }
    if (($this->configuration['background'] ?? '') === 'transparent') {
      imagealphablending($image, FALSE);
      $clear = imagecolorallocatealpha($image, 255, 255, 255, 127);
      imagefilledrectangle($image, 0, 0, intdiv(imagesx($image), 2) - 1, intdiv(imagesy($image), 2) - 1, $clear);
    }
    imagesavealpha($image, TRUE);

    $format = (string) ($this->configuration['output_format'] ?? 'png');
    ob_start();
    match ($format) {
      'jpeg' => imagejpeg($image),
      'webp' => imagewebp($image),
      default => imagepng($image),
    };
    $binary = (string) ob_get_clean();
    $extension = $format === 'jpeg' ? 'jpg' : ($format === 'webp' ? 'webp' : 'png');
    $mime = $format === 'jpeg' ? 'image/jpeg' : 'image/' . ($format === 'webp' ? 'webp' : 'png');
    return new ImageToImageOutput([new ImageFile($binary, $mime, 'edited.' . $extension)], ['model' => $model_id], []);
  }

  /**
   * Whether any pixel of an image is not fully opaque.
   */
  private static function hasTransparentPixel(string $binary): bool {
    $image = @imagecreatefromstring($binary);
    if (!$image) {
      return FALSE;
    }
    if (!imageistruecolor($image)) {
      imagepalettetotruecolor($image);
    }
    for ($y = 0; $y < imagesy($image); $y++) {
      for ($x = 0; $x < imagesx($image); $x++) {
        if ((imagecolorat($image, $x, $y) >> 24) & 0x7F) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

}
