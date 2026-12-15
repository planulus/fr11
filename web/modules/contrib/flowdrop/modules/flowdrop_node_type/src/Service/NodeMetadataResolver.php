<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type\Service;

use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\DTO\NodeMetadata\NodeMetadata;
use Drupal\flowdrop\DTO\NodeMetadata\NodeMetadataBuilder;
use Drupal\flowdrop\DTO\NodeMetadata\NodePort;
use Drupal\flowdrop\Enum\PortDataType;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\BranchingNodeProcessorInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ConfigEditProviderInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\HasSideEffectsInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\NonExecutableNodeProcessorInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\StartNodeProcessorInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\TerminalNodeProcessorInterface;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop\Utility\NodeAnchor;
use Drupal\flowdrop\Utility\PortExposure;
use Drupal\flowdrop_node_type\ConfirmationSettings;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;

/**
 * Resolves the authoritative metadata for a node type from the live source.
 *
 * The node type entity + the node processor plugin's parameter schema are the
 * single source of truth for a node's ports, config schema, defaults, executor
 * plugin, and visual type. This service derives that metadata on demand so it
 * never has to be trusted from stored workflow JSON.
 *
 * Two consumers:
 * - The node catalog API (NodesController) builds the palette from it.
 * - The workflow read path enriches stored nodes with it, so the editor renders
 *   against current definitions and the persisted node can stay slim.
 *
 * @see docs/development/workflow-node-format.md
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 *   Not declared final only so it can be test-doubled by consumers.
 *
 * @phpstan-type SchemaTypeName 'string'|'number'|'integer'|'boolean'|'null'|'object'|'array'
 * A property-level `required: bool` is NOT the port's required-ness. The
 * port's comes from the enclosing schema's `required` LIST, per JSON Schema,
 * and that is what transformSchemaToPorts() reads. The boolean has two
 * consumers, and neither of them is the runtime's input gathering:
 * - {@see \Drupal\flowdrop_runtime\Service\Runtime\ToolParameterScope::normalizeForModel()}
 *   lifts it into the standard `required` array before a tool-exposed node's
 *   schema reaches a model, so writing it changes what an LLM is told is
 *   mandatory.
 * - the node-type form reads it as the Required checkbox's default for a
 *   parameter with no saved config value yet — a suggestion to the site
 *   builder, overridden by anything they save.
 * `required: FALSE` reached neither (`!empty()` cannot tell a FALSE from an
 * absent key) and has been removed from the declarations that carried it.
 *
 * @phpstan-type PropertySchema array{type?: SchemaTypeName|list<SchemaTypeName>, title?: string, description?: string, default?: mixed, required?: bool, format?: string, connectable?: bool, configurable?: bool, x-group?: string, x-config-order?: int, x-port-order?: int, x-data-type?: string, ...<string, mixed>}
 * @phpstan-type SchemaPropertyMap array<string, PropertySchema>
 * @phpstan-type PortSchema array{type: 'object', properties: SchemaPropertyMap, required: list<string>}
 */
class NodeMetadataResolver {

  /**
   * The served lane vocabulary, or NULL when built without the container.
   *
   * Declared as a plain property rather than promoted, and nullable on
   * purpose: the unit tests build this class with
   * `newInstanceWithoutConstructor()` to exercise the pure schema→port
   * mapping, and a promoted readonly property would be uninitialized there
   * rather than NULL. With no vocabulary the gate below falls back to the
   * SHIPPED enum, which is the pre-registry behaviour — narrower than the
   * truth, never wider, so a site lane is dropped rather than a wrong lane
   * invented. The kernel tests pin the real path.
   */
  protected ?PortConfigurationInterface $portConfiguration = NULL;

  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly LoggerChannelFactoryInterface $loggerFactory,
    protected readonly FlowDropNodeProcessorPluginManager $pluginManager,
    protected readonly UiSchemaGenerator $uiSchemaGenerator,
    ?PortConfigurationInterface $portConfiguration = NULL,
  ) {
    $this->portConfiguration = $portConfiguration;
  }

  /**
   * Enrich a list of stored workflow nodes with fresh metadata.
   *
   * For each node, re-injects the constant React Flow `type` and a freshly
   * derived `data.metadata` block from the current node type. The node's user
   * config (`data.config`), id, label, and position are left untouched. Nodes
   * whose type cannot be resolved are returned unchanged.
   *
   * @param array<int, array<string, mixed>> $nodes
   *   The stored workflow nodes.
   *
   * @return array<int, array<string, mixed>>
   *   The enriched nodes.
   */
  public function enrichNodes(array $nodes): array {
    foreach ($nodes as $index => $node) {
      if (is_array($node)) {
        $nodes[$index] = $this->enrichNode($node);
      }
    }
    return $nodes;
  }

  /**
   * Enrich the nodes of a raw workflow array with fresh metadata.
   *
   * Mirrors the shape handling of WorkflowDTO::fromArray(): the node list is
   * read from `data.nodes` when a `data` wrapper is present, otherwise from the
   * top-level `nodes`. Enriching the same slot the DTO reads keeps execution
   * driven by the live node type rather than the stored metadata cache.
   *
   * Idempotent: safe to call on already-enriched or still-fat workflow arrays.
   *
   * @param array<string, mixed> $workflowData
   *   The raw workflow array (full API response or direct data).
   *
   * @return array<string, mixed>
   *   The workflow array with its nodes enriched.
   */
  public function enrichWorkflow(array $workflowData): array {
    if (isset($workflowData['data']) && is_array($workflowData['data'])) {
      if (isset($workflowData['data']['nodes']) && is_array($workflowData['data']['nodes'])) {
        /** @var array<int, array<string, mixed>> $nodes */
        $nodes = $workflowData['data']['nodes'];
        $workflowData['data']['nodes'] = $this->enrichNodes($nodes);
      }
    }
    elseif (isset($workflowData['nodes']) && is_array($workflowData['nodes'])) {
      /** @var array<int, array<string, mixed>> $nodes */
      $nodes = $workflowData['nodes'];
      $workflowData['nodes'] = $this->enrichNodes($nodes);
    }
    return $workflowData;
  }

  /**
   * Enrich a single stored workflow node with fresh metadata.
   *
   * @param array<string, mixed> $node
   *   The stored node.
   *
   * @return array<string, mixed>
   *   The enriched node, or the original if the node type cannot be resolved.
   */
  public function enrichNode(array $node): array {
    // The node-type entity id is the one anchor that is always persisted.
    // NodeAnchor reads `node_type_id` exclusively and asserts loudly if it
    // meets an un-migrated legacy node (`metadata.id` without `node_type_id`).
    $typeId = NodeAnchor::read($node);
    if ($typeId === '') {
      return $node;
    }

    $metadata = $this->buildForNodeTypeId($typeId);
    if ($metadata === NULL) {
      return $node;
    }

    // Re-inject the constant React Flow component type and fresh metadata.
    // The editor reads ports/configSchema/type from this block.
    $node['type'] = 'universalNode';
    $node['data'] = is_array($node['data'] ?? NULL) ? $node['data'] : [];
    $metadataArray = $metadata->toArray();

    // A saved per-instance visual type outside the derived set (a retired
    // shape, or anything on a gateway) is ignored on read: the editor gives
    // config.nodeType priority over metadata.type, so it must not survive.
    $config = $node['data']['config'] ?? NULL;
    if (is_array($config) && array_key_exists(ReservedName::NODE_TYPE, $config)
      && !in_array($config[ReservedName::NODE_TYPE], $metadata->supportedTypes, TRUE)) {
      unset($config[ReservedName::NODE_TYPE]);
      $node['data']['config'] = $config;
    }

    // The uiSchema baseline ships every group collapsed. Now that this
    // instance's saved config is in scope, open any group whose fields the user
    // has set so a configured value is never hidden behind a collapsed group.
    // The uiSchema key is emitted by NodeMetadata::toArray() only when the
    // DTO carries one; it is a JSON-object shape, hence the string-keyed claim.
    /** @var array<string, mixed>|null $uiSchema */
    $uiSchema = $metadataArray['uiSchema'] ?? NULL;
    if (is_array($uiSchema)) {
      /** @var array<string, mixed> $config */
      $config = is_array($node['data']['config'] ?? NULL) ? $node['data']['config'] : [];
      $metadataArray['uiSchema'] = $this->uiSchemaGenerator->applyInstanceOpenState(
        $uiSchema,
        $config,
        is_array($metadataArray['configSchema'] ?? NULL) ? $metadataArray['configSchema'] : [],
      );
    }

    $node['data']['metadata'] = $metadataArray;

    return $node;
  }

  /**
   * Derive a node's visual types from what it is.
   *
   * Executable nodes use one of three visual types, chosen deterministically:
   * 1. A branching processor renders as "gateway" (its only shape).
   * 2. A node with a tool output port starts as "default" and may be toggled
   *    to "tool" per instance.
   * 3. Everything else renders as "default".
   *
   * Non-executable canvas annotations (Note, Caption) are the exception: they
   * keep their node type's single stored shape, which the editor relies on
   * (e.g. it finds the caption node type by its "caption" type). Otherwise
   * the node type's configured visual_type and supported_visual_types are
   * deprecated and deliberately not consulted.
   *
   * @param object|null $nodeProcessor
   *   The node processor instance, or NULL when the plugin is missing.
   * @param array<int, \Drupal\flowdrop\DTO\NodeMetadata\NodePort> $outputs
   *   The node's resolved output ports.
   * @param string $storedVisualType
   *   The node type's stored visual type, used for annotations only.
   *
   * @return array{0: string, 1: list<string>}
   *   The default visual type and the supported visual types.
   */
  public static function deriveVisualTypes(?object $nodeProcessor, array $outputs, string $storedVisualType): array {
    if ($nodeProcessor instanceof NonExecutableNodeProcessorInterface) {
      return [$storedVisualType, [$storedVisualType]];
    }
    if ($nodeProcessor instanceof BranchingNodeProcessorInterface) {
      return ['gateway', ['gateway']];
    }
    foreach ($outputs as $port) {
      if ($port->id === ReservedName::PORT_TOOL) {
        return ['default', ['default', 'tool']];
      }
    }
    return ['default', ['default']];
  }

  /**
   * Build node metadata for a node type id.
   *
   * Convenience wrapper that loads the node type entity from its id (the anchor
   * persisted on a stored node) and builds its metadata.
   *
   * @param string $nodeTypeId
   *   The node type entity id.
   *
   * @return \Drupal\flowdrop\DTO\NodeMetadata\NodeMetadata|null
   *   The metadata, or NULL if the node type does not exist or has no plugin.
   */
  public function buildForNodeTypeId(string $nodeTypeId): ?NodeMetadata {
    if ($nodeTypeId === '') {
      return NULL;
    }
    $entity = $this->entityTypeManager
      ->getStorage('flowdrop_node_type')
      ->load($nodeTypeId);
    if (!$entity instanceof FlowDropNodeTypeInterface) {
      return NULL;
    }
    return $this->buildForNodeType($entity);
  }

  /**
   * Resolve the executor plugin id for a node type id.
   *
   * The authoritative executor plugin lives on the node type entity, not in the
   * stored node metadata cache. This is the light lookup for callers that only
   * need the plugin id (module-dependency calculation, export `requires`,
   * schema building) without building the full metadata DTO.
   *
   * @param string $nodeTypeId
   *   The node type entity id (the persisted node_type_id anchor).
   *
   * @return string|null
   *   The namespaced executor plugin id, or NULL if the node type does not
   *   exist or declares no executor plugin.
   */
  public function resolveExecutorPlugin(string $nodeTypeId): ?string {
    if ($nodeTypeId === '') {
      return NULL;
    }
    $entity = $this->entityTypeManager
      ->getStorage('flowdrop_node_type')
      ->load($nodeTypeId);
    if (!$entity instanceof FlowDropNodeTypeInterface) {
      return NULL;
    }
    $pluginId = $entity->getExecutorPlugin();
    return $pluginId === '' ? NULL : $pluginId;
  }

  /**
   * Whether a node type entity exists for the given id.
   *
   * Pure existence, deliberately distinct from resolveExecutorPlugin(): that
   * returns NULL both when the entity is missing and when it declares no
   * plugin, so callers that must tell "unknown node type" (R9) apart from
   * "type exists but resolves no plugin" (R1's territory) need this check.
   *
   * @param string $nodeTypeId
   *   The node type entity id (the persisted node_type_id anchor).
   *
   * @return bool
   *   TRUE when a node type entity with this id exists.
   */
  public function nodeTypeExists(string $nodeTypeId): bool {
    if ($nodeTypeId === '') {
      return FALSE;
    }
    return $this->entityTypeManager
      ->getStorage('flowdrop_node_type')
      ->load($nodeTypeId) instanceof FlowDropNodeTypeInterface;
  }

  /**
   * Build complete node metadata by merging entity and plugin data.
   *
   * Uses the Unified Parameter System to derive inputSchema and configSchema
   * from the plugin's parameterSchema combined with entity configuration.
   *
   * Note: The visual type is controlled by the config entity, not the plugin.
   * When multiple supported types are configured, a "type" parameter is added
   * to the configSchema to allow per-instance type selection.
   *
   * @param \Drupal\flowdrop_node_type\FlowDropNodeTypeInterface $flowdropNodeType
   *   The node type entity.
   * @param \Drupal\Core\Cache\CacheableMetadata|null $cacheMetadata
   *   Optional cache metadata to add dependencies to.
   *
   * @return \Drupal\flowdrop\DTO\NodeMetadata\NodeMetadata|null
   *   The complete node metadata DTO or NULL if the plugin is not found.
   */
  public function buildForNodeType(FlowDropNodeTypeInterface $flowdropNodeType, ?CacheableMetadata $cacheMetadata = NULL): ?NodeMetadata {
    // A port's lane can now come from a declared shape, so metadata built here
    // is invalidated by a shape being added, edited or deleted — not only by
    // the node type changing.
    if ($cacheMetadata !== NULL && $this->portConfiguration !== NULL) {
      $cacheMetadata->addCacheTags($this->portConfiguration->cacheTags());
    }

    try {
      $executorPlugin = $flowdropNodeType->getExecutorPlugin();

      $inputs = [];
      $outputs = [];
      $configSchema = [];
      $configDefaults = [];
      $confirmation = NULL;

      if ($executorPlugin && $this->pluginManager->hasDefinition($executorPlugin)) {
        $nodeProcessor = $this->pluginManager->createInstance($executorPlugin);

        // A processor whose schema or config edit reads other data (a
        // sub-workflow node reads its target workflow) says so as a cache
        // dependency, so a cached response is rebuilt when that data changes.
        if ($cacheMetadata !== NULL && $nodeProcessor instanceof CacheableDependencyInterface) {
          $cacheMetadata->addCacheableDependency($nodeProcessor);
        }

        // Confirmation policy summary for this node type. Mirrors
        // NodeRuntimeService::requiresConfirmation() minus the per-instance
        // author choice and dynamic escalation, which are instance-level and
        // not the type's business to report here.
        if ($nodeProcessor instanceof NonExecutableNodeProcessorInterface) {
          $confirmation = [
            'policy' => ConfirmationSettings::POLICY_SKIP,
            'source' => 'plugin',
            'authorControls' => [],
            'dynamicControls' => [],
          ];
        }
        else {
          $settings = $flowdropNodeType->getConfirmation();
          $policyBool = $settings->policyAsBool();
          $ask = $policyBool ?? ($nodeProcessor instanceof HasSideEffectsInterface);
          $confirmation = [
            'policy' => $ask ? ConfirmationSettings::POLICY_ASK : ConfirmationSettings::POLICY_SKIP,
            'source' => $policyBool === NULL ? 'plugin' : 'policy',
            'authorControls' => $settings->authorControls,
            'dynamicControls' => $settings->dynamicControls,
          ];
        }

        // Get unified parameter schema from plugin.
        $parameterSchema = $nodeProcessor->getParameterSchema();
        $outputSchema = $nodeProcessor->getOutputSchema();

        // Get entity configuration.
        $entityParameters = $flowdropNodeType->getParameters();
        $entityOutputs = $flowdropNodeType->getOutputs();

        // Derive inputSchema and configSchema
        // from parameterSchema + entity config.
        $derivedSchemas = $this->deriveSchemas($parameterSchema, $entityParameters);
        $inputSchema = $derivedSchemas["inputSchema"];
        $configSchema = $derivedSchemas["configSchema"];
        $configDefaults = $derivedSchemas["configDefaults"];

        // Add the reserved trigger input to every node, except start nodes.
        // A start node is a workflow entry point — nothing upstream fires it,
        // so an incoming trigger port is meaningless there. Triggers are one
        // kind of start node (Trigger ⊂ Start via the interface hierarchy);
        // gating on the general marker keeps the check about the capability,
        // not the Trigger subtype.
        if (!($nodeProcessor instanceof StartNodeProcessorInterface)
          && empty($inputSchema["properties"][ReservedName::PORT_TRIGGER])) {
          $inputSchema["properties"][ReservedName::PORT_TRIGGER] = [
            "x-data-type" => "trigger",
            "title" => "Trigger",
            "x-port-order" => 100,
          ];
          // Always exposed (PortExposure::isLocked()): the node type's
          // trigger_input setting is not read.
        }

        // The reserved loopback input, on every node that can be re-entered.
        // The loop machinery never asked what kind of node it targets — the
        // classifier matches the handle suffix, the compiler and job generator
        // bucket the edge out of dependency and cycle checks, and the
        // orchestrator's branch-driven arm caps re-entry on the per-node
        // iteration count alone. Only the port DECLARATION was per-node-type,
        // which is what confined loops to the three types that hand-declared
        // it. Suppressed on start nodes (nothing upstream can re-enter an entry
        // point — the same argument as the trigger input above), on terminal
        // nodes (reaching one ends the run, so re-entry is meaningless) and on
        // non-executable nodes (nothing to re-run).
        //
        // Ships hidden: it exists on every node but is meaningful on few, so
        // exposing it by default would put a re-entry handle on every node on
        // every canvas. A processor that declares its own `loop_back` keeps it
        // — ForEach's declaration carries live semantics (the value doubles as
        // `item_result`), which the guard below preserves.
        if (!($nodeProcessor instanceof StartNodeProcessorInterface)
          && !($nodeProcessor instanceof TerminalNodeProcessorInterface)
          && !($nodeProcessor instanceof NonExecutableNodeProcessorInterface)
          && empty($inputSchema["properties"][ReservedName::PORT_LOOPBACK])) {
          $inputSchema["properties"][ReservedName::PORT_LOOPBACK] = [
            // The trigger lane: a loopback input and a trigger input are the
            // same thing, a control sink with no shape whose value the
            // runtime discards. It used to say `any`, which differed from
            // `trigger` only in that the served payload built a rule into it
            // from every other lane — a property of being the sink, not of
            // being `any`. The payload now builds those rules into `trigger`.
            //
            // The loop guardrails are unaffected because none of them was
            // ever the type: the port ships hidden, and the cycle exemption
            // AND the dotted styling both key off the handle NAME in the
            // editor (`isLoopbackEdge()` matches `-input-loop_back`). The
            // `is_loopback` and `loopback_metadata` keys this port used to
            // carry were read by nothing in either repo and are gone; the
            // identically-named EDGE key in
            // {@see \Drupal\flowdrop\Constants\EdgeKeys} is a different thing
            // and is very much alive.
            "x-data-type" => "trigger",
            "title" => "Loop Back",
            "description" => "Re-entry signal. Wire a downstream output here to run this node again. The value is not delivered as data — only iterator nodes consume it.",
            "x-port-order" => 95,
          ];
          // Carry the node type's default exposure for the loopback input.
          // Only emit the flag when hidden (the exposed default omits it).
          if (!$flowdropNodeType->isReservedPortExposedByDefault('loop_back_input')) {
            $inputSchema["properties"][ReservedName::PORT_LOOPBACK]["x-exposed-by-default"] = FALSE;
          }
        }

        // The reserved dynamic confirmation input, only where governance
        // grants it: a wireable escalation port so upstream data can require
        // an operator approval for this execution (a truthy value asks; it
        // can never waive). Declaring the port here is what makes it visible
        // and wireable in the editor — the gate itself enforces the grant, so
        // an undeclared-but-wired value on an ungranted type stays inert.
        // Ships hidden like the other plumbing ports; an author exposes it
        // per instance. Meaningless on start nodes (nothing upstream) and on
        // non-executable nodes (nothing to gate).
        if (!($nodeProcessor instanceof StartNodeProcessorInterface)
          && !($nodeProcessor instanceof NonExecutableNodeProcessorInterface)
          && $flowdropNodeType->getConfirmation()->dynamicMay(ConfirmationSettings::CONTROL_REQUIRE)
          && empty($inputSchema["properties"][ReservedName::REQUIRES_CONFIRMATION])) {
          $inputSchema["properties"][ReservedName::REQUIRES_CONFIRMATION] = [
            "type" => "boolean",
            "title" => "Require confirmation",
            "description" => "When truthy, this execution pauses for operator approval before the node runs. A dynamic value can add an approval, never remove one.",
            "x-port-order" => 90,
            "x-exposed-by-default" => FALSE,
          ];
        }

        // Transform schemas to port arrays.
        if (!empty($inputSchema["properties"])) {
          $inputs = $this->transformSchemaToPorts($inputSchema, "input");
        }

        // Filter outputs based on entity configuration.
        $filteredOutputSchema = $this->filterOutputSchema($outputSchema, $entityOutputs);

        // Add the reserved trigger output to every node, except terminal nodes.
        // This lets a node emit a trigger signal for flow control. A terminal
        // node ends the run when reached (it throws WorkflowStopException and
        // abandons everything downstream), so an outgoing trigger port is
        // meaningless there — the outbound dual of suppressing the trigger
        // input on start nodes above.
        if (!($nodeProcessor instanceof TerminalNodeProcessorInterface)
          && empty($filteredOutputSchema["properties"][ReservedName::PORT_TRIGGER])) {
          $filteredOutputSchema["properties"][ReservedName::PORT_TRIGGER] = [
            "x-data-type" => "trigger",
            "title" => "Trigger",
            "description" => "Emitted when this node completes execution",
            "x-port-order" => 100,
          ];
          // Always exposed (PortExposure::isLocked()): the node type's
          // trigger_output setting is not read.
        }

        // Add tool output if the node type is exposed as a tool and the
        // processor doesn't declare one. Lets any node be wired as a tool
        // for tool-aware consumers, directly or through a ToolBox.
        if ($flowdropNodeType->isToolExposed()
          && empty($filteredOutputSchema["properties"][ReservedName::PORT_TOOL])) {
          $filteredOutputSchema["properties"][ReservedName::PORT_TOOL] = [
            "x-data-type" => "tool",
            "title" => "Tool",
            "description" => "Expose this node as a callable tool",
            "x-port-order" => 110,
          ];
          // Carry the node type's default exposure for the tool output.
          // Only emit the flag when hidden (the exposed default omits it).
          if (!$flowdropNodeType->isReservedPortExposedByDefault('tool')) {
            $filteredOutputSchema["properties"][ReservedName::PORT_TOOL]["x-exposed-by-default"] = FALSE;
          }
        }

        // Add the reserved error output port to every executable node (Note and
        // other non-executable nodes never fail, so they get no error path).
        // It ships NOT exposed by default (hidden on the canvas until the
        // author reveals it, at which point wiring an edge from it enables
        // error routing for the node); a node type can override that default.
        // Skip if the processor already declares its own error port.
        if (!($nodeProcessor instanceof NonExecutableNodeProcessorInterface)
          && empty($filteredOutputSchema["properties"][ReservedName::PORT_ERROR])) {
          $filteredOutputSchema["properties"][ReservedName::PORT_ERROR] = [
            // The JSON Schema type stays `object` — that is what the value IS,
            // and the launch boundary reads this key, not the lane. The LANE is
            // the `error` shape, which is where the payload's four fields are
            // declared instead of being spelled out in the sentence below. The
            // shape is a plugin, so it ships with this injection rather than
            // needing config installed: the lane cannot be unserved on a site
            // that has the class.
            "type" => "object",
            "x-data-type" => "error",
            "title" => "Error",
            "description" => "Emitted when this node fails. Wire it to route failures instead of failing the run.",
            "x-port-order" => 120,
          ];
          // Defaults to hidden (RESERVED_PORT_EXPOSURE_DEFAULTS['error'] is
          // FALSE); only emit the flag when the resolved default is hidden.
          if (!$flowdropNodeType->isReservedPortExposedByDefault('error')) {
            $filteredOutputSchema["properties"][ReservedName::PORT_ERROR]["x-exposed-by-default"] = FALSE;
          }
        }

        if (!empty($filteredOutputSchema["properties"])) {
          $outputs = $this->transformSchemaToPorts($filteredOutputSchema, "output");
        }

        // Add unified "input" port if configured (reserved name).
        // Only includes keys that are connectable (respects site admin config).
        if ($flowdropNodeType->isUnifiedInputExposed()) {
          $connectableKeys = $this->getConnectableKeys($parameterSchema, $entityParameters);
          $keysDescription = !empty($connectableKeys)
            ? "Available keys: " . implode(", ", $connectableKeys)
            : "No connectable parameters available";

          array_unshift($inputs, new NodePort(
            id: ReservedName::PORT_INPUT,
            name: "Input",
            type: "input",
            dataType: "json",
            required: FALSE,
            description: "All inputs as JSON object. {$keysDescription}",
            exposedByDefault: $flowdropNodeType->isReservedPortExposedByDefault('input'),
          ));
        }

        // Add unified "output" port if configured (reserved name).
        // Only includes keys that are exposed (respects site admin config).
        if ($flowdropNodeType->isUnifiedOutputExposed()) {
          $exposedKeys = $this->getExposedOutputKeys($outputSchema, $entityOutputs);
          $keysDescription = !empty($exposedKeys)
            ? "Available keys: " . implode(", ", $exposedKeys)
            : "No exposed outputs available";

          array_unshift($outputs, new NodePort(
            id: ReservedName::PORT_OUTPUT,
            name: "Output",
            type: "output",
            dataType: "json",
            required: FALSE,
            description: "All outputs as JSON object. {$keysDescription}",
            exposedByDefault: $flowdropNodeType->isReservedPortExposedByDefault('output'),
          ));
        }
      }

      // The visual type is derived from what the node is, never from the
      // node type's stored visual_type / supported_visual_types (deprecated,
      // kept untouched in config but ignored). See deriveVisualTypes().
      [$visualType, $supportedTypes] = self::deriveVisualTypes($nodeProcessor ?? NULL, $outputs, $flowdropNodeType->getVisualType());

      // If multiple types are supported, add a reserved "nodeType" parameter
      // to configSchema so users can change the visual type per node instance.
      if (count($supportedTypes) > 1) {
        $configSchema["properties"][ReservedName::NODE_TYPE] = [
          "type" => "string",
          "title" => "Visual Type",
          "description" => "Select the visual appearance for this node instance.",
          "enum" => $supportedTypes,
          "default" => $visualType,
          "x-group" => UiSchemaGenerator::GROUP_GENERAL,
        ];
        $configDefaults[ReservedName::NODE_TYPE] = $visualType;
      }

      // Inject the reserved config properties every node carries: instance
      // title/description (General group) for all nodes, plus — for executable
      // nodes — the retry budget (Execution) and the port order/exposure widget
      // (Ports). Factored into injectReservedConfigProperties() so dynamic
      // schema endpoints that serve only their own domain fields can present an
      // identical grouped form without re-implementing this machinery.
      $executable = isset($nodeProcessor)
        && !($nodeProcessor instanceof NonExecutableNodeProcessorInterface);
      $configSchema = $this->injectReservedConfigProperties($configSchema, $executable, $flowdropNodeType->getConfirmation());

      // Check if the plugin provides configEdit metadata for dynamic
      // configuration. This allows plugins to specify how their configuration
      // UI should be loaded (dynamic schema from API, external edit links,
      // or both). Uses ConfigEditProviderInterface for type-safe interface
      // checking.
      $configEdit = NULL;
      if (isset($nodeProcessor) && $nodeProcessor instanceof ConfigEditProviderInterface) {
        $configEdit = $nodeProcessor->getConfigEdit();
      }

      // Derive the config form layout (groups injected reserved props into
      // collapsible fieldsets). NULL when nothing is grouped, keeping the form
      // on its flat rendering path. The baseline ships every group collapsed;
      // enrichNode() opens a group per-instance when its fields are set.
      $uiSchema = $this->uiSchemaGenerator->generate($configSchema);

      // Build NodeMetadata using the fluent builder.
      return NodeMetadataBuilder::create()
        ->setId((string) $flowdropNodeType->id())
        ->setName((string) $flowdropNodeType->label())
        ->setType($visualType)
        ->setSupportedTypes($supportedTypes)
        ->setDescription($flowdropNodeType->getDescription())
        ->setCategory($flowdropNodeType->getCategory())
        ->setIcon($flowdropNodeType->getIcon())
        ->setPluginVersion($flowdropNodeType->getPluginVersion())
        ->setEnabled($flowdropNodeType->isEnabled())
        ->setTags($flowdropNodeType->getTags())
        ->setExecutorPlugin($executorPlugin)
        ->setInputs($inputs)
        ->setOutputs($outputs)
        ->setConfig($configDefaults)
        ->setConfigSchema($configSchema)
        ->setConfigEdit($configEdit)
        ->setUiSchema($uiSchema)
        ->setConfirmation($confirmation)
        ->setCan(['add' => TRUE])
        ->build();
    }
    catch (\Exception $e) {
      $this->loggerFactory->get("flowdrop")->error("Failed to build node data for @id: @error", [
        "@id" => $flowdropNodeType->id(),
        "@error" => $e->getMessage(),
      ]);
      return NULL;
    }
  }

  /**
   * Inject the reserved config properties every node carries into a schema.
   *
   * The single home for the reserved-name config props the config form groups
   * into fieldsets:
   * - instance title + description (General) — added to every node; the title
   *   and description double as the tool name/description a tool-exposed node
   *   presents to a model at runtime.
   * - max retries (Execution) — executable nodes only; read at job generation
   *   into the job's max_retries and consumed when the processor throws a
   *   RetryableExceptionInterface. Meaningless for non-executable nodes.
   * - ports (Ports) — executable nodes only; the `ports` format signals the
   *   editor to render the unified port order/exposure widget (the widget reads
   *   the node's ports + defaults from metadata, so no port list is embedded).
   *
   * Each is skipped when the schema already declares that property, so a plugin
   * can define its own. Called by buildForNodeType() for the static node-type
   * schema, and by dynamic-schema endpoints (e.g. the trigger config editor)
   * that serve a narrow domain schema but want the identical grouped form.
   *
   * @param array<string, mixed> $configSchema
   *   The config schema to hydrate (a JSON Schema object).
   * @param bool $executable
   *   Whether the node executes at runtime. Non-executable nodes get only the
   *   General props; the Execution and Ports props are skipped for them.
   * @param \Drupal\flowdrop_node_type\ConfirmationSettings|null $confirmation
   *   The node type's confirmation governance, to offer the instance-level
   *   choice (Execution group) limited to the granted author controls. NULL
   *   (the dynamic-schema endpoints) injects no confirmation select.
   *
   * @return array<string, mixed>
   *   The config schema with the reserved properties injected.
   */
  public function injectReservedConfigProperties(array $configSchema, bool $executable, ?ConfirmationSettings $confirmation = NULL): array {
    if (!isset($configSchema["properties"]) || !is_array($configSchema["properties"])) {
      $configSchema["properties"] = [];
    }

    // Instance display overrides (General) — position at the top of the form
    // via x-config-order. Added to every node.
    if (!isset($configSchema["properties"][ReservedName::INSTANCE_TITLE])) {
      $configSchema["properties"][ReservedName::INSTANCE_TITLE] = [
        "type" => "string",
        "title" => "Title",
        "description" => "Override the default node title for this instance.",
        "x-config-order" => -2,
        "x-group" => UiSchemaGenerator::GROUP_GENERAL,
      ];
    }
    if (!isset($configSchema["properties"][ReservedName::INSTANCE_DESCRIPTION])) {
      $configSchema["properties"][ReservedName::INSTANCE_DESCRIPTION] = [
        "type" => "string",
        "title" => "Description",
        "description" => "Override the default description for this instance.",
        "format" => "multiline",
        "x-config-order" => -1,
        "x-group" => UiSchemaGenerator::GROUP_GENERAL,
      ];
    }

    if (!$executable) {
      return $configSchema;
    }

    // Per-node retry budget (Execution) — executable nodes only.
    if (!isset($configSchema["properties"][ReservedName::MAX_RETRIES])) {
      $configSchema["properties"][ReservedName::MAX_RETRIES] = [
        "type" => "integer",
        "title" => "Max retries",
        "description" => "How many times to retry this node on a transient, retryable failure (0 = no retry). Retries are immediate, with no delay, and only apply to failures the node marks retryable.",
        "minimum" => 0,
        "default" => 0,
        "x-config-order" => 50,
        "x-group" => UiSchemaGenerator::GROUP_EXECUTION,
      ];
    }

    // Per-instance port order + exposure (Ports) — executable nodes only.
    // Order is cosmetic; exposure is semantic in v2, so the engine reads
    // exposure from `data.config`.
    if (!isset($configSchema["properties"][ReservedName::PORTS])) {
      $configSchema["properties"][ReservedName::PORTS] = [
        "type" => "object",
        "title" => "Ports",
        "description" => "Order and exposure of this node's ports. A not-exposed port is hidden on the canvas, cannot be wired, and is not runtime-overridable.",
        "format" => "ports",
        "x-config-order" => 60,
        "x-group" => UiSchemaGenerator::GROUP_PORTS,
      ];
    }

    // Instance-level confirmation choice (Execution) — only the controls the
    // node type's governance grants are offered, so the select IS the policy:
    // a value that is not allowed has no option to arrive through, and when
    // nothing is granted no field exists at all. Untouched selects serialize
    // nothing, which is the "Default" tri-state's unset arm.
    if ($confirmation !== NULL
      && $confirmation->authorControls !== []
      && !isset($configSchema["properties"][ReservedName::REQUIRES_CONFIRMATION])) {
      $options = [
        ["const" => "", "title" => "Default (node type policy)"],
      ];
      if ($confirmation->authorMay(ConfirmationSettings::CONTROL_REQUIRE)) {
        $options[] = [
          "const" => ConfirmationSettings::CONTROL_REQUIRE,
          "title" => "Require confirmation — pause this instance for operator approval",
        ];
      }
      if ($confirmation->authorMay(ConfirmationSettings::CONTROL_WAIVE)) {
        $options[] = [
          "const" => ConfirmationSettings::CONTROL_WAIVE,
          "title" => "Waive confirmation — run this trusted instance unattended",
        ];
      }
      // The type union keeps 2.1.x workflows valid: instance values were
      // stored as booleans then, and the launch validator (R6) type-checks
      // config against this served schema. The editor still renders the
      // labeled select — oneOf wins over type in its field inference.
      $configSchema["properties"][ReservedName::REQUIRES_CONFIRMATION] = [
        "type" => ["string", "boolean"],
        "title" => "Operator confirmation",
        "description" => "Whether this instance pauses for operator approval before executing. Default follows the node type's policy (side-effecting nodes ask unless configured otherwise).",
        "oneOf" => $options,
        "default" => "",
        "x-config-order" => 55,
        "x-group" => UiSchemaGenerator::GROUP_EXECUTION,
      ];
    }

    return $configSchema;
  }

  /**
   * Get the parameter schema from a plugin.
   *
   * @param string $pluginId
   *   The plugin ID.
   *
   * @return array<string, mixed>
   *   The plugin's parameter schema.
   */
  public function getPluginParameterSchema(string $pluginId): array {
    try {
      if ($this->pluginManager->hasDefinition($pluginId)) {
        $plugin = $this->pluginManager->createInstance($pluginId);
        return $plugin->getParameterSchema();
      }
    }
    catch (\Exception $e) {
      $this->loggerFactory->get("flowdrop")->error("Failed to get parameter schema for @id: @error", [
        "@id" => $pluginId,
        "@error" => $e->getMessage(),
      ]);
    }

    return [];
  }

  /**
   * Derive inputSchema and configSchema from unified parameterSchema.
   *
   * - Parameters with connectable=TRUE go into inputSchema (input ports)
   * - Parameters with configurable=TRUE go into configSchema (config form)
   * - Default values are extracted for the config object.
   *
   * @param array<string, mixed> $parameterSchema
   *   The plugin's parameter schema from getParameterSchema().
   * @param array<string, array<string, mixed>> $entityParameters
   *   The entity's parameter configuration (controls port/form behavior).
   *
   * @return array<string, mixed>
   *   Array with 'inputSchema', 'configSchema', and 'configDefaults'.
   *
   * @phpstan-return array{inputSchema: PortSchema, configSchema: PortSchema, configDefaults: array<string, mixed>}
   */
  protected function deriveSchemas(array $parameterSchema, array $entityParameters): array {
    $inputProperties = [];
    $configProperties = [];
    $configDefaults = [];
    $inputRequired = [];
    $configRequired = [];

    /** @var SchemaPropertyMap $properties */
    $properties = $parameterSchema["properties"] ?? [];

    foreach ($properties as $paramName => $paramSchema) {
      // Reserved config-schema-only params (dynamicInputs, dynamicOutputs,
      // branches) are, when surfaced:
      // 1. Routed to configSchema (never connectable as input ports)
      // 2. Rendered by the UI's dynamic-port / branch manager.
      // Individual port VALUES are resolved separately by ParameterResolver.
      //
      // But they are surfaced ONLY when the node type entity opts in by
      // declaring the parameter as configurable. This keeps the editor in step
      // with ParameterResolver, which resolves these definitions from stored
      // values only when the entity marks the param configurable. A node type
      // that does not declare the param shows no manager and gets no runtime
      // resolution — a plugin's getParameterSchema() offering the capability is
      // not enough; the sitebuilder opts in per node type.
      if (in_array($paramName, ReservedName::configSchemaOnlyParams(), TRUE)) {
        $entityConfig = $entityParameters[$paramName] ?? [];
        if (($entityConfig["configurable"] ?? FALSE) !== TRUE) {
          continue;
        }
        $cleanSchema = $this->cleanPropertySchema($paramSchema);
        $configProperties[$paramName] = $cleanSchema;
        $entityDefault = $entityConfig["default"] ?? NULL;
        $configDefaults[$paramName] = $entityDefault ?? $paramSchema["default"] ?? [];
        continue;
      }

      // Skip hidden parameters.
      // These are automatically injected by the runtime and should not
      // appear as inputs or config options in the UI.
      if (PortExposure::isHiddenParameter($paramSchema)) {
        continue;
      }

      // Get entity-level configuration for this parameter.
      $entityConfig = $entityParameters[$paramName] ?? [];

      // Determine flags from entity config with system defaults.
      // Plugins no longer declare these - entity has full control.
      $configurable = $entityConfig["configurable"] ?? FALSE;
      $connectable = $entityConfig["connectable"] ?? FALSE;
      $required = $entityConfig["required"] ?? FALSE;

      // Get default value (entity overrides schema default).
      $defaultValue = $entityConfig["default"] ?? $paramSchema["default"] ?? NULL;

      // Build clean property schema (without flowdrop metadata).
      $cleanSchema = $this->cleanPropertySchema($paramSchema);

      // Add to inputSchema if connectable (shows as input port).
      if ($connectable) {
        $inputSchema = $cleanSchema;
        // Carry the node type's default port exposure onto the port schema so
        // transformSchemaToPorts()/PortExposure resolves it. Exposure is
        // config-only: the entity's `exposed_by_default`, else exposed. The
        // plugin schema's `x-exposed-by-default` is a form-time suggestion and
        // is not read here (the node type form seeds itself from it). Only emit
        // the flag when it diverges from the exposed default, keeping the port
        // schema lean and matching NodePort::toArray()'s convention.
        $exposedByDefault = $entityConfig["exposed_by_default"] ?? TRUE;
        if ($exposedByDefault === FALSE) {
          $inputSchema["x-exposed-by-default"] = FALSE;
        }
        else {
          unset($inputSchema["x-exposed-by-default"]);
        }
        $inputProperties[$paramName] = $inputSchema;
        if ($required && !$configurable) {
          // Only required via input if no config fallback exists.
          $inputRequired[] = $paramName;
        }
      }

      // Add to configSchema if configurable (shows in config form).
      if ($configurable) {
        $configProperties[$paramName] = $cleanSchema;
        if ($required && !$connectable) {
          // Only required via config if no input fallback exists.
          $configRequired[] = $paramName;
        }

        // Add default value to config object.
        if ($defaultValue !== NULL) {
          $configDefaults[$paramName] = $defaultValue;
        }
      }
    }

    return [
      "inputSchema" => [
        "type" => "object",
        "properties" => $inputProperties,
        "required" => $inputRequired,
      ],
      "configSchema" => [
        "type" => "object",
        "properties" => $configProperties,
        "required" => $configRequired,
      ],
      "configDefaults" => $configDefaults,
    ];
  }

  /**
   * Clean property schema for API response.
   *
   * @param array<string, mixed> $schema
   *   The property schema.
   *
   * @return array<string, mixed>
   *   Clean schema suitable for API response.
   *
   * @phpstan-param PropertySchema $schema
   * @phpstan-return PropertySchema
   */
  protected function cleanPropertySchema(array $schema): array {
    return $schema;
  }

  /**
   * Filter output schema based on entity configuration.
   *
   * @param array<string, mixed> $outputSchema
   *   The plugin's output schema.
   * @param array<string, array<string, mixed>> $entityOutputs
   *   The entity's output configuration.
   *
   * @return array<string, mixed>
   *   Filtered output schema.
   *
   * @phpstan-return array{type: 'object', properties: SchemaPropertyMap}
   */
  protected function filterOutputSchema(array $outputSchema, array $entityOutputs): array {
    $filteredProperties = [];
    /** @var SchemaPropertyMap $properties */
    $properties = $outputSchema["properties"] ?? [];

    foreach ($properties as $outputName => $outputDef) {
      $entityConfig = $entityOutputs[$outputName] ?? [];

      // Default to exposed=true if not configured.
      $exposed = $entityConfig["exposed"] ?? TRUE;

      if ($exposed) {
        // Carry the node type's default port exposure onto the port schema so
        // transformSchemaToPorts()/PortExposure resolves it. Exposure is
        // config-only: the entity's `exposed_by_default`, else exposed. The
        // plugin schema's `x-exposed-by-default` is a form-time suggestion and
        // is not read here (the node type form seeds itself from it). Only emit
        // the flag when it diverges from the exposed default, keeping the port
        // schema lean and matching NodePort::toArray()'s convention.
        $exposedByDefault = $entityConfig["exposed_by_default"] ?? TRUE;
        if ($exposedByDefault === FALSE) {
          $outputDef["x-exposed-by-default"] = FALSE;
        }
        else {
          unset($outputDef["x-exposed-by-default"]);
        }
        $filteredProperties[$outputName] = $outputDef;
      }
    }

    return [
      "type" => "object",
      "properties" => $filteredProperties,
    ];
  }

  /**
   * Transform schema to NodePort array format.
   *
   * @param array<string, mixed> $schema
   *   The schema array.
   * @param string $portType
   *   The port type ('input' or 'output').
   *
   * @return array<\Drupal\flowdrop\DTO\NodeMetadata\NodePort>
   *   Array of NodePort objects.
   *
   * @phpstan-param array{properties?: SchemaPropertyMap, required?: list<string>, ...<string, mixed>} $schema
   * @phpstan-return list<\Drupal\flowdrop\DTO\NodeMetadata\NodePort>
   */
  protected function transformSchemaToPorts(array $schema, string $portType): array {
    $ports = [];
    $properties = $schema["properties"] ?? [];
    $requiredFields = $schema["required"] ?? [];

    foreach ($properties as $propertyName => $propertySchema) {
      // resolvePortLane() handles both the string and array `type` formats
      // (JSON Schema allows ["string", "null"]) and the `x-data-type`
      // declaration that overrides them.
      //
      // An ABSENT `type` is not a string port (SCH-35). It is a port whose
      // shape is undeclared, which is the sink lane — the same answer the
      // config form's `formatTypeDisplay()` has always shown a site builder,
      // and the same answer the launch boundary reaches via
      // WorkflowInterfaceProjection. Defaulting it to `string` here was one
      // of seven disagreeing answers to the same question; there is now one.
      $ports[] = new NodePort(
        id: $propertyName,
        name: $propertySchema["title"] ?? $propertyName,
        type: $portType,
        dataType: $this->resolvePortLane($propertySchema),
        required: in_array($propertyName, $requiredFields, TRUE),
        description: $propertySchema["description"] ?? "",
        defaultValue: $propertySchema["default"] ?? NULL,
        // A port ships not-exposed (hidden until the author opts in) when its
        // schema declares `x-exposed-by-default: false`. Rides the same x-*
        // extension convention as `x-group` / `x-config-order`.
        exposedByDefault: PortExposure::isLocked((string) $propertyName) || PortExposure::isExposedByDefault($propertySchema),
        // Default render-position weight; reserved injected ports declare a
        // high `x-port-order` so they sort last unless the author reorders.
        displayOrder: (int) ($propertySchema["x-port-order"] ?? 0),
        exposureLocked: PortExposure::isLocked((string) $propertyName),
      );
    }

    return $ports;
  }

  /**
   * Whether a declared lane is one the served payload knows about.
   *
   * The served payload is the vocabulary (SCH-41): the shipped enum, plus any
   * declared shape, plus whatever the site added through its `port_config`
   * overlay. Asking `PortDataType::tryFrom()` instead answers a narrower
   * question — "is it one FlowDrop ships" — and answering the wrong one is
   * what made SCH-10.a's promise false: a site could add a lane to the
   * payload, colour it, write compatibility rules for it, and then find that
   * no port could declare it, because the resolver dropped the declaration
   * and mapped the JSON Schema type instead. Silently, with the port looking
   * merely miscoloured.
   *
   * With no vocabulary service (a constructor-less instance in a unit test)
   * the shipped enum stands in. That is narrower than the truth and never
   * wider, so the failure mode is a dropped site lane in a test harness, not
   * an invented one in production.
   *
   * @param string $lane
   *   The declared lane id.
   *
   * @return bool
   *   TRUE when the payload declares the lane.
   */
  protected function isServedLane(string $lane): bool {
    if ($lane === '') {
      return FALSE;
    }
    return $this->portConfiguration === NULL
      ? PortDataType::isShipped($lane)
      : $this->portConfiguration->hasLane($lane);
  }

  /**
   * Normalize a JSON Schema type to a single string type.
   *
   * @param string|array<int, string> $type
   *   The JSON Schema type value (string or array of strings).
   *
   * @return string|null
   *   The single type string, or NULL when the value declares no non-null
   *   member (SCH-9 over an empty or null-only union).
   */
  protected function normalizeSchemaType(string|array $type): ?string {
    // If type is already a string, return it directly.
    if (is_string($type)) {
      return $type;
    }

    // If type is an array, find the first non-null type.
    // Common pattern: ["string", "null"] for nullable string.
    foreach ($type as $singleType) {
      if (is_string($singleType) && $singleType !== "null") {
        return $singleType;
      }
    }

    // `["null"]` and `[]` declare no shape, which is NULL — the caller reads
    // that as the sink lane (SCH-35), not as a string port.
    return NULL;
  }

  /**
   * Map a JSON Schema type to the port's lane.
   *
   * The lane is DERIVED, never hand-written. Its vocabulary is
   * {@see \Drupal\flowdrop\Enum\PortDataType} — a different vocabulary from
   * the JSON Schema `type` this reads, overlapping it on `string`, `number`,
   * `boolean` and `array`. That overlap is why lane names used to be written
   * into `type` and silently land here as a miss; `SchemaTypeName` on the
   * PropertySchema alias now refuses them at analysis time, so the map's
   * domain is the seven JSON Schema words and nothing else.
   *
   * `x-data-type` is the escape hatch for a lane the schema cannot express —
   * `Messages` is JSON-Schema `array` underneath, but a list of
   * provider-shaped chat messages rather than an arbitrary array. It is
   * honored for any lane FlowDrop ships (it was a one-entry const before, so
   * `messages` was the only expressible semantic type), which keeps SCH-10's
   * pairing: every value this can return is declared by
   * NodesController::getPortConfiguration(), pinned by
   * NodesControllerPortConfigTest. A lane the payload never declares would
   * leave the port compatible with nothing in the editor — not even with
   * another port of its own lane.
   *
   * That widened set includes the CONTROL lanes, and deliberately: this
   * method is how the reserved trigger, loopback and tool ports get theirs,
   * since buildForNodeType() injects them as `x-data-type` on an ordinary
   * property. It is therefore not gated on `carriesValue()` — a guard here
   * would strip the reserved ports of their own lanes. The consequence is
   * that a plugin CAN declare `x-data-type: trigger` on a data property and
   * get a control handle; it is unsupported, it only affects what the editor
   * lets an author drag, and the dynamic-port picker (which authors do pick
   * from) filters the control lanes out at its own source.
   *
   * The map is TOTAL over its domain (SCH-35): every one of the seven JSON
   * Schema words has an arm, and the two that have no lane of their own
   * (`null`, and an absent `type`) resolve to the sink rather than silently
   * to `string`. `?? "string"` was the old ending, and it was what turned a
   * mistyped `type: json` into a string port with no complaint from anything.
   *
   * @param string|null $schemaType
   *   The JSON Schema type, or NULL when the property declares no `type`.
   * @param string|null $override
   *   The property schema's `x-data-type`, if declared. Honored whenever it
   *   names a SERVED lane — a lane FlowDrop ships, a declared shape, or one
   *   the site added through the `port_config` overlay. A value naming no
   *   served lane is ignored and $schemaType is mapped as usual, because an
   *   unserved lane is compatible with nothing in the editor: the port would
   *   refuse every edge, including one to another port of its own lane.
   *
   * @return string
   *   The lane id: the declared one when served, otherwise the mapped one.
   */
  protected function mapSchemaTypeToDataType(?string $schemaType, ?string $override = NULL): string {
    if ($override !== NULL && $this->isServedLane($override)) {
      return $override;
    }

    // The derived half lives on the enum, so a reader of a STORED fragment
    // (WorkflowSchemaBuilder, WorkflowInterfaceProjection) reaches the same
    // mapping without reaching this service and its vocabulary.
    return PortDataType::fromSchemaType($schemaType);
  }

  /**
   * Resolves one property schema's lane, declaration included.
   *
   * The public entry point to the composition performed by
   * {@see self::mapSchemaTypeToDataType()}: an `x-data-type` the served
   * payload declares wins, otherwise the JSON Schema `type` decides. Callers
   * hold a raw property fragment rather than a pre-split type/override pair
   * — the snapshot builder does, and it
   * must stamp the SAME answer the editor's ports carry or a workflow's public
   * contract disagrees with the node it was derived from.
   *
   * @param array<string, mixed> $propertySchema
   *   One property fragment from a plugin's parameter or output schema.
   *
   * @return string
   *   The lane id.
   */
  public function resolvePortLane(array $propertySchema): string {
    $declaredType = $propertySchema["type"] ?? NULL;
    $override = $propertySchema["x-data-type"] ?? NULL;
    $normalized = NULL;
    if (is_string($declaredType)) {
      $normalized = $this->normalizeSchemaType($declaredType);
    }
    elseif (is_array($declaredType)) {
      // JSON Schema's union form, e.g. ["string", "null"]. Non-string members
      // are not type words, so they cannot narrow anything and are dropped
      // rather than handed on as a lane nobody declared.
      $words = array_values(array_filter($declaredType, 'is_string'));
      $normalized = $words === [] ? NULL : $this->normalizeSchemaType($words);
    }

    return $this->mapSchemaTypeToDataType(
      $normalized,
      is_string($override) ? $override : NULL,
    );
  }

  /**
   * Get parameter keys that are connectable.
   *
   * @param array<string, mixed> $parameterSchema
   *   The plugin's parameter schema.
   * @param array<string, array<string, mixed>> $entityParameters
   *   The entity's parameter configuration.
   *
   * @return array<string>
   *   Array of parameter keys that are connectable.
   */
  protected function getConnectableKeys(array $parameterSchema, array $entityParameters): array {
    $keys = [];
    /** @var SchemaPropertyMap $properties */
    $properties = $parameterSchema["properties"] ?? [];

    foreach ($properties as $name => $schema) {
      // Skip trigger - it has its own port.
      if ($name === ReservedName::PORT_TRIGGER) {
        continue;
      }

      // Skip hidden parameters.
      if (PortExposure::isHiddenParameter($schema)) {
        continue;
      }

      $entityConfig = $entityParameters[$name] ?? [];
      $connectable = $entityConfig["connectable"] ?? FALSE;

      if ($connectable) {
        $keys[] = $name;
      }
    }

    return $keys;
  }

  /**
   * Get output keys that are exposed.
   *
   * @param array<string, mixed> $outputSchema
   *   The plugin's output schema.
   * @param array<string, array<string, mixed>> $entityOutputs
   *   The entity's output configuration.
   *
   * @return array<string>
   *   Array of output keys that are exposed.
   */
  protected function getExposedOutputKeys(array $outputSchema, array $entityOutputs): array {
    $keys = [];
    /** @var SchemaPropertyMap $properties */
    $properties = $outputSchema["properties"] ?? [];

    foreach ($properties as $name => $schema) {
      // Skip trigger - it has its own port.
      if ($name === ReservedName::PORT_TRIGGER) {
        continue;
      }

      // Skip hidden outputs, mirroring getConnectableKeys(): a hidden output
      // does not exist on the instance and must not be advertised through the
      // unified output description.
      if (PortExposure::isHiddenParameter($schema)) {
        continue;
      }

      $entityConfig = $entityOutputs[$name] ?? [];
      // Default to exposed=true if not configured.
      $exposed = $entityConfig["exposed"] ?? TRUE;

      if ($exposed) {
        $keys[] = $name;
      }
    }

    return $keys;
  }

}
