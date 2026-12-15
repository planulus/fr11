<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type\Form\Trait;

/**
 * Provides plugin introspection helpers for the node type form.
 *
 * Extracts plugin lookup, grouping, and schema retrieval methods
 * that are used during both plugin selection and configuration steps.
 *
 * Requirements for using this trait:
 * - The class must have a $nodeProcessorPluginManager property
 *   of type FlowDropNodeProcessorPluginManager
 * - The class must implement messenger() returning MessengerInterface
 * - The class must implement t() for translation
 *
 * @internal This trait is not part of the public API and may change without notice.
 *
 * @phpstan-import-type ProcessorSchema from \Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface
 */
trait NodeTypePluginHelperTrait {

  /**
   * Narrows a mixed value to a string.
   *
   * @param mixed $value
   *   The raw value.
   * @param string $default
   *   Fallback when the value is not a string.
   *
   * @return string
   *   The narrowed value, or the fallback.
   */
  private static function stringValue(mixed $value, string $default = ""): string {
    return is_string($value) ? $value : $default;
  }

  /**
   * Narrows a mixed value to an array.
   *
   * @param mixed $value
   *   The raw value.
   *
   * @return array<mixed>
   *   The narrowed value, or an empty array.
   */
  private static function arrayValue(mixed $value): array {
    return is_array($value) ? $value : [];
  }

  /**
   * Renders a mixed value (scalar or Stringable, e.g. a label) as a string.
   *
   * @param mixed $value
   *   The raw value.
   * @param string $default
   *   Fallback when the value cannot be cast.
   *
   * @return string
   *   The rendered value, or the fallback.
   */
  private static function displayString(mixed $value, string $default = ""): string {
    if (is_string($value)) {
      return $value;
    }
    return is_scalar($value) || $value instanceof \Stringable ? (string) $value : $default;
  }

  /**
   * Get available FlowDropNode plugins.
   *
   * @return array<string, string>
   *   Array of plugin IDs mapped to their labels.
   */
  protected function getAvailablePlugins(): array {
    $plugins = [];

    try {
      $definitions = $this->nodeProcessorPluginManager->getDefinitions();

      foreach ($definitions as $pluginId => $definition) {
        $pluginId = (string) $pluginId;
        $definition = self::arrayValue($definition);
        $plugins[$pluginId] = self::displayString($definition["label"] ?? NULL, $pluginId);
      }

      asort($plugins);
    }
    catch (\Exception $e) {
      $this->messenger()->addError($this->t("Error loading plugins: @error", ["@error" => $e->getMessage()]));
    }

    return $plugins;
  }

  /**
   * Get plugins grouped by their provider module.
   *
   * Returns plugins organized by their providing module with full definition
   * data including label, description, and version.
   *
   * @return array<string, array{provider_id: string, plugins: array<string, array<string, mixed>>}>
   *   Keyed by provider display name; each group carries the provider id and
   *   its plugins keyed by plugin ID with their display data.
   */
  protected function getPluginsGroupedByProvider(): array {
    $grouped = [];

    try {
      $definitions = $this->nodeProcessorPluginManager->getDefinitions();

      foreach ($definitions as $pluginId => $definition) {
        $pluginId = (string) $pluginId;
        $definition = self::arrayValue($definition);

        // Extract provider from the namespaced plugin ID.
        $provider = $this->nodeProcessorPluginManager->getProviderFromNamespacedId($pluginId);
        if ($provider === NULL) {
          $provider = self::stringValue($definition["provider"] ?? NULL, "unknown");
        }

        // Format the provider name for display.
        // Converts snake_case to Title Case.
        $providerDisplay = $this->formatProviderName($provider);

        // Extract label and description, casting to string if needed.
        $labelStr = self::displayString($definition["label"] ?? NULL, $pluginId);
        $descriptionStr = self::displayString($definition["description"] ?? NULL);

        // Group by provider.
        if (!isset($grouped[$providerDisplay])) {
          $grouped[$providerDisplay] = [
            "provider_id" => $provider,
            "plugins" => [],
          ];
        }

        $grouped[$providerDisplay]["plugins"][$pluginId] = [
          "id" => $pluginId,
          "label" => $labelStr,
          "description" => $descriptionStr,
          "version" => self::displayString($definition["version"] ?? NULL),
          "original_id" => self::stringValue($definition["original_id"] ?? NULL, $pluginId),
          "tags" => $this->nodeProcessorPluginManager->getCapabilityTags($pluginId),
        ];
      }

      // Sort providers alphabetically.
      ksort($grouped);

      // Sort plugins within each provider alphabetically by label.
      foreach ($grouped as $providerDisplay => &$providerData) {
        uasort($providerData["plugins"], function (array $a, array $b): int {
          return strcasecmp(self::displayString($a["label"] ?? NULL), self::displayString($b["label"] ?? NULL));
        });
      }
      // Unset reference to avoid PHP foreach reference bug.
      unset($providerData);
    }
    catch (\Exception $e) {
      $this->messenger()->addError($this->t("Error loading plugins: @error", ["@error" => $e->getMessage()]));
    }

    return $grouped;
  }

  /**
   * Transform grouped plugins to the format expected by the SDC component.
   *
   * @param array<string, array{provider_id: string, plugins: array<string, array<string, mixed>>}> $groupedPlugins
   *   Plugins grouped by provider from getPluginsGroupedByProvider().
   * @param array<string, array<int, array{label: string, url: string}>> $usageByPlugin
   *   Optional map of plugin ID to the node types already using it.
   *
   * @return array<int, array<string, mixed>>
   *   Array of plugin groups formatted for the SDC component.
   */
  protected function transformPluginsForComponent(array $groupedPlugins, array $usageByPlugin = []): array {
    $pluginGroups = [];

    foreach ($groupedPlugins as $providerDisplay => $providerData) {
      $plugins = [];

      foreach ($providerData["plugins"] as $pluginId => $pluginInfo) {
        $plugins[] = [
          "id" => $pluginId,
          "label" => $pluginInfo["label"] ?? "",
          "description" => $pluginInfo["description"] ?? "",
          "tags" => $pluginInfo["tags"] ?? [],
          "usages" => $usageByPlugin[$pluginId] ?? [],
        ];
      }

      $pluginGroups[] = [
        "provider_name" => $providerDisplay,
        "provider_id" => $providerData["provider_id"],
        "plugins" => $plugins,
      ];
    }

    return $pluginGroups;
  }

  /**
   * Format a provider module name for display.
   *
   * Converts snake_case module names to human-readable titles.
   * For example: "flowdrop_node_processor" becomes "Flowdrop Node Processor".
   *
   * @param string $provider
   *   The provider module name.
   *
   * @return string
   *   The formatted display name.
   */
  protected function formatProviderName(string $provider): string {
    // Replace underscores with spaces and capitalize each word.
    $formatted = str_replace("_", " ", $provider);
    return ucwords($formatted);
  }

  /**
   * Get the parameter schema from a plugin, or an empty one on failure.
   *
   * Only safe where an empty schema means "render nothing". A caller that
   * CLASSIFIES stored config against the schema must use
   * {@see self::loadPluginParameterSchema()} instead and handle the NULL:
   * an empty schema is indistinguishable from "the plugin declares no
   * parameters", and reclassifying against it drops stored rows.
   *
   * @param string $pluginId
   *   The plugin ID.
   *
   * @return array<string, mixed>
   *   The plugin's parameter schema.
   *
   * @phpstan-return ProcessorSchema
   */
  protected function getPluginParameterSchema(string $pluginId): array {
    return $this->loadPluginParameterSchema($pluginId) ?? ["properties" => []];
  }

  /**
   * Load a plugin's parameter schema, distinguishing failure from emptiness.
   *
   * @param string $pluginId
   *   The plugin ID.
   *
   * @return array<string, mixed>|null
   *   The plugin's parameter schema, or NULL when it could not be loaded (a
   *   missing plugin id, a broken dependency, a throwing schema getter) OR
   *   when what loaded is unusable for classification: a schema whose
   *   `properties` is missing or not an array. A parameterless plugin
   *   declares `properties: []` (the abstract base does), so an absent map
   *   is a degraded plugin, not an empty one — and classifying stored rows
   *   against it loses them exactly like a throw would. The failure is also
   *   surfaced to the operator via the messenger.
   *
   * @phpstan-return ProcessorSchema|null
   */
  protected function loadPluginParameterSchema(string $pluginId): ?array {
    try {
      $plugin = $this->nodeProcessorPluginManager->createInstance($pluginId);
      $schema = $plugin->getParameterSchema();
    }
    catch (\Exception $e) {
      $this->messenger()->addError($this->t("Error loading parameter schema: @error", ["@error" => $e->getMessage()]));
      return NULL;
    }
    if (!is_array($schema["properties"] ?? NULL)) {
      $this->messenger()->addError($this->t("The @plugin plugin returned a parameter schema without a properties map.", ["@plugin" => $pluginId]));
      return NULL;
    }
    return $schema;
  }

  /**
   * Get the output schema from a plugin.
   *
   * @param string $pluginId
   *   The plugin ID.
   *
   * @return array<string, mixed>
   *   The plugin's output schema.
   */
  protected function getPluginOutputSchema(string $pluginId): array {
    try {
      $plugin = $this->nodeProcessorPluginManager->createInstance($pluginId);
      return $plugin->getOutputSchema();
    }
    catch (\Exception $e) {
      $this->messenger()->addError($this->t("Error loading output schema: @error", ["@error" => $e->getMessage()]));
      return [];
    }
  }

  /**
   * Get the full plugin definition.
   *
   * @param string $pluginId
   *   The plugin ID.
   *
   * @return array<string, mixed>|null
   *   The plugin definition, or NULL if not found.
   */
  protected function getPluginDefinition(string $pluginId): ?array {
    if (empty($pluginId)) {
      return NULL;
    }

    try {
      $definition = $this->nodeProcessorPluginManager->getDefinition($pluginId, FALSE);
      if (!is_array($definition)) {
        return NULL;
      }
      $keyed = [];
      foreach ($definition as $key => $value) {
        $keyed[(string) $key] = $value;
      }
      return $keyed;
    }
    catch (\Exception $e) {
      return NULL;
    }
  }

  /**
   * Get the version of a plugin from its definition.
   *
   * @param string $pluginId
   *   The plugin ID.
   *
   * @return string
   *   The plugin version, or empty string if not found.
   */
  protected function getPluginVersion(string $pluginId): string {
    $definition = $this->getPluginDefinition($pluginId);
    if ($definition !== NULL && isset($definition["version"])) {
      return self::displayString($definition["version"]);
    }
    return "";
  }

}
