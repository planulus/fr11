<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor;

use Drupal\ai\OperationType\SpeechToSpeech\SpeechToSpeechInput;
use Drupal\ai\OperationType\GenericType\AudioFile;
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
 * AI-specific executor for Speech to Speech nodes.
 */
#[FlowDropNodeProcessor(
  id: "speech_to_speech",
  label: new TranslatableMarkup("Speech to Speech"),
  description: "AI speech to speech transformation",
  version: "1.0.0",
)]
final class SpeechToSpeech extends AbstractFlowDropNodeProcessor implements ExecutionContextAwareInterface {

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
    $audio_data = $params->get('audio');
    $audio_file_path = $params->get('audio_file');

    if (empty($audio_data) && empty($audio_file_path)) {
      throw new \Exception('No audio data or file path provided');
    }

    // Get model_id from config.
    $model_id = $params->getString('model', '');
    if (empty($model_id)) {
      $model_id = $this->aiModelService->getDefaultModelForOperationType('speech_to_speech');

      if (empty($model_id)) {
        $available_models = $this->aiModelService->getAvailableModels('speech_to_speech');
        $model_ids = array_keys($available_models);
        $model_id = !empty($model_ids) ? $model_ids[0] : '';

        if (empty($model_id)) {
          throw new \Exception('No AI models configured for speech to speech operation');
        }
      }
    }

    try {
      // Get model configuration.
      $model_config = $this->aiModelService->getModel($model_id, 'speech_to_speech');
      if (!$model_config) {
        throw new \Exception("Model {$model_id} not found");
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

      $input = new SpeechToSpeechInput($audio_file);
      $provider_id = $model_config['provider'] ?? 'ollama';

      // Get the AI provider instance.
      $provider = $this->aiProviderManager->createInstance($provider_id, []);

      // Call the provider's speechToSpeech method.
      $response = $provider->speechToSpeech($input, $model_id, $this->runTags());

      return [
        'audio_files' => array_map(
          fn(AudioFile $file) => $file->toArray(),
          $response->getNormalized()
        ),
        'model' => $model_id,
        'provider' => $model_config['provider'],
      ];
    }
    catch (\Exception $e) {
      $this->getLogger()->error('Speech to speech transformation failed: @error', [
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
        'audio_files' => [
          'type' => 'array',
          'description' => 'Array of transformed audio files',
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
    if (!$this->aiModelService->hasProvidersForOperationType('speech_to_speech')) {
      return [
        'type' => 'object',
        'properties' => [
          'error_message' => [
            'type' => 'string',
            'title' => 'No provider enabled which supports Speech to Speech operation',
            'enum' => [],
            'x-operation-type' => 'speech_to_speech',
          ],
        ],
      ];
    }

    $available_models = $this->aiModelService->getAvailableModels('speech_to_speech');
    $model_ids = array_keys($available_models);
    $model_options = [];

    foreach ($available_models as $model_id => $model_info) {
      $model_options[] = [
        'value' => $model_id,
        'label' => $model_info['name'] . ' (' . $model_info['provider'] . ')',
      ];
    }

    $default_model = $this->aiModelService->getDefaultModelForOperationType('speech_to_speech');
    if (empty($default_model) && !empty($model_ids)) {
      $default_model = $model_ids[0];
    }

    return [
      'type' => 'object',
      'properties' => [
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
          'description' => 'AI model to use for speech to speech transformation',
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
    if (empty($params['audio'] ?? '') && empty($params['audio_file'] ?? '')) {
      return ValidationResult::error('audio', 'Either audio data or audio file is required.');
    }
    return ValidationResult::success();
  }

}
