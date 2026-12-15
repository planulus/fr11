<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor;

use Drupal\ai\OperationType\GenericType\AudioFile;
use Drupal\ai\OperationType\SpeechToText\SpeechToTextInput;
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
 * AI-specific executor for Speech to Text nodes.
 */
#[FlowDropNodeProcessor(
  id: "speech_to_text",
  label: new TranslatableMarkup("Speech to Text"),
  description: "Convert speech audio to text using AI models",
  version: "1.0.0",
)]
final class SpeechToText extends AbstractFlowDropNodeProcessor implements ExecutionContextAwareInterface {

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
    $audio_file = $params->getString('audio_file', '');
    $audio_url = $params->getString('audio_url', '');

    // Get model_id from config, fallback to default configured model.
    $model_id = $params->getString('model', '');
    if (empty($model_id)) {
      $model_id = $this->aiModelService->getDefaultModelForOperationType('speech_to_text');
      if (empty($model_id)) {
        $available_models = $this->aiModelService->getAvailableModels('speech_to_text');
        $model_ids = array_keys($available_models);
        $model_id = !empty($model_ids) ? $model_ids[0] : '';

        if (empty($model_id)) {
          throw new \Exception('No AI models are configured. Please configure at least one AI provider.');
        }
      }
    }

    $language = $params->getString('language', '');

    if (empty($audio_file) && empty($audio_url)) {
      throw new \Exception('No audio file or URL provided for speech-to-text');
    }

    try {
      // Get model configuration.
      $model_config = $this->aiModelService->getModel($model_id, 'speech_to_text');
      if (!$model_config) {
        throw new \Exception("Model {$model_id} not found");
      }

      // Execute AI speech-to-text request.
      $response = $this->executeSpeechToTextRequest($audio_file, $audio_url, $model_id, $language, $model_config);

      $this->getLogger()->info('Speech-to-text executed successfully with model @model', [
        '@model' => $model_id,
      ]);

      return [
        'text' => $response['text'],
        'model' => $model_id,
        'provider' => $model_config['provider'],
        'language' => $language,
      ];
    }
    catch (\Exception $e) {
      $this->getLogger()->error('Speech-to-text execution failed: @error', [
        '@error' => $e->getMessage(),
      ]);
      throw $e;
    }
  }

  /**
   * Execute speech-to-text request with AI model.
   */
  private function executeSpeechToTextRequest(string $audio_file, string $audio_url, string $model_id, string $language, array $model_config): array {
    try {
      $provider_id = $model_config['provider'] ?? 'ollama';

      // Get the AI provider instance.
      $provider = $this->aiProviderManager->createInstance($provider_id, [
        'language' => $language,
      ]);

      // Create AudioFile object using secure loader.
      if (!empty($audio_file)) {
        $audio_data = $this->secureFileLoader->loadFromFile($audio_file);
        $audio = new AudioFile($audio_data, 'audio/wav', $audio_file);
      }
      else {
        $audio_data = $this->secureFileLoader->loadFromUrl($audio_url);
        $audio = new AudioFile($audio_data, 'audio/wav', basename($audio_url));
      }

      // Set up the speech-to-text request.
      $stt_input = new SpeechToTextInput($audio);

      // Call the provider's speechToText method.
      $response = $provider->speechToText($stt_input, $model_id, $this->runTags());

      // SpeechToTextOutput::getNormalized() returns the transcript as a string.
      return [
        'text' => $response->getNormalized(),
      ];
    }
    catch (\Exception $e) {
      $this->getLogger()->error('AI speech-to-text request failed: @error', [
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
        'text' => [
          'type' => 'string',
          'description' => 'The transcribed text',
        ],
        'model' => [
          'type' => 'string',
          'description' => 'The model used',
        ],
        'provider' => [
          'type' => 'string',
          'description' => 'The AI provider',
        ],
        'language' => [
          'type' => 'string',
          'description' => 'The language detected/used',
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    if (!$this->aiModelService->hasProvidersForOperationType('speech_to_text')) {
      return [
        'type' => 'object',
        'properties' => [
          'error_message' => [
            'type' => 'string',
            'title' => 'No provider enabled which supports Speech to Text operation',
            'enum' => [],
            'x-operation-type' => 'speech_to_text',
          ],
        ],
      ];
    }

    $available_models = $this->aiModelService->getAvailableModels('speech_to_text');
    $model_ids = array_keys($available_models);
    $model_options = [];

    foreach ($available_models as $model_id => $model_info) {
      $model_options[] = [
        'value' => $model_id,
        'label' => $model_info['name'] . ' (' . $model_info['provider'] . ')',
      ];
    }

    $default_model = $this->aiModelService->getDefaultModelForOperationType('speech_to_text');
    if (empty($default_model) && !empty($model_ids)) {
      $default_model = $model_ids[0];
    }

    return [
      'type' => 'object',
      'properties' => [
        'audio_file' => [
          'type' => 'string',
          'title' => 'Audio File Path',
          'description' => 'Path to audio file to transcribe',
          'required' => FALSE,
        ],
        'audio_url' => [
          'type' => 'string',
          'title' => 'Audio URL',
          'description' => 'URL to audio file to transcribe',
          'required' => FALSE,
        ],
        'model' => [
          'type' => 'string',
          'title' => 'Model',
          'description' => 'AI model to use for speech-to-text',
          'default' => $default_model,
          'enum' => $model_ids,
          'options' => $model_options,
        ],
        'language' => [
          'type' => 'string',
          'title' => 'Language',
          'description' => 'Language code (e.g., en, es, fr). Leave empty for auto-detection',
          'default' => '',
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function validateParams(array $params): ValidationResult {
    if (empty($params['audio_file'] ?? '') && empty($params['audio_url'] ?? '')) {
      return ValidationResult::error('audio_file', 'Either audio file or audio URL is required.');
    }
    return ValidationResult::success();
  }

}
