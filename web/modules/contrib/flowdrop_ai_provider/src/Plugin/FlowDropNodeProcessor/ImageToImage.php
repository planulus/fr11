<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor;

use Drupal\ai\OperationType\GenericType\ImageFile;
use Drupal\ai\OperationType\ImageToImage\ImageToImageInput;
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
 * AI-specific executor for Image to Image nodes.
 */
#[FlowDropNodeProcessor(
  id: "image_to_image",
  label: new TranslatableMarkup("Image to Image"),
  description: "Transform images using AI models (style transfer, enhancement, etc.)",
  version: "1.0.0",
)]
final class ImageToImage extends AbstractFlowDropNodeProcessor implements ExecutionContextAwareInterface {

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
    $prompt = $params->getString('prompt', '');

    // Get model_id from config, fallback to default configured model.
    $model_id = $params->getString('model', '');
    if (empty($model_id)) {
      $model_id = $this->aiModelService->getDefaultModelForOperationType('image_to_image');
      if (empty($model_id)) {
        $available_models = $this->aiModelService->getAvailableModels('image_to_image');
        $model_ids = array_keys($available_models);
        $model_id = !empty($model_ids) ? $model_ids[0] : '';

        if (empty($model_id)) {
          throw new \Exception('No AI models are configured. Please configure at least one AI provider.');
        }
      }
    }

    $strength = $params->getFloat('strength', 0.8);

    if (empty($image_file) && empty($image_url)) {
      throw new \Exception('No image file or URL provided for transformation');
    }

    try {
      // Get model configuration.
      $model_config = $this->aiModelService->getModel($model_id, 'image_to_image');
      if (!$model_config) {
        throw new \Exception("Model {$model_id} not found");
      }

      // Execute AI image-to-image request.
      $images = $this->executeImageToImageRequest($image_file, $image_url, $strength, $model_id, $model_config);

      return [
        'images' => $images,
        'model' => $model_id,
        'provider' => $model_config['provider'],
        'prompt' => $prompt,
      ];
    }
    catch (\Exception $e) {
      $this->getLogger()->error('Image-to-image execution failed: @error', [
        '@error' => $e->getMessage(),
      ]);
      throw $e;
    }
  }

  /**
   * Execute image-to-image request with AI model.
   *
   * @return array<int, array{type: string, base64: string, mime_type: string, filename: string}>
   *   The generated images, serialized for the workflow data flow.
   */
  private function executeImageToImageRequest(string $image_file, string $image_url, float $strength, string $model_id, array $model_config): array {
    try {
      $provider_id = $model_config['provider'] ?? 'ollama';

      // Get the AI provider instance.
      $provider = $this->aiProviderManager->createInstance($provider_id, [
        'strength' => $strength,
      ]);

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

      // Set up the image-to-image request.
      // @todo ImageToImageInput takes only the source image, so the configured
      // prompt cannot be forwarded to the provider yet. Remove the prompt
      // parameter or pass it once the ai module's operation type supports it.
      $i2i_input = new ImageToImageInput($image);

      // Call the provider's imageToImage method.
      $response = $provider->imageToImage($i2i_input, $model_id, $this->runTags());

      // ImageFile objects are not JSON-serializable, so reduce each one to its
      // base64 array representation before it enters the workflow data flow.
      return array_map(
        fn(ImageFile $file) => $file->toArray(),
        $response->getNormalized()
      );
    }
    catch (\Exception $e) {
      $this->getLogger()->error('AI image-to-image request failed: @error', [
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
        'images' => [
          'type' => 'array',
          'description' => 'The transformed images, each as {type, base64, mime_type, filename}',
        ],
        'model' => [
          'type' => 'string',
          'description' => 'The model used',
        ],
        'provider' => [
          'type' => 'string',
          'description' => 'The AI provider',
        ],
        'prompt' => [
          'type' => 'string',
          'description' => 'The prompt used',
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    if (!$this->aiModelService->hasProvidersForOperationType('image_to_image')) {
      return [
        'type' => 'object',
        'properties' => [
          'error_message' => [
            'type' => 'string',
            'title' => 'No provider enabled which supports Image to Image operation',
            'enum' => [],
            'x-operation-type' => 'image_to_image',
          ],
        ],
      ];
    }

    $available_models = $this->aiModelService->getAvailableModels('image_to_image');
    $model_ids = array_keys($available_models);
    $model_options = [];

    foreach ($available_models as $model_id => $model_info) {
      $model_options[] = [
        'value' => $model_id,
        'label' => $model_info['name'] . ' (' . $model_info['provider'] . ')',
      ];
    }

    $default_model = $this->aiModelService->getDefaultModelForOperationType('image_to_image');
    if (empty($default_model) && !empty($model_ids)) {
      $default_model = $model_ids[0];
    }

    return [
      'type' => 'object',
      'properties' => [
        'image_file' => [
          'type' => 'string',
          'title' => 'Image File Path',
          'description' => 'Path to image file to transform',
          'required' => FALSE,
        ],
        'image_url' => [
          'type' => 'string',
          'title' => 'Image URL',
          'description' => 'URL to image file to transform',
          'required' => FALSE,
        ],
        'prompt' => [
          'type' => 'string',
          'title' => 'Transformation Prompt',
          'description' => 'Description of how to transform the image',
          'format' => 'multiline',
          'required' => FALSE,
        ],
        'model' => [
          'type' => 'string',
          'title' => 'Model',
          'description' => 'AI model to use for image transformation',
          'default' => $default_model,
          'enum' => $model_ids,
          'options' => $model_options,
        ],
        'strength' => [
          'type' => 'number',
          'title' => 'Transformation Strength',
          'description' => 'How much to transform the image (0.0 to 1.0)',
          'default' => 0.8,
          'minimum' => 0,
          'maximum' => 1,
          'step' => 0.01,
          'format' => 'range',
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
