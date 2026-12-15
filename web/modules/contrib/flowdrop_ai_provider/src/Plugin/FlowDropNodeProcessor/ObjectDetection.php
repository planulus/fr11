<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor;

use Drupal\ai\OperationType\GenericType\ImageFile;
use Drupal\ai\OperationType\ObjectDetection\ObjectDetectionInput;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\DTO\ValidationResult;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ExecutionContextAwareInterface;
use Drupal\flowdrop_ai_provider\Service\AiModelService;
use Drupal\flowdrop_ai_provider\Service\SecureFileLoader;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * AI-specific executor for Object Detection nodes.
 */
#[FlowDropNodeProcessor(
  id: 'object_detection',
  label: new TranslatableMarkup('Object Detection'),
  description: 'Detect and locate objects within images using AI models',
  version: '1.0.0',
)]
final class ObjectDetection extends AbstractFlowDropNodeProcessor implements ExecutionContextAwareInterface {

  use RunTagsTrait;

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected readonly LoggerChannelFactoryInterface $loggerFactory,
    protected readonly AiModelService $aiModelService,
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
      $container->get('flowdrop_ai_provider.secure_file_loader'),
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
    $model_id = $params->getString('model', '');

    if (empty($image_file) && empty($image_url)) {
      throw new \Exception('No image file or URL provided for object detection');
    }

    if (empty($model_id)) {
      $model_id = $this->aiModelService->getDefaultModelForOperationType('object_detection');
      if (empty($model_id)) {
        $available_models = $this->aiModelService->getAvailableModels('object_detection');
        $model_ids = array_keys($available_models);
        $model_id = !empty($model_ids) ? $model_ids[0] : '';
        if (empty($model_id)) {
          throw new \Exception('No AI models are configured. Please configure at least one AI provider.');
        }
      }
    }

    $model_config = $this->aiModelService->getModel($model_id, 'object_detection');
    if (!$model_config) {
      throw new \Exception("Model {$model_id} not found");
    }

    try {
      $provider = $this->aiProviderManager->createInstance($model_config['provider'], []);

      if (!empty($image_file)) {
        $image_data = $this->secureFileLoader->loadFromFile($image_file);
        $mime_type = mime_content_type($image_file);
        $image = new ImageFile($image_data, $mime_type, $image_file);
      }
      else {
        $image_data = $this->secureFileLoader->loadFromUrl($image_url);
        $image = new ImageFile($image_data, 'image/jpeg', basename($image_url));
      }

      $response = $provider->objectDetection(new ObjectDetectionInput($image), $model_id, $this->runTags());

      $detections = [];
      if (is_object($response) && method_exists($response, 'getNormalized')) {
        foreach ($response->getNormalized() as $item) {
          $detections[] = [
            'label' => $item->getLabel(),
            'confidence' => $item->getConfidenceScore(),
            'confidence_percentage' => $item->getConfidenceScorePercentage(),
            'box' => $item->getBox(),
          ];
        }
      }

      return [
        'detections' => $detections,
        'model' => $model_id,
        'provider' => $model_config['provider'],
      ];
    }
    catch (\Exception $e) {
      $this->getLogger()->error('Object detection request failed: @error', ['@error' => $e->getMessage()]);
      throw $e;
    }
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

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    if (!$this->aiModelService->hasProvidersForOperationType('object_detection')) {
      return [
        'type' => 'object',
        'properties' => [
          'error_message' => [
            'type' => 'string',
            'title' => 'No provider enabled which supports Object Detection operation',
            'enum' => [],
            'x-operation-type' => 'object_detection',
          ],
        ],
      ];
    }

    $available_models = $this->aiModelService->getAvailableModels('object_detection');
    $model_ids = array_keys($available_models);
    $model_options = [];
    foreach ($available_models as $model_id => $model_info) {
      $model_options[] = [
        'value' => $model_id,
        'label' => $model_info['name'] . ' (' . $model_info['provider'] . ')',
      ];
    }

    $default_model = $this->aiModelService->getDefaultModelForOperationType('object_detection');
    if (empty($default_model) && !empty($model_ids)) {
      $default_model = $model_ids[0];
    }

    return [
      'type' => 'object',
      'properties' => [
        'image_file' => [
          'type' => 'string',
          'title' => 'Image File Path',
          'description' => 'Path to the image file for object detection',
          'required' => FALSE,
        ],
        'image_url' => [
          'type' => 'string',
          'title' => 'Image URL',
          'description' => 'URL of the image for object detection',
          'required' => FALSE,
        ],
        'model' => [
          'type' => 'string',
          'title' => 'Model',
          'description' => 'AI model to use for object detection',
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
        'detections' => [
          'type' => 'array',
          'description' => 'Detected objects with label, confidence, and bounding box coordinates',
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
