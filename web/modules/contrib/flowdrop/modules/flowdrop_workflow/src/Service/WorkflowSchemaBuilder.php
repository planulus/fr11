<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Service;

use Drupal\Component\Plugin\Exception\PluginException;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop\Utility\DynamicPorts;
use Drupal\flowdrop\Utility\NodeAnchor;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Drupal\flowdrop_workflow\FlowDropWorkflowInterface;

/**
 * Default WorkflowSchemaBuilder implementation.
 *
 * @internal
 */
final class WorkflowSchemaBuilder implements WorkflowSchemaBuilderInterface {

  /**
   * Closed contract-key set for FlowDrop Schema fragments.
   *
   * Keys outside this set (including annotations like title/description)
   * are stripped by pickContractKeys().
   *
   * `x-data-type` is deliberately NOT a member. The declaration a plugin
   * writes is an input to lane resolution, not the answer — it may name a
   * lane the served payload does not declare, in which case the JSON Schema
   * `type` decides. build() therefore strips it with the rest and stamps the
   * RESOLVED lane back on, so the snapshot holds a lane that is known good
   * rather than one that was merely asked for.
   */
  private const CONTRACT_KEYS = [
    'type',
    'enum',
    'format',
    'default',
    'required',
    'properties',
    'items',
    'minimum',
    'maximum',
    'minLength',
    'maxLength',
    'pattern',
  ];

  public function __construct(
    private readonly FlowDropNodeProcessorPluginManager $pluginManager,
    private readonly LoggerChannelInterface $logger,
    private readonly NodeMetadataResolver $metadataResolver,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function build(
    FlowDropWorkflowInterface $workflow,
    array $ports,
    string $direction,
    array &$visited = [],
  ): array {
    $workflowId = (string) ($workflow->id() ?? '(new)');

    // Recursion guard for workflow-as-port composition.
    if (isset($visited[$workflowId])) {
      $this->logger->warning('Workflow schema build cycle detected: @path', [
        '@path' => implode(' -> ', array_keys($visited)) . ' -> ' . $workflowId,
      ]);
      return ['type' => 'object', 'properties' => []];
    }
    $visited[$workflowId] = TRUE;

    $nodesById = $this->indexNodes($workflow->getNodes());
    $properties = [];
    $required = [];

    foreach ($ports as $entry) {
      $name = $entry['name'] ?? '';
      $nodeId = $entry['node_id'] ?? '';
      $portName = $entry['port'] ?? '';

      if ($name === '' || $nodeId === '' || $portName === '') {
        continue;
      }

      if (!isset($nodesById[$nodeId])) {
        $this->logger->warning(
          'Exposure entry dropped (node missing) on workflow @workflow_id: name=@name node=@node port=@port',
          [
            '@workflow_id' => $workflowId,
            '@name' => $name,
            '@node' => $nodeId,
            '@port' => $portName,
          ]
        );
        continue;
      }

      $portSchema = $this->resolvePortSchema($workflowId, $name, $nodesById[$nodeId], $portName, $direction);
      if ($portSchema === NULL) {
        continue;
      }

      // The lane is resolved HERE, from the plugin's own fragment, and stamped
      // onto the snapshot — because pickContractKeys() strips `x-data-type`
      // along with every other annotation, and because resolving it is a
      // vocabulary question (SCH-41) that only this side of the seam can
      // answer. A snapshot is a point-in-time contract, so pinning the lane
      // into it is the same promise the rest of the fragment already makes:
      // WorkflowInterfaceProjection then reads a stored answer rather than
      // re-deriving a live one that could drift from the version the caller
      // was published against.
      $fragment = $this->pickContractKeys($portSchema);
      /** @var array<string, mixed> $portSchema */
      $fragment['x-data-type'] = $this->metadataResolver->resolvePortLane($portSchema);
      $properties[$name] = $this->overlayAuthorMetadata($fragment, $entry, $direction);

      // OPEN-16: the author-declared `required` flag is entry-level (input
      // side only), not part of the port's own schema fragment, so it is
      // folded into the object schema's top-level `required` list rather
      // than pickContractKeys()'d off the fragment.
      if ($direction === 'input' && !empty($entry['required'])) {
        $required[] = $name;
      }
    }

    // Pop the workflow off the visited path so sibling branches can re-enter
    // it.
    unset($visited[$workflowId]);

    $schema = [
      'type' => 'object',
      'properties' => $properties,
    ];
    if ($required !== []) {
      $schema['required'] = $required;
    }

    return $schema;
  }

  /**
   * {@inheritdoc}
   */
  public function pickContractKeys(array $fragment): array {
    $filtered = [];
    foreach ($fragment as $key => $value) {
      if (!in_array($key, self::CONTRACT_KEYS, TRUE)) {
        continue;
      }

      if ($key === 'properties' && is_array($value)) {
        $nested = [];
        foreach ($value as $propName => $propFragment) {
          if (is_array($propFragment)) {
            $nested[$propName] = $this->pickContractKeys($propFragment);
          }
        }
        $filtered['properties'] = $nested;
        continue;
      }

      if ($key === 'items' && is_array($value)) {
        $filtered['items'] = $this->pickContractKeys($value);
        continue;
      }

      if ($key === 'default') {
        $sanitised = $this->sanitiseDefault($value);
        if (!$sanitised['ok']) {
          $this->logger->warning('Default value dropped from schema snapshot (unsupported shape).');
          continue;
        }
        $filtered['default'] = $sanitised['value'];
        continue;
      }

      $filtered[$key] = $value;
    }
    return $filtered;
  }

  /**
   * Overlays author-supplied metadata onto a stripped contract fragment.
   *
   * The workflow author owns the external contract, so their title /
   * description / examples take precedence over anything the internal source
   * plugin declares. pickContractKeys() has already stripped the plugin's own
   * annotations, so this overlay is the sole source of these keys in the
   * stored snapshot; ?annotated=1 later fills any the author left blank from
   * the plugin (WorkflowSchemaController::reattachAnnotations, fill-if-absent).
   *
   * Author metadata is authored on the input side only in this cut; output
   * exposure entries never carry it, so the overlay is a no-op for output.
   *
   * @param array<string, mixed> $fragment
   *   The stripped contract fragment for the port.
   * @param array{name?: string, node_id?: string, port?: string, title?: mixed, description?: mixed, examples?: mixed} $entry
   *   The exposure entry, possibly carrying author metadata.
   * @param string $direction
   *   Either "input" or "output".
   *
   * @return array<string, mixed>
   *   The fragment with author metadata overlaid where present.
   */
  private function overlayAuthorMetadata(array $fragment, array $entry, string $direction): array {
    if ($direction !== 'input') {
      return $fragment;
    }

    $title = $entry['title'] ?? NULL;
    if (is_string($title) && $title !== '') {
      $fragment['title'] = $title;
    }

    $description = $entry['description'] ?? NULL;
    if (is_string($description) && $description !== '') {
      $fragment['description'] = $description;
    }

    $examples = $entry['examples'] ?? NULL;
    if (is_array($examples) && $examples !== []) {
      $fragment['examples'] = array_values($examples);
    }

    return $fragment;
  }

  /**
   * Validates that a default value is JSON-serialisable.
   *
   * Accepts scalars or one-level arrays/objects of scalars. Returns a tagged
   * result so callers don't need a sentinel value.
   *
   * @param mixed $value
   *   The default value to sanitise.
   *
   * @return array{ok: bool, value: mixed}
   *   Tagged result; 'ok' is FALSE when the value was unacceptable.
   */
  private function sanitiseDefault(mixed $value): array {
    if ($value === NULL || is_scalar($value)) {
      return ['ok' => TRUE, 'value' => $value];
    }
    if (is_array($value)) {
      foreach ($value as $element) {
        if ($element !== NULL && !is_scalar($element)) {
          return ['ok' => FALSE, 'value' => NULL];
        }
      }
      return ['ok' => TRUE, 'value' => $value];
    }
    if (is_object($value)) {
      $vars = get_object_vars($value);
      // An empty object default is an empty collection and survives (MAN-7),
      // exactly as the array branch above keeps []. It is retained as [] and
      // not as a stdClass: the snapshot this feeds is stored on a config
      // entity and exported to YAML, which carries arrays and scalars only.
      // The cost is that an empty object and an empty array default publish
      // alike as []; distinguishing them on the wire would need a
      // representation convention the snapshot does not have today.
      foreach ($vars as $element) {
        if ($element !== NULL && !is_scalar($element)) {
          return ['ok' => FALSE, 'value' => NULL];
        }
      }
      return ['ok' => TRUE, 'value' => $vars];
    }
    return ['ok' => FALSE, 'value' => NULL];
  }

  /**
   * Indexes nodes by their identifier.
   *
   * @param array<int, array<string, mixed>> $nodes
   *   The nodes to index.
   *
   * @return array<string, array<string, mixed>>
   *   Nodes keyed by identifier.
   */
  private function indexNodes(array $nodes): array {
    $indexed = [];
    foreach ($nodes as $node) {
      $id = $node['id'] ?? NULL;
      if (is_string($id) && $id !== '') {
        $indexed[$id] = $node;
      }
    }
    return $indexed;
  }

  /**
   * Resolves a single port to its FlowDrop Schema fragment.
   *
   * @param string $workflowId
   *   The workflow ID (for log context).
   * @param string $exposureName
   *   The exposure entry's caller-visible name (for log context).
   * @param array<string, mixed> $node
   *   The node data.
   * @param string $portName
   *   The port name on the node.
   * @param string $direction
   *   Either "input" or "output".
   *
   * @return array<mixed>|null
   *   The port schema fragment (untyped, straight from the plugin schema, or
   *   the fragment a dynamic port definition stands for), or NULL when no
   *   schema is available.
   */
  private function resolvePortSchema(
    string $workflowId,
    string $exposureName,
    array $node,
    string $portName,
    string $direction,
  ): ?array {
    $nodeTypeId = NodeAnchor::read($node);
    $pluginId = (is_string($nodeTypeId) && $nodeTypeId !== ''
      ? $this->metadataResolver->resolveExecutorPlugin($nodeTypeId)
      : NULL) ?? '';
    if ($pluginId === '') {
      $this->logger->warning('Exposure entry @name on workflow @workflow_id: node has no executor_plugin', [
        '@name' => $exposureName,
        '@workflow_id' => $workflowId,
      ]);
      return NULL;
    }

    try {
      /** @var \Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface $plugin */
      $plugin = $this->pluginManager->createInstance($pluginId);
    }
    catch (PluginException $e) {
      $this->logger->warning(
        'Source plugin @plugin_id missing for exposure @name on workflow @workflow_id: @message',
        [
          '@plugin_id' => $pluginId,
          '@name' => $exposureName,
          '@workflow_id' => $workflowId,
          '@message' => $e->getMessage(),
        ]
      );
      return NULL;
    }

    if (!$plugin instanceof FlowDropNodeProcessorInterface) {
      return NULL;
    }

    $schema = $direction === 'input'
      ? $plugin->getParameterSchema()
      : $plugin->getOutputSchema();

    $properties = is_array($schema['properties'] ?? NULL) ? $schema['properties'] : [];
    $portFragment = $properties[$portName] ?? NULL;

    if (!is_array($portFragment)) {
      // A port the plugin does not declare may be one this instance defines
      // (DYN-6): it stands for its definition's fragment, but only on a node
      // type that opts in to dynamic ports for this side (DYN-7) — the same
      // gate the validator applies, so a snapshot never carries an entry the
      // save would have refused.
      $def = DynamicPorts::definition($node, $direction, $portName);
      if ($def !== NULL && is_string($nodeTypeId)) {
        $configSchema = $this->metadataResolver->buildForNodeTypeId($nodeTypeId)?->configSchema;
        if (is_array($configSchema) && DynamicPorts::optsIn($configSchema, $direction)) {
          return DynamicPorts::schemaFragment($def);
        }
      }
      $this->logger->warning(
        'Exposure entry @name dropped on workflow @workflow_id: port @port not declared by plugin @plugin_id',
        [
          '@name' => $exposureName,
          '@workflow_id' => $workflowId,
          '@port' => $portName,
          '@plugin_id' => $pluginId,
        ]
      );
      return NULL;
    }

    return $portFragment;
  }

}
