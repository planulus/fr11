<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer_test\Plugin\AiProvider;

use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\Attribute\AiProvider;
use Drupal\ai\Base\AiProviderClientBase;
use Drupal\ai\Exception\AiResponseErrorException;
use Drupal\ai\OperationType\GenericType\VideoFile;
use Drupal\ai\OperationType\ImageToVideo\ImageToVideoInput;
use Drupal\ai\OperationType\ImageToVideo\ImageToVideoInterface;
use Drupal\ai\OperationType\ImageToVideo\ImageToVideoOutput;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Turns every image into the same short MP4.
 *
 * The video is named after the model, so tests can tell which model was
 * asked, and the prompt it got is kept in state. The image file name picks
 * other answers: "fail.png" fails, "empty.png" returns no video and "raw.png"
 * returns the video without a name or a video MIME type, as some APIs do.
 */
#[AiProvider(
  id: 'ai_api_explorer_test_image_to_video',
  label: new TranslatableMarkup('Test animator'),
)]
final class TestImageToVideoProvider extends AiProviderClientBase implements ImageToVideoInterface {

  /**
   * The state key of the prompt of the last request.
   */
  public const PROMPT_STATE = 'ai_api_explorer_test.image_to_video_prompt';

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
    return $generalConfig;
  }

  /**
   * {@inheritdoc}
   */
  public function getConfiguredModels(?string $operation_type = NULL, array $capabilities = []): array {
    return ['motion' => 'Motion', 'still' => 'Still'];
  }

  /**
   * {@inheritdoc}
   */
  public function isUsable(?string $operation_type = NULL, array $capabilities = []): bool {
    return $operation_type === NULL || $operation_type === 'image_to_video';
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedOperationTypes(): array {
    return ['image_to_video'];
  }

  /**
   * {@inheritdoc}
   */
  public function setAuthentication(mixed $authentication): void {
  }

  /**
   * {@inheritdoc}
   */
  public function imageToVideo(string|array|ImageToVideoInput $input, string $model_id, array $tags = []): ImageToVideoOutput {
    if (!$input instanceof ImageToVideoInput) {
      throw new AiResponseErrorException('The test animator needs an image file.');
    }
    $prompt = $input->getPrompt();
    $this->state->set(self::PROMPT_STATE, $prompt);
    $image = $input->getImageFile()->getFilename();
    $raw = [
      'model' => $model_id,
      'image' => $image,
      'prompt' => $prompt,
    ];
    if ($image === 'fail.png') {
      throw new AiResponseErrorException('The test animator could not render the video.');
    }
    if ($image === 'empty.png') {
      return new ImageToVideoOutput([], $raw, []);
    }
    $binary = (string) file_get_contents(dirname(__DIR__, 3) . '/assets/sample.mp4');
    $video = $image === 'raw.png'
      ? new VideoFile($binary, 'application/octet-stream', '')
      : new VideoFile($binary, 'video/mp4', $model_id . '.mp4');
    return new ImageToVideoOutput([$video], $raw, []);
  }

}
