<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Service\Runtime;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\DTO\Tool\ToolResult;
use Drupal\flowdrop\DTO\Tool\ToolResultInterface;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop\Service\Tool\ToolInvokerInterface;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_orchestration\Exception\InterruptEntityCarrierInterface;
use Drupal\flowdrop_orchestration\Exception\InterruptExceptionInterface;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyEdge;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyNode;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionResult;
use Drupal\flowdrop_runtime\Event\JobCompletedEvent;
use Drupal\flowdrop_runtime\Service\Observer\JobObserverRegistryInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * A {@see ToolInvokerInterface} scoped to a single consumer node.
 *
 * Created per node execution by the tool collection factory, capturing the
 * consumer's allow-list (its planned tools) and execution context. This is
 * the security boundary: every call re-checks the requested node against the
 * allow-list, so a processor can never reach a node the author did not wire as
 * one of its tools — even if it forges a node ID.
 *
 * Invocation runs the tool node through the single node-execution path
 * ({@see NodeRuntimeServiceInterface::executeNode()}), reusing its logging,
 * status, events and interrupt handling (Model A: inline, synchronous).
 *
 * When constructed with the live pipeline, every invocation is additionally
 * recorded as a NORMAL pipeline job item: a `flowdrop_job` entity created
 * before execution (running) and finalized after (completed/failed, with
 * input args, output data and timing), appended to the pipeline, with a
 * {@see JobCompletedEvent} dispatched like any orchestrated node — so tool
 * calls show up in the pipeline's job trail and to event subscribers exactly
 * as first-class node executions. Recording is best-effort: a bookkeeping
 * failure is logged and never breaks the tool call itself.
 *
 * @internal
 */
final class ScopedToolInvoker implements ToolInvokerInterface {

  /**
   * Constructs a ScopedToolInvoker.
   *
   * @param array<int, string> $allowedNodeIds
   *   The tool node IDs this consumer is authorized to call.
   * @param \Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph $graph
   *   The dependency graph, used to resolve a tool node's type and config.
   * @param \Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext $context
   *   The execution context to run tool nodes under.
   * @param string $executionId
   *   The execution ID.
   * @param \Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager $nodeProcessorManager
   *   The node processor plugin manager.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager (for loading node type entities).
   * @param \Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeServiceInterface $nodeRuntime
   *   The node runtime used to execute tool nodes.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger.
   * @param string $consumerNodeId
   *   The consumer node this invoker is scoped to (recorded on tool jobs).
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface|null $pipeline
   *   The pipeline of the current run, or NULL to skip job recording. Tool
   *   jobs are appended to it and persisted immediately, so the orchestrator's
   *   wave-boundary reloads carry the references forward.
   * @param \Symfony\Contracts\EventDispatcher\EventDispatcherInterface|null $eventDispatcher
   *   The event dispatcher for JobCompletedEvent, or NULL to skip dispatching.
   * @param \Drupal\flowdrop_runtime\Service\Observer\JobObserverRegistryInterface|null $observerRegistry
   *   The request-scoped job-completion observer registry, notified
   *   alongside the global JobCompletedEvent dispatch, or NULL to skip.
   * @param array<string, array<string, mixed>> $pinnedArgs
   *   Per tool node id, input values the CALLER of this run pinned when it
   *   supplied the tool (a tool handed into a sub-workflow whose inputs were
   *   wired from the caller's graph — snapshotted at bind time, since this run
   *   has no upstream to resolve them from). Treated exactly like connected
   *   inputs: withheld from the model and always winning over its args.
   */
  public function __construct(
    private readonly array $allowedNodeIds,
    private readonly DependencyGraph $graph,
    private readonly NodeExecutionContext $context,
    private readonly string $executionId,
    private readonly FlowDropNodeProcessorPluginManager $nodeProcessorManager,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly NodeRuntimeServiceInterface $nodeRuntime,
    private readonly LoggerInterface $logger,
    private readonly string $consumerNodeId = '',
    private readonly ?FlowDropPipelineRuntimeInterface $pipeline = NULL,
    private readonly ?EventDispatcherInterface $eventDispatcher = NULL,
    private readonly ?JobObserverRegistryInterface $observerRegistry = NULL,
    private readonly array $pinnedArgs = [],
  ) {}

  /**
   * {@inheritdoc}
   */
  public function invokeTool(string $nodeId, array $args): ToolResultInterface {
    // Authorization (integrity violation, not a recoverable error): the node
    // must be one of this consumer's wired tools.
    if (!in_array($nodeId, $this->allowedNodeIds, TRUE)) {
      $this->logger->error("Unauthorized tool call: node @node is not in the allow-list for execution @exec", [
        "@node" => $nodeId,
        "@exec" => $this->executionId,
      ]);
      throw new \RuntimeException("Unauthorized tool call: '{$nodeId}' is not an available tool.");
    }

    $node = $this->graph->getNode($nodeId);
    if ($node === NULL) {
      throw new \RuntimeException("Tool node '{$nodeId}' was not found in the graph.");
    }
    $nodeType = $node->getNodeTypeId();

    // Input ports fed by an author-drawn data edge: supplied from run state
    // below, never by the model. Empty for the common case (a tool with no
    // wired inputs), so behaviour there is unchanged.
    $connected = ToolParameterScope::connectedInputNames($this->graph, $nodeId);
    // Input ports the caller of this run pinned when it supplied the tool:
    // the same standing as a wired input, with the value already in hand.
    $pinned = $this->pinnedArgs[$nodeId] ?? [];
    $withheld = array_values(array_unique([...$connected, ...array_map('strval', array_keys($pinned))]));

    // Drop any args for params the author did not expose: the model must not
    // be able to override a not-exposed param (e.g. an HTTP node's URL). This
    // mirrors the schema projection in ToolCollectionFactory and is the
    // enforcing half — the model can ignore the advertised schema, so the
    // non-fillable args are stripped here before they reach the resolver,
    // where runtime inputs would otherwise outrank the author's config.
    $entity = $this->entityTypeManager
      ->getStorage("flowdrop_node_type")
      ->load($nodeType);
    if ($entity instanceof FlowDropNodeTypeInterface) {
      // Compute the fillable set from the SAME inputs the factory used (the
      // node type's connectable + config exposure, minus connected and pinned
      // ports), so the schema the model was shown and the args we accept here
      // cannot diverge. Still fail closed when the processor cannot be
      // instantiated: nothing is fillable, so every model-supplied arg is
      // dropped and the author's config wins outright. This mirrors the
      // factory, which advertises an empty schema in that case — the safe
      // direction for an enforcement boundary is to allow less, never more,
      // than was advertised.
      try {
        $this->nodeProcessorManager->createInstance($entity->getExecutorPlugin());
        $fillable = ToolParameterScope::fillableNames($entity->getParameters(), $node->getConfig(), $withheld);
      }
      catch (\Exception) {
        $fillable = [];
      }
      $args = ToolParameterScope::filterArgs($args, $fillable);
    }

    // Inject connected inputs: an author-wired data edge into a tool node's
    // input port feeds it from the live run state, deterministically, from
    // outside the model's control. This runs a tool the same way it would if
    // the wired source's output had been resolved by normal scheduling —
    // except a tool invocation bypasses scheduling, so it is resolved here.
    // A connected port is ALWAYS the graph's to fill, so any model-supplied
    // value for it is dropped unconditionally here — not only via the fillable
    // filter above, which is skipped when the node type entity does not load.
    // That keeps the withhold guarantee intact on the degraded path (a forged
    // value can never survive to shadow the wire). A source that has not
    // produced output this run resolves to nothing, so the port is simply
    // absent — the wire degrades to no value rather than a stale one. Injected
    // values are runtime inputs, so they outrank the author's static config.
    // A caller-pinned value is the same kind of thing with the resolution
    // already done (by the caller, from ITS run state), so it is injected the
    // same way and withheld from the model just as unconditionally.
    $args = $pinned
      + $this->resolveConnectedInputs($nodeId, $connected)
      + array_diff_key($args, array_flip($withheld));

    // A re-issued call (the orchestrator re-fired the consumer after an
    // interrupt resolution) records itself as a NEW job; the paused earlier
    // attempt is closed out as cancelled — superseded, it never ran. Left
    // interrupted, it would hold the finished run in "paused" forever: the
    // resume path resets only the consumer's job, never this bookkeeping row.
    $this->cancelSupersededInterruptedToolJobs($nodeId);

    // Record the call as a normal pipeline job item (running) before it runs,
    // so the trail is honest even if execution throws.
    $job = $this->createToolJob($node, $nodeId, $nodeType, $args);

    try {
      $result = $this->nodeRuntime->executeNode(
        $this->executionId,
        $nodeId,
        $nodeType,
        $args,
        $node->getConfig(),
        $this->context,
      );
    }
    catch (InterruptExceptionInterface $e) {
      // A pause is not a failure. The confirmation gate (or any other
      // interrupt raised inside the tool node) must reach the orchestrator's
      // InterruptHandlingTrait so the run pauses through the normal HITL
      // channel — flattening it into ToolResult::error() here is exactly the
      // blocker that made tools ungateable. The tool job is finalized as
      // interrupted, never failed, so the trail shows no phantom failure;
      // the post-resume re-invocation records the resumed call as a new job.
      $this->finalizeToolJobInterrupted($job, $e);
      throw $e;
    }
    catch (\Exception $e) {
      $this->logger->warning("Tool node @node failed: @msg", [
        "@node" => $nodeId,
        "@msg" => $e->getMessage(),
      ]);
      $this->finalizeToolJob($job, NULL, $e->getMessage());
      return ToolResult::error($e->getMessage());
    }

    // A required `when_missing: skip` parameter had nothing to resolve
    // (CFG-21). A tool call cannot be left out of a run the way a scheduled
    // node can — the model asked for it and is waiting for an answer — so it
    // is told, as an error naming what was missing.
    if ($result->isSkipped()) {
      $parameter = $result->skipDetails()[NodeExecutionResult::SKIP_PARAMETER_KEY] ?? '';
      $error = "Required input '{$parameter}' is missing.";
      $this->finalizeToolJob($job, NULL, $error);
      return ToolResult::error($error);
    }

    $output = $result->getOutput();
    if ($output->isSuccess()) {
      $this->finalizeToolJob($job, $result, NULL);
      return $this->attachArtifacts(ToolResult::success($output->getAllOutput()), $nodeId);
    }
    $error = $output->getErrorMessage() ?? "Tool execution failed.";
    $this->finalizeToolJob($job, $result, $error);
    return ToolResult::error($error);
  }

  /**
   * Lifts the reserved artifacts output key onto the result, when present.
   *
   * A tool node's output may carry {@see ReservedName::ARTIFACTS}: a list of
   * `{type, payload}` maps. This is a system channel (exempt from output
   * exposure, {@see ReservedName::CONTROL_OUTPUTS}), so it survives
   * regardless of whether the author exposed the port — the key is removed
   * from the returned result's `data` either way, so it never leaks into the
   * prose the model reads back. Each entry is validated (string `type`,
   * array `payload`); an invalid entry is dropped with a debug log rather
   * than failing the (already-succeeded) tool call over malformed artifact
   * data.
   *
   * @param \Drupal\flowdrop\DTO\Tool\ToolResult $result
   *   The successful result, built from the tool node's raw output.
   * @param string $nodeId
   *   The tool node ID (for the debug log only).
   *
   * @return \Drupal\flowdrop\DTO\Tool\ToolResult
   *   The result, with any valid artifacts attached and the reserved key
   *   removed from `data`.
   */
  private function attachArtifacts(ToolResult $result, string $nodeId): ToolResult {
    $data = $result->getData();
    $raw = $data[ReservedName::ARTIFACTS] ?? NULL;
    if (!is_array($raw) || $raw === []) {
      return $result;
    }
    unset($data[ReservedName::ARTIFACTS]);
    $result = ToolResult::success($data);

    foreach ($raw as $entry) {
      if (!is_array($entry)) {
        $this->logger->debug("Tool node @node emitted a non-array artifact entry; dropped.", ["@node" => $nodeId]);
        continue;
      }
      $type = $entry['type'] ?? NULL;
      $payload = $entry['payload'] ?? NULL;
      if (!is_string($type) || $type === '' || !is_array($payload)) {
        $this->logger->debug("Tool node @node emitted a malformed artifact (needs string type + array payload); dropped.", ["@node" => $nodeId]);
        continue;
      }
      $result = $result->withArtifact($type, self::stringKeyed($payload));
    }
    return $result;
  }

  /**
   * Re-keys an array with every key cast to string.
   *
   * @param array<array-key, mixed> $values
   *   The array to re-key.
   *
   * @return array<string, mixed>
   *   The same values, string-keyed.
   */
  private static function stringKeyed(array $values): array {
    $result = [];
    foreach ($values as $key => $value) {
      $result[(string) $key] = $value;
    }
    return $result;
  }

  /**
   * Creates a running job recording this tool call, when recording is on.
   *
   * The job is appended to the pipeline AND persisted immediately: the
   * orchestrator reloads the pipeline between waves (and right before its
   * end-of-run save), so an in-memory-only append on the current instance
   * would be dropped at the next reload — persisting here makes every later
   * reload carry the reference forward.
   *
   * @param \Drupal\flowdrop_runtime\DTO\Compiler\DependencyNode $node
   *   The tool node being invoked.
   * @param string $nodeId
   *   The node ID.
   * @param string $nodeType
   *   The node type ID.
   * @param array<string, mixed> $args
   *   The tool call arguments.
   *
   * @return \Drupal\flowdrop_job\FlowDropJobInterface|null
   *   The running job, or NULL when recording is off or bookkeeping failed.
   */
  private function createToolJob(DependencyNode $node, string $nodeId, string $nodeType, array $args): ?FlowDropJobInterface {
    if ($this->pipeline === NULL) {
      return NULL;
    }
    try {
      $storage = $this->entityTypeManager->getStorage("flowdrop_job");
      /** @var \Drupal\flowdrop_job\FlowDropJobInterface $job */
      $job = $storage->create([
        "label" => $node->getDisplayTitle(),
        "bundle" => "default",
        "node_type_id" => $nodeType,
        "metadata" => json_encode([
          "node_id" => $nodeId,
          "node_type_id" => $nodeType,
          "config" => $node->getConfig(),
          // Marks this job as a tool call run on behalf of a consumer node
          // (vs. a graph-scheduled node execution).
          "tool_invocation" => TRUE,
          "invoked_by" => $this->consumerNodeId,
        ]),
        "status" => JobStatus::Running->value,
        "input_data" => json_encode($args),
        "output_data" => json_encode([]),
        // Tool calls are model-recoverable; the runtime never retries them.
        "max_retries" => 0,
      ]);
      // The job's own record of the run it belongs to, set before the save so
      // the row is never written without it (#3592398). Only a stored
      // pipeline has an entity id to point at.
      if ($this->pipeline instanceof EntityInterface) {
        $job->setPipelineId($this->pipeline->id());
      }
      $job->markAsStarted();
      $storage->save($job);
      $this->pipeline->addJob($job);
      // Persist the reference now — the orchestrator reloads the pipeline
      // between waves, so an unsaved append would be lost at the next reload.
      if ($this->pipeline instanceof EntityInterface) {
        $this->entityTypeManager
          ->getStorage($this->pipeline->getEntityTypeId())
          ->save($this->pipeline);
      }
      return $job;
    }
    catch (\Throwable $e) {
      $this->logger->warning("Could not record tool call @node as a pipeline job: @msg", [
        "@node" => $nodeId,
        "@msg" => $e->getMessage(),
      ]);
      return NULL;
    }
  }

  /**
   * Finalizes a recorded tool job and dispatches JobCompletedEvent.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface|null $job
   *   The running job from {@see createToolJob()}, or NULL (recording off).
   * @param \Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionResult|null $result
   *   The execution result, or NULL when execution threw.
   * @param string|null $error
   *   The error message, or NULL on success.
   */
  private function finalizeToolJob(?FlowDropJobInterface $job, ?NodeExecutionResult $result, ?string $error): void {
    if ($job === NULL || $this->pipeline === NULL) {
      return;
    }
    try {
      if ($error === NULL) {
        $job->markAsCompleted($result?->getOutput()->toArray() ?? []);
      }
      else {
        $job->markAsFailed($error);
        // A tool failure is a HANDLED failure by construction: the error is
        // delivered to the consumer as a model-recoverable ToolResult (the
        // same "someone took over" semantics error_routed marks for a graph
        // node's error edge). Without the flag, hasUnhandledFailedJobs()
        // would fail the whole run over a denial or tool error the consumer
        // already recovered from.
        $metadata = $job->getMetadata();
        $metadata["error_routed"] = TRUE;
        $job->setMetadata($metadata);
      }
      if ($result !== NULL) {
        $metadata = $job->getMetadata();
        $metadata["execution_time_us"] = (int) round($result->getExecutionTime() * 1000000);
        $job->setMetadata($metadata);
      }
      $this->entityTypeManager->getStorage("flowdrop_job")->save($job);

      // Same contract as orchestrated nodes: one JobCompletedEvent per
      // finished job, success or failure.
      $event = new JobCompletedEvent($job, $this->pipeline->getExecutionContext(), $this->executionId);
      $this->eventDispatcher?->dispatch($event, JobCompletedEvent::NAME);
      // Alongside, never instead of, the global event (see
      // AbstractOrchestratorBase::dispatchJobCompleted() for the
      // orchestrator-plane counterpart of this same contract).
      $this->observerRegistry?->notify($event);
    }
    catch (\Throwable $e) {
      $this->logger->warning("Could not finalize the tool-call job for @node: @msg", [
        "@node" => $job->getNodeId() ?: $job->label(),
        "@msg" => $e->getMessage(),
      ]);
    }
  }

  /**
   * Cancels this consumer's interrupted tool jobs for a node being re-called.
   *
   * Best-effort bookkeeping like the rest of the recording: a failure is
   * logged and never breaks the tool call.
   *
   * @param string $nodeId
   *   The tool node being invoked.
   */
  private function cancelSupersededInterruptedToolJobs(string $nodeId): void {
    if ($this->pipeline === NULL) {
      return;
    }
    try {
      foreach ($this->pipeline->getJobsByStatus(JobStatus::Interrupted->value) as $job) {
        $metadata = $job->getMetadata();
        if ($job->getNodeId() === $nodeId
          && ($metadata["tool_invocation"] ?? FALSE) === TRUE
          && ($metadata["invoked_by"] ?? "") === $this->consumerNodeId) {
          $job->markAsCancelled();
          $this->entityTypeManager->getStorage("flowdrop_job")->save($job);
        }
      }
    }
    catch (\Throwable $e) {
      $this->logger->warning("Could not reconcile interrupted tool-call jobs for @node: @msg", [
        "@node" => $nodeId,
        "@msg" => $e->getMessage(),
      ]);
    }
  }

  /**
   * Finalizes a recorded tool job as interrupted (never failed).
   *
   * The interrupt id is available only for entity-shape exceptions; for
   * message-shape ones the entity was persisted by the catch-side subscriber
   * inside the tool node's executeNode() and is not on the exception — the
   * job then carries the interrupted status with an empty interrupt id,
   * which is still honest: the consumer node's own job is the one the
   * resume path correlates against.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface|null $job
   *   The running job from {@see createToolJob()}, or NULL (recording off).
   * @param \Drupal\flowdrop_orchestration\Exception\InterruptExceptionInterface $exception
   *   The interrupt escaping the tool call.
   */
  private function finalizeToolJobInterrupted(?FlowDropJobInterface $job, InterruptExceptionInterface $exception): void {
    if ($job === NULL || $this->pipeline === NULL) {
      return;
    }
    try {
      $interruptId = $exception instanceof InterruptEntityCarrierInterface
        ? (string) ($exception->getPersistedInterrupt()?->getInterruptId() ?? '')
        : '';
      $job->markAsInterrupted($interruptId, $exception->getMessage());
      $this->entityTypeManager->getStorage("flowdrop_job")->save($job);
    }
    catch (\Throwable $e) {
      $this->logger->warning("Could not finalize the interrupted tool-call job for @node: @msg", [
        "@node" => $job->getNodeId() ?: $job->label(),
        "@msg" => $e->getMessage(),
      ]);
    }
  }

  /**
   * Resolves a tool node's connected input ports from the live run state.
   *
   * Each named input port feeds from the output of the node the author wired to
   * it, read from this run's execution context — the same edge → port mapping
   * {@see \Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousOrchestrator::resolveNodeInputs()}
   * applies to a normally-scheduled node. A tool invocation is not scheduled
   * (its args come from the model), so the resolution is performed here
   * instead, for exactly the ports a data edge feeds.
   *
   * When two sources feed the same port, the parents are ordered exactly as the
   * orchestrator orders them — by `node_execution_order` descending, then a
   * stable node id — so the latest-executed source wins and a tool resolves a
   * multi-source port identically to a scheduled node. Each source is read from
   * the execution context, else this run's job trail ({@see
   * self::latestTrailOutputs()}); a source that has produced no output this run
   * resolves to nothing, so the wire degrades to "no value" rather than a stale
   * one; the author is responsible for wiring the source upstream of the
   * consumer that invokes the tool (as any data dependency must be).
   *
   * @param string $nodeId
   *   The tool node being invoked.
   * @param list<string> $connected
   *   The input port names fed by a data edge (from
   *   {@see ToolParameterScope::connectedInputNames()}).
   *
   * @return array<string, mixed>
   *   Resolved input values keyed by target port name (only ports whose source
   *   has produced a matching output this run).
   */
  private function resolveConnectedInputs(string $nodeId, array $connected): array {
    if ($connected === []) {
      return [];
    }
    $want = array_flip($connected);

    // Order data parents the same way the orchestrator does: latest-executed
    // first, so it wins the one-value-per-port fill below. Sources absent from
    // the execution-order map (e.g. loop-only sources resolved via the job
    // trail) sort last, then by a stable node id.
    $executionOrder = $this->context->getMetadata()['node_execution_order'] ?? [];
    if (!is_array($executionOrder)) {
      $executionOrder = [];
    }
    $parents = $this->graph->getParents($nodeId, DependencyEdge::TYPE_DATA);
    usort($parents, static function (array $a, array $b) use ($executionOrder): int {
      $rawOrderA = $executionOrder[$a['nodeId']] ?? 0;
      $rawOrderB = $executionOrder[$b['nodeId']] ?? 0;
      $orderA = is_numeric($rawOrderA) ? (int) $rawOrderA : 0;
      $orderB = is_numeric($rawOrderB) ? (int) $rawOrderB : 0;
      return $orderA !== $orderB
        ? $orderB <=> $orderA
        : strcmp((string) $a['nodeId'], (string) $b['nodeId']);
    });

    // The pipeline job trail is scanned at most ONCE per invocation, and only
    // when a wired source is not already in the context — so a long agent loop
    // whose trail keeps growing does not pay a re-scan per connected port per
    // tool call.
    $trailOutputs = NULL;

    $resolved = [];
    foreach ($parents as $parent) {
      $targetPort = (string) ($parent['targetPortName'] ?? '');
      $sourcePort = (string) ($parent['sourcePortName'] ?? '');
      $sourceNodeId = (string) ($parent['nodeId'] ?? '');
      // Skip unnamed ports, ports we are not injecting, and ports a
      // higher-priority (earlier-sorted) edge already filled — one value per
      // port.
      if ($targetPort === '' || $sourcePort === '' || $sourceNodeId === ''
        || !isset($want[$targetPort]) || isset($resolved[$targetPort])) {
        continue;
      }
      // Context first (the synchronous orchestrator's inline runs); else the
      // run's job trail, indexed once and memoised for the rest of the loop.
      $sourceOutput = $this->context->getNodeOutput($sourceNodeId)?->getAllOutput();
      if ($sourceOutput === NULL) {
        $trailOutputs ??= $this->latestTrailOutputs();
        $sourceOutput = $trailOutputs[$sourceNodeId] ?? NULL;
      }
      if ($sourceOutput !== NULL && array_key_exists($sourcePort, $sourceOutput)) {
        $resolved[$targetPort] = $sourceOutput[$sourcePort];
      }
    }
    return $resolved;
  }

  /**
   * Indexes this run's pipeline job trail to each node's latest output.
   *
   * The fallback for outputs not threaded through the execution context — the
   * agent/stategraph loops record their runs as pipeline jobs instead. Built
   * in a single pass over the completed jobs (the caller memoises it), so the
   * trail is walked at most once per invocation regardless of how many
   * connected ports resolve through it. The newest completed job for a node
   * wins: within one run, job IDs are assigned monotonically, so the highest
   * ID is the latest run — which is what a source re-run in a loop iteration
   * should contribute.
   *
   * @return array<string, array<string, mixed>>
   *   Each node's port-keyed output, keyed by source node ID. Empty when there
   *   is no pipeline (job recording off).
   */
  private function latestTrailOutputs(): array {
    if ($this->pipeline === NULL) {
      return [];
    }
    return array_map(
      static fn (array $entry): array => $entry['output'],
      ConnectedInputResolver::latestOutputsByNode($this->pipeline->getJobsByStatus(JobStatus::Completed->value)),
    );
  }

}
