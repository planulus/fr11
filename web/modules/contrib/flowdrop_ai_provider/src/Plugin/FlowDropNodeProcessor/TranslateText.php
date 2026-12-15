<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor;

use Drupal\ai\OperationType\TranslateText\TranslateTextInput;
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
 * AI-specific executor for Translate Text nodes.
 */
#[FlowDropNodeProcessor(
  id: "translate_text",
  label: new TranslatableMarkup("Translate Text"),
  description: "Translate text between languages using AI models",
  version: "1.0.0",
)]
final class TranslateText extends AbstractFlowDropNodeProcessor implements ExecutionContextAwareInterface {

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
    $source_language = $params->getString('source_language', '');
    $target_language = $params->getString('target_language', 'en');

    // Get model_id from config, fallback to default configured model.
    $model_id = $params->getString('model', '');
    if (empty($model_id)) {
      $model_id = $this->aiModelService->getDefaultModelForOperationType('translate_text');
      if (empty($model_id)) {
        $available_models = $this->aiModelService->getAvailableModels('translate_text');
        $model_ids = array_keys($available_models);
        $model_id = !empty($model_ids) ? $model_ids[0] : '';

        if (empty($model_id)) {
          throw new \Exception('No AI models are configured. Please configure at least one AI provider.');
        }
      }
    }

    if (empty($text)) {
      throw new \Exception('No text provided for translation');
    }

    try {
      // Get model configuration.
      $model_config = $this->aiModelService->getModel($model_id, 'translate_text');
      if (!$model_config) {
        throw new \Exception("Model {$model_id} not found");
      }

      // Execute AI translation request.
      $response = $this->executeTranslateRequest($text, $source_language, $target_language, $model_id, $model_config);

      $this->getLogger()->info('Text translation executed successfully with model @model', [
        '@model' => $model_id,
      ]);

      return [
        'translated_text' => $response['translated_text'],
        'source_language' => $source_language,
        'target_language' => $target_language,
        'model' => $model_id,
        'provider' => $model_config['provider'],
      ];
    }
    catch (\Exception $e) {
      $this->getLogger()->error('Text translation execution failed: @error', [
        '@error' => $e->getMessage(),
      ]);
      throw $e;
    }
  }

  /**
   * Execute translate request with AI model.
   */
  private function executeTranslateRequest(string $text, string $source_language, string $target_language, string $model_id, array $model_config): array {
    try {
      $provider_id = $model_config['provider'] ?? 'ollama';

      // Get the AI provider instance.
      $provider = $this->aiProviderManager->createInstance($provider_id, [
        'source_language' => $source_language,
        'target_language' => $target_language,
      ]);

      // Set up the translation request.
      $translate_input = new TranslateTextInput($text, $source_language, $target_language);

      // Call the provider's translateText method.
      $response = $provider->translateText($translate_input, $model_id, $this->runTags());

      // TranslateTextOutput::getNormalized() returns the translation as a
      // string.
      return [
        'translated_text' => $response->getNormalized(),
      ];
    }
    catch (\Exception $e) {
      $this->getLogger()->error('AI translation request failed: @error', [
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
        'translated_text' => [
          'type' => 'string',
          'description' => 'The translated text',
        ],
        'source_language' => [
          'type' => 'string',
          'description' => 'Source language code',
        ],
        'target_language' => [
          'type' => 'string',
          'description' => 'Target language code',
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
    if (!$this->aiModelService->hasProvidersForOperationType('translate_text')) {
      return [
        'type' => 'object',
        'properties' => [
          'error_message' => [
            'type' => 'string',
            'title' => 'No provider enabled which supports Translate Text operation',
            'enum' => [],
            'x-operation-type' => 'translate_text',
          ],
        ],
      ];
    }

    $available_models = $this->aiModelService->getAvailableModels('translate_text');
    $model_ids = array_keys($available_models);
    $model_options = [];

    foreach ($available_models as $model_id => $model_info) {
      $model_options[] = [
        'value' => $model_id,
        'label' => $model_info['name'] . ' (' . $model_info['provider'] . ')',
      ];
    }

    $default_model = $this->aiModelService->getDefaultModelForOperationType('translate_text');
    if (empty($default_model) && !empty($model_ids)) {
      $default_model = $model_ids[0];
    }

    return [
      'type' => 'object',
      'properties' => [
        'text' => [
          'type' => 'string',
          'title' => 'Text',
          'description' => 'Text to translate',
          'format' => 'multiline',
          'required' => TRUE,
        ],
        'source_language' => [
          'type' => 'string',
          'title' => 'Source Language',
          'description' => 'Source language code (leave empty for auto-detect)',
          'required' => FALSE,
        ],
        'model' => [
          'type' => 'string',
          'title' => 'Model',
          'description' => 'AI model to use for translation',
          'default' => $default_model,
          'enum' => $model_ids,
          'options' => $model_options,
        ],
        'target_language' => [
          'type' => 'string',
          'title' => 'Target Language',
          'description' => 'Language code to translate to (e.g., en, es, fr, de)',
          'default' => 'en',
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function validateParams(array $params): ValidationResult {
    if (empty($params['text'] ?? '')) {
      return ValidationResult::error('text', 'Text is required for translation.');
    }
    return ValidationResult::success();
  }

}
