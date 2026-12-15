<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Drupal\flowdrop\Service\ExpressionEvaluatorPluginManager;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Executor for Data Extractor nodes.
 *
 * This processor takes input data and extracts values using a configurable
 * expression engine. Site builders choose the engine per node instance.
 *
 * Supported engines:
 * - jsonpath (default): $.users[*].name, $.items[?(@.active)]
 * - property_path: [users][0][name] or users.0.name
 * - expression_language: data["users"][0]["name"]
 *
 * Error policy: an evaluator exception fails the node — it is re-wrapped as
 * a \RuntimeException so the runtime routes it to the error Output (same
 * policy as DataMapper). An extraction that yields NULL is a soft-miss, not
 * an error: the configured default is substituted and `success` reports
 * FALSE, but the node succeeds.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
#[FlowDropNodeProcessor(
  id: "data_extractor",
  label: new TranslatableMarkup("Data Extractor"),
  description: "Extract data using configurable expression engines (JSONPath, property path, etc.)",
  version: "2.1.0"
)]
class DataExtractor extends AbstractFlowDropNodeProcessor {
  use ExpressionEvaluatorAwareTrait;

  /**
   * Default expression engine.
   */
  protected const DEFAULT_ENGINE = "jsonpath";

  /**
   * Constructs a DataExtractor object.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\flowdrop\Service\ExpressionEvaluatorPluginManager $evaluatorManager
   *   The expression evaluator plugin manager.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected ExpressionEvaluatorPluginManager $evaluatorManager,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin ID for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   */
  public static function create(
    ContainerInterface $container,
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get("flowdrop.expression_evaluator_plugin_manager"),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function process(ParameterBagInterface $params): array {
    $path = $params->getString("path", "");
    $dataInput = $params->get("data");
    $defaultValue = $params->get("default");
    $extractAll = $params->getBool("extract_all", FALSE);
    $engineId = $params->getString(self::ENGINE_PARAM, self::DEFAULT_ENGINE);

    $evaluator = $this->getEvaluator($engineId);
    $isJsonPath = str_starts_with($path, '$');

    if ($path === "") {
      return [
        "data" => $dataInput,
        "path" => $path,
        "success" => TRUE,
        "is_jsonpath" => FALSE,
        "match_count" => 0,
        self::ENGINE_PARAM => $engineId,
      ];
    }

    try {
      $extractedData = $evaluator->evaluate($path, $dataInput);
    }
    catch (\Throwable $e) {
      // An expression failure fails the node: re-wrap as \RuntimeException
      // so the runtime routes it to the error Output (same policy as
      // DataMapper). A soft-miss (NULL result) is handled below instead.
      throw new \RuntimeException(
        "Expression error in Data Extractor path '{$path}' (engine '{$engineId}'): {$e->getMessage()}",
        0,
        $e
      );
    }

    // A NULL result is a soft-miss, not an error: substitute the configured
    // default and report success = FALSE (no non-NULL match found).
    $success = $extractedData !== NULL;

    // Support extract_all: when false and the jsonpath engine ran a JSONPath
    // (`$`-prefixed) query, an array result is reduced to its first match for
    // backward compatibility. Unwrapping keys off the ENGINE: other engines
    // (e.g. property_path) deliver their array results untouched, even for
    // `$`-prefixed paths — the `$` sniff is only a routing/reporting hint.
    $matchCount = 0;
    if ($extractAll && is_array($extractedData)) {
      $matchCount = count($extractedData);
      $success = $matchCount > 0;
      if (!$success) {
        $extractedData = $defaultValue;
      }
    }
    elseif (!$extractAll && is_array($extractedData) && $engineId === "jsonpath" && $isJsonPath) {
      $matchCount = count($extractedData);
      $extractedData = !empty($extractedData) ? reset($extractedData) : $defaultValue;
      $success = $matchCount > 0;
    }
    else {
      $matchCount = $success ? 1 : 0;
      if (!$success) {
        $extractedData = $defaultValue;
      }
    }

    return [
      "data" => $extractedData,
      "path" => $path,
      "success" => $success,
      "is_jsonpath" => $isJsonPath,
      "match_count" => $matchCount,
      self::ENGINE_PARAM => $engineId,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      "type" => "object",
      "properties" => [
        "data" => [
          "x-data-type" => "mixed",
          "title" => "Input Data",
          "description" => "Input data to extract from (array, object, or JSON string)",
          "required" => TRUE,
        ],
        "path" => [
          "type" => "string",
          "title" => "Path Expression",
          "description" => "Expression to evaluate. Syntax depends on the selected engine.",
          "default" => "",
        ],
        "default" => [
          "x-data-type" => "mixed",
          "title" => "Default Value",
          "description" => "Value to return if path doesn't match anything",
          "default" => NULL,
        ],
        "extract_all" => [
          "type" => "boolean",
          "title" => "Extract All Matches",
          "description" => "When true, returns all matching values as an array. When false, returns only the first match.",
          "default" => FALSE,
        ],
        self::ENGINE_PARAM => [
          "type" => "string",
          "title" => "Expression Engine",
          "description" => "The expression language to use for path expressions.",
          "default" => self::DEFAULT_ENGINE,
          "enum" => $this->getAvailableEngineIds(),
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
        "data" => [
          "x-data-type" => "mixed",
          "description" => "The extracted data (single value or array depending on extract_all)",
        ],
        "path" => [
          "type" => "string",
          "description" => "The path expression that was used",
        ],
        "success" => [
          "type" => "boolean",
          "description" => "Whether the extraction found a non-NULL match (FALSE means the configured default was delivered)",
        ],
        "is_jsonpath" => [
          "type" => "boolean",
          "description" => "Whether the path is JSONPath-shaped (starts with $) — a reporting hint independent of the engine that ran",
        ],
        "match_count" => [
          "type" => "integer",
          "description" => "Number of values matched by the path",
        ],
        self::ENGINE_PARAM => [
          "type" => "string",
          "description" => "The expression engine used",
        ],
      ],
    ];
  }

}
