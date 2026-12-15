<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor;

use Drupal\ai\OperationType\GenericType\ImageFile;
use Drupal\ai\OperationType\TextToImage\TextToImageInput;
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
 * AI-specific executor for Text to Image nodes.
 */
#[FlowDropNodeProcessor(
  id: "text_to_image",
  label: new TranslatableMarkup("Text to Image"),
  description: "Generate images from text descriptions using AI models",
  version: "1.0.0",
)]
final class TextToImage extends AbstractFlowDropNodeProcessor implements ExecutionContextAwareInterface {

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
    $prompt = $params->getString('prompt', '');

    // Get model_id from config, fallback to default configured model.
    $model_id = $params->getString('model', '');
    if (empty($model_id)) {
      $model_id = $this->aiModelService->getDefaultModelForOperationType('text_to_image');
      if (empty($model_id)) {
        $available_models = $this->aiModelService->getAvailableModels('text_to_image');
        $model_ids = array_keys($available_models);
        $model_id = !empty($model_ids) ? $model_ids[0] : '';

        if (empty($model_id)) {
          throw new \Exception('No AI models are configured. Please configure at least one AI provider.');
        }
      }
    }

    $width = $params->getInt('width', 512);
    $height = $params->getInt('height', 512);
    $num_images = $params->getInt('num_images', 1);

    if (empty($prompt)) {
      throw new \Exception('No prompt provided for text-to-image generation');
    }

    try {
      // Get model configuration.
      $model_config = $this->aiModelService->getModel($model_id, 'text_to_image');
      if (!$model_config) {
        throw new \Exception("Model {$model_id} not found");
      }

      // Execute AI text-to-image request.
      $images = $this->executeTextToImageRequest($prompt, $model_id, $width, $height, $num_images, $model_config);

      return [
        'images' => $images,
        'model' => $model_id,
        'provider' => $model_config['provider'],
        'prompt' => $prompt,
        'width' => $width,
        'height' => $height,
      ];
    }
    catch (\Exception $e) {
      $this->getLogger()->error('Text-to-image execution failed: @error', [
        '@error' => $e->getMessage(),
      ]);
      throw $e;
    }
  }

  /**
   * Execute text-to-image request with AI model.
   *
   * @return array<int, array{type: string, base64: string, mime_type: string, filename: string}>
   *   The generated images, serialized for the workflow data flow.
   */
  private function executeTextToImageRequest(string $prompt, string $model_id, int $width, int $height, int $num_images, array $model_config): array {
    try {
      $provider_id = $model_config['provider'] ?? 'ollama';

      // Get the AI provider instance.
      $provider = $this->aiProviderManager->createInstance($provider_id, [
        'width' => $width,
        'height' => $height,
        'num_images' => $num_images,
      ]);

      // Set up the text-to-image request.
      $tti_input = new TextToImageInput($prompt);

      // Call the provider's textToImage method.
      $response = $provider->textToImage($tti_input, $model_id, $this->runTags());

      // ImageFile objects are not JSON-serializable, so reduce each one to its
      // base64 array representation before it enters the workflow data flow.
      return array_map(
        fn(ImageFile $file) => $file->toArray(),
        $response->getNormalized()
      );
    }
    catch (\Exception $e) {
      $this->getLogger()->error('AI text-to-image request failed: @error', [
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
          'description' => 'The generated images, each as {type, base64, mime_type, filename}',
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
        'width' => [
          'type' => 'integer',
          'description' => 'Image width',
        ],
        'height' => [
          'type' => 'integer',
          'description' => 'Image height',
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    if (!$this->aiModelService->hasProvidersForOperationType('text_to_image')) {
      return [
        'type' => 'object',
        'properties' => [
          'error_message' => [
            'type' => 'string',
            'title' => 'No provider enabled which supports Text to Image operation',
            'enum' => [],
            'x-operation-type' => 'text_to_image',
          ],
        ],
      ];
    }

    $available_models = $this->aiModelService->getAvailableModels('text_to_image');
    $model_ids = array_keys($available_models);
    $model_options = [];

    foreach ($available_models as $model_id => $model_info) {
      $model_options[] = [
        'value' => $model_id,
        'label' => $model_info['name'] . ' (' . $model_info['provider'] . ')',
      ];
    }

    $default_model = $this->aiModelService->getDefaultModelForOperationType('text_to_image');
    if (empty($default_model) && !empty($model_ids)) {
      $default_model = $model_ids[0];
    }

    return [
      'type' => 'object',
      'properties' => [
        'prompt' => [
          'type' => 'string',
          'title' => 'Prompt',
          'description' => 'Text description of the image to generate',
          'format' => 'multiline',
          'required' => TRUE,
        ],
        'model' => [
          'type' => 'string',
          'title' => 'Model',
          'description' => 'AI model to use for text-to-image',
          'default' => $default_model,
          'enum' => $model_ids,
          'options' => $model_options,
        ],
        'width' => [
          'type' => 'integer',
          'title' => 'Width',
          'description' => 'Image width in pixels',
          'default' => 512,
          'minimum' => 256,
          'maximum' => 2048,
        ],
        'height' => [
          'type' => 'integer',
          'title' => 'Height',
          'description' => 'Image height in pixels',
          'default' => 512,
          'minimum' => 256,
          'maximum' => 2048,
        ],
        'num_images' => [
          'type' => 'integer',
          'title' => 'Number of Images',
          'description' => 'Number of images to generate',
          'default' => 1,
          'minimum' => 1,
          'maximum' => 10,
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function validateParams(array $params): ValidationResult {
    if (empty($params['prompt'] ?? '')) {
      return ValidationResult::error('prompt', 'Prompt is required for text-to-image generation.');
    }
    return ValidationResult::success();
  }

}
