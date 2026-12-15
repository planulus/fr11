<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor;

use Drupal\ai\OperationType\Rerank\ReRankInput;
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
 * AI-specific executor for Rerank nodes.
 */
#[FlowDropNodeProcessor(
  id: 'rerank',
  label: new TranslatableMarkup('Rerank'),
  description: 'Rerank a list of documents by relevance to a query using AI models',
  version: '1.0.0',
)]
final class Rerank extends AbstractFlowDropNodeProcessor implements ExecutionContextAwareInterface {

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
    $query = $params->getString('query', '');
    $documents = $params->getArray('documents', []);
    $top_n = $params->getInt('top_n', 0);
    $model_id = $params->getString('model', '');

    if (empty($query)) {
      throw new \Exception('No query provided for reranking');
    }
    if (empty($documents)) {
      throw new \Exception('No documents provided for reranking');
    }

    if (empty($model_id)) {
      $model_id = $this->aiModelService->getDefaultModelForOperationType('rerank');
      if (empty($model_id)) {
        $available_models = $this->aiModelService->getAvailableModels('rerank');
        $model_ids = array_keys($available_models);
        $model_id = !empty($model_ids) ? $model_ids[0] : '';
        if (empty($model_id)) {
          throw new \Exception('No AI models are configured. Please configure at least one AI provider.');
        }
      }
    }

    $model_config = $this->aiModelService->getModel($model_id, 'rerank');
    if (!$model_config) {
      throw new \Exception("Model {$model_id} not found");
    }

    try {
      $provider = $this->aiProviderManager->createInstance($model_config['provider'], []);
      $input = new ReRankInput($query, $documents, $top_n);
      $response = $provider->rerank($input, $model_id, $this->runTags());

      $results = [];
      if (is_object($response) && method_exists($response, 'getNormalized')) {
        $results = $response->getNormalized();
      }

      return [
        'results' => $results,
        'model' => $model_id,
        'provider' => $model_config['provider'],
      ];
    }
    catch (\Exception $e) {
      $this->getLogger()->error('Rerank request failed: @error', ['@error' => $e->getMessage()]);
      throw $e;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function validateParams(array $params): ValidationResult {
    if (empty($params['query'] ?? '')) {
      return ValidationResult::error('query', 'Query is required for reranking.');
    }
    if (empty($params['documents'] ?? [])) {
      return ValidationResult::error('documents', 'Documents are required for reranking.');
    }
    return ValidationResult::success();
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    if (!$this->aiModelService->hasProvidersForOperationType('rerank')) {
      return [
        'type' => 'object',
        'properties' => [
          'error_message' => [
            'type' => 'string',
            'title' => 'No provider enabled which supports Rerank operation',
            'enum' => [],
            'x-operation-type' => 'rerank',
          ],
        ],
      ];
    }

    $available_models = $this->aiModelService->getAvailableModels('rerank');
    $model_ids = array_keys($available_models);
    $model_options = [];
    foreach ($available_models as $model_id => $model_info) {
      $model_options[] = [
        'value' => $model_id,
        'label' => $model_info['name'] . ' (' . $model_info['provider'] . ')',
      ];
    }

    $default_model = $this->aiModelService->getDefaultModelForOperationType('rerank');
    if (empty($default_model) && !empty($model_ids)) {
      $default_model = $model_ids[0];
    }

    return [
      'type' => 'object',
      'properties' => [
        'query' => [
          'type' => 'string',
          'title' => 'Query',
          'description' => 'The query to rank documents against',
          'required' => TRUE,
        ],
        'documents' => [
          'type' => 'array',
          'title' => 'Documents',
          'description' => 'List of document strings to rerank',
          'required' => TRUE,
        ],
        'top_n' => [
          'type' => 'integer',
          'title' => 'Top N',
          'description' => 'Number of top results to return. Set to 0 to return all.',
          'default' => 0,
          'minimum' => 0,
          'required' => FALSE,
        ],
        'model' => [
          'type' => 'string',
          'title' => 'Model',
          'description' => 'AI model to use for reranking',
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
        'results' => [
          'type' => 'array',
          'description' => 'Reranked documents in order of relevance to the query',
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
