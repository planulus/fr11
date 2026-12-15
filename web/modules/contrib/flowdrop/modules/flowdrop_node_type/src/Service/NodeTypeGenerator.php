<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type\Service;

use Drupal\Component\Plugin\Exception\PluginException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop\Utility\NodeAnchor;
use Drupal\flowdrop\Utility\PortExposure;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;

/**
 * Default NodeTypeGenerator implementation.
 *
 * @internal
 *
 * @phpstan-import-type ProcessorSchema from FlowDropNodeProcessorInterface
 */
final class NodeTypeGenerator implements NodeTypeGeneratorInterface {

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
   * Renders a mixed scalar as a string.
   *
   * @param mixed $value
   *   The raw value.
   * @param string $default
   *   Fallback when the value is not a scalar.
   *
   * @return string
   *   The rendered value, or the fallback.
   */
  private static function scalarToString(mixed $value, string $default = ''): string {
    return is_scalar($value) ? (string) $value : $default;
  }

  /**
   * Machine-name pattern for a generated node-type id.
   *
   * The id comes from untrusted bundle metadata and becomes a config object
   * name (flowdrop_node_type.{id}); constrain it to the config machine-name
   * character set and a sane length before create()/save().
   */
  // \z (not $) anchors to the true end of the subject: $ also matches
  // just before a trailing "\n", which would let "port\n" through as if
  // it were the valid name "port" (DYN-3).
  private const ID_PATTERN = '/^[a-z0-9_]+\z/';

  /**
   * Maximum length of a generated node-type id.
   */
  private const ID_MAX_LENGTH = 64;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly FlowDropNodeProcessorPluginManager $pluginManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function generate(array $node): NodeTypeGenerationResult {
    /** @var array<string, mixed> $metadata */
    $metadata = self::arrayValue(self::arrayValue($node['data'] ?? NULL)['metadata'] ?? NULL);
    $id = NodeAnchor::readMetadata($metadata);
    $executorPlugin = self::scalarToString($metadata['executor_plugin'] ?? NULL);

    if ($id === '') {
      return NodeTypeGenerationResult::rejected('', ['Node metadata has no node-type id.']);
    }
    if (strlen($id) > self::ID_MAX_LENGTH || preg_match(self::ID_PATTERN, $id) !== 1) {
      return NodeTypeGenerationResult::rejected($id, [
        sprintf('Node-type id "%s" is not a valid machine name (lowercase letters, numbers and underscores, max %d chars).', $id, self::ID_MAX_LENGTH),
      ]);
    }
    if ($executorPlugin === '') {
      return NodeTypeGenerationResult::rejected($id, ['Node metadata has no executor_plugin.']);
    }

    // Additive only: never overwrite an existing node type.
    $storage = $this->entityTypeManager->getStorage('flowdrop_node_type');
    $existing = $storage->load($id);
    if ($existing instanceof FlowDropNodeTypeInterface) {
      return NodeTypeGenerationResult::skipped($id, $existing);
    }

    // Resolve the backing plugin and verify its provider matches the namespace
    // prefix (no spoofed module attribution).
    $definition = $this->pluginManager->getDefinition($executorPlugin, FALSE);
    if (!is_array($definition)) {
      return NodeTypeGenerationResult::rejected($id, [
        sprintf('Processor plugin "%s" is not available.', $executorPlugin),
      ]);
    }
    $provider = self::scalarToString($definition['provider'] ?? NULL);
    $prefix = str_contains($executorPlugin, ':') ? substr($executorPlugin, 0, (int) strpos($executorPlugin, ':')) : '';
    if ($prefix === '' || $provider === '' || $prefix !== $provider) {
      return NodeTypeGenerationResult::rejected($id, [
        sprintf('Executor plugin "%s" does not match its provider module "%s".', $executorPlugin, $provider),
      ]);
    }

    try {
      $plugin = $this->pluginManager->createInstance($executorPlugin);
    }
    catch (PluginException $e) {
      return NodeTypeGenerationResult::rejected($id, [
        sprintf('Processor plugin "%s" could not be instantiated: %s', $executorPlugin, $e->getMessage()),
      ]);
    }
    if (!$plugin instanceof FlowDropNodeProcessorInterface) {
      return NodeTypeGenerationResult::rejected($id, [
        sprintf('Plugin "%s" is not a node processor.', $executorPlugin),
      ]);
    }

    // The flags can only be inverted when the projection is present. A missing
    // projection key (not merely an empty one) means we'd have to fabricate
    // authoring intent, so refuse.
    foreach (['inputs', 'outputs', 'configSchema'] as $key) {
      if (!array_key_exists($key, $metadata)) {
        return NodeTypeGenerationResult::rejected($id, [
          sprintf('Node metadata is incomplete (missing "%s"); re-export the workflow with full metadata.', $key),
        ]);
      }
    }

    $parameterSchema = $plugin->getParameterSchema();
    $outputSchema = $plugin->getOutputSchema();
    // Numeric-looking JSON property names arrive as int keys, so normalise to
    // strings before the port names are compared.
    $pluginParams = array_map('strval', array_keys($parameterSchema['properties'] ?? []));
    $pluginOutputs = array_map('strval', array_keys(self::arrayValue($outputSchema['properties'] ?? NULL)));

    // Security gate: the file may not reference a port the plugin can't back.
    $reasons = $this->portsWithinPlugin($metadata, $pluginParams, $pluginOutputs, $executorPlugin);
    if ($reasons !== []) {
      return NodeTypeGenerationResult::rejected($id, $reasons);
    }

    $warnings = [];
    $parameters = $this->buildParameters($parameterSchema, $metadata, $warnings);
    $outputs = $this->buildOutputs($outputSchema, $metadata);

    $values = [
      'id' => $id,
      'label' => self::scalarToString($metadata['label'] ?? NULL, self::scalarToString($metadata['name'] ?? NULL, $id)),
      'description' => self::scalarToString($metadata['description'] ?? NULL, $plugin->getDescription()),
      'category' => self::scalarToString($metadata['category'] ?? NULL, 'processing'),
      'icon' => self::scalarToString($metadata['icon'] ?? NULL, 'mdi:cog'),
      'plugin_version' => self::scalarToString($definition['version'] ?? NULL, $plugin->getVersion()),
      'enabled' => TRUE,
      'parameters' => $parameters,
      'outputs' => $outputs,
      'tags' => array_values(self::arrayValue($metadata['tags'] ?? NULL)),
      'executor_plugin' => $executorPlugin,
      'visual_type' => self::scalarToString($metadata['visual_type'] ?? NULL, 'default'),
      'supported_visual_types' => $metadata['supported_visual_types'] ?? ['default'],
      'unified_input_exposed' => (bool) ($metadata['unified_input_exposed'] ?? FALSE),
      'unified_output_exposed' => (bool) ($metadata['unified_output_exposed'] ?? FALSE),
      'tool_exposed' => (bool) ($metadata['tool_exposed'] ?? FALSE),
    ];

    $entity = $storage->create($values);
    if (!$entity instanceof FlowDropNodeTypeInterface) {
      return NodeTypeGenerationResult::rejected($id, ['Failed to instantiate the node type entity.']);
    }
    $entity->save();

    return NodeTypeGenerationResult::created($id, $entity, $warnings);
  }

  /**
   * Checks every metadata-referenced port exists on the live plugin.
   *
   * @param array<string, mixed> $metadata
   *   The node metadata.
   * @param array<int, string> $pluginParams
   *   Parameter names the plugin declares.
   * @param array<int, string> $pluginOutputs
   *   Output names the plugin declares.
   * @param string $executorPlugin
   *   The plugin id (for messages).
   *
   * @return array<int, string>
   *   Rejection reasons; empty when all referenced ports are backed.
   */
  private function portsWithinPlugin(array $metadata, array $pluginParams, array $pluginOutputs, string $executorPlugin): array {
    $reasons = [];
    foreach (array_keys($this->indexById(self::arrayValue($metadata['inputs'] ?? NULL))) as $id) {
      if (!in_array($id, $pluginParams, TRUE)) {
        $reasons[] = sprintf('Input port "%s" is not a parameter of plugin "%s".', $id, $executorPlugin);
      }
    }
    $configSchemaProps = self::arrayValue(self::arrayValue($metadata['configSchema'] ?? NULL)['properties'] ?? NULL);
    foreach (array_keys($configSchemaProps) as $id) {
      if (!in_array($id, $pluginParams, TRUE)) {
        $reasons[] = sprintf('Config property "%s" is not a parameter of plugin "%s".', $id, $executorPlugin);
      }
    }
    foreach (array_keys($this->indexById(self::arrayValue($metadata['outputs'] ?? NULL))) as $id) {
      if (!in_array($id, $pluginOutputs, TRUE)) {
        $reasons[] = sprintf('Output port "%s" is not declared by plugin "%s".', $id, $executorPlugin);
      }
    }
    return $reasons;
  }

  /**
   * Reconstructs the parameters map (inverse of deriveSchemas()).
   *
   * @param array<string, mixed> $parameterSchema
   *   The live plugin parameter schema (authoritative property set).
   * @param array<string, mixed> $metadata
   *   The node metadata carrying the authoring flags.
   * @param array<int, string> $warnings
   *   Accumulator for non-blocking notes, by reference.
   *
   * @return array<string, array<string, mixed>>
   *   The parameters map keyed by parameter name.
   *
   * @phpstan-param ProcessorSchema $parameterSchema
   */
  private function buildParameters(array $parameterSchema, array $metadata, array &$warnings): array {
    $properties = $parameterSchema['properties'];
    $schemaRequired = $parameterSchema['required'] ?? [];
    $inputs = $this->indexById(self::arrayValue($metadata['inputs'] ?? NULL));
    $configSchema = self::arrayValue($metadata['configSchema'] ?? NULL);
    $configProps = self::arrayValue($configSchema['properties'] ?? NULL);
    $configRequired = self::arrayValue($configSchema['required'] ?? NULL);
    $config = self::arrayValue($metadata['config'] ?? NULL);
    $configOnly = ReservedName::configSchemaOnlyParams();

    $parameters = [];
    foreach ($properties as $name => $schema) {
      $schema = is_array($schema) ? $schema : [];
      $hidden = PortExposure::isHiddenParameter($schema);

      if ($hidden) {
        // Runtime-injected; never user-facing.
        $parameters[$name] = [
          'configurable' => FALSE,
          'connectable' => FALSE,
          'required' => in_array($name, $schemaRequired, TRUE),
        ];
        continue;
      }

      if (in_array($name, $configOnly, TRUE)) {
        // Dynamic-port definitions are always config-only, never connectable.
        $entry = ['configurable' => TRUE, 'connectable' => FALSE, 'required' => FALSE];
        $configProp = self::arrayValue($configProps[$name] ?? NULL);
        $default = $config[$name] ?? $configProp['default'] ?? $schema['default'] ?? NULL;
        if ($default !== NULL) {
          $entry['default'] = $default;
        }
        $parameters[$name] = $entry;
        continue;
      }

      $connectable = isset($inputs[$name]);
      $configurable = array_key_exists($name, $configProps);
      $required = (($inputs[$name]['required'] ?? FALSE) === TRUE) || in_array($name, $configRequired, TRUE);

      $entry = [
        'configurable' => $configurable,
        'connectable' => $connectable,
        'required' => $required,
      ];

      // Materialize the plugin's `x-exposed-by-default` suggestion into config,
      // since execution resolves exposure from config only (never the schema).
      // Only a connectable parameter is a port, and only a FALSE default
      // diverges from the exposed default — matching the shipped-config
      // convention (an absent key means exposed) so regenerating a node type
      // reproduces its shipped exposure instead of silently exposing a port the
      // plugin marked hidden.
      if ($connectable && !PortExposure::isExposedByDefault($schema)) {
        $entry['exposed_by_default'] = FALSE;
      }

      $configProp = self::arrayValue($configProps[$name] ?? NULL);
      $default = $config[$name] ?? $configProp['default'] ?? $schema['default'] ?? NULL;
      if ($default !== NULL) {
        if ($this->defaultMatchesType($default, $schema)) {
          $entry['default'] = $default;
        }
        else {
          $warnings[] = sprintf('Default for "%s" dropped (type mismatch with plugin schema).', $name);
          if (($schema['default'] ?? NULL) !== NULL) {
            $entry['default'] = $schema['default'];
          }
        }
      }

      $parameters[$name] = $entry;
    }

    return $parameters;
  }

  /**
   * Reconstructs the outputs map (inverse of filterOutputSchema()).
   *
   * @param array<string, mixed> $outputSchema
   *   The live plugin output schema (authoritative output set).
   * @param array<string, mixed> $metadata
   *   The node metadata carrying the exposed flags.
   *
   * @return array<string, array{exposed: bool}>
   *   The outputs map keyed by output name.
   */
  private function buildOutputs(array $outputSchema, array $metadata): array {
    $exposed = $this->indexById(self::arrayValue($metadata['outputs'] ?? NULL));
    $properties = self::arrayValue($outputSchema['properties'] ?? NULL);
    $outputs = [];
    foreach (array_keys($properties) as $name) {
      $isExposed = isset($exposed[$name]);
      $entry = ['exposed' => $isExposed];

      // Materialize the plugin's `x-exposed-by-default` suggestion into config
      // (execution resolves output exposure from config only). Only a shown
      // output carries the flag, and only a FALSE default diverges from the
      // exposed default — matching the shipped-config convention.
      /** @var array<string, mixed> $schema */
      $schema = is_array($properties[$name] ?? NULL) ? $properties[$name] : [];
      if ($isExposed && !PortExposure::isExposedByDefault($schema)) {
        $entry['exposed_by_default'] = FALSE;
      }

      $outputs[(string) $name] = $entry;
    }
    return $outputs;
  }

  /**
   * Indexes a list of ports by their id.
   *
   * @param array<mixed> $ports
   *   The ports list (each entry an array with an 'id').
   *
   * @return array<string, array<mixed>>
   *   Ports keyed by id; entries that are not arrays or lack a string id are
   *   skipped.
   */
  private function indexById(array $ports): array {
    $indexed = [];
    foreach ($ports as $port) {
      if (!is_array($port)) {
        continue;
      }
      $id = $port['id'] ?? NULL;
      if (is_string($id) && $id !== '') {
        $indexed[$id] = $port;
      }
    }
    return $indexed;
  }

  /**
   * Lightweight JSON-Schema type check for a default value.
   *
   * @param mixed $value
   *   The candidate default.
   * @param array<string, mixed> $schema
   *   The property schema.
   */
  private function defaultMatchesType(mixed $value, array $schema): bool {
    $type = $schema['type'] ?? NULL;
    if ($type === NULL) {
      return TRUE;
    }
    $types = is_array($type) ? $type : [$type];
    foreach ($types as $candidate) {
      $ok = match ($candidate) {
        'string' => is_string($value),
        'integer' => is_int($value),
        'number' => is_int($value) || is_float($value),
        'boolean' => is_bool($value),
        'array', 'object' => is_array($value),
        'null' => $value === NULL,
        default => TRUE,
      };
      if ($ok) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
