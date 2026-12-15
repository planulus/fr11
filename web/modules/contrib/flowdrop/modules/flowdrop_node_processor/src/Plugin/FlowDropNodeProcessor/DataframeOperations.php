<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Executor for Dataframe Operations nodes.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
#[FlowDropNodeProcessor(
  id: "dataframe_operations",
  label: new TranslatableMarkup("Dataframe Operations"),
  description: "Operations on dataframe data",
  version: "1.0.0"
)]
class DataframeOperations extends AbstractFlowDropNodeProcessor {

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
    $operation = $params->get("operation", "head");
    $rawColumns = $params->get("columns", []);
    // Columns are used as array keys, so anything that is not a valid key
    // is dropped; int keys stay ints (numeric-string keys are equivalent).
    $columns = [];
    if (is_array($rawColumns)) {
      foreach ($rawColumns as $column) {
        if (is_int($column) || is_string($column)) {
          $columns[] = $column;
        }
      }
    }
    $rows = $params->get("rows", 5);
    if (!is_int($rows)) {
      $rows = is_numeric($rows) ? (int) $rows : 5;
    }
    $condition = $params->get("condition", "");
    if (!is_string($condition)) {
      $condition = "";
    }
    $rawDataframe = $params->get("dataframe") ?: [];
    // Dataframe members live under string keys ("data", "columns", "index"),
    // so anything else is dropped.
    $dataframe = is_array($rawDataframe)
      ? array_filter($rawDataframe, 'is_string', ARRAY_FILTER_USE_KEY)
      : [];

    $result = [];
    switch ($operation) {
      case "head":
        $result = $this->head($dataframe, $rows);
        break;

      case "tail":
        $result = $this->tail($dataframe, $rows);
        break;

      case "select":
        $result = $this->select($dataframe, $columns);
        break;

      case "filter":
        $result = $this->filter($dataframe, $condition);
        break;

      case "sort":
        $result = $this->sort($dataframe, $columns);
        break;

      case "group":
        $result = $this->group($dataframe, $columns);
        break;

      case "aggregate":
        $result = $this->aggregate($dataframe, $columns);
        break;

      case "merge":
        $result = $this->merge($dataframe);
        break;
    }

    return [
      "result" => $result,
      "operation" => $operation,
      "input_rows" => count($this->member($dataframe, "data")),
      "output_rows" => count($this->member($result, "data")),
      "columns" => $columns,
      "rows" => $rows,
    ];
  }

  /**
   * Reads an array member of a dataframe, falling back to an empty array.
   *
   * @param array<string, mixed> $dataframe
   *   The dataframe.
   * @param string $key
   *   The member key ("data", "columns", "index").
   *
   * @return array<int|string, mixed>
   *   The member value, or [] when absent or not an array.
   */
  private function member(array $dataframe, string $key): array {
    $value = $dataframe[$key] ?? [];
    return is_array($value) ? $value : [];
  }

  /**
   * Get first n rows.
   *
   * @param array<string, mixed> $dataframe
   *   The dataframe.
   * @param int $rows
   *   Number of rows.
   *
   * @return array<string, mixed>
   *   The result.
   */
  private function head(array $dataframe, int $rows): array {
    return [
      "data" => array_slice($this->member($dataframe, "data"), 0, $rows),
      "columns" => $dataframe["columns"] ?? [],
      "index" => array_slice($this->member($dataframe, "index"), 0, $rows),
    ];
  }

  /**
   * Get last n rows.
   *
   * @param array<string, mixed> $dataframe
   *   The dataframe.
   * @param int $rows
   *   Number of rows.
   *
   * @return array<string, mixed>
   *   The result.
   */
  private function tail(array $dataframe, int $rows): array {
    return [
      "data" => array_slice($this->member($dataframe, "data"), -$rows),
      "columns" => $dataframe["columns"] ?? [],
      "index" => array_slice($this->member($dataframe, "index"), -$rows),
    ];
  }

  /**
   * Select specific columns.
   *
   * @param array<string, mixed> $dataframe
   *   The dataframe.
   * @param array<int, int|string> $columns
   *   The columns to select.
   *
   * @return array<string, mixed>
   *   The result.
   */
  private function select(array $dataframe, array $columns): array {
    if (empty($columns)) {
      return $dataframe;
    }

    $filteredData = [];
    foreach ($this->member($dataframe, "data") as $row) {
      $filteredRow = [];
      if (is_array($row)) {
        foreach ($columns as $column) {
          if (isset($row[$column])) {
            $filteredRow[$column] = $row[$column];
          }
        }
      }
      $filteredData[] = $filteredRow;
    }

    return [
      "data" => $filteredData,
      "columns" => $columns,
      "index" => $dataframe["index"] ?? [],
    ];
  }

  /**
   * Filter rows based on condition.
   *
   * @param array<string, mixed> $dataframe
   *   The dataframe.
   * @param string $condition
   *   The condition.
   *
   * @return array<string, mixed>
   *   The result.
   */
  private function filter(array $dataframe, string $condition): array {
    if (empty($condition)) {
      return $dataframe;
    }

    $filteredData = array_filter($this->member($dataframe, "data"), function ($row) use ($condition) {
      switch ($condition) {
        case "empty":
          return empty($row);

        case "not empty":
          return !empty($row);
      }
      return TRUE;
    });

    return [
      "data" => array_values($filteredData),
      "columns" => $dataframe["columns"] ?? [],
      "index" => array_slice($this->member($dataframe, "index"), 0, count($filteredData)),
    ];
  }

  /**
   * Sort by columns.
   *
   * @param array<string, mixed> $dataframe
   *   The dataframe.
   * @param array<int, int|string> $columns
   *   The columns to sort by.
   *
   * @return array<string, mixed>
   *   The result.
   */
  private function sort(array $dataframe, array $columns): array {
    if (empty($columns)) {
      return $dataframe;
    }

    $data = $this->member($dataframe, "data");
    usort($data, function ($a, $b) use ($columns): int {
      // A row that is not an array has no cells; it compares as "" on every
      // column, exactly like a row where the column is absent.
      $aRow = is_array($a) ? $a : [];
      $bRow = is_array($b) ? $b : [];
      foreach ($columns as $column) {
        $aVal = $aRow[$column] ?? "";
        $bVal = $bRow[$column] ?? "";
        $comparison = $aVal <=> $bVal;
        if ($comparison !== 0) {
          return $comparison;
        }
      }
      return 0;
    });

    return [
      "data" => $data,
      "columns" => $dataframe["columns"] ?? [],
      "index" => $dataframe["index"] ?? [],
    ];
  }

  /**
   * Group by columns.
   *
   * @param array<string, mixed> $dataframe
   *   The dataframe.
   * @param array<int, int|string> $columns
   *   The columns to group by.
   *
   * @return array<string, mixed>
   *   The result.
   */
  private function group(array $dataframe, array $columns): array {
    if (empty($columns)) {
      return $dataframe;
    }

    $groups = [];
    foreach ($this->member($dataframe, "data") as $row) {
      $rowCells = is_array($row) ? $row : [];
      $groupKey = [];
      foreach ($columns as $column) {
        $cell = $rowCells[$column] ?? "";
        // Scalar cells keep PHP's string conversion; anything else groups
        // under the empty segment, like an absent cell.
        $groupKey[] = is_scalar($cell) || $cell instanceof \Stringable ? (string) $cell : "";
      }
      $key = implode("|", $groupKey);

      if (!isset($groups[$key])) {
        $groups[$key] = [];
      }
      $groups[$key][] = $row;
    }

    return [
      "data" => $groups,
      "columns" => $columns,
      "index" => array_keys($groups),
    ];
  }

  /**
   * Aggregate data.
   *
   * @param array<string, mixed> $dataframe
   *   The dataframe.
   * @param array<int, int|string> $columns
   *   The columns to aggregate.
   *
   * @return array<string, mixed>
   *   The result.
   */
  private function aggregate(array $dataframe, array $columns): array {
    $data = $this->member($dataframe, "data");
    if (empty($columns)) {
      return $dataframe;
    }

    $aggregates = [];
    foreach ($columns as $column) {
      $values = array_column($data, $column);
      $count = count($values);
      $aggregates[$column] = [
        "count" => $count,
        "sum" => array_sum($values),
        "avg" => $count > 0 ? array_sum($values) / $count : 0,
        // min()/max() raise a ValueError on an empty array; a column with no
        // values has no extremes to report.
        "min" => $values === [] ? NULL : min($values),
        "max" => $values === [] ? NULL : max($values),
      ];
    }

    return [
      "data" => $aggregates,
      "columns" => $columns,
      "index" => array_keys($aggregates),
    ];
  }

  /**
   * Merge dataframes.
   *
   * @param array<string, mixed> $dataframe
   *   The dataframe.
   *
   * @return array<string, mixed>
   *   The result.
   */
  private function merge(array $dataframe): array {
    // Placeholder for merge operation.
    return $dataframe;
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      "type" => "object",
      "properties" => [
        "dataframe" => [
          "type" => "object",
          "title" => "Dataframe",
          "description" => "The dataframe to operate on",
        ],
        "operation" => [
          "type" => "string",
          "title" => "Operation",
          "description" => "Dataframe operation to perform",
          "default" => "head",
          "enum" => ["head", "tail", "select", "filter", "sort", "group", "aggregate", "merge"],
        ],
        "columns" => [
          "type" => "array",
          "title" => "Columns",
          "description" => "Columns to operate on",
          "default" => [],
        ],
        "rows" => [
          "type" => "integer",
          "title" => "Rows",
          "description" => "Number of rows for head/tail operations",
          "default" => 5,
        ],
        "condition" => [
          "type" => "string",
          "title" => "Condition",
          "description" => "Filter condition",
          "default" => "",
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
          "type" => "object",
          "description" => "The processed dataframe",
        ],
        "operation" => [
          "type" => "string",
          "description" => "The operation performed",
        ],
        "input_rows" => [
          "type" => "integer",
          "description" => "Number of input rows",
        ],
        "output_rows" => [
          "type" => "integer",
          "description" => "Number of output rows",
        ],
        "columns" => [
          "type" => "array",
          "description" => "The columns used",
        ],
        "rows" => [
          "type" => "integer",
          "description" => "The number of rows",
        ],
      ],
    ];
  }

}
