<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor;

use Drupal\ai\OperationType\Embeddings\EmbeddingsOutput;
use Drupal\ai\OperationType\Embeddings\EmbeddingsInput;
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
 * AI-specific executor for Embeddings nodes.
 */
#[FlowDropNodeProcessor(
  id: "embeddings",
  label: new TranslatableMarkup("Embeddings"),
  description: "Generate vector embeddings from text using AI models",
  version: "1.0.0",
)]
final class Embeddings extends AbstractFlowDropNodeProcessor implements ExecutionContextAwareInterface {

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
    $texts = $params->getArray('texts', []);
    $model_option = $params->getString('model', '');

    // Resolve provider and model. The model field uses the standard Drupal AI
    // 'provider_id__model_id' composite format. Legacy configs storing only a
    // model ID are handled via a registry lookup fallback.
    if (!empty($model_option) && str_contains($model_option, '__')) {
      [$provider_id, $model_id] = explode('__', $model_option, 2);
    }
    elseif (!empty($model_option)) {
      // Legacy flat model_id — look up the provider from the model registry.
      $model_config = $this->aiModelService
        ->getModel($model_option, 'embeddings');
      if (!$model_config) {
        throw new \Exception(
          "Model {$model_option} not found. "
          . "Re-configure the Embeddings node to select a provider and model."
        );
      }
      $provider_id = $model_config['provider'];
      $model_id = $model_option;
    }
    else {
      // No model configured — fall back to the Drupal AI default.
      $default = $this->aiProviderManager
        ->getDefaultProviderForOperationType('embeddings');
      if (empty($default['provider_id']) || empty($default['model_id'])) {
        $available = $this->aiModelService->getAvailableModels('embeddings');
        if (empty($available)) {
          throw new \Exception(
            'No AI models are configured for embeddings. '
            . 'Please configure at least one AI provider.'
          );
        }
        $first = reset($available);
        $provider_id = $first['provider'];
        $model_id = array_key_first($available);
      }
      else {
        $provider_id = $default['provider_id'];
        $model_id = $default['model_id'];
      }
    }

    // If single text provided, convert to array.
    if (!empty($text) && empty($texts)) {
      $texts = [$text];
    }

    if (empty($texts)) {
      throw new \Exception('No text provided for embeddings generation');
    }

    try {
      $response = $this->executeEmbeddingsRequest(
        $texts,
        $model_id,
        $provider_id,
      );

      return [
        'embeddings' => $response['embeddings'],
        'dimensions' => $response['dimensions'] ?? 0,
        'model' => $model_id,
        'provider' => $provider_id,
        'num_texts' => count($texts),
      ];
    }
    catch (\Exception $e) {
      $this->getLogger()->error('Embeddings generation failed: @error', [
        '@error' => $e->getMessage(),
      ]);
      throw $e;
    }
  }

  /**
   * Execute embeddings request with AI model.
   */
  private function executeEmbeddingsRequest(
    array $texts,
    string $model_id,
    string $provider_id,
  ): array {
    try {
      $provider = $this->aiProviderManager->createInstance($provider_id, []);

      $embeddings = [];
      $dimensions = 0;

      foreach ($texts as $text) {
        $embeddings_input = new EmbeddingsInput((string) $text);
        $response = $provider->embeddings($embeddings_input, $model_id, $this->runTags());

        if ($response instanceof EmbeddingsOutput) {
          $vector = $response->getNormalized();
        }
        elseif (is_array($response)) {
          $vector = $response;
        }
        else {
          $vector = [];
        }

        $embeddings[] = $vector;
        if ($dimensions === 0 && !empty($vector)) {
          $dimensions = count($vector);
        }
      }

      return [
        'embeddings' => $embeddings,
        'dimensions' => $dimensions,
      ];
    }
    catch (\Exception $e) {
      $this->getLogger()->error('AI embeddings request failed: @error', [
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
        'embeddings' => [
          'type' => 'array',
          'description' => 'The generated vector embeddings',
        ],
        'dimensions' => [
          'type' => 'integer',
          'description' => 'The dimensions of the embeddings',
        ],
        'model' => [
          'type' => 'string',
          'description' => 'The model used',
        ],
        'provider' => [
          'type' => 'string',
          'description' => 'The AI provider',
        ],
        'num_texts' => [
          'type' => 'integer',
          'description' => 'Number of texts embedded',
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    if (!$this->aiModelService->hasProvidersForOperationType('embeddings')) {
      return [
        'type' => 'object',
        'properties' => [
          'error_message' => [
            'type' => 'string',
            'title' => 'No provider enabled which supports Embeddings operation',
            'enum' => [],
            'x-operation-type' => 'embeddings',
          ],
        ],
      ];
    }

    // Use the standard Drupal AI 'provider_id__model_id' composite format so
    // models from every installed provider appear and the correct provider is
    // always resolved at runtime without an ambiguous registry lookup.
    $raw_options = $this->aiProviderManager
      ->getSimpleProviderModelOptions('embeddings', FALSE);

    $model_keys = [];
    $model_options = [];
    foreach ($raw_options as $key => $label) {
      $model_keys[] = $key;
      $model_options[] = ['value' => $key, 'label' => (string) $label];
    }

    $default_model = $this->aiProviderManager
      ->getSimpleDefaultProviderOptions('embeddings');
    if (empty($default_model) && !empty($model_keys)) {
      $default_model = $model_keys[0];
    }

    return [
      'type' => 'object',
      'properties' => [
        'text' => [
          'type' => 'string',
          'title' => 'Text',
          'description' => 'Single text to generate embeddings for',
          'format' => 'multiline',
          'required' => FALSE,
        ],
        'texts' => [
          'type' => 'array',
          'title' => 'Texts',
          'description' => 'Array of texts to generate embeddings for',
          'required' => FALSE,
        ],
        'model' => [
          'type' => 'string',
          'title' => 'Model',
          'description' => 'AI provider and model to use for embeddings',
          'default' => $default_model,
          'enum' => $model_keys,
          'options' => $model_options,
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function validateParams(array $params): ValidationResult {
    if (empty($params['text'] ?? '') && empty($params['texts'] ?? [])) {
      return ValidationResult::error(
        'text',
        'Either text or texts is required for embeddings.',
      );
    }
    return ValidationResult::success();
  }

}
