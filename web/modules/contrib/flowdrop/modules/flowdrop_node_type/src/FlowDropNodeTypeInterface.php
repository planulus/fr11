<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type;

use Drupal\Core\Config\Entity\ConfigEntityInterface;

/**
 * Provides an interface defining a flowdrop node type entity type.
 *
 * This interface uses the Unified Parameter System for all node configuration.
 * Parameters define both connectable inputs and configurable settings.
 *
 * @see docs/development/flowdrop-node-processor.md
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
interface FlowDropNodeTypeInterface extends ConfigEntityInterface {

  /**
   * Get the label.
   *
   * @return string
   *   The label.
   */
  public function getLabel(): string;

  /**
   * Set the label.
   *
   * @param string $label
   *   The label.
   *
   * @return static
   *   The node entity.
   */
  public function setLabel(string $label): static;

  /**
   * Get the description.
   *
   * @return string
   *   The description.
   */
  public function getDescription(): string;

  /**
   * Set the description.
   *
   * @param string $description
   *   The description.
   *
   * @return static
   *   The node entity.
   */
  public function setDescription(string $description): static;

  /**
   * Get the category.
   *
   * @return string
   *   The category.
   */
  public function getCategory(): string;

  /**
   * Set the category.
   *
   * @param string $category
   *   The category.
   *
   * @return static
   *   The node entity.
   */
  public function setCategory(string $category): static;

  /**
   * Get the icon.
   *
   * @return string
   *   The icon.
   */
  public function getIcon(): string;

  /**
   * Set the icon.
   *
   * @param string $icon
   *   The icon.
   *
   * @return static
   *   The node entity.
   */
  public function setIcon(string $icon): static;

  /**
   * Get the plugin version stored when this config was saved.
   *
   * This version is automatically captured from the selected executor plugin
   * and is used to detect if the plugin has been updated since this config
   * was last saved.
   *
   * @return string
   *   The plugin version.
   */
  public function getPluginVersion(): string;

  /**
   * Set the plugin version.
   *
   * This should be set automatically from the selected executor plugin's
   * version, not manually by users.
   *
   * @param string $plugin_version
   *   The plugin version.
   *
   * @return static
   *   The node entity.
   */
  public function setPluginVersion(string $plugin_version): static;

  /**
   * Check if the node type is enabled.
   *
   * @return bool
   *   TRUE if enabled.
   */
  public function isEnabled(): bool;

  /**
   * Set the enabled status.
   *
   * @param bool $enabled
   *   The enabled status.
   *
   * @return static
   *   The node entity.
   */
  public function setEnabled(bool $enabled): static;

  /**
   * Get the unified parameter configuration.
   *
   * @return array<string, array<string, mixed>>
   *   The parameter configuration.
   */
  public function getParameters(): array;

  /**
   * Set the unified parameter configuration.
   *
   * @param array<string, array<string, mixed>> $parameters
   *   The parameter configuration.
   *
   * @return static
   *   The node entity.
   */
  public function setParameters(array $parameters): static;

  /**
   * Get configuration for a specific parameter.
   *
   * @param string $name
   *   The parameter name.
   *
   * @return array<string, mixed>|null
   *   The parameter configuration, or NULL if not found.
   */
  public function getParameter(string $name): ?array;

  /**
   * Set configuration for a specific parameter.
   *
   * @param string $name
   *   The parameter name.
   * @param array<string, mixed> $config
   *   The parameter configuration.
   *
   * @return static
   *   The node entity.
   */
  public function setParameter(string $name, array $config): static;

  /**
   * Get the output configuration.
   *
   * @return array<string, array<string, mixed>>
   *   The output configuration.
   */
  public function getOutputs(): array;

  /**
   * Set the output configuration.
   *
   * @param array<string, array<string, mixed>> $outputs
   *   The output configuration.
   *
   * @return static
   *   The node entity.
   */
  public function setOutputs(array $outputs): static;

  /**
   * Get configuration for a specific output.
   *
   * @param string $name
   *   The output name.
   *
   * @return array<string, mixed>|null
   *   The output configuration, or NULL if not found.
   */
  public function getOutput(string $name): ?array;

  /**
   * Set configuration for a specific output.
   *
   * @param string $name
   *   The output name.
   * @param array<string, mixed> $config
   *   The output configuration.
   *
   * @return static
   *   The node entity.
   */
  public function setOutput(string $name, array $config): static;

  /**
   * Get the tags.
   *
   * @return array<string>
   *   The tags.
   */
  public function getTags(): array;

  /**
   * Set the tags.
   *
   * @param array<string> $tags
   *   The tags.
   *
   * @return static
   *   The node entity.
   */
  public function setTags(array $tags): static;

  /**
   * Get the executor plugin ID.
   *
   * @return string
   *   The executor plugin ID.
   */
  public function getExecutorPlugin(): string;

  /**
   * Set the executor plugin ID.
   *
   * @param string $executor_plugin
   *   The executor plugin ID.
   *
   * @return static
   *   The node entity.
   */
  public function setExecutorPlugin(string $executor_plugin): static;

  /**
   * Get the visual type for this node.
   *
   * The visual type determines how the node is rendered in the workflow editor.
   * This is configurable by site builders, not hardcoded in plugins.
   *
   * @return string
   *   The visual type (e.g., "default", "gateway", "simple", "square").
   */
  public function getVisualType(): string;

  /**
   * Set the visual type for this node.
   *
   * @param string $visual_type
   *   The visual type.
   *
   * @return static
   *   The node entity.
   */
  public function setVisualType(string $visual_type): static;

  /**
   * Get the supported visual types for this node.
   *
   * @return array<string>
   *   Array of supported visual type keys.
   */
  public function getSupportedVisualTypes(): array;

  /**
   * Set the supported visual types for this node.
   *
   * @param array<string> $supported_visual_types
   *   Array of supported visual type keys.
   *
   * @return static
   *   The node entity.
   */
  public function setSupportedVisualTypes(array $supported_visual_types): static;

  /**
   * Convert to node definition format.
   *
   * @return array<string, mixed>
   *   The node definition array.
   */
  public function toNodeDefinition(): array;

  /**
   * Check if the unified input port is exposed.
   *
   * When enabled, adds an "input" port (reserved name) that accepts all
   * connectable parameters as a single JSON object.
   *
   * @return bool
   *   TRUE if the unified input port should be shown.
   */
  public function isUnifiedInputExposed(): bool;

  /**
   * Set the unified input port visibility.
   *
   * @param bool $exposed
   *   TRUE to show the unified input port.
   *
   * @return static
   *   The node entity.
   */
  public function setUnifiedInputExposed(bool $exposed): static;

  /**
   * Check if the unified output port is exposed.
   *
   * When enabled, adds an "output" port (reserved name) that provides all
   * exposed outputs as a single JSON object.
   *
   * @return bool
   *   TRUE if the unified output port should be shown.
   */
  public function isUnifiedOutputExposed(): bool;

  /**
   * Set the unified output port visibility.
   *
   * @param bool $exposed
   *   TRUE to show the unified output port.
   *
   * @return static
   *   The node entity.
   */
  public function setUnifiedOutputExposed(bool $exposed): static;

  /**
   * Check if this node type is exposed as a tool.
   *
   * When enabled, a "tool" output port (reserved name) is exposed so
   * instances of this node type can be wired as callable tools for
   * tool-aware consumers, directly or through a ToolBox.
   *
   * @return bool
   *   TRUE if instances can be wired as tools.
   */
  public function isToolExposed(): bool;

  /**
   * Set whether this node type is exposed as a tool.
   *
   * @param bool $exposed
   *   TRUE to expose a tool output port.
   *
   * @return static
   *   The node entity.
   */
  public function setToolExposed(bool $exposed): static;

  /**
   * Get the stored reserved-port exposure overrides.
   *
   * @return array<string, bool>
   *   Map of reserved-port key to its default canvas exposure, holding only
   *   the keys that diverge from the built-in defaults.
   */
  public function getReservedPortExposure(): array;

  /**
   * Set the reserved-port exposure overrides.
   *
   * @param array<string, bool> $exposure
   *   Map of reserved-port key to its default canvas exposure. Store only
   *   divergences from the defaults to keep config lean.
   *
   * @return static
   *   The node entity.
   */
  public function setReservedPortExposure(array $exposure): static;

  /**
   * Get the legacy 2.1.x confirmation tri-state.
   *
   * Migration-window accessor; superseded by {@see self::getConfirmation()}.
   *
   * @return bool|null
   *   The stored legacy value, NULL once migrated.
   */
  public function getRequiresConfirmation(): ?bool;

  /**
   * Set the legacy 2.1.x confirmation tri-state.
   *
   * Migration-window accessor; superseded by {@see self::setConfirmation()}.
   *
   * @return static
   *   The node entity.
   */
  public function setRequiresConfirmation(?bool $requires_confirmation): static;

  /**
   * Get the confirmation governance settings.
   *
   * Controls whether instances of this node type must be confirmed by an
   * operator before they execute (the runtime confirmation gate), and which
   * controls workflow authors and runtime inputs get over that answer.
   * An unset policy derives from the executor plugin's
   * HasSideEffectsInterface at gate time, never baked into stored config.
   *
   * @return \Drupal\flowdrop_node_type\ConfirmationSettings
   *   The settings; defaults when the node type never stored any.
   */
  public function getConfirmation(): ConfirmationSettings;

  /**
   * Set the confirmation governance settings.
   *
   * @param \Drupal\flowdrop_node_type\ConfirmationSettings|null $confirmation
   *   The settings, or NULL to clear the stored mapping (full defaults).
   *
   * @return static
   *   The node entity.
   */
  public function setConfirmation(?ConfirmationSettings $confirmation): static;

  /**
   * Whether a reserved port ships exposed on the canvas by default.
   *
   * Reserved ports (combined input/output, tool, error, in/out triggers,
   * loopback input) are not declared in the plugin schema, so their default
   * exposure is resolved here rather than through an `x-exposed-by-default`
   * schema flag.
   *
   * @param string $key
   *   A reserved-port key: 'input', 'output', 'tool', 'error',
   *   'trigger_input', 'trigger_output', or 'loop_back_input'.
   *
   * @return bool
   *   TRUE for 'trigger_input' and 'trigger_output', which are always
   *   exposed (a stored value for them is ignored); otherwise the stored
   *   override when present, otherwise the port's default.
   */
  public function isReservedPortExposedByDefault(string $key): bool;

}
