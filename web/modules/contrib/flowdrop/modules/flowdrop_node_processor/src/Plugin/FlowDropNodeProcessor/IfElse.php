<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Exception\InvalidNodeConfigurationException;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\BranchingNodeProcessorInterface;
use Drupal\flowdrop\Utility\GatewayBranches;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Executor for If/Else Logic nodes.
 *
 * If/Else nodes provide simple conditional logic with text input,
 * match text, and operator fields for basic string comparisons.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
#[FlowDropNodeProcessor(
  id: "if_else",
  label: new TranslatableMarkup("If/Else"),
  description: "Simple boolean gateway with text input, match text, and operator",
  version: "1.0.0"
)]
class IfElse extends AbstractFlowDropNodeProcessor implements BranchingNodeProcessorInterface {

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
    return new static($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public function process(ParameterBagInterface $params): array {
    $matchText = $params->getString("matchText", "");
    $operator = $params->getString("operator", "equals");
    $caseSensitive = $params->getBool("caseSensitive", FALSE);
    $strictMode = $params->getBool("strictMode", TRUE);
    $rawInput = $params->get("data", "");

    // Normalize input to string based on strict mode setting.
    $textInput = $this->normalizeToString($rawInput, $strictMode);

    $conditionResult = $this->evaluateCondition($textInput, $operator, $matchText, $caseSensitive);
    $branches = $params->get(ReservedName::BRANCHES);
    // Emit the CONFIGURED branch name — see BooleanGateway::process().
    $activeBranch = GatewayBranches::nameForOutcome(
      $conditionResult,
      $branches,
      $conditionResult ? "true" : "false",
    );
    if ($activeBranch === NULL) {
      // BR-4 — see BooleanGateway::process() for why this is a failure and
      // not a literal.
      throw new InvalidNodeConfigurationException(
        GatewayBranches::unmatchedOutcomeMessage($conditionResult, $branches),
      );
    }

    return [
      ReservedName::ACTIVE_BRANCHES => [$activeBranch],
      "input_value" => $textInput,
      "execution_metadata" => [
        "timestamp" => time(),
        "gateway_type" => "branch",
        "flow_control" => TRUE,
        "strict_mode" => $strictMode,
      ],
    ];
  }

  /**
   * Normalizes input to a string for comparison.
   *
   * In strict mode, arrays and objects will throw an exception.
   * In non-strict mode, they will be converted to JSON for comparison.
   *
   * @param mixed $value
   *   The value to normalize.
   * @param bool $strictMode
   *   If TRUE, throws exception for arrays/objects. If FALSE, converts to JSON.
   *
   * @return string
   *   The string representation of the value.
   *
   * @throws \InvalidArgumentException
   *   When strict mode is enabled and input is an array or object.
   */
  protected function normalizeToString(mixed $value, bool $strictMode): string {
    if (is_string($value)) {
      return $value;
    }

    if (is_array($value) || is_object($value)) {
      if ($strictMode) {
        $type = is_array($value) ? "array" : get_class($value);
        throw new \InvalidArgumentException(
          "If/Else processor expects text input, but received {$type}. " .
          "Set 'Strict Mode' to OFF to convert complex types to JSON for comparison, " .
          "or use a JSON processor to extract a specific value first."
        );
      }

      // Non-strict mode: convert to JSON for comparison.
      $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
      return $encoded !== FALSE ? $encoded : "";
    }

    if (is_bool($value)) {
      return $value ? "true" : "false";
    }

    if (is_null($value)) {
      return "";
    }

    // For int, float, and other scalar types - safe to convert.
    return is_scalar($value) ? (string) $value : "";
  }

  /**
   * Evaluate a condition.
   *
   * @param string $textInput
   *   The text input to evaluate.
   * @param string $operator
   *   The comparison operator.
   * @param string $matchText
   *   The text to match against.
   * @param bool $caseSensitive
   *   Whether the comparison is case-sensitive.
   *
   * @return bool
   *   Whether the condition is met.
   */
  protected function evaluateCondition(string $textInput, string $operator, string $matchText, bool $caseSensitive): bool {
    if ($operator === "regex") {
      // The pattern is author-supplied and is never rewritten for case
      // sensitivity — lowercasing it would rewrite character classes like
      // [A-Z] into [a-z] and silently invert what the author wrote. Instead,
      // case-insensitivity is expressed as the regex engine's own "i" flag,
      // injected as an inline (?i) modifier immediately after the pattern's
      // opening delimiter. This works regardless of which delimiter the
      // author chose (/, #, ~, ...) without having to parse for the matching
      // closing delimiter, and is harmless if the author already wrote their
      // own "i" flag.
      $pattern = $matchText;
      if (!$caseSensitive && $pattern !== "") {
        $pattern = substr($pattern, 0, 1) . "(?i)" . substr($pattern, 1);
      }

      $result = @preg_match($pattern, $textInput);
      if ($result === FALSE) {
        throw new InvalidNodeConfigurationException("Regex execution failed for pattern: " . $matchText);
      }
      return $result === 1;
    }

    $inputStr = $textInput;
    $matchStr = $matchText;

    if (!$caseSensitive) {
      $inputStr = strtolower($inputStr);
      $matchStr = strtolower($matchStr);
    }

    switch ($operator) {
      case "equals":
        return $inputStr === $matchStr;

      case "not_equals":
        return $inputStr !== $matchStr;

      case "contains":
        return strpos($inputStr, $matchStr) !== FALSE;

      case "starts_with":
        return strpos($inputStr, $matchStr) === 0;

      case "ends_with":
        return strpos($inputStr, $matchStr) === (strlen($inputStr) - strlen($matchStr));

      default:
        throw new InvalidNodeConfigurationException("Unknown operator: {$operator}");
    }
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
          "description" => "Data to be evaluated",
        ],
        "matchText" => [
          "type" => "string",
          "title" => "Match Text",
          "description" => "The text to match against",
          "default" => "",
        ],
        "operator" => [
          "type" => "string",
          "title" => "Operator",
          "description" => "The comparison operator to use",
          "default" => "equals",
          "enum" => [
            "equals",
            "not_equals",
            "contains",
            "starts_with",
            "ends_with",
            "regex",
          ],
        ],
        "caseSensitive" => [
          "type" => "boolean",
          "title" => "Case Sensitive",
          "description" => "Whether string comparisons are case sensitive",
          "default" => FALSE,
        ],
        "strictMode" => [
          "type" => "boolean",
          "title" => "Strict Mode",
          "description" => "When enabled, throws an error if input is an array or object. When disabled, converts complex types to JSON for comparison.",
          "default" => TRUE,
        ],
        ReservedName::BRANCHES => [
          "type" => "array",
          "description" => "The active branches",
          "readOnly" => TRUE,
          "default" => [
            [
              "name" => "True",
              "value" => TRUE,
            ],
            [
              "name" => "False",
              "value" => FALSE,
            ],
          ],
          "items" => [
            "type" => "object",
            "properties" => [
              "name" => [
                "type" => "string",
                "description" => "The name of the branch",
              ],
              "value" => [
                "type" => "boolean",
                "description" => "The value of the branch",
              ],
            ],
            "description" => "The active branch",
          ],
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    return [];
  }

}
