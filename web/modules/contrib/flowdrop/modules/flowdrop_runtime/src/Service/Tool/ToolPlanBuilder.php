<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Service\Tool;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop\Constants\EdgeType;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\DTO\Tool\ToolName;
use Drupal\flowdrop\DTO\Tool\ToolPlan;
use Drupal\flowdrop\DTO\Tool\ToolPlanBinding;
use Drupal\flowdrop\DTO\Tool\ToolRef;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ToolForwardingConsumerInterface;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyEdge;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph;
use Drupal\flowdrop_runtime\Exception\ToolWiringException;
use Drupal\flowdrop_runtime\Service\Compiler\ToolConsumerValidatorInterface;
use Drupal\flowdrop_workflow\DTO\WorkflowDTO;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * Default {@see ToolPlanBuilderInterface} implementation.
 *
 * Carries the wiring rules that used to live in the synchronous compiler's
 * `validateToolWiring()` — and only there, which is why the Job-mode path ran
 * for a year without them — and adds the caller side: tools bound to an
 * exposed tool port are merged into the set of the node behind the port as if
 * they had been wired there, so a bound ToolBox forwards them to its consumers
 * exactly as it forwards wired ones.
 *
 * The optional collaborators exist for dependency-light unit tests: without a
 * flattener, direct edge sources stand in for the flattened leaf set; without
 * a validator, the consumer check is skipped; without plugin/entity access, a
 * port is tool-typed iff it carries the reserved tool port name and external
 * references are taken on trust.
 *
 * @internal
 */
final class ToolPlanBuilder implements ToolPlanBuilderInterface {

  /**
   * Per-build cache of external workflows' graphs, keyed by workflow id.
   *
   * @var array<string, \Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph|null>
   */
  private array $externalGraphs = [];

  /**
   * Constructs a ToolPlanBuilder.
   *
   * @param \Drupal\flowdrop_runtime\Service\Tool\ToolGraphFlattenerInterface|null $toolGraphFlattener
   *   The flattener resolving passthrough (ToolBox) wiring, or NULL to treat
   *   direct edge sources as the leaf set.
   * @param \Drupal\flowdrop_runtime\Service\Compiler\ToolConsumerValidatorInterface|null $toolConsumerValidator
   *   The consumer validator, or NULL to skip the consumer check.
   * @param \Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager|null $nodeProcessorManager
   *   The processor plugin manager, used to read a port's declared data type
   *   when deciding whether an exposed port is a tool port (optional).
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface|null $entityTypeManager
   *   The entity type manager, used to resolve node types and to load the
   *   workflows external references point into (optional).
   * @param \Drupal\flowdrop_node_type\Service\NodeMetadataResolver|null $nodeMetadataResolver
   *   Enriches an external workflow's graph from the live node types before
   *   its nodes are resolved (optional).
   */
  public function __construct(
    private readonly ?ToolGraphFlattenerInterface $toolGraphFlattener = NULL,
    private readonly ?ToolConsumerValidatorInterface $toolConsumerValidator = NULL,
    private readonly ?FlowDropNodeProcessorPluginManager $nodeProcessorManager = NULL,
    private readonly ?EntityTypeManagerInterface $entityTypeManager = NULL,
    private readonly ?NodeMetadataResolver $nodeMetadataResolver = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function build(DependencyGraph $graph, array $inputPorts = [], ?ToolPlanBinding $binding = NULL): ToolPlan {
    $this->externalGraphs = [];

    // Exposed tool ports: exposure name → node behind the port.
    $toolPorts = $this->exposedToolPorts($graph, $inputPorts);

    // What the caller bound, resolved and validated before anything else so a
    // bad binding is refused whole.
    $boundRefs = [];
    $boundProvenance = [];
    $bindingTarget = NULL;
    if ($binding !== NULL) {
      if (!isset($toolPorts[$binding->port])) {
        throw new ToolWiringException(sprintf(
          'Tools were bound to port "%s", but the workflow exposes no tool port of that name.',
          $binding->port,
        ));
      }
      $bindingTarget = $toolPorts[$binding->port];
      $this->assertBindingTargetAcceptsTools($bindingTarget, $binding->port, $graph);
      foreach ($binding->refs as $ref) {
        $this->assertRefResolves($ref, $graph);
      }
      $boundRefs = $binding->refs;
      $boundProvenance = ['port' => $binding->port] + $binding->provenance;
    }

    // Exposed tool ports the caller left unbound (DF9 D3): the component runs
    // with an empty set from that port, and every consumer it would have fed
    // records that nobody bound it.
    $unboundTargets = [];
    foreach ($toolPorts as $port => $target) {
      if ($binding === NULL || $port !== $binding->port) {
        $unboundTargets[$target][] = $port;
      }
    }

    // Every node that may need an entry: tool-edge targets, plus a bound or
    // unbound port target that is itself a consumer (it may have no edges).
    $candidates = [];
    foreach (array_keys($graph->getAllNodes()) as $nodeId) {
      $nodeId = (string) $nodeId;
      if ($graph->getIncomingEdges($nodeId, DependencyEdge::TYPE_TOOL_AVAILABILITY) !== []
        || $nodeId === $bindingTarget
        || isset($unboundTargets[$nodeId])) {
        $candidates[] = $nodeId;
      }
    }

    $plan = new ToolPlan();
    foreach ($candidates as $consumerId) {
      if ($this->toolGraphFlattener !== NULL) {
        // Flatten through passthrough nodes (ToolBoxes): names must be unique
        // on the leaf set each consumer actually receives. Flattening also
        // surfaces passthrough cycles and excessive nesting.
        $toolIds = array_values($this->toolGraphFlattener->flattenLeafTools($consumerId, $graph));
        // A passthrough's own tool set is not a model-facing manifest — name
        // uniqueness is enforced where the set lands, at the final consumer,
        // and only consumers get a plan entry. (Flattening above still ran,
        // so cycles behind passthroughs are caught even when every consumer
        // in the chain is itself a box.)
        if ($this->toolGraphFlattener->isPassthrough($consumerId, $graph)) {
          continue;
        }
        $passthroughs = $this->reachablePassthroughs($consumerId, $graph);
      }
      else {
        // Dependency-light fallback (no plugin resolution available): the
        // direct edge sources are the leaf set and nothing is a passthrough.
        $toolIds = array_values(array_unique(array_map(
          static fn (DependencyEdge $edge): string => $edge->getSource(),
          $graph->getIncomingEdges($consumerId, DependencyEdge::TYPE_TOOL_AVAILABILITY),
        )));
        $passthroughs = [];
      }

      $refs = [];
      foreach ($toolIds as $toolId) {
        $refs[] = ToolRef::node($toolId, self::connectedInputs($graph, $toolId));
      }
      $provenance = $refs !== [] ? [['bound_by' => ToolPlan::BOUND_BY_EDGES]] : [];

      // An externally bound port is a LEAF SOURCE: bound to the consumer
      // directly, or to a box the consumer's wiring reaches, its refs join
      // the consumer's set exactly as wired leaves would.
      $reach = [$consumerId, ...$passthroughs];
      if ($bindingTarget !== NULL && in_array($bindingTarget, $reach, TRUE)) {
        $refs = self::mergeRefs($refs, $boundRefs);
        $provenance[] = $boundProvenance;
      }
      foreach ($reach as $nodeId) {
        foreach ($unboundTargets[$nodeId] ?? [] as $port) {
          $provenance[] = ['bound_by' => ToolPlan::BOUND_BY_NONE, 'port' => $port];
        }
      }

      if ($refs === [] && $provenance === []) {
        continue;
      }
      $this->assertUniqueNames($consumerId, $refs, $graph);
      if ($refs !== []) {
        $this->assertForwardingTargetTakesTools($consumerId, $graph);
      }
      $plan = $plan->withConsumer($consumerId, $refs, $provenance, $this->readinessDependencies($consumerId, $refs, $graph));
    }

    // Plugin-aware check (when a validator is wired): every tool-edge target
    // must be able to consume tools (ToolsAwareInterface) or forward them
    // (ToolPassthroughInterface). Otherwise the tools would be silently
    // ignored — exactly what the Job-mode path used to do.
    if ($this->toolConsumerValidator !== NULL) {
      $errors = $this->toolConsumerValidator->validate($graph);
      if ($errors !== []) {
        throw new ToolWiringException(implode(' ', $errors));
      }
    }

    return $plan;
  }

  /**
   * The workflow's exposed input ports that are tool-typed.
   *
   * @param \Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph $graph
   *   The dependency graph.
   * @param list<array<string, mixed>> $inputPorts
   *   The workflow's `input_ports` exposure entries.
   *
   * @return array<string, string>
   *   Exposure name → the node id behind the port.
   */
  private function exposedToolPorts(DependencyGraph $graph, array $inputPorts): array {
    $ports = [];
    foreach ($inputPorts as $entry) {
      $name = $entry['name'] ?? NULL;
      $nodeId = $entry['node_id'] ?? NULL;
      $port = $entry['port'] ?? NULL;
      if (!is_string($name) || $name === '' || !is_string($nodeId) || !is_string($port)) {
        continue;
      }
      if ($graph->getNode($nodeId) !== NULL && $this->isToolPort($graph, $nodeId, $port)) {
        $ports[$name] = $nodeId;
      }
    }
    // A component exposes ONE tool port. A caller binds to a port by name and
    // a Run Workflow node publishes a single reserved `tool` input for the
    // child, so a second exposure could only ever be silently dropped.
    // Refused here, where both doors pass, rather than collapsed.
    if (count($ports) > 1) {
      throw new ToolWiringException(sprintf(
        'A workflow exposes at most one tool port; this one exposes %d (%s). Keep one and route the others through a ToolBox.',
        count($ports),
        implode(', ', array_keys($ports)),
      ));
    }
    return $ports;
  }

  /**
   * Tool readiness: the nodes a consumer must wait for before it runs.
   *
   * A tool is ready once every node feeding one of its wired inputs has
   * completed; a consumer is schedulable only when all its tools are ready.
   * Otherwise a consumer with no authored dependency on the feeder can start
   * first, and the tool call then finds no value for an input the model is
   * not allowed to fill. A feeder that is itself downstream of the consumer
   * (a loop body writing back into a tool input) cannot be waited for without
   * a cycle; it is left out and keeps the call-time lookup, which reads the
   * latest completed round from the job trail. External refs carry their
   * inputs pinned already and add nothing.
   *
   * Decided here, once per run, so the compiler and the Job-mode job
   * generator order the same way instead of each re-deriving the rule.
   *
   * @param string $consumerId
   *   The consumer node id.
   * @param list<ToolRef> $refs
   *   The consumer's tool references.
   * @param \Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph $graph
   *   The dependency graph.
   *
   * @return list<string>
   *   The feeding node ids, excluding the consumer and its downstream.
   */
  private function readinessDependencies(string $consumerId, array $refs, DependencyGraph $graph): array {
    $downstream = NULL;
    $waits = [];
    foreach ($refs as $ref) {
      if ($ref->isExternal()) {
        continue;
      }
      foreach ($ref->connected as $sources) {
        foreach ($sources as $source) {
          $sourceId = $source['node_id'];
          if ($sourceId === $consumerId || $graph->getNode($sourceId) === NULL) {
            continue;
          }
          $downstream ??= self::executionDescendants($consumerId, $graph);
          if (isset($downstream[$sourceId])) {
            continue;
          }
          $waits[] = $sourceId;
        }
      }
    }
    return array_values(array_unique($waits));
  }

  /**
   * The nodes reachable from a node over execution-relevant edges.
   *
   * @return array<string, true>
   *   The reachable node ids (excluding the start), as a set.
   */
  private static function executionDescendants(string $nodeId, DependencyGraph $graph): array {
    $seen = [];
    $queue = [$nodeId];
    while ($queue !== []) {
      $current = array_shift($queue);
      foreach ($graph->getChildren($current) as $child) {
        if (EdgeType::isExcludedFromExecution($child['edgeType'])) {
          continue;
        }
        $childId = $child['nodeId'];
        if ($childId === $nodeId || isset($seen[$childId])) {
          continue;
        }
        $seen[$childId] = TRUE;
        $queue[] = $childId;
      }
    }
    return $seen;
  }

  /**
   * Whether a node's input port is declared `x-data-type: tool`.
   *
   * Read from the processor's parameter schema — the same fragment the
   * workflow schema builder resolves an exposed port to. Falls back to the
   * reserved tool port name when the plugin cannot be resolved.
   */
  private function isToolPort(DependencyGraph $graph, string $nodeId, string $port): bool {
    $node = $graph->getNode($nodeId);
    if ($node === NULL) {
      return FALSE;
    }
    if ($this->nodeProcessorManager === NULL || $this->entityTypeManager === NULL) {
      return $port === ReservedName::PORT_TOOL;
    }
    try {
      $entity = $this->entityTypeManager->getStorage('flowdrop_node_type')->load($node->getNodeTypeId());
      if (!$entity instanceof FlowDropNodeTypeInterface) {
        return $port === ReservedName::PORT_TOOL;
      }
      $schema = $this->nodeProcessorManager->createInstance($entity->getExecutorPlugin())->getParameterSchema();
      $fragment = $schema['properties'][$port] ?? NULL;
      return is_array($fragment) && ($fragment['x-data-type'] ?? NULL) === 'tool';
    }
    catch (\Exception) {
      return $port === ReservedName::PORT_TOOL;
    }
  }

  /**
   * Refuses tools on a forwarding consumer whose target cannot take them.
   *
   * A Run Workflow node consumes tools only to hand them to the workflow it
   * runs; if that workflow exposes no tool port the tools would be dropped on
   * the floor. The consumer check passes (it IS a consumer), so this needs its
   * own refusal.
   *
   * @throws \Drupal\flowdrop_runtime\Exception\ToolWiringException
   */
  private function assertForwardingTargetTakesTools(string $consumerId, DependencyGraph $graph): void {
    $node = $graph->getNode($consumerId);
    if ($node === NULL || $this->nodeProcessorManager === NULL || $this->entityTypeManager === NULL) {
      return;
    }
    try {
      $entity = $this->entityTypeManager->getStorage('flowdrop_node_type')->load($node->getNodeTypeId());
      if (!$entity instanceof FlowDropNodeTypeInterface) {
        return;
      }
      $pluginId = $entity->getExecutorPlugin();
      if (!$this->nodeProcessorManager->definitionClassImplements($pluginId, ToolForwardingConsumerInterface::class)) {
        return;
      }
      $processor = $this->nodeProcessorManager->createInstance($pluginId);
      if ($processor instanceof ToolForwardingConsumerInterface && !$processor->acceptsForwardedTools()) {
        throw new ToolWiringException(sprintf(
          'Node "%s" has tools wired to it, but the workflow it runs exposes no tool port; the tools would be ignored. Expose the sub-workflow\'s tool port, or remove the tool edges.',
          $consumerId,
        ));
      }
    }
    catch (ToolWiringException $e) {
      throw $e;
    }
    catch (\Exception) {
      // Unresolvable processors surface where the node executes; the plan
      // does not second-guess them.
    }
  }

  /**
   * Refuses a binding whose target can neither consume nor forward tools.
   *
   * @throws \Drupal\flowdrop_runtime\Exception\ToolWiringException
   */
  private function assertBindingTargetAcceptsTools(string $nodeId, string $port, DependencyGraph $graph): void {
    if ($this->toolConsumerValidator === NULL) {
      return;
    }
    // Only a definitive negative refuses; NULL means "could not determine".
    if ($this->toolConsumerValidator->acceptsTools($nodeId, $graph) === FALSE) {
      throw new ToolWiringException(sprintf(
        'Tools were bound to port "%s", but the node behind it ("%s") neither consumes tools nor forwards them.',
        $port,
        $nodeId,
      ));
    }
  }

  /**
   * Refuses a reference that names nothing this run could execute.
   *
   * @throws \Drupal\flowdrop_runtime\Exception\ToolWiringException
   */
  private function assertRefResolves(ToolRef $ref, DependencyGraph $graph): void {
    if (!$ref->isExternal()) {
      if ($graph->getNode($ref->nodeId) === NULL) {
        throw new ToolWiringException(sprintf('Bound tool "%s" is not a node of this workflow.', $ref->nodeId));
      }
      return;
    }
    $external = $this->externalGraph((string) $ref->workflowId);
    if ($external === NULL) {
      if ($this->entityTypeManager === NULL) {
        // Dependency-light: nothing to resolve against; taken on trust.
        return;
      }
      throw new ToolWiringException(sprintf(
        'Bound tool "%s" points into workflow "%s", which does not exist.',
        $ref->nodeId,
        (string) $ref->workflowId,
      ));
    }
    if ($external->getNode($ref->nodeId) === NULL) {
      throw new ToolWiringException(sprintf(
        'Bound tool "%s" is not a node of workflow "%s".',
        $ref->nodeId,
        (string) $ref->workflowId,
      ));
    }
  }

  /**
   * The (enriched) dependency graph of another workflow, cached per build.
   */
  private function externalGraph(string $workflowId): ?DependencyGraph {
    if (array_key_exists($workflowId, $this->externalGraphs)) {
      return $this->externalGraphs[$workflowId];
    }
    if ($this->entityTypeManager === NULL) {
      return $this->externalGraphs[$workflowId] = NULL;
    }
    $workflow = $this->entityTypeManager->getStorage('flowdrop_workflow')->load($workflowId);
    if (!$workflow instanceof WorkflowDefinitionInterface) {
      return $this->externalGraphs[$workflowId] = NULL;
    }
    $graphData = $workflow->getGraphData();
    if ($this->nodeMetadataResolver !== NULL) {
      $graphData = $this->nodeMetadataResolver->enrichWorkflow($graphData);
    }
    return $this->externalGraphs[$workflowId] = DependencyGraph::fromWorkflow(WorkflowDTO::fromArray($graphData));
  }

  /**
   * The passthrough nodes a consumer's tool wiring reaches, transitively.
   *
   * Cycles were already refused by the flattening that precedes this walk.
   *
   * @return list<string>
   *   The passthrough node ids.
   */
  private function reachablePassthroughs(string $consumerId, DependencyGraph $graph): array {
    if ($this->toolGraphFlattener === NULL) {
      return [];
    }
    $seen = [];
    $queue = [$consumerId];
    while ($queue !== []) {
      $nodeId = array_shift($queue);
      foreach ($graph->getParentIds($nodeId, DependencyEdge::TYPE_TOOL_AVAILABILITY) as $parentId) {
        if (isset($seen[$parentId]) || !$this->toolGraphFlattener->isPassthrough($parentId, $graph)) {
          continue;
        }
        $seen[$parentId] = TRUE;
        $queue[] = $parentId;
      }
    }
    return array_keys($seen);
  }

  /**
   * Merges bound refs into wired ones, deduplicating by invoker id.
   *
   * @param list<ToolRef> $wired
   *   The refs from the graph's edges.
   * @param list<ToolRef> $bound
   *   The refs the caller bound.
   *
   * @return list<ToolRef>
   *   The merged list, wired first.
   */
  private static function mergeRefs(array $wired, array $bound): array {
    $byId = [];
    foreach ([...$wired, ...$bound] as $ref) {
      $byId[$ref->invokerId()] ??= $ref;
    }
    return array_values($byId);
  }

  /**
   * Refuses two tools in one consumer's set that resolve to the same name.
   *
   * Tool names are derived from the tool node's instance title (its node-type
   * label when the author set none) and must be unique within a single
   * consumer's tool set (the model addresses tools by name). Because names are
   * slugged, distinct titles can still collide (e.g. "Web Search" and
   * "web-search" both yield "web_search"); uniqueness is the site builder's
   * responsibility, caught here at plan time rather than silently later.
   *
   * @param string $consumerId
   *   The consumer node id.
   * @param list<ToolRef> $refs
   *   The consumer's tool references.
   * @param \Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph $graph
   *   The dependency graph.
   *
   * @throws \Drupal\flowdrop_runtime\Exception\ToolWiringException
   *   When two tools in the set resolve to the same name.
   */
  private function assertUniqueNames(string $consumerId, array $refs, DependencyGraph $graph): void {
    if (count($refs) < 2) {
      return;
    }
    $seen = [];
    foreach ($refs as $ref) {
      // Same source as the hydrated binding's: the instance title an author
      // gave the node, not the node type's label. Checking the label here
      // would both miss collisions the factory then hands to the model and
      // reject instances an author had already told apart.
      $home = $ref->isExternal() ? $this->externalGraph((string) $ref->workflowId) : $graph;
      $label = $home?->getNode($ref->nodeId)?->getDisplayTitle() ?? $ref->nodeId;
      $name = ToolName::fromLabel($label);

      if (isset($seen[$name])) {
        throw new ToolWiringException(sprintf(
          'Tool name collision on node "%s": tools "%s" and "%s" both resolve to "%s". Tool names must be unique within a node\'s tool set.',
          $consumerId,
          $seen[$name],
          $ref->invokerId(),
          $name,
        ));
      }
      $seen[$name] = $ref->invokerId();
    }
  }

  /**
   * The data-fed input ports of a node, each with its feeding sources.
   *
   * Recorded on the ref so a caller forwarding the tool into a child knows
   * which inputs to snapshot, and so the scheduler can order the feeding
   * nodes before the forwarding node.
   *
   * @param \Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph $graph
   *   The dependency graph.
   * @param string $nodeId
   *   The tool node.
   *
   * @return array<string, list<array{node_id: string, port: string}>>
   *   Target port name → feeding sources, in authored edge order.
   */
  public static function connectedInputs(DependencyGraph $graph, string $nodeId): array {
    $connected = [];
    foreach ($graph->getParents($nodeId, DependencyEdge::TYPE_DATA) as $parent) {
      $target = (string) ($parent['targetPortName'] ?? '');
      $source = (string) ($parent['sourcePortName'] ?? '');
      $sourceNodeId = (string) ($parent['nodeId'] ?? '');
      if ($target === '' || $source === '' || $sourceNodeId === '') {
        continue;
      }
      $connected[$target][] = ['node_id' => $sourceNodeId, 'port' => $source];
    }
    return $connected;
  }

}
