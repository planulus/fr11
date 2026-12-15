<?php

declare(strict_types=1);

namespace Drupal\flowdrop\DTO\NodeMetadata;

use Drupal\flowdrop\DTO\ConfigEdit\ConfigEdit;
use Drupal\flowdrop\Utility\NodeAnchor;

/**
 * Value object representing complete node type metadata.
 *
 * Encapsulates all metadata returned by the nodes API, providing
 * type-safe access to node configuration for the workflow editor.
 * This is the primary data structure returned by the NodesController
 * for node type listings and individual node type queries.
 *
 * @see \Drupal\flowdrop_node_type\Controller\Api\NodesController
 *
 * @api
 *
 * @phpstan-import-type NodePortArray from NodePort
 * @phpstan-type NodeMetadataArray array{node_type_id: string, name: string, type: string, supportedTypes: array<string>, description: string, category: string, icon: string, plugin_version: string, enabled: bool, tags: array<string>, executor_plugin: string, inputs: array<NodePortArray>, outputs: array<NodePortArray>, config: array<string, mixed>, configSchema: array<string, mixed>, uiSchema?: array<string, mixed>, configEdit?: array<string, mixed>, confirmation?: array<string, mixed>, can?: array<string, mixed>}
 */
final class NodeMetadata {

  /**
   * Constructs a NodeMetadata instance.
   *
   * @param string $id
   *   The node type ID (e.g., "trigger", "text_processor").
   * @param string $name
   *   The human-readable node name.
   * @param string $type
   *   The visual type (e.g., "basic", "terminal").
   * @param array<string> $supportedTypes
   *   List of supported visual types for this node.
   * @param string $description
   *   The node description.
   * @param string $category
   *   The category in plural form (e.g., "triggers", "processing").
   * @param string $icon
   *   The icon identifier (e.g., "mdi:play", "mdi:cog").
   * @param string $pluginVersion
   *   The plugin version string.
   * @param bool $enabled
   *   Whether the node type is enabled.
   * @param array<string> $tags
   *   Associated tags for categorization/filtering.
   * @param string $executorPlugin
   *   The executor plugin ID that processes this node.
   * @param array<NodePort> $inputs
   *   The input ports for this node.
   * @param array<NodePort> $outputs
   *   The output ports for this node.
   * @param array<string, mixed> $config
   *   Default configuration values.
   * @param array<string, mixed> $configSchema
   *   The JSON Schema for configuration.
   * @param \Drupal\flowdrop\DTO\ConfigEdit\ConfigEdit|null $configEdit
   *   Optional configuration edit options.
   * @param array<string, mixed>|null $uiSchema
   *   Optional JSON-Forms-style uiSchema controlling how configSchema fields
   *   are laid out and grouped in the config form. NULL when the form should
   *   render fields in flat schema order (backward compatible).
   * @param array<string, mixed>|null $confirmation
   *   Optional confirmation policy summary (`policy`, `source`,
   *   `authorControls`, `dynamicControls`). NULL when the resolver could not
   *   determine a policy (no executor plugin could be instantiated).
   * @param array<string, mixed>|null $can
   *   Optional affordances the current user has for this node type (e.g.
   *   `['add' => TRUE]`). NULL when the caller does not compute it.
   */
  public function __construct(
    public readonly string $id,
    public readonly string $name,
    public readonly string $type,
    public readonly array $supportedTypes,
    public readonly string $description,
    public readonly string $category,
    public readonly string $icon,
    public readonly string $pluginVersion,
    public readonly bool $enabled,
    public readonly array $tags,
    public readonly string $executorPlugin,
    public readonly array $inputs,
    public readonly array $outputs,
    public readonly array $config,
    public readonly array $configSchema,
    public readonly ?ConfigEdit $configEdit = NULL,
    public readonly ?array $uiSchema = NULL,
    public readonly ?array $confirmation = NULL,
    public readonly ?array $can = NULL,
  ) {}

  /**
   * Creates an instance from an array.
   *
   * Useful for testing and deserializing stored/cached node metadata.
   *
   * @param array<string, mixed> $data
   *   The array data containing node metadata properties.
   *
   * @return self
   *   A new NodeMetadata instance.
   */
  public static function fromArray(array $data): self {
    // Parse input ports.
    $inputs = [];
    if (isset($data["inputs"]) && is_array($data["inputs"])) {
      foreach ($data["inputs"] as $inputData) {
        if (is_array($inputData)) {
          $inputs[] = NodePort::fromArray($inputData);
        }
      }
    }

    // Parse output ports.
    $outputs = [];
    if (isset($data["outputs"]) && is_array($data["outputs"])) {
      foreach ($data["outputs"] as $outputData) {
        if (is_array($outputData)) {
          $outputs[] = NodePort::fromArray($outputData);
        }
      }
    }

    // Parse configEdit if present.
    $configEdit = NULL;
    if (isset($data["configEdit"]) && is_array($data["configEdit"])) {
      /** @var array<string, mixed> $configEditData */
      $configEditData = $data["configEdit"];
      $configEdit = ConfigEdit::fromArray($configEditData);
    }

    // Parse tags - handle both array and null.
    $tags = [];
    if (isset($data["tags"]) && is_array($data["tags"])) {
      foreach ($data["tags"] as $tag) {
        if (is_scalar($tag) || $tag instanceof \Stringable) {
          $tags[] = (string) $tag;
        }
      }
    }

    // Parse supportedTypes.
    $supportedTypes = [];
    if (isset($data["supportedTypes"]) && is_array($data["supportedTypes"])) {
      foreach ($data["supportedTypes"] as $supportedType) {
        if (is_scalar($supportedType) || $supportedType instanceof \Stringable) {
          $supportedTypes[] = (string) $supportedType;
        }
      }
    }

    /** @var array<string, mixed> $config */
    $config = is_array($data["config"] ?? NULL) ? $data["config"] : [];
    /** @var array<string, mixed> $configSchema */
    $configSchema = is_array($data["configSchema"] ?? NULL) ? $data["configSchema"] : [];
    /** @var array<string, mixed>|null $uiSchema */
    $uiSchema = is_array($data["uiSchema"] ?? NULL) ? $data["uiSchema"] : NULL;
    /** @var array<string, mixed>|null $confirmation */
    $confirmation = is_array($data["confirmation"] ?? NULL) ? $data["confirmation"] : NULL;
    /** @var array<string, mixed>|null $can */
    $can = is_array($data["can"] ?? NULL) ? $data["can"] : NULL;

    return new self(
      id: NodeAnchor::readMetadata($data),
      name: self::stringField($data["name"] ?? ""),
      type: self::stringField($data["type"] ?? "basic"),
      supportedTypes: $supportedTypes,
      description: self::stringField($data["description"] ?? ""),
      category: self::stringField($data["category"] ?? ""),
      icon: self::stringField($data["icon"] ?? ""),
      pluginVersion: self::stringField($data["plugin_version"] ?? $data["pluginVersion"] ?? ""),
      enabled: (bool) ($data["enabled"] ?? TRUE),
      tags: $tags,
      executorPlugin: self::stringField($data["executor_plugin"] ?? $data["executorPlugin"] ?? ""),
      inputs: $inputs,
      outputs: $outputs,
      config: $config,
      configSchema: $configSchema,
      configEdit: $configEdit,
      uiSchema: $uiSchema,
      confirmation: $confirmation,
      can: $can,
    );
  }

  /**
   * Coerces a hydration value to string, preserving scalar cast semantics.
   *
   * Scalars and Stringables cast exactly as the previous inline (string)
   * casts did; a non-castable value (array, plain object) falls back to ''
   * instead of raising a cast warning/error.
   *
   * @param mixed $value
   *   The raw value from the source array.
   *
   * @return string
   *   The string value, or '' when the value is not castable.
   */
  private static function stringField(mixed $value): string {
    if (is_scalar($value) || $value instanceof \Stringable) {
      return (string) $value;
    }
    return "";
  }

  /**
   * Converts the object to an array suitable for JSON serialization.
   *
   * The output format matches the existing API response structure
   * to ensure backward compatibility. The uiSchema and configEdit keys are
   * emitted only when the DTO carries them — hence optional in the shape.
   *
   * @return array<string, mixed>
   *   The array representation for API responses.
   *
   * @phpstan-return NodeMetadataArray
   */
  public function toArray(): array {
    $result = [
      "node_type_id" => $this->id,
      "name" => $this->name,
      "type" => $this->type,
      "supportedTypes" => $this->supportedTypes,
      "description" => $this->description,
      "category" => $this->category,
      "icon" => $this->icon,
      "plugin_version" => $this->pluginVersion,
      "enabled" => $this->enabled,
      "tags" => $this->tags,
      "executor_plugin" => $this->executorPlugin,
      "inputs" => array_map(
        static fn(NodePort $port): array => $port->toArray(),
        $this->inputs
      ),
      "outputs" => array_map(
        static fn(NodePort $port): array => $port->toArray(),
        $this->outputs
      ),
      "config" => $this->config,
      "configSchema" => $this->configSchema,
    ];

    // Only include uiSchema when present; its absence keeps the editor on its
    // flat field-rendering path (backward compatible).
    if ($this->uiSchema !== NULL) {
      $result["uiSchema"] = $this->uiSchema;
    }

    // Only include configEdit if present.
    if ($this->configEdit !== NULL) {
      $result["configEdit"] = $this->configEdit->toArray();
    }

    // Only include confirmation/can when present (same pattern as uiSchema).
    if ($this->confirmation !== NULL) {
      $result["confirmation"] = $this->confirmation;
    }
    if ($this->can !== NULL) {
      $result["can"] = $this->can;
    }

    return $result;
  }

  /**
   * Checks if this node has configEdit options.
   *
   * @return bool
   *   TRUE if configEdit is configured.
   */
  public function hasConfigEdit(): bool {
    return $this->configEdit !== NULL;
  }

  /**
   * Gets an input port by ID.
   *
   * @param string $id
   *   The port ID to find.
   *
   * @return \Drupal\flowdrop\DTO\NodeMetadata\NodePort|null
   *   The matching port or NULL if not found.
   */
  public function getInputById(string $id): ?NodePort {
    foreach ($this->inputs as $port) {
      if ($port->id === $id) {
        return $port;
      }
    }
    return NULL;
  }

  /**
   * Gets an output port by ID.
   *
   * @param string $id
   *   The port ID to find.
   *
   * @return \Drupal\flowdrop\DTO\NodeMetadata\NodePort|null
   *   The matching port or NULL if not found.
   */
  public function getOutputById(string $id): ?NodePort {
    foreach ($this->outputs as $port) {
      if ($port->id === $id) {
        return $port;
      }
    }
    return NULL;
  }

  /**
   * Gets the count of input ports.
   *
   * @return int
   *   The number of input ports.
   */
  public function getInputCount(): int {
    return count($this->inputs);
  }

  /**
   * Gets the count of output ports.
   *
   * @return int
   *   The number of output ports.
   */
  public function getOutputCount(): int {
    return count($this->outputs);
  }

  /**
   * Checks if this node has any required inputs.
   *
   * @return bool
   *   TRUE if at least one input port is required.
   */
  public function hasRequiredInputs(): bool {
    foreach ($this->inputs as $port) {
      if ($port->required) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Gets all required input ports.
   *
   * @return array<NodePort>
   *   Array of required input ports.
   */
  public function getRequiredInputs(): array {
    return array_filter(
      $this->inputs,
      static fn(NodePort $port): bool => $port->required
    );
  }

}
