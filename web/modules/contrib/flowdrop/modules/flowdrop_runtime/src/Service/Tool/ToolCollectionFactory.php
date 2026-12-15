<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Service\Tool;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop\DTO\Tool\ToolBinding;
use Drupal\flowdrop\DTO\Tool\ToolCollection;
use Drupal\flowdrop\DTO\Tool\ToolCollectionInterface;
use Drupal\flowdrop\DTO\Tool\ToolName;
use Drupal\flowdrop\DTO\Tool\ToolPlan;
use Drupal\flowdrop\DTO\Tool\ToolRef;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyNode;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext;
use Drupal\flowdrop_runtime\Service\Observer\JobObserverRegistryInterface;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeServiceInterface;
use Drupal\flowdrop_runtime\Service\Runtime\ScopedToolInvoker;
use Drupal\flowdrop_runtime\Service\Runtime\ToolParameterScope;
use Drupal\flowdrop_workflow\DTO\WorkflowDTO;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Default {@see ToolCollectionFactoryInterface} implementation.
 *
 * Resolves each reference in a consumer's plan entry to a node definition,
 * reads the node's instance title and description (for the model-facing name
 * and description, falling back to the node type's label and the processor's
 * description) and its processor's parameter schema, and wires every binding
 * to a single per-consumer {@see ScopedToolInvoker} whose allow-list is
 * exactly the plan entry.
 *
 * An `external_node` reference (a tool the caller supplied from another
 * workflow) is resolved by loading that workflow's graph and adding the node
 * to a view of this run's graph under its qualified invoker id. It then
 * executes INSIDE this run's pipeline through the same invoker as a wired
 * tool: gates, the job trail, artifacts and at-most-once all work unchanged
 * because nothing downstream knows the node came from elsewhere. Its inputs
 * that were wired in the caller's graph arrive pinned on the reference.
 *
 * @internal
 */
final class ToolCollectionFactory implements ToolCollectionFactoryInterface {

  /**
   * How many external graphs the per-service cache keeps.
   */
  private const CACHE_LIMIT = 16;

  /**
   * Cache of external workflows' graphs, keyed by workflow id + changed time.
   *
   * Caching per factory instance keeps a long agent loop from rebuilding the
   * same graph per iteration. The changed time in the key means an edit to
   * the external workflow is picked up by the next hydration instead of
   * served stale for the process's lifetime; the bound keeps a daemon that
   * touches many workflows from growing without limit. A missing workflow is
   * not cached — its absence is re-checked each time, which is cheap and
   * lets a restored workflow reappear.
   *
   * @var array<string, \Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph>
   */
  private array $externalGraphs = [];

  /**
   * Constructs a ToolCollectionFactory.
   *
   * @param \Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager $nodeProcessorManager
   *   The node processor plugin manager.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeServiceInterface $nodeRuntime
   *   The node runtime, passed to the scoped invoker for tool execution.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger.
   * @param \Symfony\Contracts\EventDispatcher\EventDispatcherInterface|null $eventDispatcher
   *   The event dispatcher the scoped invoker uses for JobCompletedEvent when
   *   tool calls are recorded as pipeline jobs.
   * @param \Drupal\flowdrop_runtime\Service\Observer\JobObserverRegistryInterface|null $observerRegistry
   *   The request-scoped job-completion observer registry, passed to the
   *   scoped invoker so tool-plane job completions reach a waited turn's
   *   observer exactly like orchestrated node completions (optional).
   * @param \Drupal\flowdrop_node_type\Service\NodeMetadataResolver|null $nodeMetadataResolver
   *   Enriches an external workflow's graph from the live node types before
   *   its nodes are resolved (optional).
   */
  public function __construct(
    private readonly FlowDropNodeProcessorPluginManager $nodeProcessorManager,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly NodeRuntimeServiceInterface $nodeRuntime,
    private readonly LoggerInterface $logger,
    private readonly ?EventDispatcherInterface $eventDispatcher = NULL,
    private readonly ?JobObserverRegistryInterface $observerRegistry = NULL,
    private readonly ?NodeMetadataResolver $nodeMetadataResolver = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function hydrate(
    ToolPlan $plan,
    string $consumerNodeId,
    DependencyGraph $graph,
    NodeExecutionContext $context,
    string $executionId,
    ?FlowDropPipelineRuntimeInterface $pipeline = NULL,
  ): ToolCollectionInterface {
    $refs = $plan->getRefs($consumerNodeId);
    if ($refs === []) {
      return new ToolCollection();
    }

    $allowed = [];
    $pinned = [];
    $external = [];
    foreach ($refs as $ref) {
      $allowed[] = $ref->invokerId();
      if ($ref->pinnedArgs !== []) {
        $pinned[$ref->invokerId()] = $ref->pinnedArgs;
      }
      if ($ref->isExternal()) {
        $node = $this->externalNode($ref);
        if ($node === NULL) {
          $this->logger->warning("Tool @node planned for @consumer could not be resolved in workflow @workflow; skipping.", [
            "@node" => $ref->nodeId,
            "@consumer" => $consumerNodeId,
            "@workflow" => (string) $ref->workflowId,
          ]);
          continue;
        }
        $external[] = $node;
      }
    }
    // The graph the invoker resolves nodes against: this run's, plus the
    // external nodes under their qualified ids (edge-less — their wired
    // inputs, if any, arrive pinned on the reference).
    if ($external !== []) {
      $graph = $graph->withAdditionalNodes($external);
    }

    $invoker = new ScopedToolInvoker(
      $allowed,
      $graph,
      $context,
      $executionId,
      $this->nodeProcessorManager,
      $this->entityTypeManager,
      $this->nodeRuntime,
      $this->logger,
      $consumerNodeId,
      $pipeline,
      $this->eventDispatcher,
      $this->observerRegistry,
      $pinned,
    );

    $bindings = [];
    foreach ($refs as $ref) {
      $invokerId = $ref->invokerId();
      $node = $graph->getNode($invokerId);
      if ($node === NULL) {
        $this->logger->warning("Tool node @node planned for @consumer was not found; skipping.", [
          "@node" => $invokerId,
          "@consumer" => $consumerNodeId,
        ]);
        continue;
      }
      $bindings[] = $this->bind($ref, $node, $graph, $invoker);
    }

    return new ToolCollection($bindings);
  }

  /**
   * Resolves an external reference to a node of this run's graph view.
   *
   * @param \Drupal\flowdrop\DTO\Tool\ToolRef $ref
   *   An `external_node` reference.
   *
   * @return \Drupal\flowdrop_runtime\DTO\Compiler\DependencyNode|null
   *   The node, re-keyed to the ref's invoker id, or NULL when the workflow
   *   or node no longer exists.
   */
  private function externalNode(ToolRef $ref): ?DependencyNode {
    $workflowId = (string) $ref->workflowId;
    $workflow = $this->entityTypeManager->getStorage('flowdrop_workflow')->load($workflowId);
    if (!$workflow instanceof WorkflowDefinitionInterface) {
      return NULL;
    }
    $key = $workflowId . ':' . $workflow->getChanged();
    if (!isset($this->externalGraphs[$key])) {
      $graphData = $workflow->getGraphData();
      if ($this->nodeMetadataResolver !== NULL) {
        $graphData = $this->nodeMetadataResolver->enrichWorkflow($graphData);
      }
      unset($this->externalGraphs[$key]);
      $this->externalGraphs[$key] = DependencyGraph::fromWorkflow(WorkflowDTO::fromArray($graphData));
      while (count($this->externalGraphs) > self::CACHE_LIMIT) {
        unset($this->externalGraphs[array_key_first($this->externalGraphs)]);
      }
    }
    $source = $this->externalGraphs[$key]->getNode($ref->nodeId);
    if ($source === NULL) {
      return NULL;
    }
    return new DependencyNode(
      $ref->invokerId(),
      $source->getTypeId(),
      $source->getLabel(),
      $source->getConfig(),
      $source->getInputs(),
      $source->getOutputs(),
      $source->getMetadata(),
    );
  }

  /**
   * Builds the model-facing binding for one planned tool.
   *
   * @param \Drupal\flowdrop\DTO\Tool\ToolRef $ref
   *   The plan reference.
   * @param \Drupal\flowdrop_runtime\DTO\Compiler\DependencyNode $node
   *   The resolved node definition.
   * @param \Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph $graph
   *   The graph the node's wired inputs are read from.
   * @param \Drupal\flowdrop_runtime\Service\Runtime\ScopedToolInvoker $invoker
   *   The consumer's invoker.
   */
  private function bind(ToolRef $ref, DependencyNode $node, DependencyGraph $graph, ScopedToolInvoker $invoker): ToolBinding {
    // The author's per-instance rename wins over the node type's label: it is
    // what the editor shows on the canvas, and naming a tool for the job it
    // does in *this* workflow is how an author steers the model's choice.
    $label = $node->getDisplayTitle();
    [$pluginDescription, $schema] = $this->describe($node, $graph, $ref->pinnedNames());

    // An instance description replaces the type-level text wholesale rather
    // than joining it — the author wrote it as an override, and the editor
    // renders it as one.
    $instanceDescription = $node->getInstanceDescription();
    $description = $instanceDescription !== ""
      ? $instanceDescription
      : implode(" — ", array_filter([$label, $pluginDescription]));

    return new ToolBinding(
      ToolName::fromLabel($label),
      $ref->invokerId(),
      $description,
      $schema,
      sprintf("%s (%s)", $label, $ref->invokerId()),
      $invoker,
    );
  }

  /**
   * Reads a tool node's plugin description and model-facing parameter schema.
   *
   * The schema is projected down to the params the author left open (see
   * {@see ToolParameterScope}): params the author pinned in the node's
   * config, already fed by a data edge, or pinned by the caller that supplied
   * the tool are removed — so the model is neither offered them nor able to
   * override the configured/wired/pinned value.
   *
   * @param \Drupal\flowdrop_runtime\DTO\Compiler\DependencyNode $node
   *   The tool node being described.
   * @param \Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph $graph
   *   The dependency graph, used to detect input ports fed by a data edge.
   * @param list<string> $pinnedNames
   *   Input ports pinned by the caller (withheld like connected ones).
   *
   * @return array{0: string, 1: array<string, mixed>}
   *   The plugin description and projected parameter schema (empty defaults on
   *   failure).
   */
  private function describe(DependencyNode $node, DependencyGraph $graph, array $pinnedNames): array {
    $entity = $this->entityTypeManager
      ->getStorage("flowdrop_node_type")
      ->load($node->getNodeTypeId());
    if (!$entity instanceof FlowDropNodeTypeInterface) {
      return ["", []];
    }

    try {
      $processor = $this->nodeProcessorManager->createInstance($entity->getExecutorPlugin());
      $parameterSchema = $processor->getParameterSchema();
      $withheld = array_values(array_unique([
        ...ToolParameterScope::connectedInputNames($graph, $node->getId()),
        ...$pinnedNames,
      ]));
      $fillable = ToolParameterScope::fillableNames($entity->getParameters(), $node->getConfig(), $withheld);
      $schema = ToolParameterScope::projectSchema($parameterSchema, $fillable);
      // Normalize the relaxed internal schema dialect into standard JSON Schema
      // before it becomes a tool's model-facing input_schema, so providers
      // accept it and a consumer need not strip it (per-property `required`
      // booleans, non-standard `mixed`/`any` types).
      $schema = ToolParameterScope::normalizeForModel($schema);
      return [$processor->getDescription(), $schema];
    }
    catch (\Exception $e) {
      $this->logger->warning("Could not describe tool node type @type: @msg", [
        "@type" => $node->getNodeTypeId(),
        "@msg" => $e->getMessage(),
      ]);
      return ["", []];
    }
  }

}
