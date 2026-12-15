<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor;

use Drupal\ai\OperationType\Summarization\SummarizationInput;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\DTO\ValidationResult;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ExecutionContextAwareInterface;
use Drupal\flowdrop_ai_provider\Service\AiModelService;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * AI-specific executor for Summarize nodes.
 */
#[FlowDropNodeProcessor(
  id: 'summarize',
  label: new TranslatableMarkup('Summarize'),
  description: 'Summarize long text into a shorter version using AI models',
  version: '1.0.0',
)]
final class Summarize extends AbstractFlowDropNodeProcessor implements ExecutionContextAwareInterface {

  use RunTagsTrait;

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected readonly LoggerChannelFactoryInterface $loggerFactory,
    protected readonly AiModelService $aiModelService,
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
      $container->get('ai.provider'),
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
    $prompt = $params->getString('prompt', '');
    $model_id = $params->getString('model', '');

    if (empty($text)) {
      throw new \Exception('No text provided for summarization');
    }

    if (empty($model_id)) {
      $model_id = $this->aiModelService->getDefaultModelForOperationType('summarize');
      if (empty($model_id)) {
        $available_models = $this->aiModelService->getAvailableModels('summarize');
        $model_ids = array_keys($available_models);
        $model_id = !empty($model_ids) ? $model_ids[0] : '';
        if (empty($model_id)) {
          throw new \Exception('No AI models are configured. Please configure at least one AI provider.');
        }
      }
    }

    $model_config = $this->aiModelService->getModel($model_id, 'summarize');
    if (!$model_config) {
      throw new \Exception("Model {$model_id} not found");
    }

    try {
      $provider = $this->aiProviderManager->createInstance($model_config['provider'], []);
      $input = new SummarizationInput($text, $prompt !== '' ? $prompt : NULL);
      $response = $provider->summarize($input, $model_id, $this->runTags());

      $summary = '';
      if (is_object($response) && method_exists($response, 'getNormalized')) {
        $summary = $response->getNormalized();
      }
      elseif (is_string($response)) {
        $summary = $response;
      }

      return [
        'summary' => $summary,
        'model' => $model_id,
        'provider' => $model_config['provider'],
      ];
    }
    catch (\Exception $e) {
      $this->getLogger()->error('Summarization request failed: @error', ['@error' => $e->getMessage()]);
      throw $e;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function validateParams(array $params): ValidationResult {
    if (empty($params['text'] ?? '')) {
      return ValidationResult::error('text', 'Text is required for summarization.');
    }
    return ValidationResult::success();
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    if (!$this->aiModelService->hasProvidersForOperationType('summarize')) {
      return [
        'type' => 'object',
        'properties' => [
          'error_message' => [
            'type' => 'string',
            'title' => 'No provider enabled which supports Summarize operation',
            'enum' => [],
            'x-operation-type' => 'summarize',
          ],
        ],
      ];
    }

    $available_models = $this->aiModelService->getAvailableModels('summarize');
    $model_ids = array_keys($available_models);
    $model_options = [];
    foreach ($available_models as $model_id => $model_info) {
      $model_options[] = [
        'value' => $model_id,
        'label' => $model_info['name'] . ' (' . $model_info['provider'] . ')',
      ];
    }

    $default_model = $this->aiModelService->getDefaultModelForOperationType('summarize');
    if (empty($default_model) && !empty($model_ids)) {
      $default_model = $model_ids[0];
    }

    return [
      'type' => 'object',
      'properties' => [
        'text' => [
          'type' => 'string',
          'title' => 'Text',
          'description' => 'Text to summarize',
          'format' => 'multiline',
          'required' => TRUE,
        ],
        'prompt' => [
          'type' => 'string',
          'title' => 'Custom Prompt',
          'description' => 'Optional prompt to guide the summarization style or focus',
          'format' => 'multiline',
          'required' => FALSE,
          'default' => '',
        ],
        'model' => [
          'type' => 'string',
          'title' => 'Model',
          'description' => 'AI model to use for summarization',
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
  public function getOutputSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'summary' => [
          'type' => 'string',
          'description' => 'The summarized text',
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

}
