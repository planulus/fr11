<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor;

use Drupal\ai\OperationType\ExtractiveQuestionAnswering\ExtractiveQuestionAnsweringInput;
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
 * AI-specific executor for Extractive Question Answering nodes.
 */
#[FlowDropNodeProcessor(
  id: "extractive_question_answering",
  label: new TranslatableMarkup("Extractive Question Answering"),
  description: "Extract the answer to a question from a context passage using AI models",
  version: "1.0.0",
)]
final class ExtractiveQuestionAnswering extends AbstractFlowDropNodeProcessor implements ExecutionContextAwareInterface {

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
    $question = $params->getString("question", "");
    $context = $params->getString("context", "");
    $model_id = $params->getString("model", "");

    if (empty($question)) {
      throw new \Exception("No question provided for extractive question answering");
    }
    if (empty($context)) {
      throw new \Exception("No context provided for extractive question answering");
    }

    if (empty($model_id)) {
      $model_id = $this->aiModelService->getDefaultModelForOperationType("extractive_question_answering");
      if (empty($model_id)) {
        $available_models = $this->aiModelService->getAvailableModels("extractive_question_answering");
        $model_ids = array_keys($available_models);
        $model_id = !empty($model_ids) ? $model_ids[0] : "";
        if (empty($model_id)) {
          throw new \Exception("No AI models are configured. Please configure at least one AI provider.");
        }
      }
    }

    $model_config = $this->aiModelService->getModel($model_id, "extractive_question_answering");
    if (!$model_config) {
      throw new \Exception("Model {$model_id} not found");
    }

    try {
      $provider = $this->aiProviderManager->createInstance($model_config["provider"], []);
      $response = $provider->extractiveQuestionAnswering(new ExtractiveQuestionAnsweringInput($question, $context), $model_id, $this->runTags());

      $answers = [];
      foreach ($response->getNormalized() as $item) {
        $answers[] = [
          "answer" => $item->getAnswer(),
          "score" => $item->getScore(),
          "start" => $item->getStart(),
          "end" => $item->getEnd(),
        ];
      }

      // Providers do not guarantee ordering, so pick the best answer by score.
      $best = NULL;
      foreach ($answers as $answer) {
        if ($best === NULL || ($answer["score"] ?? 0.0) > ($best["score"] ?? 0.0)) {
          $best = $answer;
        }
      }

      return [
        "answers" => $answers,
        "answer" => $best["answer"] ?? "",
        "model" => $model_id,
        "provider" => $model_config["provider"],
      ];
    }
    catch (\Exception $e) {
      $this->getLogger()->error("Extractive question answering request failed: @error", ["@error" => $e->getMessage()]);
      throw $e;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function validateParams(array $params): ValidationResult {
    if (empty($params["question"] ?? "")) {
      return ValidationResult::error("question", "A question is required for extractive question answering.");
    }
    if (empty($params["context"] ?? "")) {
      return ValidationResult::error("context", "A context passage is required for extractive question answering.");
    }
    return ValidationResult::success();
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    if (!$this->aiModelService->hasProvidersForOperationType("extractive_question_answering")) {
      return [
        "type" => "object",
        "properties" => [
          "error_message" => [
            "type" => "string",
            "title" => "No provider enabled which supports Extractive Question Answering operation",
            "enum" => [],
            "x-operation-type" => "extractive_question_answering",
          ],
        ],
      ];
    }

    $available_models = $this->aiModelService->getAvailableModels("extractive_question_answering");
    $model_ids = array_keys($available_models);
    $model_options = [];
    foreach ($available_models as $model_id => $model_info) {
      $model_options[] = [
        "value" => $model_id,
        "label" => $model_info["name"] . " (" . $model_info["provider"] . ")",
      ];
    }

    $default_model = $this->aiModelService->getDefaultModelForOperationType("extractive_question_answering");
    if (empty($default_model) && !empty($model_ids)) {
      $default_model = $model_ids[0];
    }

    return [
      "type" => "object",
      "properties" => [
        "question" => [
          "type" => "string",
          "title" => "Question",
          "description" => "The question to answer",
          "required" => TRUE,
        ],
        "context" => [
          "type" => "string",
          "title" => "Context",
          "description" => "The passage the answer is extracted from",
          "format" => "multiline",
          "required" => TRUE,
        ],
        "model" => [
          "type" => "string",
          "title" => "Model",
          "description" => "AI model to use for extractive question answering",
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
        "answers" => [
          "type" => "array",
          "description" => "The extracted answers with scores and character offsets",
          "items" => [
            "type" => "object",
            "properties" => [
              "answer" => ["type" => "string"],
              "score" => ["type" => "number"],
              "start" => ["type" => "integer"],
              "end" => ["type" => "integer"],
            ],
          ],
        ],
        "answer" => [
          "type" => "string",
          "description" => "The highest-scoring answer",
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
