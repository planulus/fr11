<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor;

use Drupal\ai\OperationType\Moderation\ModerationInput;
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
 * AI-specific executor for Moderation nodes.
 */
#[FlowDropNodeProcessor(
  id: "moderation",
  label: new TranslatableMarkup("Content Moderation"),
  description: "Moderate content for inappropriate or harmful material using AI",
  version: "1.0.0",
)]
final class Moderation extends AbstractFlowDropNodeProcessor implements ExecutionContextAwareInterface {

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
      $model_id = $this->aiModelService->getDefaultModelForOperationType('moderation');
      if (empty($model_id)) {
        $available_models = $this->aiModelService->getAvailableModels('moderation');
        $model_ids = array_keys($available_models);
        $model_id = !empty($model_ids) ? $model_ids[0] : '';

        if (empty($model_id)) {
          throw new \Exception('No AI models are configured. Please configure at least one AI provider.');
        }
      }
    }

    if (empty($text)) {
      throw new \Exception('No text provided for moderation');
    }

    try {
      // Get model configuration.
      $model_config = $this->aiModelService->getModel($model_id, 'moderation');
      if (!$model_config) {
        throw new \Exception("Model {$model_id} not found");
      }

      // Execute AI moderation request.
      $response = $this->executeModerationRequest($text, $model_id, $model_config);

      return [
        'flagged' => $response['flagged'],
        'information' => $response['information'],
        'message' => $response['message'],
        'model' => $model_id,
        'provider' => $model_config['provider'],
      ];
    }
    catch (\Exception $e) {
      $this->getLogger()->error('Content moderation execution failed: @error', [
        '@error' => $e->getMessage(),
      ]);
      throw $e;
    }
  }

  /**
   * Execute moderation request with AI model.
   *
   * @return array{flagged: bool, information: array, message: string}
   *   The moderation verdict, serialized for the workflow data flow.
   */
  private function executeModerationRequest(string $text, string $model_id, array $model_config): array {
    try {
      $provider_id = $model_config['provider'] ?? 'ollama';

      // Get the AI provider instance.
      $provider = $this->aiProviderManager->createInstance($provider_id, []);

      // Set up the moderation request.
      $moderation_input = new ModerationInput($text);

      // Call the provider's moderation method.
      $response = $provider->moderation($moderation_input, $model_id, $this->runTags());

      // getNormalized() returns a ModerationResponse object. The message is a
      // TranslatableMarkup, which is not JSON-serializable — cast it.
      $normalized = $response->getNormalized();
      $message = $normalized->getMessage();

      return [
        'flagged' => (bool) $normalized->isFlagged(),
        'information' => $normalized->getInformation(),
        'message' => $message === NULL ? '' : (string) $message,
      ];
    }
    catch (\Exception $e) {
      $this->getLogger()->error('AI moderation request failed: @error', [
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
        'flagged' => [
          'type' => 'boolean',
          'description' => 'Whether the content was flagged',
        ],
        'information' => [
          'type' => 'object',
          'description' => 'Provider-specific moderation details, such as per-category scores',
        ],
        'message' => [
          'type' => 'string',
          'description' => 'Human-readable explanation of the verdict, when the provider gives one',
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
    if (!$this->aiModelService->hasProvidersForOperationType('moderation')) {
      return [
        'type' => 'object',
        'properties' => [
          'error_message' => [
            'type' => 'string',
            'title' => 'No provider enabled which supports Moderation operation',
            'enum' => [],
            'x-operation-type' => 'moderation',
          ],
        ],
      ];
    }

    $available_models = $this->aiModelService->getAvailableModels('moderation');
    $model_ids = array_keys($available_models);
    $model_options = [];

    foreach ($available_models as $model_id => $model_info) {
      $model_options[] = [
        'value' => $model_id,
        'label' => $model_info['name'] . ' (' . $model_info['provider'] . ')',
      ];
    }

    $default_model = $this->aiModelService->getDefaultModelForOperationType('moderation');
    if (empty($default_model) && !empty($model_ids)) {
      $default_model = $model_ids[0];
    }

    return [
      'type' => 'object',
      'properties' => [
        'text' => [
          'type' => 'string',
          'title' => 'Text',
          'description' => 'Text content to moderate',
          'format' => 'multiline',
          'required' => TRUE,
        ],
        'model' => [
          'type' => 'string',
          'title' => 'Model',
          'description' => 'AI model to use for content moderation',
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
    if (empty($params['text'] ?? '')) {
      return ValidationResult::error('text', 'Text content is required for moderation.');
    }
    return ValidationResult::success();
  }

}
