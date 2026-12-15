<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\DTO\Compiler;

use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\Utility\NodeAnchor;
use Drupal\flowdrop_workflow\DTO\WorkflowNodeDTO;

/**
 * Represents a node in the dependency graph.
 *
 * Contains all metadata about a node including its type, configuration,
 * inputs, outputs, and additional metadata.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class DependencyNode {

  /**
   * Constructs a new DependencyNode.
   *
   * @param string $id
   *   The unique node identifier.
   * @param string $typeId
   *   The node type identifier (processor ID).
   * @param string $label
   *   The human-readable node label.
   * @param array<string, mixed> $config
   *   The node configuration.
   * @param array<int, array<string, mixed>> $inputs
   *   The node input port definitions.
   * @param array<int, array<string, mixed>> $outputs
   *   The node output port definitions.
   * @param array<string, mixed> $metadata
   *   Additional node metadata.
   */
  public function __construct(
    private readonly string $id,
    private readonly string $typeId,
    private readonly string $label,
    private readonly array $config = [],
    private readonly array $inputs = [],
    private readonly array $outputs = [],
    private readonly array $metadata = [],
  ) {}

  /**
   * Creates a DependencyNode from a WorkflowNodeDTO.
   *
   * @param \Drupal\flowdrop_workflow\DTO\WorkflowNodeDTO $node
   *   The workflow node DTO.
   *
   * @return self
   *   A new DependencyNode instance.
   */
  public static function fromWorkflowNode(WorkflowNodeDTO $node): self {
    return new self(
      id: $node->getId(),
      typeId: $node->getTypeId(),
      label: $node->getLabel(),
      config: $node->getConfig(),
      inputs: $node->getInputs(),
      outputs: $node->getOutputs(),
      metadata: $node->getMetadata(),
    );
  }

  /**
   * Gets the node ID.
   *
   * @return string
   *   The node ID.
   */
  public function getId(): string {
    return $this->id;
  }

  /**
   * Gets the node type ID (processor ID).
   *
   * @return string
   *   The node type ID.
   */
  public function getTypeId(): string {
    return $this->typeId;
  }

  /**
   * Gets the flowdrop_node_type config-entity ID.
   *
   * Unlike {@see getTypeId()} — which returns the executor plugin ID, colon-
   * separated for derivative or module-prefixed plugins — this returns the
   * `flowdrop_node_type` config entity ID (underscore form) as carried in node
   * metadata. It is the ID expected when loading a node type from storage.
   * Falls back to the type ID for stock node types whose entity ID equals the
   * executor plugin ID.
   *
   * @return string
   *   The node type config-entity ID.
   */
  public function getNodeTypeId(): string {
    $id = NodeAnchor::readMetadata($this->metadata);
    return $id !== "" ? $id : $this->typeId;
  }

  /**
   * Gets the node label.
   *
   * @return string
   *   The node label.
   */
  public function getLabel(): string {
    return $this->label;
  }

  /**
   * Gets the title an author gave this instance, falling back to the type's.
   *
   * The editor writes a per-instance rename to the reserved
   * `instanceTitle` config key, not to the node label — the label keeps the
   * node *type*'s name for the lifetime of the instance. Anything naming the
   * node to a human or a model must therefore read this, not
   * {@see self::getLabel()}, or it shows text the author already replaced on
   * the canvas.
   *
   * @return string
   *   The instance title, the node label, or the node ID — first non-empty.
   */
  public function getDisplayTitle(): string {
    $title = $this->config[ReservedName::INSTANCE_TITLE] ?? NULL;
    if (is_string($title) && trim($title) !== "") {
      return trim($title);
    }

    return $this->label !== "" ? $this->label : $this->id;
  }

  /**
   * Gets the description an author gave this instance, if any.
   *
   * The counterpart to {@see self::getDisplayTitle()}: the reserved
   * `instanceDescription` config key, which the editor presents as "Override
   * the default description for this instance". Empty when the author left it
   * alone — the caller decides what the default is (a node type's description,
   * a processor's).
   *
   * @return string
   *   The instance description, or an empty string.
   */
  public function getInstanceDescription(): string {
    $description = $this->config[ReservedName::INSTANCE_DESCRIPTION] ?? NULL;

    return is_string($description) ? trim($description) : "";
  }

  /**
   * Gets the node configuration.
   *
   * @return array<string, mixed>
   *   The node configuration.
   */
  public function getConfig(): array {
    return $this->config;
  }

  /**
   * Gets a specific configuration value.
   *
   * @param string $key
   *   The configuration key.
   * @param mixed $default
   *   The default value if key doesn't exist.
   *
   * @return mixed
   *   The configuration value.
   */
  public function getConfigValue(string $key, mixed $default = NULL): mixed {
    return $this->config[$key] ?? $default;
  }

  /**
   * Gets the node input port definitions.
   *
   * @return array<int, array<string, mixed>>
   *   The input port definitions.
   */
  public function getInputs(): array {
    return $this->inputs;
  }

  /**
   * Gets the node output port definitions.
   *
   * @return array<int, array<string, mixed>>
   *   The output port definitions.
   */
  public function getOutputs(): array {
    return $this->outputs;
  }

  /**
   * Gets the node metadata.
   *
   * @return array<string, mixed>
   *   The node metadata.
   */
  public function getMetadata(): array {
    return $this->metadata;
  }

  /**
   * Gets a specific metadata value.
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
   * Checks if this node is an agent type.
   *
   * @return bool
   *   TRUE if this is an agent node.
   */
  public function isAgent(): bool {
    return $this->typeId === "agent";
  }

  /**
   * Gets the special type if this node requires special handling.
   *
   * @return string|null
   *   The special type ("agent") or NULL for regular nodes.
   */
  public function getSpecialType(): ?string {
    if ($this->isAgent()) {
      return "agent";
    }
    return NULL;
  }

  /**
   * Converts to array format.
   *
   * @return array<string, mixed>
   *   Array representation of the node.
   */
  public function toArray(): array {
    return [
      "id" => $this->id,
      "typeId" => $this->typeId,
      "label" => $this->label,
      "config" => $this->config,
      "inputs" => $this->inputs,
      "outputs" => $this->outputs,
      "metadata" => $this->metadata,
    ];
  }

}
