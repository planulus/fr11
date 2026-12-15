<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Service;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\DTO\Tool\ToolPlan;
use Drupal\flowdrop\DTO\ExecutionEdge;
use Drupal\flowdrop\DTO\JsApi\Edge as TransportEdge;
use Drupal\flowdrop\Utility\BranchActivation;
use Drupal\flowdrop\Utility\GatewayBranches;
use Drupal\flowdrop\Utility\NodeAnchor;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use Drupal\flowdrop_workflow\Exception\WorkflowExecutionException;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\NonExecutableNodeProcessorInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\TriggerNodeProcessorInterface;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop\DTO\LoopMap;
use Drupal\flowdrop\Utility\EdgePortClassifier;
use Drupal\flowdrop\Utility\LoopExtent;
use Drupal\flowdrop\Utility\LoopRound;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Drupal\flowdrop_workflow\DTO\WorkflowDTO;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\flowdrop_pipeline\Event\JobCreatedEvent;
use Drupal\flowdrop_pipeline\Event\PipelineJobsGeneratedEvent;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Service for generating jobs from pipeline workflows.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class JobGenerationService {

  /**
   * Memo of already-logged cross-iteration data reads, keyed by job+edge.
   *
   * Readiness for a given job is commonly re-evaluated across several
   * `getReadyJobs()` calls in the same request (e.g. a queue worker ticking
   * a pipeline forward). Without this memo the same stale-read warning
   * would be re-logged on every tick. The service is request-scoped
   * (default Drupal container sharing), so an instance property is enough —
   * no cache backend needed for a warning that only needs to fire once per
   * request.
   *
   * @var array<string, true>
   */
  protected array $loggedCrossIterationReads = [];

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected LoggerChannelFactoryInterface $loggerFactory,
    protected EventDispatcherInterface $eventDispatcher,
    protected FlowDropNodeProcessorPluginManager $nodeProcessorManager,
    protected NodeMetadataResolver $metadataResolver,
  ) {}

  /**
   * Generate jobs for a pipeline based on its workflow.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline to generate jobs for.
   *
   * @return array<int, \Drupal\flowdrop_job\FlowDropJobInterface>
   *   Array of created job entities.
   *
   * @throws \Exception
   *   If job generation fails.
   */
  public function generateJobs(FlowDropPipelineRuntimeInterface $pipeline): array {
    $logger = $this->loggerFactory->get('flowdrop_pipeline');

    try {
      $logger->info('Starting job generation for pipeline @id', [
        '@id' => $pipeline->id(),
      ]);

      // Get the workflow.
      $workflow = $pipeline->getWorkflow();
      if (!$workflow) {
        throw new \RuntimeException('Workflow not found for pipeline ' . $pipeline->id());
      }

      // Get nodes and edges from workflow.
      $nodes = $workflow->getNodes();
      $edges = $workflow->getEdges();

      if (empty($nodes)) {
        throw new \RuntimeException('No nodes found in workflow ' . $workflow->id());
      }

      // Build detailed edge information for each node.
      $edge_info = $this->buildEdgeInformation($nodes, $edges);

      // Build dependency graph.
      $dependency_graph = $this->buildDependencyGraph($nodes, $edges);

      // Tool readiness: a consumer is schedulable only once every node
      // feeding one of its tools' wired inputs has run — an implicit
      // dependency the canvas does not draw, read off the run's tool plan
      // (stamped before job generation). DF9 D9, widened to every consumer.
      $dependency_graph = $this->addToolReadinessDependencies($dependency_graph, $pipeline);

      // Validate dependency graph for cycles.
      $this->validateDependencyGraph($dependency_graph);

      // Calculate execution order and priorities.
      $execution_order = $this->calculateExecutionOrder($dependency_graph);

      // Job values per node, in node order; the entities are created and
      // saved after this loop, upstream first (see createJobAfterUpstream()).
      $planned_jobs = [];
      $created_jobs = [];
      $job_storage = $this->entityTypeManager->getStorage('flowdrop_job');
      // Map node IDs to job entities.
      $node_to_job_map = [];

      // Enrich the stored (slim) nodes from the live node type, then build a
      // WorkflowDTO. Enrichment re-injects each type's authoritative metadata
      // (executor plugin, config defaults, ports) — the same step every
      // orchestrator runs before constructing a DTO (see
      // WorkflowCompiler::compile()). The DTO then owns config-merge (node-type
      // defaults under the user's data.config) and node lookup, so this service
      // no longer carries a second copy of that logic. Edge classification
      // stays on EdgePortClassifier below: the DTO models neither loopback/tool
      // edges nor branch names, and the job-metadata edge shape is a persisted
      // contract.
      $enriched = $this->metadataResolver->enrichWorkflow([
        'id' => (string) $workflow->id(),
        'nodes' => $nodes,
        'edges' => $edges,
      ]);
      $workflowDTO = WorkflowDTO::fromArray($enriched);

      // Tripwire: by job-generation time the workflow has passed save-time R8,
      // so the DTO's repair-on-read should find nothing to prune. A non-empty
      // set means a dangling edge slipped past validation — log it rather than
      // silently diverge from the edges this service still reads raw below.
      if ($workflowDTO->getDroppedEdges() !== []) {
        $logger->warning('Workflow @id reached job generation with @count dangling edge(s) the DTO pruned on read; none expected after R8 validation.', [
          '@id' => $workflow->id(),
          '@count' => count($workflowDTO->getDroppedEdges()),
        ]);
      }

      // The job metadata persists the slim node_data verbatim (BC), so keep the
      // original stored node arrays addressable by id — enrichment must not
      // leak into what gets written back.
      $slimNodesById = [];
      foreach ($nodes as $slimNode) {
        if (is_array($slimNode) && isset($slimNode['id'])) {
          $slimNodesById[(string) $slimNode['id']] = $slimNode;
        }
      }

      // Typed transport edges for tool-only classification (camelCase graph
      // shape). Built once; the classifier reads the typed getters.
      $transportEdges = array_map(
        static fn(array $edge): TransportEdge => TransportEdge::fromArray($edge),
        array_values(array_filter($edges, 'is_array')),
      );

      // Which nodes are inside which loop, computed once and snapshotted onto
      // the pipeline below. Deciding extent here rather than at re-dispatch
      // time is the same argument as the branch-declaration snapshot: an author
      // editing the workflow mid-run must not redraw the body of a loop that is
      // already several rounds deep.
      $loopMap = LoopExtent::fromTransportEdges($transportEdges);
      foreach ($loopMap->mergedHeads() as $survivor => $folded) {
        // Debug, not warning: this is a static property of the graph, so a
        // warning here repeats once per run of the workflow forever and is
        // addressed to whoever reads dblog rather than to whoever drew the
        // edges. LoopDiagnostic reports it to the author in the workflow
        // doctor, where it can be acted on. This line stays only to explain an
        // otherwise puzzling round counter when debugging a live run.
        $logger->debug('Workflow @id has loops that overlap without nesting; heads @folded were merged into @survivor and share one round counter. Rounds are still sound, just coarser than the topology suggests.', [
          '@id' => $workflow->id(),
          '@folded' => implode(', ', $folded),
          '@survivor' => $survivor,
        ]);
      }

      foreach ($workflowDTO->getNodes() as $node_id => $nodeDTO) {
        $node_id = (string) $node_id;
        $rawNode = $slimNodesById[$node_id] ?? [];
        $node_type_id = NodeAnchor::read($rawNode);

        // Tool-only nodes (every outgoing edge supplies a tool to a
        // consumer) execute inline via the tool invoker when the consumer
        // calls them — scheduling them as ordinary jobs would run them once
        // with empty args. Mirrors WorkflowCompiler::shouldExcludeNode().
        if (EdgePortClassifier::isToolOnlyNode($node_id, $transportEdges)) {
          $logger->debug('Skipping tool-only node @node_id from job generation', [
            '@node_id' => $node_id,
          ]);
          continue;
        }

        // Non-executable nodes (e.g. Note) declare via a marker interface that
        // they have no runtime behaviour. They never become jobs, regardless of
        // wiring. Mirrors WorkflowCompiler::shouldExcludeNode(). The processor
        // plugin ID is namespaced (e.g. "flowdrop_node_processor:note"); it is
        // re-resolved from the node type (the source of truth), with the bare
        // node-type id as a last resort when the type cannot be resolved.
        $executor_plugin = $nodeDTO->getMetadataValue('executor_plugin', '');
        $executor_plugin_id = (is_scalar($executor_plugin) ? (string) $executor_plugin : '') ?: $node_type_id;
        if ($this->isNonExecutableNodeProcessor($executor_plugin_id)) {
          $logger->debug('Skipping non-executable node @node_id from job generation', [
            '@node_id' => $node_id,
          ]);
          continue;
        }

        // Every trigger node gets a job. The one that fired has its event on
        // its `event` input; every other one has nothing to resolve there and
        // skips itself, taking its branch with it (CFG-21, DATA-4, BR-7).
        // Calculate priority based on execution order.
        $priority = $this->calculateJobPriority($node_id, $execution_order, $dependency_graph);

        // Merged config (node-type defaults under the user's values) is owned
        // by the WorkflowNodeDTO, built from the enriched node above — keeping
        // the merge in a single place shared with the compiler/orchestrators.
        // node_data stays the slim stored shape for BC.
        $nodeData = $rawNode['data'] ?? [];
        $mergedConfig = $nodeDTO->getConfig();

        // Prepare job metadata with edge information and config.
        // Metadata contains design-time configuration:
        // - node_id: The workflow node ID
        // - node_type_id: The node type entity ID
        // - config: Merged parameters (defaults + user-configured values)
        // - node_data: Original node data for reference
        // - incoming_edges/outgoing_edges: Edge connections.
        $metadata = [
          'node_id' => $node_id,
          'node_type_id' => $node_type_id,
          'config' => $mergedConfig,
          'node_data' => $nodeData,
          'incoming_edges' => $edge_info[$node_id]['incoming'] ?? [],
          'outgoing_edges' => $edge_info[$node_id]['outgoing'] ?? [],
          // Round-0 stamp: every loop this node is inside, at round 0. Written
          // on every job, empty array included, so membership is decidable
          // without inferring it from the absence of a clone's metadata.
          LoopMap::JOB_METADATA_KEY => $loopMap->initialStampFor($node_id),
        ];

        // The author's per-instance rename (reserved `instanceTitle`) is what
        // the canvas shows and what names the node everywhere else it is
        // reported; `data.label` keeps the node *type*'s name for the
        // instance's whole life, so reading it alone labels every job after
        // the type rather than after the node.
        $instanceTitle = $mergedConfig[ReservedName::INSTANCE_TITLE] ?? NULL;
        $jobLabel = is_string($instanceTitle) && trim($instanceTitle) !== ''
          ? trim($instanceTitle)
          : ($nodeData['label'] ?? 'Job ' . $node_id);

        // Prepare job data (dependencies are added as entity references
        // when the job is created, once its upstream jobs exist).
        // input_data is initialized empty - it will be populated with
        // runtime inputs from upstream nodes during execution.
        // Jobs start in 'idle' status - they will be transitioned to 'pending'
        // when their dependencies are met and they are ready to run.
        $job_data = [
          'label' => $jobLabel,
          'bundle' => 'default',
          'metadata' => json_encode($metadata),
          'node_type_id' => $node_type_id,
          'status' => JobStatus::Idle->value,
          'priority' => $priority,
          'input_data' => json_encode([]),
          'output_data' => json_encode([]),
          'max_retries' => $this->getMaxRetriesForNode($rawNode),
        ];

        // The job's own record of which run it belongs to, set at creation so
        // no job ever exists without it (#3592398). Only a stored pipeline
        // has an entity id to point at; an in-memory run has none, and its
        // jobs are reached through the in-memory map instead.
        if ($pipeline instanceof EntityInterface) {
          $job_data['pipeline_id'] = $pipeline->id();
        }

        $planned_jobs[$node_id] = $job_data;
      }

      // Create every job with its dependencies already set, so each is
      // written once. A job's `depends_on` holds its upstream jobs' entity
      // ids, so the upstream jobs are created first: the dependency graph is
      // acyclic (validated above; loopback edges are not in it), so walking
      // it upstream-first always ends. A workflow whose nodes are listed
      // upstream-first, the usual case, gets its jobs in node order.
      // Nothing outside this run can see the jobs yet: they enter the job
      // list the poll reads with the pipeline save below.
      foreach (array_keys($planned_jobs) as $node_id) {
        $this->createJobAfterUpstream((string) $node_id, $planned_jobs, $dependency_graph, $job_storage, $node_to_job_map);
      }

      // List, return and announce the jobs in node order, whatever order they
      // were created in: the pipeline's job list and the returned array keep
      // the order they always had.
      foreach (array_keys($planned_jobs) as $node_id) {
        $node_id = (string) $node_id;
        $job = $node_to_job_map[$node_id] ?? NULL;

        // Add job to pipeline's job_id field.
        if (!$job instanceof FlowDropJobInterface) {
          continue;
        }
        $pipeline->addJob($job);

        $created_jobs[] = $job;

        // Dispatch job created event.
        $this->eventDispatcher->dispatch(new JobCreatedEvent(
          job: $job,
          pipelineId: $pipeline->id(),
          nodeId: $node_id,
          dependencies: $dependency_graph[$node_id] ?? [],
        ), JobCreatedEvent::NAME);

        $logger->info('Created job @job_id for node @node_id in pipeline @pipeline_id', [
          '@job_id' => $job->id(),
          '@node_id' => $node_id,
          '@pipeline_id' => $pipeline->id(),
        ]);
      }

      // Snapshot the loop map alongside the jobs it stamped, so the
      // orchestrator's round counters and any later membership question read
      // the extent as it was when this run's jobs were generated.
      $context = $pipeline->getExecutionContext();
      $context[LoopMap::CONTEXT_KEY] = $loopMap->toArray();
      $pipeline->setExecutionContext($context);

      // Save pipeline with all added jobs.
      $pipeline->save();

      // Dispatch pipeline jobs generated event.
      $this->eventDispatcher->dispatch(new PipelineJobsGeneratedEvent(
        pipeline: $pipeline,
        jobsCreated: count($created_jobs),
        jobIds: array_map(fn($job) => (string) $job->id(), $created_jobs),
      ), PipelineJobsGeneratedEvent::NAME);

      $logger->info('Successfully generated @count jobs for pipeline @id', [
        '@count' => count($created_jobs),
        '@id' => $pipeline->id(),
      ]);

      return $created_jobs;

    }
    catch (\Exception $e) {
      $logger->error('Failed to generate jobs for pipeline @id: @message', [
        '@id' => $pipeline->id(),
        '@message' => $e->getMessage(),
      ]);
      throw $e;
    }
  }

  /**
   * Creates a node's job after its upstream jobs, dependencies set, saved once.
   *
   * Walks the dependency graph upstream-first: every upstream node that has a
   * planned job is created (recursively) before this one, so its entity id
   * exists when this job's `depends_on` is filled. An upstream node without a
   * planned job — a note, a tool-only node, a trigger that did not fire —
   * adds no dependency, exactly as when the dependencies were written in a
   * second pass over saved jobs.
   *
   * @param string $node_id
   *   The node whose job to create.
   * @param array<string, array<string, mixed>> $planned_jobs
   *   Job values keyed by node id; only these nodes become jobs.
   * @param array<string, array<int, string>> $dependency_graph
   *   The validated, acyclic dependency graph (node id => upstream node ids).
   * @param \Drupal\Core\Entity\EntityStorageInterface $job_storage
   *   The job storage.
   * @param array<string, \Drupal\Core\Entity\EntityInterface> $node_to_job_map
   *   The jobs created so far, keyed by node id; this node's job and any
   *   upstream jobs it creates are added.
   * @param array<string, true> $in_progress
   *   Nodes whose creation is waiting on their upstream, to fail loudly
   *   rather than recurse forever should a cycle ever get past validation.
   *
   * @throws \RuntimeException
   *   If the walk meets a node already waiting on its upstream (a cycle).
   */
  private function createJobAfterUpstream(string $node_id, array $planned_jobs, array $dependency_graph, EntityStorageInterface $job_storage, array &$node_to_job_map, array $in_progress = []): void {
    if (isset($node_to_job_map[$node_id])) {
      return;
    }
    if (isset($in_progress[$node_id])) {
      throw new \RuntimeException('Circular dependency detected in workflow');
    }
    $in_progress[$node_id] = TRUE;

    $dependency_jobs = [];
    foreach ($dependency_graph[$node_id] ?? [] as $dependency_node_id) {
      if (!isset($planned_jobs[$dependency_node_id])) {
        continue;
      }
      $this->createJobAfterUpstream($dependency_node_id, $planned_jobs, $dependency_graph, $job_storage, $node_to_job_map, $in_progress);
      $dependency_jobs[] = $node_to_job_map[$dependency_node_id];
    }

    $job = $job_storage->create($planned_jobs[$node_id]);
    if ($job instanceof FlowDropJobInterface) {
      foreach ($dependency_jobs as $dependency_job) {
        if ($dependency_job instanceof FlowDropJobInterface) {
          $job->addDependentJob($dependency_job);
        }
      }
    }
    $job->save();
    $node_to_job_map[$node_id] = $job;
  }

  /**
   * Build detailed edge information for each node.
   *
   * This stores full edge details including sourceHandle and targetHandle,
   * which are needed to implement gateway nodes and trigger inputs.
   *
   * @param array<int, array<string, mixed>> $nodes
   *   The workflow nodes.
   * @param array<int, array<string, mixed>> $edges
   *   The workflow edges.
   *
   * @return array<string, array{incoming: array<int, array<string, mixed>>, outgoing: array<int, array<string, mixed>>}>
   *   Edge information keyed by node ID with 'incoming' and 'outgoing' arrays.
   */
  protected function buildEdgeInformation(array $nodes, array $edges): array {
    $edge_info = [];

    // Initialize empty edge arrays for all nodes.
    foreach ($nodes as $node) {
      $node_id = $node['id'] ?? NULL;
      if (!is_string($node_id)) {
        continue;
      }
      $edge_info[$node_id] = [
        'incoming' => [],
        'outgoing' => [],
      ];
    }

    // Process each edge.
    foreach ($edges as $edge) {
      $transportEdge = TransportEdge::fromArray($edge);
      $source_id = $transportEdge->getSource();
      $target_id = $transportEdge->getTarget();
      $source_handle = $transportEdge->getSourceHandle();
      $target_handle = $transportEdge->getTargetHandle();

      // Classify by reserved input ports (exact-suffix rules shared with
      // the compiler via EdgePortClassifier):
      // - Trigger inputs: {nodeId}-input-trigger.
      // - Loopback inputs: {nodeId}-input-loop_back (loop continuation;
      //   excluded from cycle detection, not regular dependencies).
      // - Tool inputs: {nodeId}-input-tool (tool supply; not dependencies,
      //   tool nodes are not jobs).
      $is_trigger = EdgePortClassifier::isTriggerTarget($target_handle);
      $is_loopback = EdgePortClassifier::isLoopbackTarget($target_handle);
      $is_tool = EdgePortClassifier::isToolEdge($transportEdge);

      // Extract the branch name from sourceHandle if present.
      // Format: {nodeId}-output-{branchName} (e.g., "node-123-output-True")
      // Branch names are used for gateway nodes (e.g., If-Else) that have
      // conditional outputs like "True", "False", "default".
      // The "trigger" output port is NOT a branch - it's a standard trigger
      // signal that doesn't require branch matching.
      $branch_name = '';
      $candidate_branch = EdgePortClassifier::portName($source_handle, 'output');
      if ($candidate_branch !== '' && $candidate_branch !== 'trigger') {
        $branch_name = $candidate_branch;
      }

      // The execution record owns the snake_case job-metadata serialisation;
      // building it once keeps the persisted key list in a single place.
      $executionEdge = new ExecutionEdge(
        source: $source_id,
        target: $target_id,
        sourceHandle: $source_handle,
        targetHandle: $target_handle,
        isTrigger: $is_trigger,
        isLoopback: $is_loopback,
        isTool: $is_tool,
        branchName: $branch_name,
        edgeId: $transportEdge->getId() !== '' ? $transportEdge->getId() : uniqid('edge_'),
      );

      // Store incoming edge for target node.
      if (isset($edge_info[$target_id])) {
        $edge_info[$target_id]['incoming'][] = $executionEdge->toMetadata();
      }

      // Store outgoing edge for source node.
      if (isset($edge_info[$source_id])) {
        $edge_info[$source_id]['outgoing'][] = $executionEdge->toMetadata();
      }
    }

    return $edge_info;
  }

  /**
   * Build dependency graph from workflow nodes and edges.
   *
   * This method excludes loopback edges from the dependency graph.
   * Loopback edges (targeting loop_back ports) are special edges that:
   * - Create intentional cycles for loop iteration.
   * - Should not be treated as regular dependencies.
   * - Are handled separately by the orchestrator for loop execution.
   *
   * @param array<int, array<string, mixed>> $nodes
   *   The workflow nodes.
   * @param array<int, array<string, mixed>> $edges
   *   The workflow edges.
   *
   * @return array<string, array<int, string>>
   *   Dependency graph where keys are node IDs and values are arrays of
   *   dependency node IDs.
   */
  protected function buildDependencyGraph(array $nodes, array $edges): array {
    $dependencies = [];

    // Initialize empty dependencies for all nodes.
    foreach ($nodes as $node) {
      $node_id = $node['id'] ?? NULL;
      if (!is_string($node_id)) {
        continue;
      }
      $dependencies[$node_id] = [];
    }

    // Build dependencies from edges.
    foreach ($edges as $edge) {
      $transportEdge = TransportEdge::fromArray($edge);
      $source_id = $transportEdge->getSource();
      $target_id = $transportEdge->getTarget();
      $target_handle = $transportEdge->getTargetHandle();

      // Skip loopback edges - they create intentional cycles for loops.
      // Loopback inputs have format: {nodeId}-input-loop_back.
      if (EdgePortClassifier::isLoopbackTarget($target_handle)) {
        continue;
      }

      // Skip tool edges - a consumer must not depend on its tools
      // "completing": tool nodes are not jobs, they execute inline via the
      // tool invoker when the consumer calls them.
      if (EdgePortClassifier::isToolEdge($transportEdge)) {
        continue;
      }

      // Target depends on source.
      if (isset($dependencies[$target_id])) {
        $dependencies[$target_id][] = $source_id;
      }
    }

    return $dependencies;
  }

  /**
   * Adds the tool-readiness dependencies the run's plan decided.
   *
   * A tool is READY once every node feeding one of its wired inputs has
   * completed; a consumer runs only when all its tools are ready. The plan
   * builder decided the set per consumer (ToolPlan::getWaitsFor(), loop-body
   * feeders already left out); here it becomes synthetic job dependencies,
   * never authored edges. A feeder that still turns out to depend on the
   * consumer in THIS map is skipped rather than allowed to form a cycle.
   *
   * A stamped plan that cannot be read fails the run: it was written by this
   * module, so an unreadable one is a bug or a downgrade, and scheduling
   * without the dependencies it carried would silently run the graph in an
   * order the author never saw.
   *
   * @param array<string, array<int, string>> $dependency_graph
   *   The dependency graph from the edges.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline, carrying the stamped tool plan (or none).
   *
   * @return array<string, array<int, string>>
   *   The augmented dependency graph.
   *
   * @throws \RuntimeException
   *   When the stamped plan is unreadable.
   */
  protected function addToolReadinessDependencies(array $dependency_graph, FlowDropPipelineRuntimeInterface $pipeline): array {
    $stored = $pipeline->getToolPlan();
    if ($stored === NULL) {
      return $dependency_graph;
    }
    try {
      $plan = ToolPlan::fromArray($stored);
    }
    catch (\InvalidArgumentException $e) {
      throw new \RuntimeException(sprintf('Pipeline %s carries an unreadable tool plan: %s', (string) $pipeline->id(), $e->getMessage()), 0, $e);
    }

    foreach ($plan->consumerIds() as $consumerId) {
      if (!isset($dependency_graph[$consumerId])) {
        continue;
      }
      foreach ($plan->getWaitsFor($consumerId) as $sourceId) {
        if ($sourceId === $consumerId
          || !isset($dependency_graph[$sourceId])
          || in_array($sourceId, $dependency_graph[$consumerId], TRUE)
          || $this->dependsOn($dependency_graph, $sourceId, $consumerId)) {
          continue;
        }
        $dependency_graph[$consumerId][] = $sourceId;
      }
    }
    return $dependency_graph;
  }

  /**
   * Whether a node transitively depends on another.
   *
   * @param array<string, array<int, string>> $dependency_graph
   *   The dependency graph (node id => ids it depends on).
   * @param string $nodeId
   *   The node whose ancestry is walked.
   * @param string $ancestorId
   *   The node looked for among its dependencies.
   *
   * @return bool
   *   TRUE when $ancestorId is reachable walking $nodeId's dependencies.
   */
  private function dependsOn(array $dependency_graph, string $nodeId, string $ancestorId): bool {
    $seen = [];
    $queue = [$nodeId];
    while ($queue !== []) {
      $current = array_shift($queue);
      foreach ($dependency_graph[$current] ?? [] as $dependency) {
        if ($dependency === $ancestorId) {
          return TRUE;
        }
        if (!isset($seen[$dependency])) {
          $seen[$dependency] = TRUE;
          $queue[] = $dependency;
        }
      }
    }
    return FALSE;
  }

  /**
   * Validate dependency graph for cycles.
   *
   * @param array<string, array<int, string>> $dependency_graph
   *   The dependency graph to validate.
   *
   * @throws \RuntimeException
   *   If a cycle is detected.
   */
  protected function validateDependencyGraph(array $dependency_graph): void {
    $visited = [];
    $rec_stack = [];

    foreach (array_keys($dependency_graph) as $node_id) {
      if (!isset($visited[$node_id])) {
        if ($this->hasCycleDfs($dependency_graph, $node_id, $visited, $rec_stack)) {
          throw new \RuntimeException('Circular dependency detected in workflow');
        }
      }
    }
  }

  /**
   * Depth-first search to detect cycles.
   *
   * @param array<string, array<int, string>> $dependency_graph
   *   The dependency graph.
   * @param string $node_id
   *   Current node ID.
   * @param array<string, bool> $visited
   *   Visited nodes tracker.
   * @param array<string, bool> $rec_stack
   *   Recursion stack tracker.
   *
   * @return bool
   *   TRUE if cycle is detected.
   */
  protected function hasCycleDfs(array $dependency_graph, string $node_id, array &$visited, array &$rec_stack): bool {
    $visited[$node_id] = TRUE;
    $rec_stack[$node_id] = TRUE;

    // Check all dependencies (reverse direction for cycle detection)
    foreach ($dependency_graph as $target_id => $dependencies) {
      if (in_array($node_id, $dependencies, TRUE)) {
        if (!isset($visited[$target_id])) {
          if ($this->hasCycleDfs($dependency_graph, $target_id, $visited, $rec_stack)) {
            return TRUE;
          }
        }
        elseif (isset($rec_stack[$target_id]) && $rec_stack[$target_id]) {
          return TRUE;
        }
      }
    }

    $rec_stack[$node_id] = FALSE;
    return FALSE;
  }

  /**
   * Calculate execution order using topological sort.
   *
   * The graph holds one entry per edge, so a node wired to the same upstream
   * node twice (two ports, or a data edge plus a trigger edge) lists that
   * node twice. In-degree counts distinct upstream nodes, because dequeuing
   * an upstream node releases each node depending on it once: counting every
   * entry would leave such a node, and everything downstream of it, without
   * an order (#3592462).
   *
   * @param array<string, array<int, string>> $dependency_graph
   *   The dependency graph.
   *
   * @return array<string, int>
   *   Execution order where keys are node IDs and values are order indices.
   */
  protected function calculateExecutionOrder(array $dependency_graph): array {
    $in_degree = [];
    $execution_order = [];
    $order_index = 0;

    // Calculate in-degree for each node: its distinct upstream nodes.
    foreach (array_keys($dependency_graph) as $node_id) {
      $in_degree[$node_id] = count(array_unique($dependency_graph[$node_id]));
    }

    // Queue nodes with no dependencies.
    $queue = [];
    foreach ($in_degree as $node_id => $degree) {
      if ($degree === 0) {
        $queue[] = $node_id;
      }
    }

    // Process nodes in topological order.
    while (!empty($queue)) {
      $current_node = array_shift($queue);
      $execution_order[$current_node] = $order_index++;

      // Reduce in-degree for nodes that depend on current node.
      foreach ($dependency_graph as $node_id => $dependencies) {
        if (in_array($current_node, $dependencies, TRUE)) {
          $in_degree[$node_id]--;
          if ($in_degree[$node_id] === 0) {
            $queue[] = $node_id;
          }
        }
      }
    }

    return $execution_order;
  }

  /**
   * Calculate job priority based on execution order and dependencies.
   *
   * @param string $node_id
   *   The node ID.
   * @param array<string, int> $execution_order
   *   The execution order.
   * @param array<string, array<int, string>> $dependency_graph
   *   The dependency graph.
   *
   * @return int
   *   The calculated priority (lower number = higher priority).
   */
  protected function calculateJobPriority(string $node_id, array $execution_order, array $dependency_graph): int {
    $base_priority = ($execution_order[$node_id] ?? 1000) * 10;

    // Adjust priority based on number of dependencies.
    $dependency_count = count($dependency_graph[$node_id] ?? []);
    $dependency_adjustment = $dependency_count * 5;

    return $base_priority + $dependency_adjustment;
  }

  /**
   * Get the executor plugin ID for a node.
   *
   * @param array<string, mixed> $node
   *   The workflow node.
   *
   * @return string
   *   The executor plugin ID.
   */
  protected function getExecutorPluginIdForNode(array $node): string {
    $node_type_id = NodeAnchor::read($node) ?: 'unknown';

    // Try to load the node type entity to get the executor plugin.
    $node_type = $this->entityTypeManager->getStorage('flowdrop_node_type')->load($node_type_id);

    if ($node_type instanceof FlowDropNodeTypeInterface && $node_type->getExecutorPlugin()) {
      return $node_type->getExecutorPlugin();
    }

    // Fall back to a default or throw exception.
    throw new WorkflowExecutionException(
      "No executor plugin ID found for node type: $node_type_id"
    );
  }

  /**
   * Get max retries for a node based on its configuration.
   *
   * @param array<string, mixed> $node
   *   The workflow node.
   *
   * @return int
   *   The maximum number of retries.
   */
  protected function getMaxRetriesForNode(array $node): int {
    // Read the injected `maxRetries` reserved config property (see
    // ReservedName::MAX_RETRIES / NodeMetadataResolver). The snake_case
    // `max_retries` is tolerated as a fallback for hand-authored config.
    $data = $node['data'] ?? [];
    $config = is_array($data) ? ($data['config'] ?? []) : [];
    $config = is_array($config) ? $config : [];
    $value = $config[ReservedName::MAX_RETRIES] ?? $config['max_retries'] ?? NULL;
    if (is_numeric($value)) {
      return max(0, (int) $value);
    }

    // Retry is opt-in: by default a node is not retried.
    return 0;
  }

  /**
   * Get ready jobs for a pipeline (jobs whose dependencies are completed).
   *
   * Jobs follow this status lifecycle:
   * - idle: Job is created but not yet ready to run (dependencies not met).
   * - pending: Job is ready to run (all dependencies met).
   * - running: Job is currently executing.
   * - completed/failed/cancelled/skipped: Terminal states.
   *
   * This method finds idle jobs whose dependencies are met and transitions
   * them to 'pending' status, then returns all pending jobs.
   *
   * The returned set is built from ONE read of the pipeline's job list: the
   * jobs promoted in this call plus the jobs that list already showed as
   * pending. It is never re-read from storage after the promotion saves.
   * Reading it back looked equivalent and was not: another request loading
   * the same jobs (an admin page, a Playground poll) can write a copy it read
   * before the save into the entity cache after the save's own invalidation,
   * and the read-back then returns the job as still idle. The promoted job
   * was saved as pending, yet the pass that promoted it never got it back,
   * so the engine saw an empty set and stopped while the job sat ready
   * (#3592444). The one-list rule closes that window on this side; a stale
   * read that lands before a pass is defeated by the engines' per-pass
   * reload, which invalidates the whole job cache first.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline.
   *
   * @return array<int, \Drupal\flowdrop_job\FlowDropJobInterface>
   *   Array of ready job entities (jobs in 'pending' status).
   */
  public function getReadyJobs(FlowDropPipelineRuntimeInterface $pipeline): array {
    $logger = $this->loggerFactory->get('flowdrop_pipeline');

    $completed_jobs_map = $this->completedJobsByNode($pipeline);
    $error_routed_jobs_map = $this->errorRoutedJobsByNode($pipeline);
    $latest_job_ids = $this->latestJobIdsByNode($pipeline);

    // One read. An idle job whose dependencies are met is promoted, saved and
    // kept; a job already pending is kept as it is; everything else is left
    // untouched. See the method doc for why the pending set must not be
    // re-read from storage after the saves.
    $pending_jobs = [];
    foreach ($pipeline->getJobs() as $job) {
      $status = $job->getStatus();
      if ($status === JobStatus::Pending->value) {
        $pending_jobs[] = $job;
        continue;
      }
      if ($status !== JobStatus::Idle->value) {
        continue;
      }
      if ($this->areJobDependenciesMet($job, $completed_jobs_map, $latest_job_ids, $error_routed_jobs_map, (string) $pipeline->id())) {
        $logger->debug('Transitioning job @job_id (@label) from idle to pending', [
          '@job_id' => $job->id(),
          '@label' => $job->label(),
        ]);
        $job->markAsPending();
        $job->save();
        $pending_jobs[] = $job;
      }
    }

    // Sort by priority (lower number = higher priority).
    usort($pending_jobs, function ($a, $b) {
      return $a->getPriority() <=> $b->getPriority();
    });

    return $pending_jobs;
  }

  /**
   * The newest COMPLETED job per node.
   *
   * A node can have several jobs in a loop (one per round) — the newest one is
   * picked explicitly rather than by relying on iteration order.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline.
   *
   * @return array<string, \Drupal\flowdrop_job\FlowDropJobInterface>
   *   Newest completed job, keyed by node id.
   */
  protected function completedJobsByNode(FlowDropPipelineRuntimeInterface $pipeline): array {
    $map = [];
    foreach ($pipeline->getJobsByStatus(JobStatus::Completed->value) as $job) {
      $existing = $map[$job->getNodeId()] ?? NULL;
      if ($existing === NULL || (int) $job->id() > (int) $existing->id()) {
        $map[$job->getNodeId()] = $job;
      }
    }
    return $map;
  }

  /**
   * The newest "handled failure" job per node.
   *
   * A job marked FAILED that carries the `error_routed` flag had its failure
   * routed down an error edge. These satisfy incoming error edges the same way
   * a COMPLETED job satisfies a data edge.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline.
   *
   * @return array<string, \Drupal\flowdrop_job\FlowDropJobInterface>
   *   Newest FAILED + `error_routed` job, keyed by node id.
   */
  protected function errorRoutedJobsByNode(FlowDropPipelineRuntimeInterface $pipeline): array {
    $map = [];
    foreach ($pipeline->getJobsByStatus(JobStatus::Failed->value) as $job) {
      if (($job->getMetadata()['error_routed'] ?? FALSE) !== TRUE) {
        continue;
      }
      $existing = $map[$job->getNodeId()] ?? NULL;
      if ($existing === NULL || (int) $job->id() > (int) $existing->id()) {
        $map[$job->getNodeId()] = $job;
      }
    }
    return $map;
  }

  /**
   * The newest job id per node, across ALL statuses.
   *
   * A completed job gates control flow only while it is the node's newest job:
   * once a newer job for the same node is in flight (a loop-round clone), the
   * old branch decision is stale and must not satisfy trigger edges or branch
   * gates of the new round.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline.
   *
   * @return array<string, int>
   *   Newest job entity id, keyed by node id.
   */
  protected function latestJobIdsByNode(FlowDropPipelineRuntimeInterface $pipeline): array {
    $latest = [];
    foreach ($pipeline->getJobs() as $job) {
      $node_id = $job->getNodeId();
      $latest[$node_id] = max($latest[$node_id] ?? 0, (int) $job->id());
    }
    return $latest;
  }

  /**
   * Check if a job's dependencies are met.
   *
   * This method implements support for:
   * - Gateway nodes (e.g., IfElse) with conditional branches
   * - Trigger inputs that control execution flow
   * - Regular data inputs.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job to check.
   * @param array<string, \Drupal\flowdrop_job\FlowDropJobInterface> $completed_jobs_map
   *   Map of completed node IDs to job entities (newest completed per node).
   * @param array<string, int> $latest_job_ids
   *   Newest job entity id per node ID, across all statuses.
   * @param array<string, \Drupal\flowdrop_job\FlowDropJobInterface> $error_routed_jobs_map
   *   Map of node IDs to their newest FAILED+`error_routed` job. These satisfy
   *   incoming error edges (a node's failure was routed to a handler).
   * @param string $pipeline_id
   *   The pipeline id, for cross-iteration stale-read log messages only.
   *
   * @return bool
   *   TRUE if all dependencies are met.
   */
  protected function areJobDependenciesMet(FlowDropJobInterface $job, array $completed_jobs_map, array $latest_job_ids = [], array $error_routed_jobs_map = [], string $pipeline_id = ''): bool {
    $logger = $this->loggerFactory->get('flowdrop_pipeline');
    $dependent_jobs = $job->getDependentJobs();

    if (empty($dependent_jobs)) {
      // No dependencies - job is ready to run.
      return TRUE;
    }

    $classified = $this->classifyIncomingEdges($job);
    $trigger_edges = $classified['trigger'];
    $data_edges = $classified['data'];
    $loopback_edges = $classified['loopback'];
    $error_edges = $classified['error'];

    $logger->debug('Checking dependencies for job @job_id (@label): @trigger_count trigger, @data_count data, @loopback_count loopback, @error_count error edges', [
      '@job_id' => $job->id(),
      '@label' => $job->label(),
      '@trigger_count' => count($trigger_edges),
      '@data_count' => count($data_edges),
      '@loopback_count' => count($loopback_edges),
      '@error_count' => count($error_edges),
    ]);

    // RULE: An incoming error edge activates an error handler as soon as its
    // source node has failed and routed its error here (FAILED + error_routed),
    // mirroring trigger OR-semantics. This is checked before the trigger/data
    // rules so a node reachable from BOTH a success path and an error path
    // runs on whichever fires first.
    if (!empty($error_edges)) {
      foreach ($error_edges as $error_edge) {
        $source_node_id = $error_edge->getSource();
        $source_job = $error_routed_jobs_map[$source_node_id] ?? NULL;
        if ($source_job === NULL) {
          continue;
        }
        // A stale source (a newer job for the node is already in flight)
        // cannot satisfy the edge — same rule as trigger/branch gating.
        if (!$this->isNewestJobForNode($source_job, $latest_job_ids)) {
          continue;
        }
        // The per-iteration staleness barrier, on error edges. The check above
        // only asks whether a NEWER job for the source node exists; it says
        // nothing about which round produced the failure that is about to fire
        // this handler. Inside a loop the round-N wavefront crosses the body
        // one node at a time, so a failure routed in round N−1 is still that
        // node's newest job for as long as the wavefront has not reached it,
        // and would re-activate a handler that already handled it.
        //
        // Bounded by shared-loop membership, exactly as on the data path: a
        // source outside every loop the consumer is in has no later round to
        // wait for, so its routed failure keeps satisfying forever. There is
        // no new failure mode here — an error edge that stops being satisfied
        // simply leaves the consumer idle, and the end-of-run skip sweep
        // collects it, which is what an unfired error path already does.
        if (LoopRound::isBehind(
          $source_job->getMetadataValue(LoopMap::JOB_METADATA_KEY),
          $job->getMetadataValue(LoopMap::JOB_METADATA_KEY),
        )) {
          $logger->debug('Error edge not satisfied for job @job_id: source @source routed its failure a round behind this consumer', [
            '@job_id' => $job->id(),
            '@source' => $source_node_id,
          ]);
          continue;
        }
        $logger->info('Error edge satisfied for job @job_id (@label): source @source routed its failure here', [
          '@job_id' => $job->id(),
          '@label' => $job->label(),
          '@source' => $source_node_id,
        ]);
        return TRUE;
      }

      // A pure error handler (only error edges) whose source has not failed-
      // and-routed is not ready. With additional trigger/data edges, fall
      // through so the success path can still activate it.
      if (empty($trigger_edges) && empty($data_edges)) {
        $logger->debug('Job @job_id (@label) NOT ready: no error edge satisfied', [
          '@job_id' => $job->id(),
          '@label' => $job->label(),
        ]);
        return FALSE;
      }
    }

    // RULE: If a job has trigger inputs, ONLY triggers control execution.
    // Data edges are for fetching data, not for execution flow.
    if (!empty($trigger_edges)) {
      $logger->debug('Job @job_id has trigger inputs - checking ONLY triggers for execution', [
        '@job_id' => $job->id(),
      ]);

      $any_trigger_satisfied = FALSE;

      foreach ($trigger_edges as $trigger_edge) {
        $source_node_id = $trigger_edge->getSource();
        $branch_name = $trigger_edge->getBranchName();

        // Check if source node is completed.
        if (!isset($completed_jobs_map[$source_node_id])) {
          // Source not completed, this trigger not satisfied.
          $logger->debug('Trigger not satisfied for job @job_id: source @source not completed', [
            '@job_id' => $job->id(),
            '@source' => $source_node_id,
          ]);
          continue;
        }

        $source_job = $completed_jobs_map[$source_node_id];

        // A stale source cannot satisfy a trigger: when a newer job for the
        // source node is already in flight (a loop-iteration clone), the
        // completed job carries the PREVIOUS iteration's branch decision.
        // Treat it as not-completed — the consumer waits for the in-flight
        // job of its own iteration. Out-of-loop sources never have newer
        // jobs, so their (final) decision keeps satisfying triggers.
        if (!$this->isNewestJobForNode($source_job, $latest_job_ids)) {
          $logger->debug('Trigger not satisfied for job @job_id: source @source completed job is stale (newer job in flight)', [
            '@job_id' => $job->id(),
            '@source' => $source_node_id,
          ]);
          continue;
        }

        // The per-iteration staleness barrier, on trigger edges. The check
        // above catches a source the wavefront has ALREADY re-dispatched — a
        // newer job exists — but not the far commoner case inside a loop,
        // where the consumer's round-N job has been minted and the trigger
        // source has simply not been re-dispatched yet. Its round-(N−1)
        // completion is still its newest job, and firing on it runs the
        // consumer on the PREVIOUS round's routing decision.
        //
        // Bounded by shared-loop membership, exactly as on the data path: an
        // out-of-loop trigger source never gets a later round, so its decision
        // must keep firing or the loop deadlocks. Nothing fails here — a
        // consumer whose triggers all stop satisfying stays idle and is
        // collected by the end-of-run skip sweep, which is precisely the
        // "the node was not meant to run this round" outcome.
        if (LoopRound::isBehind(
          $source_job->getMetadataValue(LoopMap::JOB_METADATA_KEY),
          $job->getMetadataValue(LoopMap::JOB_METADATA_KEY),
        )) {
          $logger->debug('Trigger not satisfied for job @job_id: source @source completed a round behind this consumer', [
            '@job_id' => $job->id(),
            '@source' => $source_node_id,
          ]);
          continue;
        }

        // Gate on branch membership, by the same rule the data path uses. An
        // unnamed port, a source that declares no branches, and a value port
        // that merely shares a branch's name all satisfy — see
        // BranchActivation, which owns those three cases.
        $trigger_output = $source_job->getOutputData();
        // Resolved only for a branch-emitting source: an ordinary node's
        // trigger is satisfied without ever consulting a branch set.
        $trigger_branches = BranchActivation::declaresBranches($trigger_output)
          ? self::declaredBranchesFor($source_job)
          : NULL;

        if (BranchActivation::isActive($branch_name, $trigger_output, $trigger_branches)) {
          $logger->info('Trigger satisfied for job @job_id (@label): branch @branch is active', [
            '@job_id' => $job->id(),
            '@label' => $job->label(),
            '@branch' => $branch_name !== '' ? $branch_name : '(none required)',
          ]);
          $any_trigger_satisfied = TRUE;
          break;
        }

        $logger->debug('Trigger not satisfied for job @job_id: branch @branch is not active', [
          '@job_id' => $job->id(),
          '@branch' => $branch_name,
        ]);
      }

      // If no trigger is satisfied, job is not ready.
      if (!$any_trigger_satisfied) {
        $logger->info('Job @job_id (@label) NOT ready: no triggers satisfied', [
          '@job_id' => $job->id(),
          '@label' => $job->label(),
        ]);
        return FALSE;
      }

      // Trigger satisfied - job is ready!
      // Data edges are ignored for execution flow when triggers are present.
      $logger->info('Job @job_id (@label) is READY to execute (trigger satisfied)', [
        '@job_id' => $job->id(),
        '@label' => $job->label(),
      ]);
      return TRUE;
    }

    // No triggers - use port-aware dependency checking.
    //
    // DATA DEPENDENCY RULES:
    // - Multiple edges → SAME port:   OR logic (any one source is enough)
    // - Multiple edges → DIFFERENT ports: AND logic (all ports must have data)
    //
    // This allows branching workflows where only one branch executes,
    // but both branches connect to the same downstream input port.
    $logger->debug('Job @job_id has NO triggers - checking port-aware data dependencies', [
      '@job_id' => $job->id(),
    ]);

    // If no data edges remain after filtering (only loopback edges existed),
    // fall back to traditional dependency checking using dependent_jobs.
    // This ensures we still respect the dependency graph even when all edges
    // are loopback type.
    if (empty($data_edges)) {
      $logger->debug('Job @job_id has no data edges - falling back to dependent_jobs check', [
        '@job_id' => $job->id(),
      ]);

      foreach ($dependent_jobs as $dependent_job) {
        $dependency_node_id = $dependent_job->getNodeId();

        if (!isset($completed_jobs_map[$dependency_node_id])) {
          $logger->debug('Dependency not met for job @job_id: @dep_node_id not completed', [
            '@job_id' => $job->id(),
            '@dep_node_id' => $dependency_node_id,
          ]);
          return FALSE;
        }
      }

      $logger->info('Job @job_id (@label) is READY to execute (all dependent jobs completed)', [
        '@job_id' => $job->id(),
        '@label' => $job->label(),
      ]);
      return TRUE;
    }

    $edgesByTargetPort = $this->groupDataEdgesByPort($data_edges);

    $logger->debug('Job @job_id has @port_count unique target ports with data edges', [
      '@job_id' => $job->id(),
      '@port_count' => count($edgesByTargetPort),
    ]);

    // For each port, at least ONE source must be completed (OR within port).
    // All ports must have at least one completed source (AND across ports).
    foreach ($edgesByTargetPort as $targetPort => $portEdges) {
      $anySourceCompleted = FALSE;
      $sourceNodes = [];

      foreach ($portEdges as $edge) {
        $sourceNodeId = $edge->getSource();
        $sourceNodes[] = $sourceNodeId;

        if (!$this->dataEdgeIsSatisfied($edge, $job, $completed_jobs_map, $latest_job_ids)) {
          $logger->debug('Port @port on job @job_id: source @source does not satisfy the edge', [
            '@port' => $targetPort,
            '@job_id' => $job->id(),
            '@source' => $sourceNodeId,
          ]);
          continue;
        }

        $anySourceCompleted = TRUE;
        $logger->debug('Port @port on job @job_id: source @source is COMPLETED', [
          '@port' => $targetPort,
          '@job_id' => $job->id(),
          '@source' => $sourceNodeId,
        ]);
        // Observability floor for the staleness the barrier above cannot see,
        // across BR-6's three cases: (1) a trigger-driven consumer, whose
        // data ports readiness never evaluates at all; (2) a pipeline whose
        // jobs predate the `loops` stamp; and (3) a source that shares no
        // loop with the consumer, where the older value is delivered on
        // purpose (SG-19's anti-deadlock arm) — logged at `debug`, not
        // `warning`, unlike (1) and (2). Where both stamps are readable and
        // share a loop, the barrier has already gated the edge and this
        // never fires.
        $this->logCrossIterationDataRead($pipeline_id, $job, $completed_jobs_map[$sourceNodeId]);
        // Found at least one completed source for this port - that's enough!
        break;
      }

      if (!$anySourceCompleted) {
        $logger->debug('Port @port on job @job_id has NO completed sources. Sources: @sources', [
          '@port' => $targetPort,
          '@job_id' => $job->id(),
          '@sources' => implode(', ', $sourceNodes),
        ]);
        return FALSE;
      }
    }

    // All ports have at least one completed source!
    $logger->info('Job @job_id (@label) is READY to execute (all ports have data - port-aware OR logic)', [
      '@job_id' => $job->id(),
      '@label' => $job->label(),
    ]);
    return TRUE;
  }

  /**
   * Splits a job's incoming edges into the four classes readiness reasons over.
   *
   * Loopback edges are excluded from dependency checking because they carry
   * data only AFTER the loop body executes. Tool edges are dropped entirely:
   * tool nodes are not jobs (they execute inline via the tool invoker), so they
   * can never appear in the completed map and must not gate readiness — the
   * classifier fallback covers jobs generated before the `is_tool` flag
   * existed. Error edges are recognised first so a node-error path is never
   * mistaken for an ordinary data dependency.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job whose `incoming_edges` metadata is read.
   *
   * @return array{trigger: list<\Drupal\flowdrop\DTO\ExecutionEdge>, data: list<\Drupal\flowdrop\DTO\ExecutionEdge>, loopback: list<\Drupal\flowdrop\DTO\ExecutionEdge>, error: list<\Drupal\flowdrop\DTO\ExecutionEdge>}
   *   The classified edges, hydrated into typed execution records so the
   *   gating logic reads getters rather than raw snake_case keys.
   */
  protected function classifyIncomingEdges(FlowDropJobInterface $job): array {
    $raw_incoming_edges = $job->getMetadata()['incoming_edges'] ?? [];
    /** @var list<array<string, mixed>> $edge_rows */
    $edge_rows = array_values(array_filter(is_array($raw_incoming_edges) ? $raw_incoming_edges : [], 'is_array'));

    $classified = ['trigger' => [], 'data' => [], 'loopback' => [], 'error' => []];
    foreach ($edge_rows as $row) {
      $edge = ExecutionEdge::fromMetadata($row);
      if (EdgePortClassifier::isErrorEdge($edge)) {
        $classified['error'][] = $edge;
      }
      elseif ($edge->isLoopback()) {
        $classified['loopback'][] = $edge;
      }
      elseif ($edge->isTool()
        || EdgePortClassifier::isToolTarget($edge->getTargetHandle())) {
        continue;
      }
      elseif ($edge->isTrigger()) {
        $classified['trigger'][] = $edge;
      }
      else {
        $classified['data'][] = $edge;
      }
    }

    return $classified;
  }

  /**
   * Groups data edges by the input port they land on.
   *
   * @param list<\Drupal\flowdrop\DTO\ExecutionEdge> $data_edges
   *   The data edges.
   *
   * @return array<string, list<\Drupal\flowdrop\DTO\ExecutionEdge>>
   *   Edges keyed by target port name, falling back to the full handle when
   *   the port name cannot be parsed out of it.
   */
  protected function groupDataEdgesByPort(array $data_edges): array {
    $byPort = [];
    foreach ($data_edges as $edge) {
      $targetHandle = $edge->getTargetHandle();
      $targetPort = $this->extractPortNameFromHandle($targetHandle, 'input') ?? $targetHandle;
      $byPort[$targetPort][] = $edge;
    }
    return $byPort;
  }

  /**
   * Whether one data edge is satisfied for a given consumer job right now.
   *
   * Three gates, all of which must pass:
   * - the source node has a COMPLETED job;
   * - the edge's branch (if any) is active on that job's decision;
   * - the per-iteration staleness barrier (Clause 1). A completed source that
   *   shares a loop with this consumer and is a round behind it did not produce
   *   this round's value: the round-N wavefront simply has not reached it yet,
   *   because StateGraph mints jobs on dispatch rather than from a plan for the
   *   round. Delivering it anyway is how a consumer with two or more
   *   re-executing inputs comes to run on a MIX of rounds — round N on one
   *   port, round N−1 on another — with every downstream artefact, an
   *   operator's confirmation prompt included, rendering as coherent.
   *
   * The bound on that last gate is shared-loop membership, and it is what keeps
   * it from deadlocking: a source outside every loop the consumer is in has no
   * later round to wait for, so it is never gated.
   *
   * @param \Drupal\flowdrop\DTO\ExecutionEdge $edge
   *   The data edge.
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The consumer job.
   * @param array<string, \Drupal\flowdrop_job\FlowDropJobInterface> $completed_jobs_map
   *   Newest completed job per node id.
   * @param array<string, int> $latest_job_ids
   *   Newest job entity id per node id, across all statuses.
   *
   * @return bool
   *   TRUE when the edge delivers a value for this consumer's round.
   */
  protected function dataEdgeIsSatisfied(ExecutionEdge $edge, FlowDropJobInterface $job, array $completed_jobs_map, array $latest_job_ids): bool {
    $source_job = $completed_jobs_map[$edge->getSource()] ?? NULL;
    if ($source_job === NULL) {
      return FALSE;
    }
    if (!$this->isEdgeBranchActive($edge, $completed_jobs_map, $latest_job_ids)) {
      return FALSE;
    }
    return !LoopRound::isBehind(
      $source_job->getMetadataValue(LoopMap::JOB_METADATA_KEY),
      $job->getMetadataValue(LoopMap::JOB_METADATA_KEY),
    );
  }

  /**
   * Whether a data edge is unsatisfied SPECIFICALLY because of Clause 1.
   *
   * The precondition for Clause 2, and the line between the two outcomes BR-7
   * separates. An edge whose source has a completed, branch-active job that is
   * only held back by the round comparison is a port the node WAS meant to fill
   * and now cannot: the value exists, it is simply from the wrong round. An
   * edge that is unsatisfied for any older reason — the source never ran, or a
   * gateway routed away from it in a round nobody is waiting on — means the
   * node was not meant to run, and has always terminated through the end-of-run
   * skip sweep. Clause 2 must not convert that second case into a failure.
   *
   * @param \Drupal\flowdrop\DTO\ExecutionEdge $edge
   *   The data edge.
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The consumer job.
   * @param array<string, \Drupal\flowdrop_job\FlowDropJobInterface> $completed_jobs_map
   *   Newest completed job per node id.
   * @param array<string, int> $latest_job_ids
   *   Newest job entity id per node id, across all statuses.
   *
   * @return bool
   *   TRUE when the round comparison is the only thing stopping this edge.
   */
  protected function dataEdgeIsRoundGated(ExecutionEdge $edge, FlowDropJobInterface $job, array $completed_jobs_map, array $latest_job_ids): bool {
    $source_job = $completed_jobs_map[$edge->getSource()] ?? NULL;
    if ($source_job === NULL
      || !$this->isEdgeBranchActive($edge, $completed_jobs_map, $latest_job_ids)) {
      return FALSE;
    }
    return LoopRound::isBehind(
      $source_job->getMetadataValue(LoopMap::JOB_METADATA_KEY),
      $job->getMetadataValue(LoopMap::JOB_METADATA_KEY),
    );
  }

  /**
   * Jobs whose data port can never be filled in the round they are waiting for.
   *
   * Clause 2 of the per-iteration staleness barrier, and the reason Clause 1
   * cannot hang. Clause 1 stops a round-behind source satisfying a data edge;
   * on its own that means a consumer whose in-loop source was routed away from
   * by a gateway waits for a round-N value that no longer has a producer, until
   * the run's budget pause. This method turns that wait into a determinate
   * verdict as soon as the fact is known.
   *
   * The test is liveness over the snapshotted forward graph: the gate stops
   * waiting when no job still `idle`, `pending` or `running` can REACH the
   * source node ({@see \Drupal\flowdrop\DTO\LoopMap::ancestorsOf()}, which
   * includes the source itself — an idle job for the source node is the first
   * thing that could still produce its result). The loop head is an ancestor of
   * everything in its own body, so a live head job correctly holds the barrier
   * up across a re-entry.
   *
   * The liveness set is restricted to jobs whose `loops` stamp is NOT behind
   * the consumer's, by the same comparison Clause 1 uses. Without that
   * restriction an abandoned `idle` job from an older round would satisfy
   * "something live can reach the source" forever and the barrier would hang —
   * reintroducing exactly what this clause exists to prevent.
   *
   * Deliberately narrow, because a premature verdict fails a workflow that was
   * doing nothing wrong. Four restrictions, each load-bearing:
   *
   * - Only a job with data edges and NO trigger or error edges. A
   *   trigger-driven consumer's data ports are never evaluated at readiness at
   *   all (DATA-4), and an error edge can still be satisfied by a failure that
   *   has not happened yet.
   * - Only a port on which EVERY source shares a loop with the consumer. A
   *   port with even one out-of-loop source is not governed by Clause 1: that
   *   source has no later round to wait for, so nothing here could unblock it.
   * - Only a port that Clause 1 ACTUALLY GATED — at least one of its edges has
   *   a completed, branch-active source held back by nothing but the round
   *   comparison ({@see ::dataEdgeIsRoundGated()}). Without this the verdict
   *   would also fire on a port whose source was simply never dispatched,
   *   which has always been a skip and not a failure (BR-7), and Clause 2
   *   would silently become a general unfillable-port rule.
   * - Only when the snapshot actually carries the ancestor set. A pipeline
   *   generated before it existed keeps the behaviour it was launched with.
   *
   * It is a sibling of, not a change to, {@see ::getReadyJobs()}: that method's
   * return value is consumed by several `!empty(...)` "is there more work"
   * checks and passes through a storage interface, so a tri-state return would
   * break callers silently. The verdict is REPORTED here and routed by the
   * orchestrator, because marking a job FAILED + `error_routed` lives in
   * flowdrop_runtime and pipeline cannot call up into it.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline.
   *
   * @return list<array{job: \Drupal\flowdrop_job\FlowDropJobInterface, reason: string}>
   *   One entry per idle job whose verdict has been reached, carrying the job
   *   and the author-facing reason naming the port, the round and the source.
   */
  public function getUnsatisfiableJobs(FlowDropPipelineRuntimeInterface $pipeline): array {
    $context = $pipeline->getExecutionContext();
    $loopMap = LoopMap::fromArray($context[LoopMap::CONTEXT_KEY] ?? NULL);
    if ($loopMap->isEmpty()) {
      // No loops, no rounds, nothing for Clause 1 to have gated.
      return [];
    }

    $idle_jobs = $pipeline->getJobsByStatus(JobStatus::Idle->value);
    if ($idle_jobs === []) {
      return [];
    }

    $live_jobs = array_values(array_merge(
      $idle_jobs,
      $pipeline->getJobsByStatus(JobStatus::Pending->value),
      $pipeline->getJobsByStatus(JobStatus::Running->value),
    ));
    $completed_jobs_map = $this->completedJobsByNode($pipeline);
    $latest_job_ids = $this->latestJobIdsByNode($pipeline);
    $newest_jobs_map = [];
    foreach ($pipeline->getJobs() as $job) {
      $existing = $newest_jobs_map[$job->getNodeId()] ?? NULL;
      if ($existing === NULL || (int) $job->id() > (int) $existing->id()) {
        $newest_jobs_map[$job->getNodeId()] = $job;
      }
    }

    $verdicts = [];
    foreach ($idle_jobs as $job) {
      $reason = $this->unsatisfiableDataPortReason(
        $job,
        $loopMap,
        $completed_jobs_map,
        $latest_job_ids,
        $newest_jobs_map,
        $live_jobs,
      );
      if ($reason !== NULL) {
        $verdicts[] = ['job' => $job, 'reason' => $reason];
      }
    }

    return $verdicts;
  }

  /**
   * The reason one idle job's data port can never be filled, or NULL.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The idle consumer job.
   * @param \Drupal\flowdrop\DTO\LoopMap $loopMap
   *   The loop-extent snapshot taken when this run's jobs were generated.
   * @param array<string, \Drupal\flowdrop_job\FlowDropJobInterface> $completed_jobs_map
   *   Newest completed job per node id.
   * @param array<string, int> $latest_job_ids
   *   Newest job entity id per node id, across all statuses.
   * @param array<string, \Drupal\flowdrop_job\FlowDropJobInterface> $newest_jobs_map
   *   Newest job per node id, across all statuses.
   * @param list<\Drupal\flowdrop_job\FlowDropJobInterface> $live_jobs
   *   Every job still idle, pending or running.
   *
   * @return string|null
   *   The author-facing message, or NULL when no verdict is reached.
   */
  protected function unsatisfiableDataPortReason(
    FlowDropJobInterface $job,
    LoopMap $loopMap,
    array $completed_jobs_map,
    array $latest_job_ids,
    array $newest_jobs_map,
    array $live_jobs,
  ): ?string {
    $consumerStamp = $job->getMetadataValue(LoopMap::JOB_METADATA_KEY);
    if (!is_array($consumerStamp) || $consumerStamp === []) {
      // Outside every loop, or a job generated before the stamp existed.
      // Clause 1 cannot have gated anything here.
      return NULL;
    }
    $consumerLoops = array_map('strval', array_keys($consumerStamp));

    $classified = $this->classifyIncomingEdges($job);
    if ($classified['trigger'] !== [] || $classified['error'] !== [] || $classified['data'] === []) {
      return NULL;
    }

    foreach ($this->groupDataEdgesByPort($classified['data']) as $port => $portEdges) {
      $sources = [];
      $stillLive = FALSE;
      $roundGated = FALSE;
      foreach ($portEdges as $edge) {
        if ($this->dataEdgeIsSatisfied($edge, $job, $completed_jobs_map, $latest_job_ids)) {
          // OR within port: one satisfying source is enough, so this port is
          // not the one that cannot be filled.
          continue 2;
        }
        $roundGated = $roundGated
          || $this->dataEdgeIsRoundGated($edge, $job, $completed_jobs_map, $latest_job_ids);
        $sourceNodeId = $edge->getSource();
        if (array_intersect($loopMap->loopsForNode($sourceNodeId), $consumerLoops) === []) {
          // Not governed by Clause 1: the source shares no loop with the
          // consumer, so it was never gated and has no later round to wait for.
          continue 2;
        }
        $ancestors = $loopMap->ancestorsOf($sourceNodeId);
        if ($ancestors === []) {
          // A snapshot that predates the ancestor sets. Waiting is the
          // behaviour such a pipeline was launched with; do not fail it.
          continue 2;
        }
        if ($this->anyLiveJobCanReach($ancestors, $live_jobs, $consumerStamp)) {
          $stillLive = TRUE;
          break;
        }
        $sources[$sourceNodeId] = $sourceNodeId;
      }

      if ($stillLive || $sources === [] || !$roundGated) {
        continue;
      }

      $sourceList = array_values($sources);
      return $this->unsatisfiablePortMessage(
        (string) $port,
        $sourceList,
        $this->roundOnInnermostSharedLoop($consumerStamp, $loopMap, $sourceList[0]),
        $completed_jobs_map,
        $latest_job_ids,
        $newest_jobs_map,
      );
    }

    return NULL;
  }

  /**
   * Whether any live job can still produce a source node's result this round.
   *
   * @param list<string> $ancestors
   *   The source node's forward-graph ancestors, itself included.
   * @param list<\Drupal\flowdrop_job\FlowDropJobInterface> $live_jobs
   *   Every job still idle, pending or running.
   * @param array<mixed> $consumerStamp
   *   The consumer's `loops` stamp, as stored.
   *
   * @return bool
   *   TRUE when a live job sits on a node that can reach the source AND is not
   *   itself from a round behind the consumer's. The second half is what stops
   *   an abandoned older-round job holding the barrier open forever.
   */
  protected function anyLiveJobCanReach(array $ancestors, array $live_jobs, array $consumerStamp): bool {
    $reachable = array_flip($ancestors);
    foreach ($live_jobs as $live) {
      if (!isset($reachable[$live->getNodeId()])) {
        continue;
      }
      if (LoopRound::isBehind($live->getMetadataValue(LoopMap::JOB_METADATA_KEY), $consumerStamp)) {
        continue;
      }
      return TRUE;
    }
    return FALSE;
  }

  /**
   * The consumer's round on the innermost loop it shares with a source.
   *
   * The stamp is stored outermost-first, so the LAST shared loop is the
   * innermost one — the one whose round the author is watching turn.
   *
   * @param array<mixed> $consumerStamp
   *   The consumer's `loops` stamp, as stored.
   * @param \Drupal\flowdrop\DTO\LoopMap $loopMap
   *   The loop-extent snapshot.
   * @param string $sourceNodeId
   *   A source node sharing at least one loop with the consumer.
   *
   * @return int
   *   The round to name in the message.
   */
  protected function roundOnInnermostSharedLoop(array $consumerStamp, LoopMap $loopMap, string $sourceNodeId): int {
    $sourceLoops = $loopMap->loopsForNode($sourceNodeId);
    $round = 0;
    foreach ($consumerStamp as $loopId => $consumerRound) {
      if (is_int($consumerRound) && in_array((string) $loopId, $sourceLoops, TRUE)) {
        $round = $consumerRound;
      }
    }
    return $round;
  }

  /**
   * Builds the author-facing message for an unfillable data port.
   *
   * The contract is: name the PORT, the ROUND and the SOURCE always; attribute
   * the GATEWAY only when it is actually determinable. Naming a gateway that
   * merely might be responsible would send an author to the wrong node, so the
   * sentence degrades to "can no longer produce a value" rather than guessing.
   *
   * @param string $port
   *   The input port that cannot be filled.
   * @param list<string> $sources
   *   The in-loop source node ids that can no longer produce a value.
   * @param int $round
   *   The consumer's round on the innermost shared loop.
   * @param array<string, \Drupal\flowdrop_job\FlowDropJobInterface> $completed_jobs_map
   *   Newest completed job per node id.
   * @param array<string, int> $latest_job_ids
   *   Newest job entity id per node id, across all statuses.
   * @param array<string, \Drupal\flowdrop_job\FlowDropJobInterface> $newest_jobs_map
   *   Newest job per node id, across all statuses.
   *
   * @return string
   *   The message.
   */
  protected function unsatisfiablePortMessage(
    string $port,
    array $sources,
    int $round,
    array $completed_jobs_map,
    array $latest_job_ids,
    array $newest_jobs_map,
  ): string {
    $prefix = sprintf("port '%s' cannot be satisfied in round %d — ", $port, $round);

    if (count($sources) === 1) {
      $source = $sources[0];
      $gateway = $this->gatewayThatRoutedAway(
        $newest_jobs_map[$source] ?? NULL,
        $completed_jobs_map,
        $latest_job_ids,
      );
      if ($gateway !== NULL) {
        return $prefix . sprintf(
          "its only in-loop source '%s' was skipped by gateway '%s'",
          $source,
          $gateway,
        );
      }
      return $prefix . sprintf(
        "its only in-loop source '%s' can no longer produce a value for this round",
        $source,
      );
    }

    return $prefix . sprintf(
      'none of its in-loop sources %s can still produce a value for this round',
      implode(', ', array_map(static fn(string $id): string => "'{$id}'", $sources)),
    );
  }

  /**
   * The gateway whose branch decision routed away from a source node, if any.
   *
   * Read from the source node's own incoming edges: a branch edge whose
   * gateway has completed and whose branch is NOT active is the reason nothing
   * re-dispatched the source this round. Returns NULL — rather than a guess —
   * when no such edge is found, which is what the degraded message wording is
   * for.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface|null $sourceJob
   *   The source node's newest job, or NULL when it has none.
   * @param array<string, \Drupal\flowdrop_job\FlowDropJobInterface> $completed_jobs_map
   *   Newest completed job per node id.
   * @param array<string, int> $latest_job_ids
   *   Newest job entity id per node id, across all statuses.
   *
   * @return string|null
   *   The gateway node id, or NULL when it is not determinable.
   */
  protected function gatewayThatRoutedAway(?FlowDropJobInterface $sourceJob, array $completed_jobs_map, array $latest_job_ids): ?string {
    if ($sourceJob === NULL) {
      return NULL;
    }
    foreach ($this->classifyIncomingEdges($sourceJob) as $class => $edges) {
      if ($class === 'loopback') {
        continue;
      }
      foreach ($edges as $edge) {
        if ($edge->getBranchName() === '') {
          continue;
        }
        $gatewayJob = $completed_jobs_map[$edge->getSource()] ?? NULL;
        if ($gatewayJob === NULL
          || !BranchActivation::declaresBranches($gatewayJob->getOutputData())) {
          continue;
        }
        if (!$this->isEdgeBranchActive($edge, $completed_jobs_map, $latest_job_ids)) {
          return $edge->getSource();
        }
      }
    }
    return NULL;
  }

  /**
   * Whether a data edge from a branch-emitting source is on an active branch.
   *
   * A source that declares `active_branches` in its output (gateways) gates
   * its BRANCH-port edges by branch membership — whatever input port the
   * edge lands on. Trigger-port targets always had this gating; without it
   * here, a gateway branch wired to a plain data port executed both branches.
   * Sources that emit no `active_branches` (ordinary nodes — their output
   * ports are values, not branches) gate nothing.
   *
   * A branch-emitting source may still expose ordinary data-output ports
   * alongside its branches — dual-mode nodes (e.g. Confirmation, which emits
   * a `confirmed` value and a true/false branch) and gateway pass-through
   * values. A source port is a genuine branch only when its name is NOT one
   * of the source's data-output keys; data ports carry values and are never
   * gated. Without this distinction the `active_branches` emission poisons the
   * node's own data edges (branch "confirmed" ∉ ["true"] → skipped downstream).
   *
   * @param \Drupal\flowdrop\DTO\ExecutionEdge $edge
   *   The incoming edge (job-metadata execution record).
   * @param array<string, \Drupal\flowdrop_job\FlowDropJobInterface> $completed_jobs_map
   *   Completed jobs keyed by node ID (newest completed per node).
   * @param array<string, int> $latest_job_ids
   *   Newest job entity id per node ID, across all statuses.
   *
   * @return bool
   *   FALSE only when the source declares branches and this edge's branch
   *   is not active.
   */
  protected function isEdgeBranchActive(ExecutionEdge $edge, array $completed_jobs_map, array $latest_job_ids = []): bool {
    $branch_name = $edge->getBranchName();
    if ($branch_name === '') {
      return TRUE;
    }

    $source_job = $completed_jobs_map[$edge->getSource()] ?? NULL;
    if (!$source_job instanceof FlowDropJobInterface) {
      // Not completed yet — the completion check owns that part.
      return TRUE;
    }

    $output_data = $source_job->getOutputData();
    if (!BranchActivation::declaresBranches($output_data)) {
      // The source does not declare branches: its named outputs are
      // ordinary value ports.
      return TRUE;
    }

    // A branch-emitting source vouches only for its own iteration: with a
    // newer source job in flight, this decision is stale and cannot
    // activate the edge. This staleness rule is the scheduling concern the
    // shared BranchActivation rule deliberately leaves out.
    if (!$this->isNewestJobForNode($source_job, $latest_job_ids)) {
      return FALSE;
    }

    return BranchActivation::isActive(
      $branch_name,
      $output_data,
      self::declaredBranchesFor($source_job),
    );
  }

  /**
   * The configured branch names of the node a job belongs to.
   *
   * Job metadata already carries the node's merged config (node-type defaults
   * plus the author's values), so the gateway's own branch definitions are
   * readable without loading the node type or walking back to the workflow.
   * Snapshotting them at generation is also the correct semantics: a workflow
   * edited mid-run must not change how an in-flight pipeline routes.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The completed source job.
   *
   * @return list<string>|null
   *   Configured branch names, or NULL when the node declares no `branches` —
   *   an ordinary node, or a gateway that configures none.
   */
  protected static function declaredBranchesFor(FlowDropJobInterface $job): ?array {
    $config = $job->getMetadataValue('config');
    if (!is_array($config) || !array_key_exists(ReservedName::BRANCHES, $config)) {
      return NULL;
    }

    return GatewayBranches::names($config[ReservedName::BRANCHES]);
  }

  /**
   * Whether a job is the newest job that exists for its node.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job to check.
   * @param array<string, int> $latest_job_ids
   *   Newest job entity id per node ID, across all statuses.
   *
   * @return bool
   *   TRUE when no newer job exists for the same node (or no map was given).
   */
  protected function isNewestJobForNode(FlowDropJobInterface $job, array $latest_job_ids): bool {
    $latest_id = $latest_job_ids[$job->getNodeId()] ?? 0;
    return $latest_id === 0 || (int) $job->id() >= $latest_id;
  }

  /**
   * Logs (once) a DATA edge satisfied by a stale, older-iteration source.
   *
   * Inside a loop, a consumer with 2+ re-executing inputs can have its data
   * edge satisfied by a source job that completed for an EARLIER loop
   * iteration than the consumer's own — the source simply hasn't landed its
   * current-iteration job yet in this scheduler pass.
   *
   * The staleness barrier now gates that case rather than tolerating it, so
   * where both jobs carry a readable `loops` stamp and share a loop this
   * never fires (and if it somehow does, that is a real anomaly — see below).
   * What is left is the observability floor under BR-6's three cases, and the
   * SEVERITY differs by case because the remedy does:
   *
   * - (1) the data ports of a TRIGGER-DRIVEN consumer, which readiness never
   *   evaluates at all, and which the StateGraph input builder then fills
   *   from the highest job id per source node — a genuine gap, but this
   *   method's ONE call site (the OR-within-port loop inside
   *   `areJobDependenciesMet()`, DATA-4) is only ever reached after the
   *   `!empty($trigger_edges)` arm has already returned, so a trigger-driven
   *   consumer never reaches this line. There is nothing to name here for
   *   case (1); it would need a different call site entirely;
   * - (2) a pipeline whose jobs were generated before the `loops` stamp
   *   existed, so at least one stamp is unreadable — `warning`, a genuine
   *   gap, and the only thing an unreadable stamp reaching this method can
   *   mean, given (1) above;
   * - (3) a source that shares no loop with the consumer, where delivering
   *   the older value is correct because there will be no newer one — this
   *   is SG-19's anti-deadlock arm working as designed, not an anomaly, so it
   *   is logged at `debug`: still useful when tracing a run, but not a
   *   warning an author needs to act on.
   *
   * Reaching this method with both stamps readable AND sharing a loop is not
   * supposed to happen either — the barrier above should have gated the edge
   * — so that case still warns, naming it as an anomaly.
   *
   * Loop clones carry `is_loop_iteration`/`loop_iteration` metadata (see
   * StateGraphOrchestrator::createLoopIterationJob()). Only the consumer
   * needs to be loop-lineage-aware for this to be meaningful: the source
   * may be a plain (non-cloned) job whose absent `loop_iteration` is
   * treated as iteration 0, which is still "older" than any consumer
   * iteration greater than 0.
   *
   * @param string $pipeline_id
   *   The pipeline id, for the log message only.
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The consumer (idle) job whose data edge is being evaluated.
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $source_job
   *   The completed source job that satisfies the data edge.
   */
  protected function logCrossIterationDataRead(string $pipeline_id, FlowDropJobInterface $job, FlowDropJobInterface $source_job): void {
    if ($job->getMetadataValue('is_loop_iteration') !== TRUE) {
      // Consumer is not itself loop-lineage-aware: not a loop re-execution
      // scenario, nothing to detect.
      return;
    }

    $raw_consumer_iteration = $job->getMetadataValue('loop_iteration');
    $consumer_iteration = is_numeric($raw_consumer_iteration) ? (int) $raw_consumer_iteration : 0;
    $raw_source_iteration = $source_job->getMetadataValue('loop_iteration');
    $source_iteration = is_numeric($raw_source_iteration) ? (int) $raw_source_iteration : 0;

    if ($source_iteration >= $consumer_iteration) {
      // Source is current or newer — not a stale read.
      return;
    }

    $memo_key = $job->id() . ':' . $source_job->getNodeId() . ':' . $source_job->id();
    if (isset($this->loggedCrossIterationReads[$memo_key])) {
      return;
    }
    $this->loggedCrossIterationReads[$memo_key] = TRUE;

    $context = [
      '@pipeline' => $pipeline_id !== '' ? $pipeline_id : 'unknown',
      '@job_id' => $job->id(),
      '@node' => $job->getNodeId(),
      '@consumer_iteration' => $consumer_iteration,
      '@source_node' => $source_job->getNodeId(),
      '@source_job_id' => $source_job->id(),
      '@source_iteration' => $source_iteration,
    ];

    $logger = $this->loggerFactory->get('flowdrop_pipeline');
    $shares_a_loop = LoopRound::sharesLoop(
      $job->getMetadataValue(LoopMap::JOB_METADATA_KEY),
      $source_job->getMetadataValue(LoopMap::JOB_METADATA_KEY),
    );

    if ($shares_a_loop === FALSE) {
      // Case (3): both stamps are readable and the intersection is empty.
      // SG-19's anti-deadlock arm — the source will never produce a newer
      // round, so delivering the value it already has is intended, not an
      // anomaly.
      $logger->debug(
        'Cross-iteration data read on pipeline @pipeline: job @job_id (node @node, iteration @consumer_iteration) is satisfied by source node @source_node (job @source_job_id, iteration @source_iteration) — an OLDER iteration than the consumer, but the two jobs share no loop. This is the intended out-of-loop delivery (BR-6 case 3, SG-19\'s anti-deadlock arm), not an anomaly.',
        $context
      );
      return;
    }

    if ($shares_a_loop === TRUE) {
      // Both stamps readable and a loop shared: the barrier above should
      // already have gated this edge. Reaching here is a real anomaly.
      $logger->warning(
        'Cross-iteration data read on pipeline @pipeline: job @job_id (node @node, iteration @consumer_iteration) is satisfied by source node @source_node (job @source_job_id, iteration @source_iteration) — an OLDER iteration than the consumer, on a loop the two jobs SHARE. The staleness barrier should have gated this edge; treat as an anomaly.',
        $context
      );
      return;
    }

    // $shares_a_loop === NULL: at least one stamp could not be read as
    // rounds. Case (2) — a pipeline whose jobs predate the `loops` stamp.
    // Case (1) (a trigger-driven consumer) cannot reach this line: see the
    // docblock above.
    $logger->warning(
      'Cross-iteration data read on pipeline @pipeline: job @job_id (node @node, iteration @consumer_iteration) is satisfied by source node @source_node (job @source_job_id, iteration @source_iteration) — an OLDER iteration than the consumer. The barrier could not read a `loops` stamp for this edge (BR-6 case 2); delivery is not gated.',
      $context
    );
  }

  /**
   * Extracts the port name from a handle string.
   *
   * Handle format: {nodeId}-{direction}-{portName}
   * Examples:
   * - "text_input.1-output-text" → "text"
   * - "chat_model.1-input-message" → "message"
   * - "logger.1-input-trigger" → "trigger"
   *
   * @param string $handle
   *   The handle string to parse.
   * @param string $direction
   *   The direction to match ("input" or "output").
   *
   * @return string|null
   *   The extracted port name, or NULL if parsing fails.
   */
  protected function extractPortNameFromHandle(string $handle, string $direction): ?string {
    if (empty($handle)) {
      return NULL;
    }

    $pattern = "/-" . preg_quote($direction, "/") . "-/";
    $parts = preg_split($pattern, $handle, 2);

    if ($parts !== FALSE && count($parts) === 2) {
      return $parts[1];
    }

    return NULL;
  }

  /**
   * Clear all jobs for a pipeline.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline to clear jobs for.
   *
   * @return int
   *   Number of jobs deleted.
   */
  public function clearJobs(FlowDropPipelineRuntimeInterface $pipeline): int {
    $jobs = $pipeline->getJobs();
    $count = count($jobs);

    if ($count > 0) {
      $job_storage = $this->entityTypeManager->getStorage('flowdrop_job');
      $job_storage->delete($jobs);

      // Clear jobs from pipeline's job_id field.
      $pipeline->clearJobs();
      $pipeline->save();

      $this->loggerFactory->get('flowdrop_pipeline')->info('Cleared @count jobs for pipeline @id', [
        '@count' => $count,
        '@id' => $pipeline->id(),
      ]);
    }

    return $count;
  }

  /**
   * Checks if a processor is a trigger node processor.
   *
   * @param string $processorId
   *   The processor plugin ID.
   *
   * @return bool
   *   TRUE if the processor implements TriggerNodeProcessorInterface,
   *   FALSE otherwise.
   */
  protected function isTriggerNodeProcessor(string $processorId): bool {
    return $this->nodeProcessorManager->definitionClassImplements($processorId, TriggerNodeProcessorInterface::class);
  }

  /**
   * Checks if a processor is a non-executable node processor.
   *
   * @param string $processorId
   *   The processor plugin ID.
   *
   * @return bool
   *   TRUE if the processor implements NonExecutableNodeProcessorInterface,
   *   FALSE otherwise.
   */
  protected function isNonExecutableNodeProcessor(string $processorId): bool {
    return $this->nodeProcessorManager->definitionClassImplements($processorId, NonExecutableNodeProcessorInterface::class);
  }

}
