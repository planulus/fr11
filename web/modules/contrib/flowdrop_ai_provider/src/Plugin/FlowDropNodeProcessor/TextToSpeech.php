<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor;

use Drupal\ai\OperationType\GenericType\AudioFile;
use Drupal\ai\OperationType\TextToSpeech\TextToSpeechInput;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ExecutionContextAwareInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\flowdrop_ai_provider\Service\AiModelService;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\DTO\ValidationResult;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * AI-specific executor for Text to Speech nodes.
 */
#[FlowDropNodeProcessor(
  id: "text_to_speech",
  label: new TranslatableMarkup("Text to Speech"),
  description: "Convert text to speech using AI models",
  version: "1.0.0",
)]
final class TextToSpeech extends AbstractFlowDropNodeProcessor implements ExecutionContextAwareInterface {

  use RunTagsTrait;

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected LoggerChannelFactoryInterface $loggerFactory,
    protected AiModelService $aiModelService,
    protected $aiProviderManager,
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
      $container->get('ai.provider')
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
    $text = $params->getString('text', '');

    // Get model_id from config, fallback to default configured model.
    $model_id = $params->getString('model', '');
    if (empty($model_id)) {
      $model_id = $this->aiModelService->getDefaultModelForOperationType('text_to_speech');
      if (empty($model_id)) {
        $available_models = $this->aiModelService->getAvailableModels('text_to_speech');
        $model_ids = array_keys($available_models);
        $model_id = !empty($model_ids) ? $model_ids[0] : '';

        if (empty($model_id)) {
          throw new \Exception('No AI models are configured. Please configure at least one AI provider.');
        }
      }
    }

    $voice = $params->getString('voice', 'default');

    if (empty($text)) {
      throw new \Exception('No text provided for text-to-speech');
    }

    try {
      // Get model configuration.
      $model_config = $this->aiModelService->getModel($model_id, 'text_to_speech');
      if (!$model_config) {
        throw new \Exception("Model {$model_id} not found");
      }

      // Execute AI text-to-speech request.
      $audio_files = $this->executeTextToSpeechRequest($text, $model_id, $voice, $model_config);

      return [
        'audio_files' => $audio_files,
        'model' => $model_id,
        'provider' => $model_config['provider'],
        'voice' => $voice,
        'text' => $text,
      ];
    }
    catch (\Exception $e) {
      $this->getLogger()->error('Text-to-speech execution failed: @error', [
        '@error' => $e->getMessage(),
      ]);
      throw $e;
    }
  }

  /**
   * Execute text-to-speech request with AI model.
   *
   * @param string $text
   *   The text to convert to speech.
   * @param string $model_id
   *   The model ID to use.
   * @param string $voice
   *   The voice to use.
   * @param array $model_config
   *   The model configuration.
   *
   * @return array<int, array{type: string, base64: string, mime_type: string, filename: string}>
   *   The generated audio files, serialized for the workflow data flow.
   */
  private function executeTextToSpeechRequest(string $text, string $model_id, string $voice, array $model_config): array {
    try {
      $provider_id = $model_config['provider'] ?? 'ollama';

      // Get the AI provider instance.
      $provider = $this->aiProviderManager->createInstance($provider_id, [
        'voice' => $voice,
      ]);

      // Set up the text-to-speech request.
      $tts_input = new TextToSpeechInput($text);

      // Call the provider's textToSpeech method.
      $response = $provider->textToSpeech($tts_input, $model_id, $this->runTags());

      // AudioFile objects are not JSON-serializable, so reduce each one to its
      // base64 array representation before it enters the workflow data flow.
      return array_map(
        fn(AudioFile $file) => $file->toArray(),
        $response->getNormalized()
      );
    }
    catch (\Exception $e) {
      $this->getLogger()->error('AI text-to-speech request failed: @error', [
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
          'description' => 'The generated audio files, each as {type, base64, mime_type, filename}',
        ],
        'model' => [
          'type' => 'string',
          'description' => 'The model used',
        ],
        'provider' => [
          'type' => 'string',
          'description' => 'The AI provider',
        ],
        'voice' => [
          'type' => 'string',
          'description' => 'The voice used',
        ],
        'text' => [
          'type' => 'string',
          'description' => 'The input text',
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    if (!$this->aiModelService->hasProvidersForOperationType('text_to_speech')) {
      return [
        'type' => 'object',
        'properties' => [
          'error_message' => [
            'type' => 'string',
            'title' => 'No provider enabled which supports Text to Speech operation',
            'enum' => [],
            'x-operation-type' => 'text_to_speech',
          ],
        ],
      ];
    }

    $available_models = $this->aiModelService->getAvailableModels('text_to_speech');
    $model_ids = array_keys($available_models);
    $model_options = [];

    foreach ($available_models as $model_id => $model_info) {
      $model_options[] = [
        'value' => $model_id,
        'label' => $model_info['name'] . ' (' . $model_info['provider'] . ')',
      ];
    }

    $default_model = $this->aiModelService->getDefaultModelForOperationType('text_to_speech');
    if (empty($default_model) && !empty($model_ids)) {
      $default_model = $model_ids[0];
    }

    return [
      'type' => 'object',
      'properties' => [
        'text' => [
          'type' => 'string',
          'title' => 'Text',
          'description' => 'Text to convert to speech',
          'required' => TRUE,
        ],
        'model' => [
          'type' => 'string',
          'title' => 'Model',
          'description' => 'AI model to use for text-to-speech',
          'default' => $default_model,
          'enum' => $model_ids,
          'options' => $model_options,
        ],
        'voice' => [
          'type' => 'string',
          'title' => 'Voice',
          'description' => 'Voice to use for speech generation',
          'default' => 'default',
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function validateParams(array $params): ValidationResult {
    if (empty($params['text'] ?? '')) {
      return ValidationResult::error('text', 'Text is required for text-to-speech.');
    }
    return ValidationResult::success();
  }

}
