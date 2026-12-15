<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor;

use Drupal\ai\OperationType\ImageAndAudioToVideo\ImageAndAudioToVideoInput;
use Drupal\ai\OperationType\GenericType\AudioFile;
use Drupal\ai\OperationType\GenericType\ImageFile;
use Drupal\ai\OperationType\GenericType\VideoFile;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ExecutionContextAwareInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\flowdrop_ai_provider\Service\AiModelService;
use Drupal\flowdrop_ai_provider\Service\SecureFileLoader;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\DTO\ValidationResult;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * AI-specific executor for Image and Audio to Video nodes.
 */
#[FlowDropNodeProcessor(
  id: "image_and_audio_to_video",
  label: new TranslatableMarkup("Image and Audio to Video"),
  description: "AI image and audio to video transformation",
  version: "1.0.0",
)]
final class ImageAndAudioToVideo extends AbstractFlowDropNodeProcessor implements ExecutionContextAwareInterface {

  use RunTagsTrait;

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected LoggerChannelFactoryInterface $loggerFactory,
    protected AiModelService $aiModelService,
    protected $aiProviderManager,
    protected readonly SecureFileLoader $secureFileLoader,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('logger.factory'),
      $container->get('flowdrop_ai_provider.model_service'),
      $container->get('ai.provider'),
      $container->get('flowdrop_ai_provider.secure_file_loader')
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function getLogger(): LoggerChannelInterface {
    return $this->loggerFactory->get('flowdrop_node_processor');
  }

  /**
   * {@inheritdoc}
   */
  public function process(ParameterBagInterface $params): array {
    $image_data = $params->get('image');
    $image_file_path = $params->get('image_file');
    $audio_data = $params->get('audio');
    $audio_file_path = $params->get('audio_file');

    if (empty($image_data) && empty($image_file_path)) {
      throw new \Exception('No image data or file path provided');
    }

    if (empty($audio_data) && empty($audio_file_path)) {
      throw new \Exception('No audio data or file path provided');
    }

    // Get model_id from config.
    $model_id = $params->getString('model', '');
    if (empty($model_id)) {
      $model_id = $this->aiModelService->getDefaultModelForOperationType('image_and_audio_to_video');

      if (empty($model_id)) {
        $available_models = $this->aiModelService->getAvailableModels('image_and_audio_to_video');
        $model_ids = array_keys($available_models);
        $model_id = !empty($model_ids) ? $model_ids[0] : '';

        if (empty($model_id)) {
          throw new \Exception('No AI models configured for image and audio to video operation');
        }
      }
    }

    try {
      // Get model configuration.
      $model_config = $this->aiModelService->getModel($model_id, 'image_and_audio_to_video');
      if (!$model_config) {
        throw new \Exception("Model {$model_id} not found");
      }

      // Create image file object using secure loader.
      if (!empty($image_file_path)) {
        $image_file = new ImageFile(
          $this->secureFileLoader->loadFromFile($image_file_path),
          mime_content_type($image_file_path),
          basename($image_file_path)
        );
      }
      else {
        $image_file = new ImageFile(
          $image_data,
          'image/png',
          'image.png'
        );
      }

      // Create audio file object using secure loader.
      if (!empty($audio_file_path)) {
        $audio_file = new AudioFile(
          $this->secureFileLoader->loadFromFile($audio_file_path),
          mime_content_type($audio_file_path),
          basename($audio_file_path)
        );
      }
      else {
        $audio_file = new AudioFile(
          $audio_data,
          'audio/wav',
          'audio.wav'
        );
      }

      $input = new ImageAndAudioToVideoInput($image_file, $audio_file);
      $provider_id = $model_config['provider'] ?? 'ollama';

      // Get the AI provider instance.
      $provider = $this->aiProviderManager->createInstance($provider_id, []);

      // Call the provider's imageAndAudioToVideo method.
      $response = $provider->imageAndAudioToVideo($input, $model_id, $this->runTags());

      return [
        'video_files' => array_map(
          fn(VideoFile $file) => $file->toArray(),
          $response->getNormalized()
        ),
        'model' => $model_id,
        'provider' => $model_config['provider'],
      ];
    }
    catch (\Exception $e) {
      $this->getLogger()->error('Image and audio to video transformation failed: @error', [
        '@error' => $e->getMessage(),
      ]);
      throw $e;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'video_files' => [
          'type' => 'array',
          'description' => 'Array of generated video files',
        ],
        'model' => [
          'type' => 'string',
          'description' => 'The model used',
        ],
        'provider' => [
          'type' => 'string',
          'description' => 'The AI provider',
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    if (!$this->aiModelService->hasProvidersForOperationType('image_and_audio_to_video')) {
      return [
        'type' => 'object',
        'properties' => [
          'error_message' => [
            'type' => 'string',
            'title' => 'No provider enabled which supports Image and Audio to Video operation',
            'enum' => [],
            'x-operation-type' => 'image_and_audio_to_video',
          ],
        ],
      ];
    }

    $available_models = $this->aiModelService->getAvailableModels('image_and_audio_to_video');
    $model_ids = array_keys($available_models);
    $model_options = [];

    foreach ($available_models as $model_id => $model_info) {
      $model_options[] = [
        'value' => $model_id,
        'label' => $model_info['name'] . ' (' . $model_info['provider'] . ')',
      ];
    }

    $default_model = $this->aiModelService->getDefaultModelForOperationType('image_and_audio_to_video');
    if (empty($default_model) && !empty($model_ids)) {
      $default_model = $model_ids[0];
    }

    return [
      'type' => 'object',
      'properties' => [
        'image' => [
          'type' => 'string',
          'title' => 'Image Data',
          'description' => 'Image binary data',
          'required' => FALSE,
        ],
        'image_file' => [
          'type' => 'string',
          'title' => 'Image File Path',
          'description' => 'Path to image file',
          'required' => FALSE,
        ],
        'audio' => [
          'type' => 'string',
          'title' => 'Audio Data',
          'description' => 'Audio binary data',
          'required' => FALSE,
        ],
        'audio_file' => [
          'type' => 'string',
          'title' => 'Audio File Path',
          'description' => 'Path to audio file',
          'required' => FALSE,
        ],
        'model' => [
          'type' => 'string',
          'title' => 'Model',
          'description' => 'AI model to use for image and audio to video transformation',
          'default' => $default_model,
          'enum' => $model_ids,
          'options' => $model_options,
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function validateParams(array $params): ValidationResult {
    $has_image = !empty($params['image'] ?? '') || !empty($params['image_file'] ?? '');
    $has_audio = !empty($params['audio'] ?? '') || !empty($params['audio_file'] ?? '');
    if (!$has_image) {
      return ValidationResult::error('image', 'Either image data or image file is required.');
    }
    if (!$has_audio) {
      return ValidationResult::error('audio', 'Either audio data or audio file is required.');
    }
    return ValidationResult::success();
  }

}
