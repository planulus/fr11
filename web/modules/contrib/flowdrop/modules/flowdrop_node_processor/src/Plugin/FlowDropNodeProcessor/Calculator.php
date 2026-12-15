<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Exception\InvalidNodeConfigurationException;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Executor for Calculator nodes.
 *
 * Performs mathematical operations on numeric values.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
#[FlowDropNodeProcessor(
  id: "calculator",
  label: new TranslatableMarkup("Calculator"),
  description: "Perform mathematical operations on numeric values",
  version: "1.0.0"
)]
class Calculator extends AbstractFlowDropNodeProcessor {

  /**
   * The operations the node knows, in the order the form lists them.
   */
  private const OPERATIONS = [
    "add",
    "subtract",
    "multiply",
    "divide",
    "power",
    "sqrt",
    "average",
    "min",
    "max",
    "median",
    "mode",
  ];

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
    $operation = $params->get("operation", "add");
    $precision = $params->get("precision", 2);
    if (!is_int($precision)) {
      $precision = is_numeric($precision) ? (int) $precision : 2;
    }
    $rawValues = $params->get("values", []);

    $label = is_scalar($operation) ? (string) $operation : get_debug_type($operation);
    // The operation first: an unknown one is the error to report, not the
    // values it would have been given.
    if (!in_array($operation, self::OPERATIONS, TRUE)) {
      throw new InvalidNodeConfigurationException("Unknown operation: {$label}");
    }
    $values = $this->normalizeValues($label, $rawValues);
    $this->assertArity($label, $values);

    $result = 0;
    switch ($operation) {
      case "add":
        $result = array_sum($values);
        break;

      case "subtract":
        $result = $values[0];
        for ($i = 1; $i < count($values); $i++) {
          $result -= $values[$i];
        }
        break;

      case "multiply":
        $result = array_product($values);
        break;

      case "divide":
        $result = $values[0];
        for ($i = 1; $i < count($values); $i++) {
          if ($values[$i] == 0) {
            throw new InvalidNodeConfigurationException("Calculator operation divide cannot divide by zero (value at position {$i}).");
          }
          $result /= $values[$i];
        }
        break;

      case "power":
        if ($values[0] == 0 && $values[1] < 0) {
          throw new InvalidNodeConfigurationException("Calculator operation power cannot raise zero to the negative power {$values[1]}.");
        }
        $result = pow($values[0], $values[1]);
        break;

      case "sqrt":
        if ($values[0] < 0) {
          throw new InvalidNodeConfigurationException("Calculator operation sqrt cannot take the square root of the negative number {$values[0]}.");
        }
        $result = sqrt($values[0]);
        break;

      case "average":
        $result = array_sum($values) / count($values);
        break;

      case "min":
        $result = min($values);
        break;

      case "max":
        $result = max($values);
        break;

      case "median":
        $result = $this->calculateMedian($values);
        break;

      case "mode":
        $result = $this->calculateMode($values);
        break;

      default:
        throw new InvalidNodeConfigurationException("Unknown operation: {$label}");
    }

    if (!is_finite((float) $result)) {
      throw new InvalidNodeConfigurationException("Calculator operation {$label} produced a result that is not a finite number.");
    }
    $result = round($result, $precision);

    return [
      "result" => $result,
      "operation" => $operation,
      "values" => $values,
      "precision" => $precision,
    ];
  }

  /**
   * Turn the raw "values" input into a list of ints and floats.
   *
   * Ints and floats pass through, numeric strings coerce via arithmetic
   * (+ 0). A single scalar of those kinds becomes a one-element list.
   * Anything else throws; nothing is dropped.
   *
   * @param string $label
   *   The operation label, for messages.
   * @param mixed $rawValues
   *   The raw input.
   *
   * @return array<int, float|int>
   *   The numeric values.
   *
   * @throws \Drupal\flowdrop\Exception\InvalidNodeConfigurationException
   *   When an entry or the input as a whole is not numeric.
   */
  private function normalizeValues(string $label, mixed $rawValues): array {
    $single = !is_array($rawValues);
    if ($single) {
      $rawValues = [$rawValues];
    }
    $values = [];
    $position = 0;
    foreach ($rawValues as $value) {
      if (is_int($value) || is_float($value)) {
        $values[] = $value;
      }
      elseif (is_string($value) && is_numeric($value)) {
        $values[] = $value + 0;
      }
      else {
        $where = $single ? 'the input' : "the entry at position {$position}";
        throw new InvalidNodeConfigurationException("Calculator operation {$label} needs numbers, but {$where} is " . get_debug_type($value) . '.');
      }
      $position++;
    }
    return $values;
  }

  /**
   * Check the number of values the operation needs.
   *
   * @param string $label
   *   The operation label, for messages.
   * @param array<int, float|int> $values
   *   The numeric values.
   *
   * @phpstan-assert non-empty-array<int, float|int> $values
   *
   * @throws \Drupal\flowdrop\Exception\InvalidNodeConfigurationException
   *   When the count does not fit the operation.
   */
  private function assertArity(string $label, array $values): void {
    $count = count($values);
    $exact = ['sqrt' => 1, 'power' => 2];
    if (isset($exact[$label])) {
      if ($count !== $exact[$label]) {
        throw new InvalidNodeConfigurationException("Calculator operation {$label} needs exactly {$exact[$label]} value(s), got {$count}.");
      }
    }
    elseif ($count < 1) {
      throw new InvalidNodeConfigurationException("Calculator operation {$label} needs at least 1 value, got 0.");
    }
  }

  /**
   * Calculate the median of an array of values.
   *
   * @param array<int, float|int> $values
   *   The array of numeric values.
   *
   * @return float
   *   The median value.
   */
  private function calculateMedian(array $values): float {
    if (empty($values)) {
      return 0.0;
    }

    sort($values);
    $count = count($values);

    // intdiv() keeps the offsets integers; "/" yields a float for odd counts.
    $middle = intdiv($count, 2);

    if ($count % 2 === 0) {
      return ($values[$middle - 1] + $values[$middle]) / 2;
    }

    return (float) $values[$middle];
  }

  /**
   * Calculate the mode of an array of values.
   *
   * @param array<int, float|int> $values
   *   The array of numeric values.
   *
   * @return float
   *   The mode value (most frequent value).
   */
  private function calculateMode(array $values): float {
    if (empty($values)) {
      return 0.0;
    }

    // array_count_values() counts only int and string values — it warns on and
    // skips floats — so count string representations and convert back below.
    $counts = array_count_values(array_map('strval', $values));
    $maxCount = max($counts);
    $modes = array_keys($counts, $maxCount, TRUE);

    return (float) $modes[0];
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      "type" => "object",
      "properties" => [
        "values" => [
          "type" => "array",
          "title" => "Values",
          "description" => "Numbers (or numeric strings) to calculate with. Any other entry fails the node. sqrt takes exactly one value, power exactly two, every other operation at least one.",
        ],
        "operation" => [
          "type" => "string",
          "title" => "Operation",
          "description" => "Mathematical operation to perform",
          "default" => "add",
          "enum" => self::OPERATIONS,
        ],
        "precision" => [
          "type" => "integer",
          "title" => "Precision",
          "description" => "Number of decimal places",
          "default" => 2,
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
        "result" => [
          "type" => "number",
          "description" => "The calculation result",
        ],
        "operation" => [
          "type" => "string",
          "description" => "The operation performed",
        ],
        "values" => [
          "type" => "array",
          "description" => "The input values used",
        ],
        "precision" => [
          "type" => "integer",
          "description" => "The precision used",
        ],
      ],
    ];
  }

}
