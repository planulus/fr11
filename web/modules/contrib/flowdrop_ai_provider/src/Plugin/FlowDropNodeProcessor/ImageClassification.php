<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor;

use Drupal\ai\OperationType\GenericType\ImageFile;
use Drupal\ai\OperationType\ImageClassification\ImageClassificationInput;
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
 * AI-specific executor for Image Classification nodes.
 */
#[FlowDropNodeProcessor(
  id: "image_classification",
  label: new TranslatableMarkup("Image Classification"),
  description: "Classify images and identify their content using AI models",
  version: "1.0.0",
)]
final class ImageClassification extends AbstractFlowDropNodeProcessor implements ExecutionContextAwareInterface {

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
    $image_file = $params->getString('image_file', '');
    $image_url = $params->getString('image_url', '');
    $labels = $params->getArray('labels', []);

    // Get model_id from config, fallback to default configured model.
    $model_id = $params->getString('model', '');
    if (empty($model_id)) {
      $model_id = $this->aiModelService->getDefaultModelForOperationType('image_classification');
      if (empty($model_id)) {
        $available_models = $this->aiModelService->getAvailableModels('image_classification');
        $model_ids = array_keys($available_models);
        $model_id = !empty($model_ids) ? $model_ids[0] : '';

        if (empty($model_id)) {
          throw new \Exception('No AI models are configured. Please configure at least one AI provider.');
        }
      }
    }

    if (empty($image_file) && empty($image_url)) {
      throw new \Exception('No image file or URL provided for classification');
    }

    try {
      // Get model configuration.
      $model_config = $this->aiModelService->getModel($model_id, 'image_classification');
      if (!$model_config) {
        throw new \Exception("Model {$model_id} not found");
      }

      // Execute AI image classification request.
      $response = $this->executeImageClassificationRequest($image_file, $image_url, $labels, $model_id, $model_config);

      $this->getLogger()->info('Image classification executed successfully with model @model', [
        '@model' => $model_id,
      ]);

      return [
        'classifications' => $response['classifications'],
        'model' => $model_id,
        'provider' => $model_config['provider'],
      ];
    }
    catch (\Exception $e) {
      $this->getLogger()->error('Image classification execution failed: @error', [
        '@error' => $e->getMessage(),
      ]);
      throw $e;
    }
  }

  /**
   * Execute image classification request with AI model.
   */
  private function executeImageClassificationRequest(string $image_file, string $image_url, array $labels, string $model_id, array $model_config): array {
    try {
      $provider_id = $model_config['provider'] ?? 'ollama';

      // Get the AI provider instance.
      $provider = $this->aiProviderManager->createInstance($provider_id, []);

      // Create ImageFile object using secure loader.
      if (!empty($image_file)) {
        $image_data = $this->secureFileLoader->loadFromFile($image_file);
        $mime_type = mime_content_type($image_file);
        $image = new ImageFile($image_data, $mime_type, $image_file);
      }
      else {
        $image_data = $this->secureFileLoader->loadFromUrl($image_url);
        $mime_type = 'image/jpeg';
        $image = new ImageFile($image_data, $mime_type, basename($image_url));
      }

      // Set up the image classification request.
      $classification_input = new ImageClassificationInput($image, $labels);

      // Call the provider's imageClassification method.
      $response = $provider->imageClassification($classification_input, $model_id, $this->runTags());

      // Extract the response classifications.
      $classifications = [];

      if (is_object($response) && method_exists($response, 'getNormalized')) {
        $items = $response->getNormalized();
        foreach ($items as $item) {
          $classifications[] = [
            'label' => $item->getLabel(),
            'confidence' => $item->getConfidenceScore(),
            'confidence_percentage' => $item->getConfidenceScorePercentage(),
          ];
        }
      }

      return [
        'classifications' => $classifications,
      ];
    }
    catch (\Exception $e) {
      $this->getLogger()->error('AI image classification request failed: @error', [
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
        'classifications' => [
          'type' => 'array',
          'description' => 'The classification results',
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
    if (!$this->aiModelService->hasProvidersForOperationType('image_classification')) {
      return [
        'type' => 'object',
        'properties' => [
          'error_message' => [
            'type' => 'string',
            'title' => 'No provider enabled which supports Image Classification operation',
            'enum' => [],
            'x-operation-type' => 'image_classification',
          ],
        ],
      ];
    }

    $available_models = $this->aiModelService->getAvailableModels('image_classification');
    $model_ids = array_keys($available_models);
    $model_options = [];

    foreach ($available_models as $model_id => $model_info) {
      $model_options[] = [
        'value' => $model_id,
        'label' => $model_info['name'] . ' (' . $model_info['provider'] . ')',
      ];
    }

    $default_model = $this->aiModelService->getDefaultModelForOperationType('image_classification');
    if (empty($default_model) && !empty($model_ids)) {
      $default_model = $model_ids[0];
    }

    return [
      'type' => 'object',
      'properties' => [
        'image_file' => [
          'type' => 'string',
          'title' => 'Image File Path',
          'description' => 'Path to image file to classify',
          'required' => FALSE,
        ],
        'image_url' => [
          'type' => 'string',
          'title' => 'Image URL',
          'description' => 'URL to image file to classify',
          'required' => FALSE,
        ],
        'labels' => [
          'type' => 'array',
          'title' => 'Filter Labels',
          'description' => 'Optional labels to filter classification results',
          'required' => FALSE,
        ],
        'model' => [
          'type' => 'string',
          'title' => 'Model',
          'description' => 'AI model to use for image classification',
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
    if (empty($params['image_file'] ?? '') && empty($params['image_url'] ?? '')) {
      return ValidationResult::error('image_file', 'Either image file or image URL is required.');
    }
    return ValidationResult::success();
  }

}
