<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\DTO;

use Drupal\flowdrop\DTO\JsApi\Node as TransportNode;
use Drupal\flowdrop\Utility\NodeAnchor;

/**
 * Data Transfer Object for a workflow node.
 *
 * This DTO normalizes the node structure from the frontend JSON format
 * to a consistent internal representation used by the orchestrator.
 *
 * For the full stored-JSON shape and its mapping to this DTO, see
 * docs/development/workflow-node-format.md.
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
class WorkflowNodeDTO {

  /**
   * The unique node ID.
   *
   * @var string
   */
  private readonly string $id;

  /**
   * The node type ID (executor plugin ID).
   *
   * @var string
   */
  private readonly string $typeId;

  /**
   * The display label.
   *
   * @var string
   */
  private readonly string $label;

  /**
   * The node configuration.
   *
   * @var array<string, mixed>
   */
  private readonly array $config;

  /**
   * The node metadata.
   *
   * @var array<string, mixed>
   */
  private readonly array $metadata;

  /**
   * The node position.
   *
   * @var array{x: float, y: float}|null
   */
  private readonly ?array $position;

  /**
   * Input port definitions.
   *
   * @var array<int, array<string, mixed>>
   */
  private readonly array $inputs;

  /**
   * Output port definitions.
   *
   * @var array<int, array<string, mixed>>
   */
  private readonly array $outputs;

  /**
   * The original raw node data.
   *
   * @var array<string, mixed>
   */
  private readonly array $rawData;

  /**
   * Constructs a WorkflowNodeDTO.
   *
   * @param string $id
   *   The unique node ID.
   * @param string $typeId
   *   The node type ID (executor plugin ID).
   * @param string $label
   *   The display label.
   * @param array<string, mixed> $config
   *   The node configuration.
   * @param array<string, mixed> $metadata
   *   The node metadata.
   * @param array{x: float, y: float}|null $position
   *   The node position.
   * @param array<int, array<string, mixed>> $inputs
   *   Input port definitions.
   * @param array<int, array<string, mixed>> $outputs
   *   Output port definitions.
   * @param array<string, mixed> $rawData
   *   The original raw node data.
   */
  public function __construct(
    string $id,
    string $typeId,
    string $label,
    array $config,
    array $metadata,
    ?array $position,
    array $inputs,
    array $outputs,
    array $rawData,
  ) {
    $this->id = $id;
    $this->typeId = $typeId;
    $this->label = $label;
    $this->config = $config;
    $this->metadata = $metadata;
    $this->position = $position;
    $this->inputs = $inputs;
    $this->outputs = $outputs;
    $this->rawData = $rawData;
  }

  /**
   * Create a WorkflowNodeDTO from raw node data.
   *
   * This factory method handles the JSON structure from the frontend:
   * - node.id: The unique node ID
   * - node.type: UI component type (e.g., "universalNode") - NOT the executor
   * - node.data.label: Display label
   * - node.data.config: Node configuration
   * - node.data.metadata.node_type_id: Actual node type ID
   * - node.data.metadata.executor_plugin: Executor plugin ID
   * - node.data.metadata.inputs: Input port definitions
   * - node.data.metadata.outputs: Output port definitions.
   *
   * @param array<string, mixed> $nodeData
   *   The raw node data from workflow JSON.
   *
   * @return self
   *   The created WorkflowNodeDTO.
   */
  public static function fromArray(array $nodeData): self {
    return self::fromTransport(TransportNode::fromArray($nodeData), $nodeData);
  }

  /**
   * Create a WorkflowNodeDTO from a typed transport node.
   *
   * The transport node ({@see \Drupal\flowdrop\DTO\JsApi\Node}) is the sole
   * reader of the camelCase JS keys; this factory normalises it into the
   * domain model — resolving the executor plugin, merging config defaults from
   * metadata, and surfacing the port definitions.
   *
   * @param \Drupal\flowdrop\DTO\JsApi\Node $node
   *   The transport node.
   * @param array<string, mixed>|null $rawData
   *   The original raw node array, preserved for callers that still inspect
   *   it. Defaults to the transport node's own array form when not supplied.
   *
   * @return self
   *   The created WorkflowNodeDTO.
   */
  public static function fromTransport(TransportNode $node, ?array $rawData = NULL): self {
    $id = $node->getId();
    $metadata = $node->getMetadata();

    // Get the actual node type ID - prefer the executor plugin, then the
    // node-type anchor (NodeAnchor reads node_type_id only), then the UI type.
    $anchor = NodeAnchor::readMetadata($metadata);
    $type = $node->getType();
    $executorPlugin = $metadata['executor_plugin'] ?? NULL;
    $typeId = is_string($executorPlugin)
      ? $executorPlugin
      : ($anchor !== '' ? $anchor : ($type !== '' ? $type : ''));

    // Get label from data.label, fall back to metadata name, then node ID.
    $name = $metadata['name'] ?? NULL;
    $label = $node->getLabel() ?? (is_string($name) ? $name : NULL) ?? $id;

    // Get config from data.config, merge with metadata.config defaults.
    $config = array_merge(self::stringKeyed($metadata['config'] ?? NULL), $node->getConfig());

    // Get inputs and outputs from metadata.
    $inputs = self::portList($metadata['inputs'] ?? NULL);
    $outputs = self::portList($metadata['outputs'] ?? NULL);

    return new self(
      id: $id,
      typeId: $typeId,
      label: $label,
      config: $config,
      metadata: $metadata,
      position: $node->getPosition(),
      inputs: $inputs,
      outputs: $outputs,
      rawData: $rawData ?? $node->toArray(),
    );
  }

  /**
   * Get the node ID.
   *
   * @return string
   *   The node ID.
   */
  public function getId(): string {
    return $this->id;
  }

  /**
   * Get the node type ID (executor plugin ID).
   *
   * @return string
   *   The node type ID.
   */
  public function getTypeId(): string {
    return $this->typeId;
  }

  /**
   * Get the display label.
   *
   * @return string
   *   The label.
   */
  public function getLabel(): string {
    return $this->label;
  }

  /**
   * Get the node configuration.
   *
   * @return array<string, mixed>
   *   The configuration array.
   */
  public function getConfig(): array {
    return $this->config;
  }

  /**
   * Get a specific config value.
   *
   * @param string $key
   *   The config key.
   * @param mixed $default
   *   The default value if key doesn't exist.
   *
   * @return mixed
   *   The config value.
   */
  public function getConfigValue(string $key, mixed $default = NULL): mixed {
    return $this->config[$key] ?? $default;
  }

  /**
   * Get the node metadata.
   *
   * @return array<string, mixed>
   *   The metadata array.
   */
  public function getMetadata(): array {
    return $this->metadata;
  }

  /**
   * Get a specific metadata value.
   *
   * @param string $key
   *   The metadata key.
   * @param mixed $default
   *   The default value if key doesn't exist.
   *
   * @return mixed
   *   The metadata value.
   */
  public function getMetadataValue(string $key, mixed $default = NULL): mixed {
    return $this->metadata[$key] ?? $default;
  }

  /**
   * Get the node position.
   *
   * @return array{x: float, y: float}|null
   *   The position or NULL if not set.
   */
  public function getPosition(): ?array {
    return $this->position;
  }

  /**
   * Get input port definitions.
   *
   * @return array<int, array<string, mixed>>
   *   The input ports.
   */
  public function getInputs(): array {
    return $this->inputs;
  }

  /**
   * Get output port definitions.
   *
   * @return array<int, array<string, mixed>>
   *   The output ports.
   */
  public function getOutputs(): array {
    return $this->outputs;
  }

  /**
   * Check if this node has a trigger input.
   *
   * @return bool
   *   TRUE if the node has a trigger input.
   */
  public function hasTriggerInput(): bool {
    foreach ($this->inputs as $input) {
      $dataType = $input['dataType'] ?? '';
      if ($dataType === 'trigger') {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Check if this node is a gateway (has branching outputs).
   *
   * @return bool
   *   TRUE if the node is a gateway type.
   */
  public function isGateway(): bool {
    $type = $this->metadata['type'] ?? '';
    return $type === 'gateway';
  }

  /**
   * Get the category of this node.
   *
   * @return string
   *   The category (e.g., "inputs", "outputs", "models").
   */
  public function getCategory(): string {
    $category = $this->metadata['category'] ?? NULL;
    return is_string($category) ? $category : 'default';
  }

  /**
   * Narrows an untyped metadata value to a string-keyed array.
   *
   * Hydration-boundary narrowing: metadata values arrive untyped from the
   * transport node, and a non-array value falls back to [] exactly as the
   * previous `?? []` reads did for an absent key.
   *
   * @param mixed $value
   *   The metadata value.
   *
   * @return array<string, mixed>
   *   The value as a string-keyed array, or [] when it is not an array.
   */
  private static function stringKeyed(mixed $value): array {
    if (!is_array($value)) {
      return [];
    }
    $result = [];
    foreach ($value as $key => $item) {
      $result[(string) $key] = $item;
    }
    return $result;
  }

  /**
   * Narrows an untyped metadata value to a list of port definition arrays.
   *
   * @param mixed $value
   *   The metadata `inputs`/`outputs` value.
   *
   * @return array<int, array<string, mixed>>
   *   The port definitions; non-array entries are dropped.
   */
  private static function portList(mixed $value): array {
    if (!is_array($value)) {
      return [];
    }
    $ports = [];
    foreach ($value as $port) {
      if (is_array($port)) {
        $ports[] = self::stringKeyed($port);
      }
    }
    return $ports;
  }

  /**
   * Get the original raw node data.
   *
   * Fidelity caveat: this is verbatim only when the DTO was built via
   * {@see self::fromArray()} (the original array is passed through). On the
   * workflow-load path ({@see WorkflowDTO::fromTransport()}) it is
   * reconstructed from the typed transport node and therefore carries only the
   * canonical keys (id/type/position/data) — any non-canonical top-level keys
   * are not preserved.
   *
   * @return array<string, mixed>
   *   The raw data.
   */
  public function getRawData(): array {
    return $this->rawData;
  }

  /**
   * Convert back to array format for serialization.
   *
   * @return array<string, mixed>
   *   Array representation.
   */
  public function toArray(): array {
    return [
      'id' => $this->id,
      'type_id' => $this->typeId,
      'label' => $this->label,
      'config' => $this->config,
      'metadata' => $this->metadata,
      'position' => $this->position,
      'inputs' => $this->inputs,
      'outputs' => $this->outputs,
    ];
  }

}
