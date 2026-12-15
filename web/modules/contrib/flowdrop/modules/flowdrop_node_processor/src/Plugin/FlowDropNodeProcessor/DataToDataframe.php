<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Executor for Data to Dataframe nodes.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
#[FlowDropNodeProcessor(
  id: "data_to_dataframe",
  label: new TranslatableMarkup("Data to Dataframe"),
  description: "Convert data to dataframe format",
  version: "1.0.0"
)]
class DataToDataframe extends AbstractFlowDropNodeProcessor {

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
    $format = $params->get("format", "json");
    $includeIndex = $params->getBool("includeIndex", FALSE);
    $orient = $params->getString("orient", "records");
    $data = $params->get("data") ?: [];
    if (!is_array($data)) {
      $data = [];
    }

    $dataframe = $this->createDataframe($data, $includeIndex, $orient);

    return [
      "dataframe" => $dataframe,
      "format" => $format,
      "rows_count" => count($dataframe["data"]),
      "columns_count" => count($dataframe["columns"]),
      "include_index" => $includeIndex,
      "orient" => $orient,
    ];
  }

  /**
   * Create a dataframe-like structure from data.
   *
   * @param array<int|string, mixed> $data
   *   The input data.
   * @param bool $includeIndex
   *   Whether to include index.
   * @param string $orient
   *   The orientation.
   *
   * @return array{data: array<int|string, mixed>, columns: array<int, string>, index: array<int, int|string>}
   *   The dataframe structure.
   */
  private function createDataframe(array $data, bool $includeIndex, string $orient): array {
    if (empty($data)) {
      return [
        "data" => [],
        "columns" => [],
        "index" => [],
      ];
    }

    // Determine columns from first item.
    $columns = [];
    $firstItem = reset($data);
    if (is_array($firstItem)) {
      $columns = array_keys($firstItem);
    }

    // Create index if requested.
    $index = [];
    if ($includeIndex) {
      $index = array_keys($data);
    }

    // Normalize data based on orient.
    $normalizedData = [];
    switch ($orient) {
      case "records":
        $normalizedData = $data;
        break;

      case "index":
        $normalizedData = array_values($data);
        break;

      case "columns":
        $normalizedData = $this->transposeData($data);
        break;

      case "split":
        $normalizedData = $this->splitData($data);
        break;

      default:
        $normalizedData = $data;
    }

    return [
      "data" => $normalizedData,
      "columns" => $columns,
      "index" => $index,
    ];
  }

  /**
   * Transpose data for columns orient.
   *
   * @param array<int|string, mixed> $data
   *   The input data.
   *
   * @return array<string, array<int, mixed>>
   *   The transposed data.
   */
  private function transposeData(array $data): array {
    if (empty($data)) {
      return [];
    }

    $transposed = [];
    $firstItem = reset($data);
    if (is_array($firstItem)) {
      foreach (array_keys($firstItem) as $key) {
        $transposed[(string) $key] = array_column($data, $key);
      }
    }

    return $transposed;
  }

  /**
   * Split data for split orient.
   *
   * @param array<int|string, mixed> $data
   *   The input data.
   *
   * @return array{data: array<int|string, mixed>, index: array<int, int|string>, columns: array<int, string>}
   *   The split data. "data" keeps the input keys when the items are not rows,
   *   because "index" is only populated for row-shaped input.
   */
  private function splitData(array $data): array {
    if (empty($data)) {
      return ["data" => [], "index" => [], "columns" => []];
    }

    $firstItem = reset($data);
    if (!is_array($firstItem)) {
      return ["data" => $data, "index" => [], "columns" => []];
    }

    return [
      "data" => array_values($data),
      "index" => array_keys($data),
      // Numeric-looking column names arrive as int keys; a dataframe's columns
      // are names, so normalise to strings.
      "columns" => array_map('strval', array_keys($firstItem)),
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
          "type" => "array",
          "title" => "Data",
          "description" => "The data to convert to dataframe",
        ],
        "format" => [
          "type" => "string",
          "title" => "Format",
          "description" => "Output format to use",
          "default" => "json",
          "enum" => ["json", "csv", "parquet"],
        ],
        "includeIndex" => [
          "type" => "boolean",
          "title" => "Include Index",
          "description" => "Whether to include row indices",
          "default" => FALSE,
        ],
        "orient" => [
          "type" => "string",
          "title" => "Orientation",
          "description" => "Data orientation to use",
          "default" => "records",
          "enum" => ["records", "index", "columns", "split"],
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
        "dataframe" => [
          "type" => "object",
          "description" => "The dataframe structure",
        ],
        "format" => [
          "type" => "string",
          "description" => "The output format",
        ],
        "rows_count" => [
          "type" => "integer",
          "description" => "Number of rows in dataframe",
        ],
        "columns_count" => [
          "type" => "integer",
          "description" => "Number of columns in dataframe",
        ],
        "include_index" => [
          "type" => "boolean",
          "description" => "Whether index is included",
        ],
        "orient" => [
          "type" => "string",
          "description" => "The orientation used",
        ],
      ],
    ];
  }

}
