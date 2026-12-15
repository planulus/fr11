<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Plugin\FlowDropNodeProcessor;

use Drupal\ai\OperationType\Decision\DecisionInput;
use Drupal\ai\OperationType\GenericType\ImageFile;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\DTO\ValidationResult;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ExecutionContextAwareInterface;
use Drupal\flowdrop_ai_provider\Service\AiModelService;
use Drupal\flowdrop_ai_provider\Service\SecureFileLoader;
use Drupal\flowdrop_ai_provider\Service\TokenUsageBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * AI-specific executor for Decision nodes.
 *
 * Asks typed questions (noul true/false, choice, score) about a state and
 * returns one typed answer with probabilities per question id.
 */
#[FlowDropNodeProcessor(
  id: "decision",
  label: new TranslatableMarkup("Decision"),
  description: "Answer typed questions (true/false, choice, score) about a state with probabilities using AI models",
  version: "1.0.0",
)]
final class Decision extends AbstractFlowDropNodeProcessor implements ExecutionContextAwareInterface {

  use RunTagsTrait;

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected readonly LoggerChannelFactoryInterface $loggerFactory,
    protected readonly AiModelService $aiModelService,
    protected $aiProviderManager,
    protected readonly SecureFileLoader $secureFileLoader,
    protected readonly TokenUsageBuilder $tokenUsageBuilder,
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
      $container->get("flowdrop_ai_provider.secure_file_loader"),
      $container->get("flowdrop_ai_provider.token_usage"),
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
    $state = $params->get("state", "");
    $questions = $params->get("questions", []);
    $image_file = $params->getString("image_file", "");
    $image_url = $params->getString("image_url", "");
    $model_id = $params->getString("model", "");

    // Questions typed into a text port arrive as a JSON string.
    if (is_string($questions)) {
      $questions = trim($questions) === "" ? [] : json_decode($questions, TRUE);
    }
    if (!is_array($questions) || $questions === []) {
      throw new \InvalidArgumentException("No questions provided for decision. Expected an object keyed by question id.");
    }
    if ((!is_string($state) && !is_array($state)) || $state === "" || $state === []) {
      throw new \InvalidArgumentException("No state provided for decision");
    }

    if (empty($model_id)) {
      $model_id = $this->aiModelService->getDefaultModelForOperationType("decision");
      if (empty($model_id)) {
        $available_models = $this->aiModelService->getAvailableModels("decision");
        $model_ids = array_keys($available_models);
        $model_id = !empty($model_ids) ? $model_ids[0] : "";
        if (empty($model_id)) {
          throw new \Exception("No AI models are configured. Please configure at least one AI provider.");
        }
      }
    }

    $model_config = $this->aiModelService->getModel($model_id, "decision");
    if (!$model_config) {
      throw new \Exception("Model {$model_id} not found");
    }

    try {
      $files = [];
      if (!empty($image_file) || !empty($image_url)) {
        $image_data = !empty($image_file)
          ? $this->secureFileLoader->loadFromFile($image_file)
          : $this->secureFileLoader->loadFromUrl($image_url);
        $mime_type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($image_data) ?: "image/jpeg";
        $files[] = new ImageFile($image_data, $mime_type, basename(!empty($image_file) ? $image_file : $image_url));
      }

      $provider = $this->aiProviderManager->createInstance($model_config["provider"], []);
      $output = $provider->decision(new DecisionInput($state, $questions, $files), $model_id, $this->runTags());
      $response = $output->getNormalized()->toArray();

      return [
        "answers" => $response["answers"],
        "usage" => $this->tokenUsageBuilder->fromTokenUsage($output->getTokenUsage(), $model_config["provider"], $model_id),
        "model" => $model_id,
        "provider" => $model_config["provider"],
      ];
    }
    catch (\Exception $e) {
      $this->getLogger()->error("Decision request failed: @error", ["@error" => $e->getMessage()]);
      throw $e;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function validateParams(array $params): ValidationResult {
    $state = $params["state"] ?? "";
    if ($state === "" || $state === []) {
      return ValidationResult::error("state", "A state is required for decision.");
    }
    if (empty($params["questions"] ?? [])) {
      return ValidationResult::error("questions", "At least one question is required for decision.");
    }
    return ValidationResult::success();
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    if (!$this->aiModelService->hasProvidersForOperationType("decision")) {
      return [
        "type" => "object",
        "properties" => [
          "error_message" => [
            "type" => "string",
            "title" => "No provider enabled which supports Decision operation",
            "enum" => [],
            "x-operation-type" => "decision",
          ],
        ],
      ];
    }

    $available_models = $this->aiModelService->getAvailableModels("decision");
    $model_ids = array_keys($available_models);
    $model_options = [];
    foreach ($available_models as $model_id => $model_info) {
      $model_options[] = [
        "value" => $model_id,
        "label" => $model_info["name"] . " (" . $model_info["provider"] . ")",
      ];
    }

    $default_model = $this->aiModelService->getDefaultModelForOperationType("decision");
    if (empty($default_model) && !empty($model_ids)) {
      $default_model = $model_ids[0];
    }

    return [
      "type" => "object",
      "properties" => [
        "state" => [
          "type" => "string",
          "title" => "State",
          "description" => "The material to judge. Text, or structured data from an upstream node",
          "format" => "multiline",
          "required" => TRUE,
        ],
        "questions" => [
          "type" => "object",
          "format" => "json",
          "title" => "Questions",
          "description" => "Questions keyed by id. Each is {\"type\": \"noul\"|\"choice\"|\"score\", \"instructions\": \"...\", \"criteria\": ...}. Choice criteria are options keyed by option key; score criteria are ordered level descriptions, lowest first; noul criteria optionally describe \"true\" and \"false\"",
          "required" => TRUE,
          "default" => [],
        ],
        "image_file" => [
          "type" => "string",
          "title" => "Image File Path",
          "description" => "Optional image judged together with the state. Requires a model with file support",
          "required" => FALSE,
        ],
        "image_url" => [
          "type" => "string",
          "title" => "Image URL",
          "description" => "Optional image URL judged together with the state. Used when no image file is set",
          "required" => FALSE,
        ],
        "model" => [
          "type" => "string",
          "title" => "Model",
          "description" => "AI model to use for decision",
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
          "type" => "object",
          "description" => "Typed answers keyed by question id. Noul: {type, noul}. Choice: {type, choice, probabilities, confidence}. Score: {type, score, legend, probabilities, confidence}",
        ],
        "usage" => TokenUsageBuilder::getOutputSchema(),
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
