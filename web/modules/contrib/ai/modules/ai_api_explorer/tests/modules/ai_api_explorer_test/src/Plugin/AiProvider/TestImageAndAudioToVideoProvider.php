<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer_test\Plugin\AiProvider;

use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\Attribute\AiProvider;
use Drupal\ai\Base\AiProviderClientBase;
use Drupal\ai\Exception\AiResponseErrorException;
use Drupal\ai\OperationType\GenericType\VideoFile;
use Drupal\ai\OperationType\ImageAndAudioToVideo\ImageAndAudioToVideoInput;
use Drupal\ai\OperationType\ImageAndAudioToVideo\ImageAndAudioToVideoInterface;
use Drupal\ai\OperationType\ImageAndAudioToVideo\ImageAndAudioToVideoOutput;

/**
 * Turns every image and audio into the same short MP4.
 *
 * The video is named after the model, so tests can tell which model was
 * asked. The image file name picks other answers: "fail.png" fails,
 * "empty.png" returns no video and "raw.png" returns the video without a
 * name or a video MIME type, as some APIs do.
 */
#[AiProvider(
  id: 'ai_api_explorer_test_image_and_audio_to_video',
  label: new TranslatableMarkup('Test video maker'),
)]
final class TestImageAndAudioToVideoProvider extends AiProviderClientBase implements ImageAndAudioToVideoInterface {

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
    return ['talker' => 'Talker', 'poster' => 'Poster'];
  }

  /**
   * {@inheritdoc}
   */
  public function isUsable(?string $operation_type = NULL, array $capabilities = []): bool {
    return $operation_type === NULL || $operation_type === 'image_and_audio_to_video';
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedOperationTypes(): array {
    return ['image_and_audio_to_video'];
  }

  /**
   * {@inheritdoc}
   */
  public function setAuthentication(mixed $authentication): void {
  }

  /**
   * {@inheritdoc}
   */
  public function imageAndAudioToVideo(string|array|ImageAndAudioToVideoInput $input, string $model_id, array $tags = []): ImageAndAudioToVideoOutput {
    if (!$input instanceof ImageAndAudioToVideoInput) {
      throw new AiResponseErrorException('The test video maker needs an image and an audio file.');
    }
    $image = $input->getImageFile()->getFilename();
    $raw = [
      'model' => $model_id,
      'image' => $image,
      'audio' => $input->getAudioFile()->getFilename(),
    ];
    if ($image === 'fail.png') {
      throw new AiResponseErrorException('The test video maker could not render the video.');
    }
    if ($image === 'empty.png') {
      return new ImageAndAudioToVideoOutput([], $raw, []);
    }
    $binary = (string) file_get_contents(dirname(__DIR__, 3) . '/assets/sample.mp4');
    $video = $image === 'raw.png'
      ? new VideoFile($binary, 'application/octet-stream', '')
      : new VideoFile($binary, 'video/mp4', $model_id . '.mp4');
    return new ImageAndAudioToVideoOutput([$video], $raw, []);
  }

}
