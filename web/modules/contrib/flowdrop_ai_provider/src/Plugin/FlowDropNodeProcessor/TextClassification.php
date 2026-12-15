<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor;

use Drupal\ai\OperationType\TextClassification\TextClassificationInput;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\DTO\ValidationResult;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ExecutionContextAwareInterface;
use Drupal\flowdrop_ai_provider\Service\AiModelService;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * AI-specific executor for Text Classification nodes.
 */
#[FlowDropNodeProcessor(
  id: "text_classification",
  label: new TranslatableMarkup("Text Classification"),
  description: "Classify text into labels using AI models",
  version: "1.0.0",
)]
final class TextClassification extends AbstractFlowDropNodeProcessor implements ExecutionContextAwareInterface {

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
      $container->get("logger.factory"),
      $container->get("flowdrop_ai_provider.model_service"),
      $container->get("ai.provider"),
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function getLogger(): LoggerChannelInterface {
    return $this->loggerFactory->get("flowdrop_node_processor");
  }

  /**
   * {@inheritdoc}
   */
  public function process(ParameterBagInterface $params): array {
    $text = $params->getString("text", "");
    $labels = array_values(array_filter(array_map("strval", $params->getArray("labels", [])), static fn (string $label): bool => trim($label) !== ""));
    $model_id = $params->getString("model", "");

    if (empty($text)) {
      throw new \Exception("No text provided for classification");
    }

    if (empty($model_id)) {
      $model_id = $this->aiModelService->getDefaultModelForOperationType("text_classification");
      if (empty($model_id)) {
        $available_models = $this->aiModelService->getAvailableModels("text_classification");
        $model_ids = array_keys($available_models);
        $model_id = !empty($model_ids) ? $model_ids[0] : "";
        if (empty($model_id)) {
          throw new \Exception("No AI models are configured. Please configure at least one AI provider.");
        }
      }
    }

    $model_config = $this->aiModelService->getModel($model_id, "text_classification");
    if (!$model_config) {
      throw new \Exception("Model {$model_id} not found");
    }

    try {
      $provider = $this->aiProviderManager->createInstance($model_config["provider"], []);
      $response = $provider->textClassification(new TextClassificationInput($text, $labels), $model_id, $this->runTags());

      $classifications = [];
      foreach ($response->getNormalized() as $item) {
        $classifications[] = [
          "label" => $item->getLabel(),
          "confidence" => $item->getConfidenceScore(),
          "confidence_percentage" => $item->getConfidenceScorePercentage(),
        ];
      }

      // Providers do not guarantee ordering, so pick the top label by score.
      $top = NULL;
      foreach ($classifications as $classification) {
        if ($top === NULL || ($classification["confidence"] ?? 0.0) > ($top["confidence"] ?? 0.0)) {
          $top = $classification;
        }
      }

      return [
        "classifications" => $classifications,
        "top_label" => $top["label"] ?? "",
        "model" => $model_id,
        "provider" => $model_config["provider"],
      ];
    }
    catch (\Exception $e) {
      $this->getLogger()->error("Text classification request failed: @error", ["@error" => $e->getMessage()]);
      throw $e;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function validateParams(array $params): ValidationResult {
    if (empty($params["text"] ?? "")) {
      return ValidationResult::error("text", "Text is required for classification.");
    }
    return ValidationResult::success();
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    if (!$this->aiModelService->hasProvidersForOperationType("text_classification")) {
      return [
        "type" => "object",
        "properties" => [
          "error_message" => [
            "type" => "string",
            "title" => "No provider enabled which supports Text Classification operation",
            "enum" => [],
            "x-operation-type" => "text_classification",
          ],
        ],
      ];
    }

    $available_models = $this->aiModelService->getAvailableModels("text_classification");
    $model_ids = array_keys($available_models);
    $model_options = [];
    foreach ($available_models as $model_id => $model_info) {
      $model_options[] = [
        "value" => $model_id,
        "label" => $model_info["name"] . " (" . $model_info["provider"] . ")",
      ];
    }

    $default_model = $this->aiModelService->getDefaultModelForOperationType("text_classification");
    if (empty($default_model) && !empty($model_ids)) {
      $default_model = $model_ids[0];
    }

    return [
      "type" => "object",
      "properties" => [
        "text" => [
          "type" => "string",
          "title" => "Text",
          "description" => "Text to classify",
          "format" => "multiline",
          "required" => TRUE,
        ],
        "labels" => [
          "type" => "array",
          "title" => "Labels",
          "description" => "Candidate labels. Required by zero-shot models, optional filter for others",
          "required" => FALSE,
          "default" => [],
        ],
        "model" => [
          "type" => "string",
          "title" => "Model",
          "description" => "AI model to use for text classification",
          "default" => $default_model,
          "enum" => $model_ids,
          "options" => $model_options,
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    return [
      "type" => "object",
      "properties" => [
        "classifications" => [
          "type" => "array",
          "description" => "The classification results",
          "items" => [
            "type" => "object",
            "properties" => [
              "label" => ["type" => "string"],
              "confidence" => ["type" => "number"],
              "confidence_percentage" => ["type" => "number"],
            ],
          ],
        ],
        "top_label" => [
          "type" => "string",
          "description" => "The label with the highest confidence",
        ],
        "model" => [
          "type" => "string",
          "description" => "The model used",
        ],
        "provider" => [
          "type" => "string",
          "description" => "The AI provider",
        ],
      ],
    ];
  }

}
