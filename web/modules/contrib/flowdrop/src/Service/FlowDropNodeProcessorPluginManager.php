<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Service;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\BranchingNodeProcessorInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\HasSideEffectsInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\TriggerNodeProcessorInterface;

/**
 * Plugin manager for FlowDropNode plugins using attribute-based discovery.
 *
 * This manager automatically namespaces plugin IDs with their provider module
 * to prevent ID collisions when multiple modules define plugins with the same
 * base ID. For example, a plugin with `id: "chat_model"` from module
 * `flowdrop_ai_provider` becomes `flowdrop_ai_provider:chat_model`.
 *
 * The namespacing format is: `{provider}:{original_id}`
 *
 * Supports plugin derivers via DerivativeDiscoveryDecorator, enabling modules
 * to dynamically generate multiple plugin instances from a single base plugin.
 * Derivative plugins (e.g., `tool_api:entity_save`) are also namespaced with
 * their provider to ensure uniqueness across modules.
 *
 * @see \Drupal\flowdrop\Attribute\FlowDropNodeProcessor
 *
 * @api
 */
class FlowDropNodeProcessorPluginManager extends DefaultPluginManager {

  use StringTranslationTrait;

  /**
   * The separator used between provider and plugin ID.
   */
  public const NAMESPACE_SEPARATOR = ":";

  /**
   * Constructs a FlowDropNodeProcessorPluginManager object.
   *
   * @param \Traversable<string, string> $namespaces
   *   An object that implements \Traversable which contains the root paths
   *   keyed by the corresponding namespace to look for plugin implementations.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache_backend
   *   Cache backend instance to use.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $module_handler
   *   The module handler to invoke the alter hook.
   */
  public function __construct(
    \Traversable $namespaces,
    CacheBackendInterface $cache_backend,
    ModuleHandlerInterface $module_handler,
  ) {
    parent::__construct(
      'Plugin/FlowDropNodeProcessor',
      $namespaces,
      $module_handler,
      FlowDropNodeProcessorInterface::class,
      FlowDropNodeProcessor::class
    );
    $this->setCacheBackend($cache_backend, 'flowdrop_node_processor_plugins');
    $this->alterInfo('flowdrop_node_processor_info');
  }

  /**
   * {@inheritdoc}
   *
   * Narrows the return type: every plugin in this manager implements
   * FlowDropNodeProcessorInterface (enforced by the $plugin_interface passed to
   * the parent constructor), so callers should not have to re-establish that
   * before reaching schema methods.
   *
   * @param string $plugin_id
   *   The ID of the plugin being instantiated.
   * @param array<string, mixed> $configuration
   *   An array of configuration relevant to the plugin instance.
   *
   * @return \Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface
   *   The node processor plugin instance.
   */
  public function createInstance($plugin_id, array $configuration = []): FlowDropNodeProcessorInterface {
    $instance = $this->getFactory()->createInstance($plugin_id, $configuration);

    if (!$instance instanceof FlowDropNodeProcessorInterface) {
      throw new \InvalidArgumentException(sprintf(
        "Node processor plugin '%s' must implement FlowDropNodeProcessorInterface.",
        $plugin_id,
      ));
    }

    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * Processes plugin definitions to add provider-based namespacing.
   *
   * This method prefixes each plugin ID with its provider module name,
   * ensuring unique IDs across all contributing modules. The original
   * (non-prefixed) ID is preserved in the 'original_id' property.
   *
   * For derivative plugins (e.g., `tool_api:entity_save`), the full composite
   * ID is namespaced with the provider to ensure unique IDs across modules.
   * The derivative's ":" separator is distinct from the provider namespace.
   *
   * @param array<string, mixed> $definition
   *   The plugin definition to process.
   * @param string $plugin_id
   *   The plugin ID.
   */
  public function processDefinition(&$definition, $plugin_id): void {
    $processed = $definition;
    parent::processDefinition($processed, $plugin_id);
    /** @var array<string, mixed> $processed */
    $processed = is_array($processed) ? $processed : [];

    // Store the original ID before prefixing.
    $processed["original_id"] = $plugin_id;

    // Ensure the definition has an ID set (derivatives may not have one).
    if (!isset($processed["id"]) || $processed["id"] !== $plugin_id) {
      $processed["id"] = $plugin_id;
    }

    // Prefix the ID with the provider if available.
    // Note: Derivative plugins contain ":" (e.g., "base:derivative"), but this
    // is different from our provider namespace. We check if the ID already
    // starts with the provider prefix to avoid double-namespacing.
    $provider = $processed["provider"] ?? "";
    if (is_string($provider) && $provider !== "" && !$this->isProviderNamespaced($plugin_id, $provider)) {
      $processed["id"] = $this->buildNamespacedId($provider, $plugin_id);
    }

    $definition = $processed;
  }

  /**
   * {@inheritdoc}
   *
   * Re-keys definitions by their namespaced IDs after processing.
   *
   * @return array<string, array<string, mixed>>
   *   The array of plugin definitions, keyed by namespaced plugin ID.
   */
  protected function findDefinitions(): array {
    $definitions = $this->getDiscovery()->getDefinitions();

    // Attribute discovery yields array definitions; process each and re-key
    // by the namespaced ID processDefinition() assigns.
    $reKeyed = [];
    foreach ($definitions as $plugin_id => $definition) {
      if (!is_array($definition)) {
        continue;
      }
      $arrayDefinition = [];
      foreach ($definition as $key => $value) {
        $arrayDefinition[(string) $key] = $value;
      }
      $this->processDefinition($arrayDefinition, $plugin_id);
      $namespacedId = $arrayDefinition["id"];
      if (!is_string($namespacedId)) {
        continue;
      }
      $reKeyed[$namespacedId] = $arrayDefinition;
    }

    $this->alterDefinitions($reKeyed);
    /** @var array<string, array<string, mixed>> $reKeyed */

    // Remove plugins from non-existent providers.
    foreach ($reKeyed as $plugin_id => $plugin_definition) {
      $provider = $this->extractProviderFromDefinition($plugin_definition);
      if ($provider && !in_array($provider, ["core", "component"]) && !$this->providerExists($provider)) {
        unset($reKeyed[$plugin_id]);
      }
    }

    return $reKeyed;
  }

  /**
   * Builds a namespaced plugin ID from provider and original ID.
   *
   * @param string $provider
   *   The provider module name.
   * @param string $originalId
   *   The original plugin ID.
   *
   * @return string
   *   The namespaced ID in format "provider:original_id".
   */
  public function buildNamespacedId(string $provider, string $originalId): string {
    return $provider . self::NAMESPACE_SEPARATOR . $originalId;
  }

  /**
   * Checks if a plugin ID contains a namespace separator.
   *
   * Note: This only checks for the presence of ":" in the ID. It does NOT
   * distinguish between provider namespacing (e.g., "provider:plugin") and
   * derivative IDs (e.g., "base:derivative"). Use isProviderNamespaced() to
   * check if an ID is already prefixed with a specific provider.
   *
   * @param string $pluginId
   *   The plugin ID to check.
   *
   * @return bool
   *   TRUE if the ID contains the namespace separator.
   */
  public function isNamespaced(string $pluginId): bool {
    return str_contains($pluginId, self::NAMESPACE_SEPARATOR);
  }

  /**
   * Checks if a plugin ID is already namespaced with a specific provider.
   *
   * This method correctly distinguishes between:
   * - Provider-namespaced IDs: "my_module:plugin_id" (already namespaced)
   * - Derivative IDs: "base_plugin:derivative_id" (NOT provider-namespaced)
   *
   * @param string $pluginId
   *   The plugin ID to check.
   * @param string $provider
   *   The provider module name to check for.
   *
   * @return bool
   *   TRUE if the ID starts with the provider prefix.
   */
  public function isProviderNamespaced(string $pluginId, string $provider): bool {
    return str_starts_with($pluginId, $provider . self::NAMESPACE_SEPARATOR);
  }

  /**
   * Extracts the provider from a namespaced plugin ID.
   *
   * @param string $pluginId
   *   The namespaced plugin ID.
   *
   * @return string|null
   *   The provider name, or NULL if the ID is not namespaced.
   */
  public function getProviderFromNamespacedId(string $pluginId): ?string {
    if (!$this->isNamespaced($pluginId)) {
      return NULL;
    }
    $parts = explode(self::NAMESPACE_SEPARATOR, $pluginId, 2);
    return $parts[0];
  }

  /**
   * Extracts the original ID from a namespaced plugin ID.
   *
   * @param string $pluginId
   *   The namespaced plugin ID.
   *
   * @return string
   *   The original plugin ID without the provider prefix.
   */
  public function getOriginalIdFromNamespacedId(string $pluginId): string {
    if (!$this->isNamespaced($pluginId)) {
      return $pluginId;
    }
    $parts = explode(self::NAMESPACE_SEPARATOR, $pluginId, 2);
    return $parts[1] ?? $pluginId;
  }

  /**
   * Checks whether a plugin's class implements the given interface.
   *
   * Answers from the definition's class string (no plugin instantiation), so
   * it stays cheap when called per node during compilation or job generation.
   * An unknown plugin ID is reported as not implementing the interface rather
   * than as an error, so callers can probe freely.
   *
   * @param string $pluginId
   *   The plugin ID.
   * @param class-string $interface
   *   The fully qualified interface name.
   *
   * @return bool
   *   TRUE if the plugin's class implements the interface.
   */
  public function definitionClassImplements(string $pluginId, string $interface): bool {
    $definition = $this->getDefinition($pluginId, FALSE);
    $class = is_array($definition) ? ($definition["class"] ?? NULL) : NULL;

    return is_string($class) && is_a($class, $interface, TRUE);
  }

  /**
   * Detects capability tags for a plugin from the interfaces it implements.
   *
   * Capability interfaces are the single source of truth for the badges shown
   * across the node type UI. Detection uses class-string checks (no plugin
   * instantiation) so it stays cheap even with many plugins.
   *
   * @param string $pluginId
   *   The plugin ID.
   *
   * @return array<int, array{key: string, label: string}>
   *   List of capability tags, each with a machine key and display label.
   */
  public function getCapabilityTags(string $pluginId): array {
    try {
      $definition = $this->getDefinition($pluginId, FALSE);
    }
    catch (\Exception) {
      return [];
    }

    $class = is_array($definition) ? ($definition["class"] ?? NULL) : NULL;
    if (!is_string($class) || $class === "") {
      return [];
    }

    // Map of marker interface to the tag shown for plugins implementing it.
    $capabilities = [
      BranchingNodeProcessorInterface::class => [
        "key" => "gateway",
        "label" => (string) $this->t("Gateway"),
      ],
      TriggerNodeProcessorInterface::class => [
        "key" => "trigger",
        "label" => (string) $this->t("Trigger"),
      ],
      HasSideEffectsInterface::class => [
        "key" => "side-effects",
        "label" => (string) $this->t("Side effects"),
      ],
    ];

    $implemented = @class_implements($class) ?: [];

    $tags = [];
    foreach ($capabilities as $interface => $tag) {
      if (isset($implemented[$interface])) {
        $tags[] = $tag;
      }
    }

    return $tags;
  }

}
