<?php

declare(strict_types=1);

namespace Drupal\flowdrop_stategraph\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * State Storage node processor for managing graph state data.
 *
 * This node provides a key-value storage mechanism within the graph state,
 * enabling workflows to:
 * - Store values for use by later nodes.
 * - Retrieve previously stored values.
 * - Accumulate data across multiple executions.
 * - Clear or reset stored values.
 *
 * The storage uses the graph state's `data` field, which persists across
 * checkpoints and can be accessed by other state-aware nodes.
 *
 * `data` is folded into GraphState through the `merge` reducer (SG-1), which
 * ADDS to what is stored — it cannot prune a key, and it concatenates lists
 * rather than replacing them. Every write below is therefore shaped as a
 * *delta*: the smallest nested map naming only the path that changed, never the
 * whole `data` map. A whole-map write folded by an additive reducer
 * double-counts — precisely how `append` grew at 2^n - 1 per iteration.
 *
 * Operations:
 * - set: Store a value under a key.
 * - get: Retrieve a value by key.
 * - append: Append a value to an array stored under a key.
 * - increment: Increment a numeric value.
 *
 * `delete` and `clear` are NOT supported and throw. Removal cannot be expressed
 * through an additive reducer at all, and there is no per-update override to
 * ask for different semantics; both shipped for releases as silent no-ops. They
 * are refused loudly here rather than left to look like they work.
 *
 * Inputs:
 * - operation: The operation to perform (set, get, append, increment,
 *   delete, clear).
 * - key: The storage key (required for most operations).
 * - value: The value to store (required for set, append).
 * - default: Default value if key not found (optional for get).
 * - __data__: Current state data (injected from graph state).
 *
 * Outputs:
 * - value: The stored or retrieved value.
 * - key: The key that was operated on.
 * - operation: The operation that was performed.
 * - exists: Whether the key exists in storage.
 * - state_update: State update to apply to graph state.
 *
 * @see \Drupal\flowdrop_stategraph\DTO\GraphState
 *
 * @internal This class is not part of the public API and may change without notice.
 */
#[FlowDropNodeProcessor(
  id: "state_storage",
  label: new TranslatableMarkup("State Storage"),
  description: "Store and retrieve values in the graph state for use across nodes",
  version: "1.0.0"
)]
class StateStorageNode extends AbstractFlowDropNodeProcessor {
  /**
   * Valid operations for state storage.
   *
   * @var array<string>
   */
  private const VALID_OPERATIONS = [
    "set",
    "get",
    "append",
    "increment",
  ];

  /**
   * Operations the node once offered and cannot implement.
   *
   * Kept as an explicit list so a node type built by hand while they were
   * documented fails with a message that names the reason, instead of silently
   * falling through to the `default` arm and reading state.
   *
   * @var array<string>
   */
  private const REFUSED_OPERATIONS = [
    "delete",
    "clear",
  ];

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin_id for the plugin instance.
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
    $operation = $params->get("operation", "get");
    $key = $params->get("key", "");
    if (!is_string($key)) {
      // Scalars keep PHP's string conversion; anything else means "no key",
      // which every handler treats as its empty-key path.
      $key = is_scalar($key) ? (string) $key : "";
    }
    $value = $params->get("value");
    $default = $params->get("default");
    $rawData = $params->get("__data__", []);
    $amount = $params->get("amount", 1);
    if (!is_int($amount) && !is_float($amount)) {
      // A numeric string increments by its numeric value; anything else
      // falls back to the default step of 1.
      $amount = is_numeric($amount) ? $amount + 0 : 1;
    }

    // Ensure currentData is a string-keyed array.
    $currentData = [];
    if (is_array($rawData)) {
      foreach ($rawData as $dataKey => $dataValue) {
        $currentData[(string) $dataKey] = $dataValue;
      }
    }

    if (is_string($operation) && in_array($operation, self::REFUSED_OPERATIONS, TRUE)) {
      throw new \RuntimeException(sprintf(
        'The "%s" operation is not supported by the State Storage node. Graph state data is folded in through the merge reducer, which can add and overwrite but cannot remove, so the operation would silently do nothing.',
        $operation
      ));
    }

    return match ($operation) {
      "set" => $this->handleSet($key, $value),
      "get" => $this->handleGet($key, $default, $currentData),
      "append" => $this->handleAppend($key, $value, $currentData),
      "increment" => $this->handleIncrement($key, $amount, $currentData),
      default => $this->handleGet($key, $default, $currentData),
    };
  }

  /**
   * Handles the 'set' operation.
   *
   * Writes a delta naming only this key, so the merge reducer overwrites the
   * leaf and leaves every sibling — including one a parallel branch wrote after
   * this node read state — untouched.
   *
   * @param string $key
   *   The storage key.
   * @param mixed $value
   *   The value to store.
   *
   * @return array<string, mixed>
   *   The output array.
   */
  private function handleSet(string $key, mixed $value): array {
    return [
      "value" => $value,
      "key" => $key,
      "operation" => "set",
      "exists" => TRUE,
      "state_update" => [
        "data" => $this->buildDelta($key, $value),
      ],
    ];
  }

  /**
   * Handles the 'get' operation.
   *
   * @param string $key
   *   The storage key.
   * @param mixed $default
   *   Default value if key not found.
   * @param array<string, mixed> $currentData
   *   Current state data.
   *
   * @return array<string, mixed>
   *   The output array.
   */
  private function handleGet(string $key, mixed $default, array $currentData): array {
    $value = $this->getNestedValue($currentData, $key);
    $exists = $value !== NULL || $this->hasNestedKey($currentData, $key);

    return [
      "value" => $exists ? $value : $default,
      "key" => $key,
      "operation" => "get",
      "exists" => $exists,
      // No state update for get operations.
    ];
  }

  /**
   * Handles the 'append' operation.
   *
   * @param string $key
   *   The storage key.
   * @param mixed $value
   *   The value to append.
   * @param array<string, mixed> $currentData
   *   Current state data.
   *
   * @return array<string, mixed>
   *   The output array.
   */
  private function handleAppend(string $key, mixed $value, array $currentData): array {
    $existing = $this->getNestedValue($currentData, $key);

    if ($existing === NULL) {
      // Nothing stored: the reducer has no key to fold into and simply sets
      // what arrives, so the one-element list is both the delta and the result.
      $full = [$value];
      $delta = [$value];
    }
    elseif (!is_array($existing)) {
      // A stored SCALAR is the one case a delta cannot express. The reducer
      // replaces a scalar with whatever array arrives rather than descending
      // into it, so a one-element delta would DROP the stored value. Send the
      // complete list: replacing a scalar wholesale is exactly right.
      $full = [$existing, $value];
      $delta = $full;
    }
    else {
      // A stored LIST concatenates with the overlay, so send only the new item
      // and let the reducer do the accumulating. Sending the whole list here is
      // what made this operation grow at 2^n - 1.
      $full = $existing;
      $full[] = $value;
      $delta = [$value];
    }

    return [
      "value" => $full,
      "key" => $key,
      "operation" => "append",
      "exists" => TRUE,
      "count" => count($full),
      "state_update" => [
        "data" => $this->buildDelta($key, $delta),
      ],
    ];
  }

  /**
   * Handles the 'increment' operation.
   *
   * @param string $key
   *   The storage key.
   * @param int|float $amount
   *   The amount to increment by.
   * @param array<string, mixed> $currentData
   *   Current state data.
   *
   * @return array<string, mixed>
   *   The output array.
   */
  private function handleIncrement(string $key, int|float $amount, array $currentData): array {
    $existing = $this->getNestedValue($currentData, $key);

    // Initialize as 0 if not already numeric.
    if ($existing === NULL || !is_numeric($existing)) {
      $existing = 0;
    }

    $newValue = $existing + $amount;

    return [
      "value" => $newValue,
      "key" => $key,
      "operation" => "increment",
      "exists" => TRUE,
      "previous_value" => $existing,
      "amount" => $amount,
      "state_update" => [
        "data" => $this->buildDelta($key, $newValue),
      ],
    ];
  }

  /**
   * Builds the smallest state update that names one dot-notation path.
   *
   * "user.profile.name" plus a value becomes
   * `["user" => ["profile" => ["name" => $value]]]` — every key the node did
   * not touch is simply absent, so the merge reducer has nothing to fold there
   * and leaves it alone. An empty key produces `["" => $value]`, matching what
   * the read side resolves for the same input.
   *
   * @param string $key
   *   The dot-notation key.
   * @param mixed $value
   *   The value to place at the end of the path.
   *
   * @return array<string, mixed>
   *   The nested single-path delta.
   */
  private function buildDelta(string $key, mixed $value): array {
    $parts = array_reverse(explode(".", $key));
    $delta = $value;

    foreach ($parts as $part) {
      $delta = [$part => $delta];
    }

    // The loop always runs at least once, because explode() never returns an
    // empty list, so $delta is an array by here.
    return is_array($delta) ? $delta : [$key => $value];
  }

  /**
   * Gets a nested value using dot notation.
   *
   * @param array<string, mixed> $data
   *   The data array.
   * @param string $key
   *   The dot-notation key (e.g., "user.profile.name").
   *
   * @return mixed
   *   The value or NULL if not found.
   */
  private function getNestedValue(array $data, string $key): mixed {
    $parts = explode(".", $key);
    $current = $data;

    foreach ($parts as $part) {
      if (!is_array($current) || !array_key_exists($part, $current)) {
        return NULL;
      }
      $current = $current[$part];
    }

    return $current;
  }

  /**
   * Checks if a nested key exists.
   *
   * @param array<string, mixed> $data
   *   The data array.
   * @param string $key
   *   The dot-notation key.
   *
   * @return bool
   *   TRUE if the key exists.
   */
  private function hasNestedKey(array $data, string $key): bool {
    $parts = explode(".", $key);
    $current = $data;

    foreach ($parts as $part) {
      if (!is_array($current) || !array_key_exists($part, $current)) {
        return FALSE;
      }
      $current = $current[$part];
    }

    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      "type" => "object",
      "properties" => [
        "operation" => [
          "type" => "string",
          "enum" => self::VALID_OPERATIONS,
          "description" => "The storage operation to perform",
        ],
        "key" => [
          "type" => "string",
          "description" => "The storage key (supports dot notation for nested values)",
        ],
        "value" => [
          "x-data-type" => "mixed",
          "description" => "The value to store (for set, append operations)",
        ],
        "default" => [
          "x-data-type" => "mixed",
          "description" => "Default value if key not found (for get operation)",
        ],
        "amount" => [
          "type" => "number",
          "description" => "Amount to increment by (for increment operation, default: 1)",
        ],
        "__data__" => [
          "type" => "object",
          "description" => "Current state data (automatically injected from graph state)",
          "format" => "hidden",
        ],
      ],
      "required" => ["operation"],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    return [
      "type" => "object",
      "properties" => [
        "value" => [
          "x-data-type" => "mixed",
          "description" => "The stored, retrieved, or modified value",
        ],
        "key" => [
          "type" => "string",
          "description" => "The key that was operated on",
        ],
        "operation" => [
          "type" => "string",
          "description" => "The operation that was performed",
        ],
        "exists" => [
          "type" => "boolean",
          "description" => "Whether the key exists in storage after the operation",
        ],
        "state_update" => [
          "type" => "object",
          "description" => "State update to apply to graph state. Not exposed by default.",
          // An engine channel, not author-facing data: StateGraphOrchestrator
          // reads it straight off the raw output, so exposure does not govern
          // whether it is delivered (see ReservedName::CONTROL_OUTPUTS). It
          // ships hidden to keep it off the canvas, and the suggestion has to
          // say so too or a regenerated node type seeds it exposed.
          "x-exposed-by-default" => FALSE,
        ],
      ],
    ];
  }

}
