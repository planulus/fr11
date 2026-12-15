<?php

declare(strict_types=1);

namespace Drupal\flowdrop_stategraph\Service;

use Drupal\Core\Entity\EntityInterface;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\DTO\ExecutionEdge;
use Drupal\flowdrop\DTO\JsApi\Edge as TransportEdge;
use Drupal\flowdrop\DTO\LoopMap;
use Drupal\flowdrop\Exception\NodeProcessingException;
use Drupal\flowdrop\Exception\WorkflowStopException;
use Drupal\flowdrop\Utility\BranchActivation;
use Drupal\flowdrop\Utility\GatewayBranches;
use Drupal\flowdrop\Utility\EdgePortClassifier;
use Drupal\flowdrop\Utility\LoopRound;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionResult;
use Drupal\flowdrop_runtime\Exception\BookkeepingException;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Constants\PausedReason;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineJobLookupInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_pipeline\Service\FailureRecorderInterface;
use Drupal\flowdrop_pipeline\Service\JobGenerationService;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationResponse;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext;
use Drupal\flowdrop\DTO\Tool\ToolPlan;
use Drupal\flowdrop\DTO\Tool\ToolPlanBinding;
use Drupal\flowdrop_runtime\Exception\ToolWiringException;
use Drupal\flowdrop_runtime\Service\Tool\ToolCollectionFactoryInterface;
use Drupal\flowdrop_runtime\Service\Tool\ToolPlanBuilderInterface;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Drupal\flowdrop_workflow\DTO\WorkflowDTO;
use Drupal\flowdrop_orchestration\DTO\Snapshot\NodeSnapshot;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_orchestration\Exception\InterruptExceptionInterface;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_runtime\Exception\OrchestrationException;
use Drupal\flowdrop_runtime\Service\Observer\JobObserverRegistryInterface;
use Drupal\flowdrop_runtime\Service\Orchestrator\AbstractOrchestratorBase;
use Drupal\flowdrop_runtime\Service\Orchestrator\PipelineExecutorInterface;
use Drupal\flowdrop_runtime\Service\RealTime\RealTimeManagerInterface;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeServiceInterface;
use Drupal\flowdrop_runtime\Service\Storage\JobStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface;
use Drupal\flowdrop_runtime\Service\WorkflowState\WorkflowStateManagerInterface;
use Drupal\flowdrop_stategraph\Checkpointer\CheckpointerInterface;
use Drupal\flowdrop_stategraph\DTO\ExecutionConfig;
use Drupal\flowdrop_stategraph\DTO\GraphState;
use Drupal\flowdrop_stategraph\DTO\StateUpdate;
use Drupal\flowdrop_stategraph\Exception\MaxIterationsException;
use Drupal\flowdrop_stategraph\Plugin\FlowDropNodeProcessor\StateAwareProcessorInterface;
use Drupal\flowdrop_runtime\Event\PipelineCompletedEvent;
use Drupal\flowdrop_runtime\Event\SessionContext;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * StateGraph Orchestrator - stateful graph execution with checkpointing.
 *
 * This orchestrator provides:
 * - Typed state with reducer-based updates.
 * - Checkpointing for durable execution.
 * - Conditional edge routing for loops.
 * - Iteration limits for safety.
 * - Thread-based conversation continuity.
 *
 * @see \Drupal\flowdrop_runtime\Service\Orchestrator\AbstractOrchestratorBase
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class StateGraphOrchestrator extends AbstractOrchestratorBase implements PipelineExecutorInterface {
  /**
   * Execution-context key holding the namespaced orchestrator type.
   */
  public const CONTEXT_ORCHESTRATOR_TYPE = "orchestrator_type";

  /**
   * Execution-context key holding the stamped stategraph ExecutionConfig.
   */
  public const CONTEXT_STATEGRAPH_CONFIG = "stategraph_config";

  /**
   * Job-metadata key naming why a job was skipped, when the engine knows.
   */
  public const SKIP_REASON_KEY = "skip_reason";

  /**
   * Skip reason: the job's loop round ended before the job could run (SG-21).
   */
  public const SKIP_REASON_SUPERSEDED_ROUND = "superseded_round";

  /**
   * Constructs a new StateGraphOrchestrator.
   *
   * @param \Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface $pipelineStorageRegistry
   *   The pipeline storage registry.
   * @param \Drupal\flowdrop_runtime\Service\Storage\JobStorageInterface $jobStorage
   *   The job storage service.
   * @param \Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeServiceInterface $nodeRuntime
   *   The node runtime service.
   * @param \Drupal\flowdrop_pipeline\Service\JobGenerationService $jobGenerationService
   *   The job generation service.
   * @param \Symfony\Component\EventDispatcher\EventDispatcherInterface $eventDispatcher
   *   The event dispatcher.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger service.
   * @param \Drupal\flowdrop_stategraph\Service\StateManagerInterface $stateManager
   *   The state manager service.
   * @param \Drupal\flowdrop_stategraph\Service\CheckpointerFactory $checkpointerFactory
   *   The checkpointer factory.
   * @param \Drupal\flowdrop_runtime\Service\WorkflowState\WorkflowStateManagerInterface|null $workflowStateManager
   *   The workflow state manager (optional).
   * @param \Drupal\flowdrop_runtime\Service\RealTime\RealTimeManagerInterface|null $realTimeManager
   *   The real-time manager (optional).
   * @param \Drupal\flowdrop_runtime\Service\Tool\ToolCollectionFactoryInterface|null $toolCollectionFactory
   *   Hydrates a consumer's tool-plan entry into live tool bindings right
   *   before the consumer runs — how wired tool nodes reach the agent loop
   *   (optional; without it ToolsAware nodes receive no tools).
   * @param \Drupal\flowdrop_node_type\Service\NodeMetadataResolver|null $nodeMetadataResolver
   *   Re-injects fresh node metadata from the live node type before the run
   *   graph is built, so it reflects the authoritative definition rather than
   *   the stored metadata cache (optional).
   * @param \Drupal\flowdrop_runtime\Service\Observer\JobObserverRegistryInterface|null $observerRegistry
   *   The request-scoped job-completion observer registry (optional).
   * @param \Drupal\flowdrop_runtime\Service\Tool\ToolPlanBuilderInterface|null $toolPlanBuilder
   *   Builds the run's tool plan once, at pipeline creation, before jobs are
   *   generated — where this engine validates tool wiring (optional; without
   *   it no plan is built and consumers run with no tools).
   * @param \Drupal\flowdrop_pipeline\Service\FailureRecorderInterface|null $failureRecorder
   *   The failure recorder (optional; defaults to the built-in one).
   */
  public function __construct(
    PipelineStorageRegistryInterface $pipelineStorageRegistry,
    JobStorageInterface $jobStorage,
    NodeRuntimeServiceInterface $nodeRuntime,
    JobGenerationService $jobGenerationService,
    EventDispatcherInterface $eventDispatcher,
    LoggerInterface $logger,
    protected readonly StateManagerInterface $stateManager,
    protected readonly CheckpointerFactory $checkpointerFactory,
    ?WorkflowStateManagerInterface $workflowStateManager = NULL,
    ?RealTimeManagerInterface $realTimeManager = NULL,
    protected readonly ?ToolCollectionFactoryInterface $toolCollectionFactory = NULL,
    protected readonly ?NodeMetadataResolver $nodeMetadataResolver = NULL,
    ?JobObserverRegistryInterface $observerRegistry = NULL,
    protected readonly ?ToolPlanBuilderInterface $toolPlanBuilder = NULL,
    ?FailureRecorderInterface $failureRecorder = NULL,
  ) {
    parent::__construct(
      $pipelineStorageRegistry,
      $jobStorage,
      $nodeRuntime,
      $jobGenerationService,
      $eventDispatcher,
      $logger,
      $workflowStateManager,
      $realTimeManager,
      $observerRegistry,
      $failureRecorder,
    );
  }

  /**
   * How many entries each per-service cache below keeps before evicting.
   *
   * The service lives as long as the process. A queue worker or daemon runs
   * many pipelines in one process, so an unbounded per-pipeline cache is a
   * leak; a small bound keeps the hot run's entries and lets the rest go.
   */
  private const CACHE_LIMIT = 32;

  /**
   * The page size restoreLoopRounds() reads the job history in.
   *
   * A page, not a chunk of something already in hand: each one is a ranged,
   * indexed query for the next `pipeline_id = :id AND id < :last ORDER BY id
   * DESC` window, so a page the walk never asks for is a page the database
   * never reads.
   * The restore stops as soon as every loop in the map has been answered,
   * which is normally inside the first page, so a history of any length
   * normally costs exactly one such query.
   *
   * The worst case is a loop present in the map that no job has ever been
   * stamped with: the walk cannot know it will never be answered, so it pages
   * to the end of the history — `ceil(N / 50)` queries. Each is still a seek
   * into the index and a bounded read, not a scan, and none of them sorts:
   * the ordering is the index's. That is a cheap worst case, and it is the
   * uncommon one.
   */
  private const LOOP_RESTORE_CHUNK = 50;

  /**
   * Cache of dependency graphs built for tool hydration.
   *
   * Keyed by workflow id AND its changed time, so an edit to the workflow
   * is picked up by the next run instead of served stale for the process's
   * lifetime. Bounded (see CACHE_LIMIT).
   *
   * @var array<string, \Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph>
   */
  private array $toolGraphCache = [];

  /**
   * Per-pipeline cache of the run's tool plan, read from the pipeline once.
   *
   * Bounded (see CACHE_LIMIT).
   *
   * @var array<string, \Drupal\flowdrop\DTO\Tool\ToolPlan>
   */
  private array $toolPlanCache = [];

  /**
   * {@inheritdoc}
   */
  public function getType(): string {
    return OrchestratorHelperInterface::STATEGRAPH;
  }

  /**
   * {@inheritdoc}
   */
  public function orchestrate(OrchestrationRequest $request): OrchestrationResponse {
    $startTime = microtime(TRUE);
    $executionId = '';

    // A terminal snapshot describes a finished run (completed, failed or
    // cancelled): there is nothing left to resume, and rebuilding state
    // from it would re-animate a dead run. Refuse it up front, before the
    // try, so the refusal is never re-wrapped as a generic failure.
    $initialSnapshot = $request->getInitialSnapshot();
    if ($initialSnapshot !== NULL && $initialSnapshot->isTerminal()) {
      throw new OrchestrationException(sprintf(
        'Cannot resume from snapshot "%s" (workflow "%s"): its status "%s" is terminal — a finished run is never resumed. Start a fresh run instead.',
        $initialSnapshot->executionId,
        $request->getWorkflowId(),
        $initialSnapshot->status,
      ));
    }

    try {
      // Extract execution configuration from options.
      $options = $request->getOptions();
      $config = ExecutionConfig::fromArray(self::stringKeyedOrEmpty($options["stategraph"] ?? []));

      // Create checkpointer based on configuration.
      $checkpointer = $this->checkpointerFactory->create($config->checkpointerType);

      // Initialize or restore state.
      if ($initialSnapshot !== NULL) {
        $this->logger->info("Initializing StateGraph from WorkflowSnapshot @id", [
          "@id" => $initialSnapshot->executionId,
        ]);
        $state = $this->convertFromWorkflowSnapshot($initialSnapshot, $config->threadId);
      }
      else {
        $state = $this->initializeState($config, $checkpointer, $request->getInitialData());
      }

      // Create pipeline from workflow using trait. The effective stategraph
      // config (with the resolved thread id) goes into the insert itself, so
      // the run's record says how it was started from its first row and
      // keeps it if the run is refused before its jobs are saved (#3592449).
      // A later executePipeline() — deferred launch or interrupt resume —
      // rebuilds the exact same configuration from it.
      // It is passed as the engine's context rather than an option: options
      // are handed to PipelineCreatedEvent subscribers as the caller's
      // request, and the stamp is the engine's.
      $effectiveConfig = $config->withThreadId($state->threadId);
      $pipeline = $this->createPipelineFromWorkflow(
        $request->getWorkflow(),
        $request->getInitialData(),
        $options,
        self::stateGraphContext($effectiveConfig),
      );

      if ($pipeline === NULL) {
        throw new OrchestrationException("Failed to create pipeline from workflow");
      }

      // Use the pipeline entity ID as the execution ID so the frontend can call
      // GET /api/flowdrop/pipeline/{id} to fetch node statuses.
      $executionId = (string) $pipeline->id();

      // A pipeline the caller created (`pipeline_entity_id`, a session
      // turn) was inserted without the stamp: stamp and save it here. One
      // this method inserted already carries it, and this is a no-op.
      $this->stampStateGraphContext($pipeline, $effectiveConfig);

      $this->logger->info("StateGraph orchestration started", [
        "@execution_id" => $executionId,
        "@workflow_id" => $request->getWorkflowId(),
      ]);

      // Decide every consumer's tool set ONCE, before the first job exists:
      // this is where the Job-mode path validates tool wiring (a tool edge
      // into a node that cannot take tools, a passthrough cycle, duplicate
      // leaf names) instead of running with a silently wrong set. The plan is
      // stamped on the pipeline so queue workers and interrupt resumes
      // hydrate the same set this run started with.
      $this->stampToolPlan($pipeline, $options);

      // Generate jobs for the pipeline. Its save — one, after the jobs —
      // also writes the tool plan set above.
      $this->jobGenerationService->generateJobs($pipeline);

      // Reload pipeline to ensure fresh job references.
      $pipeline = $this->reloadPipeline($pipeline);

      // Execute the pipeline with stateful tracking.
      $response = $this->executePipelineWithState(
        $pipeline,
        $state,
        $config,
        $checkpointer,
        $executionId,
        $startTime
      );

      // Generate and attach workflow snapshot.
      $finalState = GraphState::fromArray(self::stringKeyedOrEmpty($response->getMetadata()["final_state"] ?? []));
      $snapshot = $this->generateStateGraphSnapshot(
        $executionId,
        $request,
        $finalState,
        $response->getResults(),
      );

      if ($snapshot !== NULL && $this->workflowStateManager !== NULL) {
        try {
          $snapshot = $this->workflowStateManager->save($snapshot);
          $this->logger->debug("Saved workflow snapshot @exec for workflow @workflow", [
            "@exec" => $snapshot->executionId,
            "@workflow" => $snapshot->workflowId,
          ]);
        }
        catch (\Exception $e) {
          $this->logger->error("Failed to save workflow snapshot: @error", [
            "@error" => $e->getMessage(),
            "@exec" => $executionId,
          ]);
        }

        $metadata = $response->getMetadata();
        $metadata["snapshot"] = $snapshot->toArray();
        $response = new OrchestrationResponse(
          executionId: $response->getExecutionId(),
          status: $response->getStatus(),
          results: $response->getResults(),
          executionTime: $response->getExecutionTime(),
          metadata: $metadata,
        );
      }

      return $response;
    }
    catch (InterruptExceptionInterface $e) {
      $partialResults = [];
      $persistedInterrupt = NULL;
      if (isset($pipeline)) {
        // A persisted terminal status is never paused over.
        $endedElsewhere = $this->endedElsewhereResponse($pipeline, $executionId, $startTime);
        if ($endedElsewhere !== NULL) {
          $this->settleInterruptOnEndedRun($pipeline, $endedElsewhere);
          return $endedElsewhere;
        }
        $pipeline = $this->reloadPipeline($pipeline);
        $partialResults = $this->collectPartialResultsFromPipeline($pipeline);

        // Pause the pipeline so resume subscribers can detect and restart it.
        $pipeline->pause();
        $this->getPipelineStorage()->save($pipeline);

        // Resolve the persisted interrupt entity (handles both entity- and
        // message-shape exceptions) so the response metadata carries the
        // entity data downstream callers expect.
        $persistedInterrupt = $this->resolvePersistedInterrupt($e, $pipeline);
      }

      return $this->handleInterruptException(
        $e,
        $executionId,
        $request->getWorkflowId(),
        $startTime,
        $partialResults,
        [
          "checkpoint_id" => NULL,
          "thread_id" => NULL,
        ],
        $persistedInterrupt,
      );
    }
    catch (MaxIterationsException $e) {
      $executionTime = microtime(TRUE) - $startTime;

      $this->logger->error("StateGraph execution exceeded max iterations: @message", [
        "@message" => $e->getMessage(),
        "@execution_id" => $executionId,
      ]);

      return new OrchestrationResponse(
        executionId: $executionId,
        status: "max_iterations_exceeded",
        results: [],
        executionTime: $executionTime,
        metadata: [
          "max_iterations" => $e->maxIterations,
          "current_iterations" => $e->currentIterations,
          "node_id" => $e->nodeId,
        ]
      );
    }
    catch (\Exception $e) {
      // Dispatch the event so subscribers add a failure notice to the session.
      // The happy-path dispatch inside executePipelineWithState() is bypassed
      // when an exception escapes the job-execution loop.
      if (isset($pipeline)) {
        $endedElsewhere = $this->endedElsewhereResponse($pipeline, $executionId, $startTime);
        if ($endedElsewhere !== NULL) {
          return $endedElsewhere;
        }
        $this->failPipelineAndDispatch($pipeline, $executionId, $e, $startTime);
      }
      else {
        $this->logger->error("StateGraph orchestration failed: @message", [
          "@message" => $e->getMessage(),
          "@execution_id" => $executionId,
        ]);
      }

      throw new OrchestrationException(
        "StateGraph orchestration failed: " . $e->getMessage(),
        0,
        $e
      );
    }
  }

  /**
   * {@inheritdoc}
   *
   * Executes (or resumes) a pre-existing stategraph pipeline — the entry
   * point used by the deferred launch path and the interrupt-resume
   * subscribers, where the pipeline was created earlier and no
   * OrchestrationRequest exists.
   *
   * The ExecutionConfig is rebuilt from the config stamped on the pipeline
   * at creation time (see {@see stampStateGraphContext()}), falling back to
   * the workflow's declared orchestrator settings. A stamped/declared
   * configuration wins over the $maxIterations argument — the workflow
   * author's intent is authoritative; the argument only bounds pipelines
   * that carry no configuration of their own.
   *
   * State restore: when the thread's latest checkpoint is available (entity
   * checkpointer), execution continues from it; with the default memory
   * checkpointer nothing survives the original request, so state is rebuilt
   * from the pipeline's input data — job statuses on the pipeline still
   * carry run progress, so completed nodes are not re-executed.
   *
   * Workflow snapshots are not generated on this path; they are an artifact
   * of the request/response chat flow and nothing on the deferred or resume
   * paths consumes them.
   */
  public function executePipeline(
    FlowDropPipelineRuntimeInterface $pipeline,
    ?int $maxIterations = 100,
    ?float $maxExecutionTime = NULL,
    ?string $executionId = NULL,
  ): OrchestrationResponse {
    // INT-11: a finished run is never re-entered, whatever is still ready in
    // it. Refused untouched, before anything is stamped or saved — a cancelled
    // run reached by a late resume must stay cancelled.
    if (in_array($pipeline->getStatus(), PipelineStatus::terminalStatuses(), TRUE)) {
      throw new OrchestrationException(sprintf(
        'Pipeline %s is in terminal state "%s" and cannot be re-run. Create a new pipeline for the workflow instead.',
        (string) $pipeline->id(),
        $pipeline->getStatus(),
      ));
    }

    $startTime = microtime(TRUE);
    $executionId = $executionId ?? (string) $pipeline->id();

    $config = $this->resolveConfigForPipeline($pipeline, $maxIterations);
    $checkpointer = $this->checkpointerFactory->create($config->checkpointerType);
    $state = $this->initializeState($config, $checkpointer, $pipeline->getInputData());

    // Re-stamp with the effective thread id so subsequent resumes of this
    // pipeline land on the same thread even if the original stamp is absent.
    $this->stampStateGraphContext($pipeline, $config->withThreadId($state->threadId));

    $this->logger->info("StateGraph pipeline execution started", [
      "@execution_id" => $executionId,
      "@pipeline_id" => $pipeline->id(),
      "@thread_id" => $state->threadId,
    ]);

    try {
      return $this->executePipelineWithState(
        $pipeline,
        $state,
        $config,
        $checkpointer,
        $executionId,
        $startTime,
      );
    }
    catch (InterruptExceptionInterface $e) {
      // A run ended elsewhere while the job raised its question keeps the
      // outcome it has: pausing it here would overwrite a persisted cancel.
      $endedElsewhere = $this->endedElsewhereResponse($pipeline, $executionId, $startTime);
      if ($endedElsewhere !== NULL) {
        $this->settleInterruptOnEndedRun($pipeline, $endedElsewhere);
        return $this->finalizeSignalledRun($endedElsewhere, $state, $config, $checkpointer, NULL);
      }
      $pipeline = $this->reloadPipeline($pipeline);
      $partialResults = $this->collectPartialResultsFromPipeline($pipeline);

      // Pause the pipeline so resume subscribers can detect and restart it.
      $pipeline->pause();
      $this->getPipelineStorage()->save($pipeline);

      $persistedInterrupt = $this->resolvePersistedInterrupt($e, $pipeline);

      return $this->handleInterruptException(
        $e,
        $executionId,
        $pipeline->getWorkflowId(),
        $startTime,
        $partialResults,
        [
          "checkpoint_id" => NULL,
          "thread_id" => $state->threadId,
        ],
        $persistedInterrupt,
      );
    }
    catch (\Exception $e) {
      // Same for a failure: the stored outcome wins and is not announced again.
      $endedElsewhere = $this->endedElsewhereResponse($pipeline, $executionId, $startTime);
      if ($endedElsewhere !== NULL) {
        $this->logger->warning("StateGraph pipeline @id hit an error after it was ended elsewhere: @message", [
          "@id" => $pipeline->id(),
          "@message" => $e->getMessage(),
        ]);
        return $this->finalizeSignalledRun($endedElsewhere, $state, $config, $checkpointer, NULL);
      }
      $this->failPipelineAndDispatch($pipeline, $executionId, $e, $startTime);

      throw new OrchestrationException(
        "StateGraph pipeline execution failed: " . $e->getMessage(),
        0,
        $e,
      );
    }
  }

  /**
   * Stamps the effective stategraph configuration onto the pipeline and saves.
   *
   * Written with the insert of a pipeline orchestrate() creates (handed to
   * createPipelineFromWorkflow() as the engine's context); stamped here,
   * with a save, on a pipeline orchestrate() was handed and by
   * executePipeline() (deferred launch, interrupt resume). Read back by
   * {@see resolveConfigForPipeline()} so deferred execution and interrupt
   * resume reconstruct the configuration the run started with. Also records
   * the namespaced orchestrator type for executor resolution. Saves only when
   * the stamp changed.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline to stamp.
   * @param \Drupal\flowdrop_stategraph\DTO\ExecutionConfig $config
   *   The effective configuration (thread id already resolved).
   */
  protected function stampStateGraphContext(
    FlowDropPipelineRuntimeInterface $pipeline,
    ExecutionConfig $config,
  ): void {
    if ($this->applyStateGraphContext($pipeline, $config)) {
      $this->getPipelineStorage()->save($pipeline);
    }
  }

  /**
   * Sets the effective stategraph configuration on the pipeline, unsaved.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline to stamp.
   * @param \Drupal\flowdrop_stategraph\DTO\ExecutionConfig $config
   *   The effective configuration (thread id already resolved).
   *
   * @return bool
   *   TRUE when the context changed and needs a save; FALSE when the
   *   pipeline already carried exactly this stamp.
   */
  private function applyStateGraphContext(
    FlowDropPipelineRuntimeInterface $pipeline,
    ExecutionConfig $config,
  ): bool {
    $context = $pipeline->getExecutionContext();
    $stamp = self::stateGraphContext($config);
    if (($context[self::CONTEXT_ORCHESTRATOR_TYPE] ?? NULL) === $stamp[self::CONTEXT_ORCHESTRATOR_TYPE]
      && ($context[self::CONTEXT_STATEGRAPH_CONFIG] ?? NULL) === $stamp[self::CONTEXT_STATEGRAPH_CONFIG]) {
      return FALSE;
    }
    $pipeline->setExecutionContext(array_replace($context, $stamp));
    return TRUE;
  }

  /**
   * The execution-context keys that stamp a pipeline as a StateGraph run.
   *
   * @param \Drupal\flowdrop_stategraph\DTO\ExecutionConfig $config
   *   The effective configuration (thread id already resolved).
   *
   * @return array{orchestrator_type: string, stategraph_config: array<string, mixed>}
   *   The namespaced orchestrator type and the effective config.
   */
  private static function stateGraphContext(ExecutionConfig $config): array {
    return [
      self::CONTEXT_ORCHESTRATOR_TYPE => OrchestratorHelperInterface::STATEGRAPH,
      self::CONTEXT_STATEGRAPH_CONFIG => $config->toArray(),
    ];
  }

  /**
   * Rebuilds the ExecutionConfig for a pre-existing pipeline.
   *
   * Resolution order: config stamped on the pipeline's execution context →
   * the workflow's declared orchestrator settings → defaults bounded by the
   * caller's $fallbackMaxIterations. The thread id, when still unresolved,
   * is derived via {@see resolveThreadId()}.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline being executed or resumed.
   * @param int|null $fallbackMaxIterations
   *   Iteration bound to apply only when no stamped or declared
   *   configuration provides one.
   *
   * @return \Drupal\flowdrop_stategraph\DTO\ExecutionConfig
   *   The effective configuration.
   */
  protected function resolveConfigForPipeline(
    FlowDropPipelineRuntimeInterface $pipeline,
    ?int $fallbackMaxIterations,
  ): ExecutionConfig {
    $context = $pipeline->getExecutionContext();

    $stamped = $context[self::CONTEXT_STATEGRAPH_CONFIG] ?? NULL;
    if (is_array($stamped)) {
      $config = ExecutionConfig::fromArray(self::stringKeyedOrEmpty($stamped));
    }
    else {
      // Launcher-created or legacy pipelines: fall back to the workflow's
      // declared orchestrator settings (the author's configuration).
      $settings = [];
      $workflow = $pipeline->getWorkflow();
      if ($workflow !== NULL) {
        $metadata = $workflow->getMetadata();
        $orchestratorSettings = $metadata["orchestrator_settings"] ?? [];
        $settings = self::stringKeyedOrEmpty(
          is_array($orchestratorSettings) ? ($orchestratorSettings["stategraph"] ?? []) : []
        );
        // The common `timeout` setting lives at the settings root and
        // doubles as the loop's execution-time budget.
        if (is_array($orchestratorSettings)
          && isset($orchestratorSettings["timeout"])
          && !isset($settings["timeout"])) {
          $settings["timeout"] = $orchestratorSettings["timeout"];
        }
      }
      if ($fallbackMaxIterations !== NULL
        && !isset($settings["maxIterations"])
        && !isset($settings["max_iterations"])) {
        $settings["maxIterations"] = $fallbackMaxIterations;
      }
      $config = ExecutionConfig::fromArray($settings);
    }

    if ($config->threadId === NULL) {
      $config = $config->withThreadId($this->resolveThreadId($pipeline, $context));
    }

    return $config;
  }

  /**
   * Resolves the checkpoint thread for a pipeline with no explicit thread.
   *
   * Layered resolution:
   * an author-pinned thread id never reaches this method (it arrives via
   * config); a session-attached run shares the chat convention; everything
   * else gets an isolated per-pipeline thread that a later resume can
   * re-derive from the pipeline alone.
   *
   * Session:thread is N:N in real life ("clear conversation" moves a
   * session to a fresh thread; an author pin shares one thread across
   * sessions) — this helper is the single owner of the naming convention,
   * so a future decoupling changes only this method.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline.
   * @param array<string, mixed> $context
   *   The pipeline's execution context.
   *
   * @return string
   *   The resolved thread id.
   */
  protected function resolveThreadId(
    FlowDropPipelineRuntimeInterface $pipeline,
    array $context,
  ): string {
    $session = SessionContext::bag($context);
    $sessionId = is_array($session) ? ($session["session_id"] ?? NULL) : NULL;
    if (($sessionId === NULL || $sessionId === "")
      && $pipeline instanceof FlowDropPipelineInterface) {
      $sessionId = $pipeline->getSessionId();
    }
    if ((is_scalar($sessionId) || $sessionId instanceof \Stringable) && (string) $sessionId !== "") {
      return "playground_session_" . $sessionId;
    }
    return "pipeline_" . $pipeline->id();
  }

  /**
   * Marks the pipeline failed and dispatches PipelineCompletedEvent.
   *
   * Shared by the failure paths of orchestrate() and executePipeline(); the
   * happy-path dispatch inside executePipelineWithState() is bypassed when
   * an exception escapes the job-execution loop.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline that failed.
   * @param string $executionId
   *   The execution id.
   * @param \Exception $exception
   *   The escaping exception.
   * @param float $startTime
   *   The execution start time.
   */
  protected function failPipelineAndDispatch(
    FlowDropPipelineRuntimeInterface $pipeline,
    string $executionId,
    \Exception $exception,
    float $startTime,
  ): void {
    try {
      // Reload before mutating: the caller's instance can predate work the
      // execution loop persisted on its own reloaded copies — most notably
      // the loop-iteration clones the dispatch loop lists — and saving the
      // stale entity would silently revert the job_id references, detaching
      // exactly the failed job this failure is about. The interrupt arm
      // already reloads for the same reason.
      $pipeline = $this->reloadPipeline($pipeline);
      $executionTimeUs = (int) round((microtime(TRUE) - $startTime) * 1000000);
      $context = $pipeline->getExecutionContext();
      $context["execution_time_us"] = $executionTimeUs;
      unset($context[PausedReason::CONTEXT_KEY]);
      $pipeline->setExecutionContext($context);
      // Fail-safe: the status transition must land even if the message
      // cannot be stored (#3592447).
      $this->failureRecorder->markFailed($pipeline, fn () => $this->getPipelineStorage()->save($pipeline), $exception->getMessage(), $exception);
      $this->eventDispatcher->dispatch(
        new PipelineCompletedEvent($context, $executionId, PipelineStatus::Failed->value, $executionTimeUs, (string) $pipeline->id()),
        PipelineCompletedEvent::NAME,
      );
    }
    catch (\Throwable $dispatchError) {
      $this->logger->error("Failed to dispatch PipelineCompletedEvent after failure: @msg", [
        "@msg" => $dispatchError->getMessage(),
      ]);
    }

    $this->logger->error("StateGraph orchestration failed: @message", [
      "@message" => $exception->getMessage(),
      "@execution_id" => $executionId,
    ]);
  }

  /**
   * {@inheritdoc}
   */
  protected function getPipelineLabelSuffix(): string {
    return " - StateGraph Pipeline " . date("Y-m-d H:i:s");
  }

  /**
   * {@inheritdoc}
   */
  protected function buildPipelineExecutionContext(array $options): array {
    $context = parent::buildPipelineExecutionContext($options);

    // Store the session bag for interrupt handlers, under `session` whether
    // the caller passed it as `session` or as the pre-2.x `playground`.
    $session = SessionContext::bag($options);
    if ($session !== NULL) {
      $context[SessionContext::CONTEXT_KEY] = $session;
    }

    return $context;
  }

  /**
   * Initializes or restores state based on configuration.
   *
   * @param \Drupal\flowdrop_stategraph\DTO\ExecutionConfig $config
   *   The execution configuration.
   * @param \Drupal\flowdrop_stategraph\Checkpointer\CheckpointerInterface $checkpointer
   *   The checkpointer instance.
   * @param array<string, mixed> $initialData
   *   The initial data for new executions.
   *
   * @return \Drupal\flowdrop_stategraph\DTO\GraphState
   *   The initialized or restored state.
   *
   * @throws \Drupal\flowdrop_runtime\Exception\OrchestrationException
   *   When the explicitly requested checkpoint captures a terminal state —
   *   a finished run is never resumed.
   */
  private function initializeState(
    ExecutionConfig $config,
    CheckpointerInterface $checkpointer,
    array $initialData,
  ): GraphState {
    if ($config->resumeFromCheckpoint !== NULL) {
      $checkpoint = $checkpointer->get($config->resumeFromCheckpoint);
      if ($checkpoint !== NULL) {
        // An explicit checkpoint resume re-enters THAT run mid-flight. A
        // checkpoint whose state is already terminal (the workflow_end
        // checkpoint of a completed, failed or cancelled run) has nothing
        // left to resume — re-entering it would re-fire side-effecting nodes.
        if ($checkpoint->state->isTerminal()) {
          throw new OrchestrationException(sprintf(
            'Cannot resume from checkpoint "%s" (thread "%s"): it captures a finished run with status "%s" — a terminal state is never resumed. Start a fresh run, or continue the conversation via its thread id without an explicit checkpoint.',
            $config->resumeFromCheckpoint,
            $checkpoint->threadId,
            $checkpoint->state->resolveSnapshotStatus(),
          ));
        }
        $this->logger->debug("Restoring state from checkpoint @id", [
          "@id" => $config->resumeFromCheckpoint,
        ]);
        return $this->stateManager->restoreFromCheckpoint($checkpoint);
      }
      $this->logger->warning("Checkpoint @id not found, creating new state", [
        "@id" => $config->resumeFromCheckpoint,
      ]);
    }

    // Thread continuity deliberately has NO terminal gate: restoring the
    // latest checkpoint of a thread (typically the workflow_end state of the
    // previous turn) seeds a NEW run with the accumulated conversation
    // state — it does not re-enter the finished run. Sessions depend on it.
    // Because it IS a new run, everything the previous RUN owned is dropped
    // from the seed — its outcome, so the new turn reports its own status
    // rather than a verdict it never earned, and its execution position
    // (iterator, iteration count, current node), so the new turn starts its
    // loops from the beginning instead of resuming an exhausted one.
    // A non-terminal checkpoint is a paused run and is restored untouched:
    // that is a genuine resume and must keep its position.
    if ($config->threadId !== NULL) {
      $latestCheckpoint = $checkpointer->getLatest($config->threadId);
      if ($latestCheckpoint !== NULL) {
        $this->logger->debug("Resuming thread @thread from checkpoint @id", [
          "@thread" => $config->threadId,
          "@id" => $latestCheckpoint->id,
        ]);
        $restored = $this->stateManager->restoreFromCheckpoint($latestCheckpoint);
        return $restored->isTerminal() ? $restored->withRunStateCleared() : $restored;
      }
    }

    return $this->stateManager->createInitialState($config->threadId, $initialData);
  }

  /**
   * Executes a pipeline with stateful tracking.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline to execute.
   * @param \Drupal\flowdrop_stategraph\DTO\GraphState $state
   *   The current graph state.
   * @param \Drupal\flowdrop_stategraph\DTO\ExecutionConfig $config
   *   The execution configuration.
   * @param \Drupal\flowdrop_stategraph\Checkpointer\CheckpointerInterface $checkpointer
   *   The checkpointer.
   * @param string $executionId
   *   The execution ID.
   * @param float $startTime
   *   The start time.
   *
   * @return \Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationResponse
   *   The orchestration response.
   */
  private function executePipelineWithState(
    FlowDropPipelineRuntimeInterface $pipeline,
    GraphState $state,
    ExecutionConfig $config,
    CheckpointerInterface $checkpointer,
    string $executionId,
    float $startTime,
  ): OrchestrationResponse {
    if ($pipeline->isReadyToStart() || $pipeline->isPaused()) {
      // Re-entry clears a stale budget-pause reason from the previous run
      // segment — otherwise a resume that completes (or fails) would still
      // report the old reason on the status endpoint.
      $context = $pipeline->getExecutionContext();
      if (isset($context[PausedReason::CONTEXT_KEY])) {
        unset($context[PausedReason::CONTEXT_KEY]);
        $pipeline->setExecutionContext($context);
      }
      $pipeline->markAsStarted();
      $this->getPipelineStorage()->save($pipeline);
    }

    $results = [];
    $executedJobs = [];
    $iteration = 0;
    $lastCheckpointId = NULL;
    $nodeIterationCounts = [];
    // Extent as it was when this run's jobs were generated — not as the
    // workflow reads now. $loopRounds counts rounds PER LOOP; the per-node
    // counts above stay what they always were (result keys and the legacy
    // loop_iteration stamp), because they answer a different question.
    $rawLoopMap = $pipeline->getExecutionContext()[LoopMap::CONTEXT_KEY] ?? NULL;
    $loopMap = LoopMap::fromArray($rawLoopMap);
    if ($rawLoopMap !== NULL && $loopMap->isEmpty() && !self::isEmptyLoopMapSnapshot($rawLoopMap)) {
      // A pipeline generated before extent existed has no snapshot at all and
      // takes the per-node fallback quietly. A snapshot that is PRESENT and
      // restores to nothing is different: every loop in this run silently
      // loses its round bound, and nothing downstream would say so. A
      // snapshot that is present and well-formed but EMPTY is the ordinary
      // case of a workflow with no loops — the fallback then bounds nothing,
      // and there is nothing to warn about.
      $this->logger->warning("Pipeline @pipeline has a loop-extent snapshot that could not be restored; loops in this run fall back to the per-node bound.", [
        "@pipeline" => $pipeline->id(),
      ]);
    }
    $loopRounds = $this->restoreLoopRounds($pipeline, $loopMap);
    $pauseReason = NULL;
    $stopRequested = FALSE;
    // The iteration budget is spent PER RUN SEGMENT: `$iteration` restarts at
    // zero here, and a resume is documented to get a fresh window (ORC-10).
    // The state's own counter does not restart — a resumed run restores the
    // position it paused at — so the StateManager guard has to be told which
    // window it is bounding. Handing it the bare budget instead measured the
    // segment from the start of the RUN: the first wave after a
    // max-iterations resume pushed the restored count past the cap and threw
    // MaxIterationsException out of the loop, failing a run whose jobs had
    // all just completed (#3592411).
    $stateIterationCeiling = $state->iterationCount + $config->maxIterations;
    // TRUE once a pass found no ready job AND a fresh load agreed. Only then
    // is "nothing left to run" the loop's own verdict; every other exit is a
    // budget break (reason stamped) or a terminal stop.
    $drained = FALSE;

    while (TRUE) {
      // Poll for inward Cancel/Pause signals before each iteration. The
      // flowdrop_interrupt subscriber answers via PipelineSignalPollEvent;
      // a non-null response means the pipeline was cancelled or paused
      // and we should stop here. Mirrors SynchronousPipelineOrchestrator.
      $signalResponse = $this->pollPipelineSignal($pipeline, $executionId, $startTime);
      if ($signalResponse !== NULL) {
        return $this->finalizeSignalledRun(
          $signalResponse,
          $state,
          $config,
          $checkpointer,
          $lastCheckpointId,
        );
      }

      if ($iteration >= $config->maxIterations) {
        $pauseReason = PausedReason::MAX_ITERATIONS;
        $this->logger->info("Reached max iterations (@max)", [
          "@max" => $config->maxIterations,
        ]);
        break;
      }

      // Enforce the time budget (the orchestrator settings' `timeout`).
      // Breaking here lands in the post-loop status handling: remaining
      // ready jobs pause the pipeline, same as the max-iterations break.
      // The stamped reason turns the pause into a pending system Pause
      // signal (BudgetPauseSignalSubscriber), so `POST .../resume` and
      // inbox resolution can continue the run with a fresh budget window.
      if ($config->maxExecutionTime !== NULL
        && (microtime(TRUE) - $startTime) >= $config->maxExecutionTime) {
        $pauseReason = PausedReason::TIME_BUDGET;
        $this->logger->info("Reached max execution time (@time seconds)", [
          "@time" => round($config->maxExecutionTime, 2),
        ]);
        break;
      }

      $pipeline = $this->reloadPipeline($pipeline);
      $readyJobs = $this->jobGenerationService->getReadyJobs($pipeline);

      // Clause 2 of the per-iteration staleness barrier, alongside readiness
      // in the same pass. StateGraph is the only orchestrator that reaches
      // this: rounds only ever differ because ::createLoopIterationJob()
      // advances a stamp, which lives here. Everywhere else every job carries
      // the round-0 stamp job generation wrote, so no source is ever behind,
      // Clause 1 never gates and there is nothing for Clause 2 to terminate.
      //
      // A routed failure can satisfy an error handler that was waiting on it,
      // so readiness is re-evaluated when a verdict was reached — otherwise
      // the handler would not run until the next scheduling pass, and would
      // not run at all if this one had no other ready job.
      if ($this->failUnsatisfiableJobs($pipeline, $executionId) > 0) {
        $pipeline = $this->reloadPipeline($pipeline);
        $readyJobs = $this->jobGenerationService->getReadyJobs($pipeline);
      }

      if (empty($readyJobs)) {
        // An empty set is the run's exit condition, so it is confirmed on a
        // fresh load before it is acted on. A pass has been seen to promote a
        // job to pending and not get it back — a stale entity-cache entry
        // written by a concurrent request (#3592444) — and until now the only
        // second opinion was the post-loop check, which could do nothing but
        // pause the run with no reason to stamp, leaving the ready job behind
        // and a parent WorkflowNode waiting on it. A second opinion that
        // finds work re-schedules it; one that agrees ends the run, and the
        // terminal ladder takes that as final (ORC-11).
        $pipeline = $this->reloadPipeline($pipeline);
        $readyJobs = $this->jobGenerationService->getReadyJobs($pipeline);
        if (empty($readyJobs)) {
          $drained = TRUE;
          break;
        }
        $this->logger->warning("Pipeline @pipeline: a scheduling pass saw no ready job but a fresh load finds @count; continuing.", [
          "@pipeline" => $pipeline->id(),
          "@count" => count($readyJobs),
        ]);
      }

      foreach ($readyJobs as $job) {
        // INT-5/INT-11: an entity-level cancel is not a signal row, so it is
        // seen by re-reading the run before each job.
        $endedElsewhere = $this->endedElsewhereResponse($pipeline, $executionId, $startTime);
        if ($endedElsewhere !== NULL) {
          return $this->finalizeSignalledRun($endedElsewhere, $state, $config, $checkpointer, $lastCheckpointId);
        }
        $nodeId = $job->getNodeId();
        $nodeIteration = $nodeIterationCounts[$nodeId] ?? 0;

        $state = $this->stateManager->applyUpdate(
          $state,
          StateUpdate::create(["currentNodeId" => $nodeId]),
          $stateIterationCeiling
        );

        $resultKey = $nodeIteration > 0 ? "{$nodeId}:{$nodeIteration}" : $nodeId;
        try {
          $jobResult = $this->executeJobWithState($job, $pipeline, $state, $executionId);
        }
        catch (WorkflowStopException $e) {
          // A terminal node ended the run cleanly. Record its payload and stop
          // scheduling; downstream and unprocessed sibling jobs are abandoned.
          $results[$resultKey] = $e->getResult();
          $executedJobs[] = $job->id();
          $stopRequested = TRUE;
          break;
        }

        // Skipped for want of an input (CFG-21): no result, no checkpoint and
        // nothing dispatched along its edges.
        if (($jobResult["skipped"] ?? FALSE) === TRUE) {
          continue;
        }

        $results[$resultKey] = $jobResult["output"];
        $nodeIterationCounts[$nodeId] = $nodeIteration + 1;

        if (isset($jobResult["stateUpdate"])) {
          $state = $this->stateManager->applyUpdate(
            $state,
            $jobResult["stateUpdate"],
            $stateIterationCeiling
          );
        }

        if ($config->createCheckpoints) {
          $checkpoint = $this->stateManager->createCheckpoint(
            $state,
            $nodeId,
            $lastCheckpointId
          );
          $checkpointer->put($checkpoint);
          $lastCheckpointId = $checkpoint->id;
        }

        $executedJobs[] = $job->id();

        $sourceOutput = is_array($jobResult["output"] ?? NULL) ? $jobResult["output"] : [];
        // Only a branch-emitting source needs its branch set resolved; for an
        // ordinary node the gate short-circuits and never consults it.
        $declaredBranches = BranchActivation::declaresBranches($sourceOutput)
          ? self::declaredBranchesFor($job)
          : NULL;

        // Decide per EDGE, dispatch per TARGET. The two are not the same: a
        // source can reach one target by several edges, and rejecting one of
        // them says nothing about the others. Deciding per target instead
        // would drop a live forward edge because a loopback edge beside it
        // was gated off.
        $nextNodes = [];
        $loopbackTargets = [];
        foreach ($this->outgoingEdges($nodeId, $pipeline) as $edge) {
          $targetId = $edge->getTarget();
          if ($targetId === "" || isset($nextNodes[$targetId])) {
            // Already reached by an earlier edge — one dispatch is enough,
            // and this is where parallel edges to one target are OR'd.
            continue;
          }

          if (EdgePortClassifier::isLoopbackTarget($edge->getTargetHandle())) {
            // A gateway wired into a loop expresses termination by branch:
            // re-enter only over an edge whose branch is active.
            if (!self::isLoopbackBranchActive(
              self::loopbackBranchName($edge),
              $sourceOutput,
              $declaredBranches
            )) {
              $this->logger->debug("Loop re-entry into @target skipped: no active branch from @source", [
                "@target" => $targetId,
                "@source" => $nodeId,
              ]);
              continue;
            }

            if (!$this->shouldFollowLoopbackEdge(
              $state,
              $targetId,
              $loopMap,
              $loopRounds,
              $nodeIterationCounts,
              $config->maxIterations
            )) {
              continue;
            }

            $loopbackTargets[$targetId] = TRUE;
          }

          $nextNodes[$targetId] = TRUE;
        }

        // The clones this source's dispatch mints are listed on the pipeline
        // by ONE save after the loop, not one save per clone (#3592449). No
        // node runs in between, so a poller sees them appear together, as
        // soon as before. A process that dies between a clone's own save and
        // this one leaves that clone unlisted — exactly what dying between
        // the two saves of a single clone always did: the clone is idle (or
        // pending, if a later target's readiness pass promoted it), carries
        // `pipeline_id`, and is never scheduled, since readiness only walks
        // the listed jobs.
        $minted = FALSE;
        foreach (array_keys($nextNodes) as $nextNodeId) {
          $minted = $this->ensureJobExistsForNode(
            $nextNodeId,
            $pipeline,
            $state,
            $job,
            $nodeIterationCounts[$nextNodeId] ?? 0,
            $loopMap,
            $loopRounds,
            isset($loopbackTargets[$nextNodeId])
          ) || $minted;
        }
        if ($minted) {
          $this->getPipelineStorage()->save($pipeline);
        }
      }

      if ($stopRequested) {
        break;
      }

      $state = $this->stateManager->incrementIteration($state, $stateIterationCeiling);
      $iteration++;
    }

    // The final status write must not overwrite a terminal one that is
    // already persisted (ORC-15: that outcome was announced by its owner).
    $endedElsewhere = $this->endedElsewhereResponse($pipeline, $executionId, $startTime);
    if ($endedElsewhere !== NULL) {
      return $this->finalizeSignalledRun($endedElsewhere, $state, $config, $checkpointer, $lastCheckpointId);
    }

    $executionTime = microtime(TRUE) - $startTime;
    $pipeline = $this->reloadPipeline($pipeline);

    // Only a budget pause with ready jobs remaining stamps a reason; the
    // HITL (interrupted-jobs) pause deliberately carries none — the reason
    // is what gates the automatic Pause-signal creation downstream.
    $stampedPauseReason = NULL;

    // The remaining work is read once, and only when the loop did not itself
    // settle the question: a drained exit was confirmed on a fresh load, and a
    // terminal stop abandons whatever is left by design.
    $remainingReadyJobs = ($drained || $stopRequested)
      ? []
      : $this->jobGenerationService->getReadyJobs($pipeline);

    if ($this->hasUnhandledFailedJobs($pipeline)) {
      $pipeline->markAsFailed("Some jobs failed during execution");
      $state = $this->stateManager->markError($state, "Pipeline execution failed");
      $status = PipelineStatus::Failed->value;
      $this->markRemainingJobsAsSkipped($pipeline);
    }
    elseif ($pipeline->hasInterruptedJobs()) {
      $pipeline->pause();
      $status = PipelineStatus::Paused->value;
      $this->logger->info("Pipeline @id paused due to interrupted jobs", [
        "@id" => $pipeline->id(),
      ]);
    }
    elseif (!empty($remainingReadyJobs) && $pauseReason === NULL) {
      // Unreachable by construction: ready work outlives the loop only over a
      // budget break, and every budget break stamps its reason. If a future
      // exit path forgets to, this is a scheduler defect and is reported as
      // one. It used to be a pause "on unknown budget" — a pause with no
      // reason is what the session layer reads as a HITL hold, so the run sat
      // in awaiting_input with no question pending (#3592444).
      $this->logger->error("Pipeline @id stopped scheduling with @count ready job(s) and no budget reason; failing the run rather than pausing it without one.", [
        "@id" => $pipeline->id(),
        "@count" => count($remainingReadyJobs),
      ]);
      $pipeline->markAsFailed("Scheduler stopped with ready jobs and no budget reason");
      $state = $this->stateManager->markError($state, "Scheduler stopped with ready jobs and no budget reason");
      $status = PipelineStatus::Failed->value;
      $this->markRemainingJobsAsSkipped($pipeline);
    }
    elseif (!empty($remainingReadyJobs)) {
      $pipeline->pause();
      $status = PipelineStatus::Paused->value;
      $stampedPauseReason = $pauseReason;
      $this->logger->info("Pipeline @id paused on @reason with ready jobs remaining; resumable via Pause-signal resolution", [
        "@id" => $pipeline->id(),
        "@reason" => $pauseReason,
      ]);
    }
    else {
      $pipeline->markAsCompleted($results);
      $state = $this->stateManager->markComplete($state);
      $status = PipelineStatus::Completed->value;
      $this->markRemainingJobsAsSkipped($pipeline);
    }

    $executionTimeUs = (int) round($executionTime * 1000000);
    $pipelineContext = $pipeline->getExecutionContext();
    $pipelineContext["execution_time_us"] = $executionTimeUs;
    if ($stampedPauseReason !== NULL) {
      $pipelineContext[PausedReason::CONTEXT_KEY] = $stampedPauseReason;
    }
    else {
      unset($pipelineContext[PausedReason::CONTEXT_KEY]);
    }
    $pipeline->setExecutionContext($pipelineContext);
    $this->getPipelineStorage()->save($pipeline);

    // The status above is saved: this loop ended the run. A failure while
    // announcing it or writing the final checkpoint must not reach the
    // callers' catches, which would take the persisted terminal status for
    // another process's and answer "ended elsewhere" (or fail a completed
    // run, ORC-15). It is logged; the run keeps the outcome it has.
    try {
      $this->eventDispatcher->dispatch(
        new PipelineCompletedEvent($pipelineContext, $executionId, $status, $executionTimeUs, (string) $pipeline->id()),
        PipelineCompletedEvent::NAME,
      );

      if ($config->createCheckpoints) {
        $finalCheckpoint = $this->stateManager->createCheckpoint(
          $state,
          "workflow_end",
          $lastCheckpointId
        );
        $checkpointer->put($finalCheckpoint);
      }
    }
    catch (\Exception $e) {
      $this->logger->error("Pipeline @pipeline_id was saved as @status, but announcing it or writing its final checkpoint failed: @message", [
        "@pipeline_id" => $pipeline->id(),
        "@status" => $status,
        "@message" => $e->getMessage(),
      ]);
    }

    $this->logger->info("StateGraph execution @status in @time seconds", [
      "@status" => $status,
      "@time" => round($executionTime, 3),
      "@executed_jobs" => count($executedJobs),
    ]);

    return new OrchestrationResponse(
      executionId: $executionId,
      status: $status,
      results: $results,
      executionTime: $executionTime,
      metadata: [
        "pipeline_id" => $pipeline->id(),
        "executed_jobs" => $executedJobs,
        "iterations" => $iteration,
        "total_jobs" => count($pipeline->getJobs()),
        "thread_id" => $state->threadId,
        "final_state" => $state->toArray(),
        "node_iteration_counts" => $nodeIterationCounts,
      ]
    );
  }

  /**
   * Finalizes a run stopped by an inward Cancel or Pause signal.
   *
   * A cancelled run is finished, so its state records the cancellation and —
   * when checkpoints are enabled — a final `workflow_end` checkpoint persists
   * it. That is what makes CANCELLED survive the checkpoint round-trip: the
   * status is stored, never re-derived from `isComplete` (which cannot tell
   * cancellation from completion). The final state also rides on the response
   * metadata, the same channel a normally-finishing run uses, so the workflow
   * snapshot generated afterwards reports CANCELLED too.
   *
   * A pause is not an outcome and is passed through untouched.
   *
   * @param \Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationResponse $signalResponse
   *   The response built by the signal handler.
   * @param \Drupal\flowdrop_stategraph\DTO\GraphState $state
   *   The state as of the last completed node.
   * @param \Drupal\flowdrop_stategraph\DTO\ExecutionConfig $config
   *   The execution configuration.
   * @param \Drupal\flowdrop_stategraph\Checkpointer\CheckpointerInterface $checkpointer
   *   The checkpointer.
   * @param string|null $lastCheckpointId
   *   The most recent checkpoint id, parent of the final checkpoint.
   *
   * @return \Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationResponse
   *   The response to return from orchestration.
   */
  private function finalizeSignalledRun(
    OrchestrationResponse $signalResponse,
    GraphState $state,
    ExecutionConfig $config,
    CheckpointerInterface $checkpointer,
    ?string $lastCheckpointId,
  ): OrchestrationResponse {
    if ($signalResponse->getStatus() !== WorkflowSnapshot::STATUS_CANCELLED) {
      return $signalResponse;
    }

    $cancelledState = $this->stateManager->markCancelled($state);

    if ($config->createCheckpoints) {
      $finalCheckpoint = $this->stateManager->createCheckpoint(
        $cancelledState,
        "workflow_end",
        $lastCheckpointId,
      );
      $checkpointer->put($finalCheckpoint);
    }

    $metadata = $signalResponse->getMetadata();
    $metadata["thread_id"] = $cancelledState->threadId;
    $metadata["final_state"] = $cancelledState->toArray();

    return new OrchestrationResponse(
      executionId: $signalResponse->getExecutionId(),
      status: $signalResponse->getStatus(),
      results: $signalResponse->getResults(),
      executionTime: $signalResponse->getExecutionTime(),
      metadata: $metadata,
    );
  }

  /**
   * Collects partial results from completed jobs in a pipeline.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline to collect results from.
   *
   * @return array<string, mixed>
   *   The partial results keyed by nodeId or nodeId:iteration.
   */
  private function collectPartialResultsFromPipeline(
    FlowDropPipelineRuntimeInterface $pipeline,
  ): array {
    $completedJobs = $pipeline->getJobsByStatus(JobStatus::Completed->value);

    usort($completedJobs, function (FlowDropJobInterface $a, FlowDropJobInterface $b): int {
      $aId = $a->id();
      $bId = $b->id();
      if ($aId === NULL || $bId === NULL) {
        return 0;
      }
      return (int) $aId <=> (int) $bId;
    });

    $partialResults = [];
    $nodeOccurrences = [];

    foreach ($completedJobs as $completedJob) {
      $nodeId = $completedJob->getNodeId();
      $outputData = $completedJob->getOutputData();

      if (empty($outputData)) {
        continue;
      }

      $metadata = $completedJob->getMetadata();
      $loopIteration = $metadata["loop_iteration"] ?? NULL;
      if (!is_scalar($loopIteration) && !$loopIteration instanceof \Stringable) {
        $loopIteration = NULL;
      }

      if (!isset($nodeOccurrences[$nodeId])) {
        $nodeOccurrences[$nodeId] = 0;
      }
      $currentOccurrence = $nodeOccurrences[$nodeId];
      $nodeOccurrences[$nodeId]++;

      if ($loopIteration !== NULL) {
        $resultKey = "{$nodeId}:{$loopIteration}";
      }
      elseif ($currentOccurrence > 0) {
        $resultKey = "{$nodeId}:{$currentOccurrence}";
      }
      else {
        $resultKey = $nodeId;
      }

      $partialResults[$resultKey] = $outputData;
    }

    return $partialResults;
  }

  /**
   * Ensures a job exists for a node, creating one if needed for loop iteration.
   *
   * @param string $nodeId
   *   The node ID to create a job for.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline.
   * @param \Drupal\flowdrop_stategraph\DTO\GraphState $state
   *   The current graph state.
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $sourceJob
   *   The job that triggered this.
   * @param int $loopIteration
   *   The loop iteration number.
   * @param \Drupal\flowdrop\DTO\LoopMap $loopMap
   *   The run's loop-extent snapshot.
   * @param array<string, int> $loopRounds
   *   Rounds so far, keyed by loop id. Advanced here, by reference: creating
   *   the clone IS the start of the next round, and doing it anywhere else
   *   would either double-count (two sources re-entering one head in the same
   *   scheduler pass) or count a round that never ran (an existing live job
   *   short-circuits below).
   * @param bool $viaLoopback
   *   TRUE when this dispatch came over a loopback edge. A forward dispatch of
   *   a loop head is entry, not re-entry, and must not advance the round.
   *
   * @return bool
   *   TRUE when a loop-iteration job was created and added to $pipeline. The
   *   pipeline is NOT saved here: the caller saves it once for every clone a
   *   source's dispatch mints.
   */
  private function ensureJobExistsForNode(
    string $nodeId,
    FlowDropPipelineRuntimeInterface $pipeline,
    GraphState $state,
    FlowDropJobInterface $sourceJob,
    int $loopIteration,
    LoopMap $loopMap,
    array &$loopRounds,
    bool $viaLoopback = FALSE,
  ): bool {
    // A dispatch is absorbed by an existing job for the node ONLY when that
    // job belongs to the round being dispatched. A job's `loops` stamp is the
    // round it executes in (SG-17), and the staleness barrier (SG-19/SG-20)
    // reads it as ground truth; reusing a job minted for an older round would
    // run this round's work under last round's stamp, and the consumer minted
    // afterwards — stamped correctly — would then see its source as
    // round-behind and fail under SG-20 with nothing upstream left to wait
    // for. The sweep in retireSupersededBodyJobs() retires such jobs when the
    // round advances, so a behind job found here is a hole in that sweep; it
    // is retired all the same, and loudly, rather than absorbed. (SG-21)
    $currentStamp = self::loopStampFor($loopMap, $nodeId, $loopRounds);
    foreach ([JobStatus::Idle->value, JobStatus::Pending->value] as $status) {
      foreach ($pipeline->getJobsByStatus($status) as $existing) {
        if ($existing->getNodeId() !== $nodeId) {
          continue;
        }
        if (!LoopRound::isBehind($existing->getMetadata()[LoopMap::JOB_METADATA_KEY] ?? NULL, $currentStamp)) {
          return FALSE;
        }
        $this->logger->warning("Job @job for node @node was minted for an older round and survived the re-entry sweep; retiring it instead of reusing it.", [
          "@job" => $existing->id(),
          "@node" => $nodeId,
        ]);
        $this->retireSupersededJob($existing);
      }
    }

    $readyJobs = $this->jobGenerationService->getReadyJobs($pipeline);
    foreach ($readyJobs as $readyJob) {
      if ($readyJob->getNodeId() === $nodeId
        && !LoopRound::isBehind($readyJob->getMetadata()[LoopMap::JOB_METADATA_KEY] ?? NULL, $currentStamp)) {
        return FALSE;
      }
    }

    $originalJob = $this->findOriginalJobForNode($nodeId, $pipeline);
    if ($originalJob === NULL) {
      $this->logger->warning("No original job found for node @node", [
        "@node" => $nodeId,
      ]);
      return FALSE;
    }

    // Below every early return above, so a re-entry absorbed by a job that
    // already exists does not advance the round. The absorbed round does run,
    // on the existing job, and goes uncounted — so the counter reads LOW, and a
    // low counter LOOSENS the bound: the loop gets more rounds than the author
    // configured. That is the same class of defect as the lagging per-node
    // count this replaced, not a conservative fallback.
    //
    // It is tolerated because it cannot be reached on a loop head, which is the
    // only node whose round this advances: the early returns above fire when an
    // idle or ready job for the node already exists AT THE CURRENT ROUND, and a
    // head that is being re-entered has no such job — the job for the new round
    // is the one this call is about to create. The one shape that does reach
    // it is two tails of one loop firing in the same round: the second
    // re-entry finds the head job the first one minted, which is correct
    // (one round, one head job) and is why the round-aware check above must
    // compare against the stamp BEFORE the advance, not after.
    //
    // Advancing the round also retires every body job still waiting on the
    // round that just ended (SG-21), so the new round starts with no live job
    // in the body but the head clone created below.
    if ($viaLoopback) {
      $this->advanceLoopRound($loopMap, $nodeId, $loopRounds);
      $this->retireSupersededBodyJobs($pipeline, $loopMap, $nodeId, $loopRounds);
    }

    $this->createLoopIterationJob(
      $nodeId,
      $pipeline,
      $originalJob,
      $sourceJob,
      $loopIteration,
      $state,
      self::loopStampFor($loopMap, $nodeId, $loopRounds)
    );
    return TRUE;
  }

  /**
   * Advances the round of the loop a loopback edge re-enters.
   *
   * An outer round restarts every loop nested inside it: without the reset an
   * inner loop spends its budget once for the whole run rather than once per
   * outer round, and inner round numbers stop being comparable across outer
   * rounds.
   *
   * @param \Drupal\flowdrop\DTO\LoopMap $loopMap
   *   The run's loop-extent snapshot.
   * @param string $head
   *   The node being re-entered.
   * @param array<string, int> $loopRounds
   *   Rounds keyed by loop id; updated in place.
   */
  private function advanceLoopRound(LoopMap $loopMap, string $head, array &$loopRounds): void {
    $loopId = $loopMap->loopIdForHead($head);
    if ($loopId === NULL) {
      // The snapshot does not know this head — a pipeline whose jobs were
      // generated before extent existed. The per-node fallback in
      // shouldFollowLoopbackEdge() bounds the loop instead.
      return;
    }
    $loopRounds[$loopId] = ($loopRounds[$loopId] ?? 0) + 1;
    foreach ($loopMap->innerLoopsOf($loopId) as $innerLoopId) {
      $loopRounds[$innerLoopId] = 0;
    }
  }

  /**
   * Retires every body job left waiting on a round that has just ended.
   *
   * The invariant the staleness barrier assumes and nothing else enforces:
   * live jobs inside a loop body are always at the body's current round. A
   * body job that is still IDLE or PENDING when its loop re-enters can never be
   * satisfied without a crossed read — its in-loop sources will only ever
   * produce values for later rounds — and, left alive, it is exactly what
   * ensureJobExistsForNode() would absorb the next dispatch of its node into,
   * running round N+1's work under round N's stamp. Such jobs come from two
   * places: the round-0 originals `generateJobs()` mints for every node,
   * including branches the first round never took; and the idle jobs the
   * dispatch loop mints for every target of a completed node, active branch or
   * not. Both used to wait for the end-of-run sweep; inside a loop that is
   * too late, because the next round reuses them first.
   *
   * The walk is over the re-entered loop's body (SG-16). Loops nested inside
   * it have bodies that are subsets of it, and their rounds were just reset by
   * advanceLoopRound(), so the one comparison covers them: a job is behind
   * when `LoopRound::isBehind()` says so against the stamp a job for its node
   * would be minted with now. Out-of-loop jobs are never touched — they have
   * no round to be behind on — and RUNNING jobs are left to finish. (SG-21)
   *
   * Visible consequence, deliberate: a node on an untaken arm of a loop body
   * is now skipped when the round ends rather than when the run ends, so its
   * skipped job appears one round earlier and carries `skip_reason`.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline.
   * @param \Drupal\flowdrop\DTO\LoopMap $loopMap
   *   The loop-extent snapshot.
   * @param string $head
   *   The head node that was just re-entered.
   * @param array<string, int> $loopRounds
   *   The round counters, already advanced for this re-entry.
   */
  private function retireSupersededBodyJobs(
    FlowDropPipelineRuntimeInterface $pipeline,
    LoopMap $loopMap,
    string $head,
    array $loopRounds,
  ): void {
    $loopId = $loopMap->loopIdForHead($head);
    if ($loopId === NULL) {
      return;
    }
    $body = array_flip($loopMap->bodyOf($loopId));
    $retired = 0;
    foreach ([JobStatus::Idle->value, JobStatus::Pending->value] as $status) {
      foreach ($pipeline->getJobsByStatus($status) as $job) {
        $nodeId = $job->getNodeId();
        if (!isset($body[$nodeId])) {
          continue;
        }
        $expected = self::loopStampFor($loopMap, $nodeId, $loopRounds);
        if (!LoopRound::isBehind($job->getMetadata()[LoopMap::JOB_METADATA_KEY] ?? NULL, $expected)) {
          continue;
        }
        $this->retireSupersededJob($job);
        $retired++;
      }
    }
    if ($retired > 0) {
      $this->logger->info("Loop @loop re-entered round @round: retired @count body job(s) left waiting on the round before.", [
        "@loop" => $loopId,
        "@round" => $loopRounds[$loopId] ?? 0,
        "@count" => $retired,
      ]);
    }
  }

  /**
   * Skips one job whose round has ended, and says why on the job.
   *
   * The reason is recorded in job metadata because BR-7's fixed
   * `branch_not_active` cannot distinguish this skip from an untaken branch,
   * and an author reading the job list needs to.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The idle or pending job to retire.
   */
  private function retireSupersededJob(FlowDropJobInterface $job): void {
    $job->setMetadataValue(self::SKIP_REASON_KEY, self::SKIP_REASON_SUPERSEDED_ROUND);
    $job->markAsSkipped();
    $this->jobStorage->save($job);
  }

  /**
   * Whether a stored loop-extent snapshot is well-formed and lists no loops.
   *
   * `LoopMap::toArray()` of a loop-free workflow is `{bodies: [], merged: [],
   * ancestors: []}`, which restores to an empty map exactly like a malformed
   * snapshot does. The two must be told apart by shape, not by the result.
   */
  private static function isEmptyLoopMapSnapshot(mixed $raw): bool {
    return is_array($raw)
      && isset($raw['bodies']) && is_array($raw['bodies'])
      && $raw['bodies'] === [];
  }

  /**
   * Rebuilds the per-loop round counters from the jobs already on the pipeline.
   *
   * $loopRounds is a local, so without this a run that pauses mid-loop — a HITL
   * interrupt, or ORC-10's budget pause — would resume with every counter back
   * at zero and hand the loop its whole budget again. That is exactly the
   * runaway the bound exists to stop, and a paused loop is the case most likely
   * to be near its cap.
   *
   * The rounds are already durable: SG-17 stamps `loops` on every job, and a
   * re-dispatched clone carries the round it was created for, so the counters
   * are recoverable from storage without persisting a second copy that could
   * drift from the stamps.
   *
   * Split into two paths by what the pipeline can do cheaply.
   * FlowDropPipelineJobLookupInterface implementers get the chunked
   * newest-first walk (restoreLoopRoundsFromLookup()); anything else falls
   * back to the pre-branch whole-history replay
   * (restoreLoopRoundsFromFullHistory()), deprecated, because it is the only
   * behaviour a third-party FlowDropPipelineRuntimeInterface implementer that
   * predates #3592398 can still be given.
   *
   * The structural fix is built: `flowdrop_job` carries a `pipeline_id`
   * reference, indexed, so the lookup path is a ranged entity query per page
   * rather than a read of the pipeline's whole reference list followed by a
   * sort in PHP. The fallback below still pays the old cost, because a
   * pipeline that does not implement the lookup interface has nothing else to
   * offer.
   *
   * That makes the restore depend on the field being filled in. A job written
   * before the field existed carries no pipeline until
   * flowdrop_pipeline_post_update_backfill_job_pipeline_id() reaches it, and
   * a history that has not been backfilled restores to nothing — every
   * counter back at zero, which is the runaway this method exists to
   * prevent. Nothing guards against it at runtime because nothing has to:
   * the backfill is a post-update, so it has run by the time `drush updb`
   * returns and the site is serving again, and a job created since is
   * stamped at creation.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline being executed.
   * @param \Drupal\flowdrop\DTO\LoopMap $loopMap
   *   The run's loop-extent snapshot.
   *
   * @return array<string, int>
   *   Rounds reached, keyed by loop id. Empty on a fresh run, and on any
   *   pipeline whose jobs predate the stamp.
   */
  private function restoreLoopRounds(
    FlowDropPipelineRuntimeInterface $pipeline,
    LoopMap $loopMap,
  ): array {
    if ($loopMap->isEmpty()) {
      return [];
    }

    if ($pipeline instanceof FlowDropPipelineJobLookupInterface) {
      return $this->restoreLoopRoundsFromLookup($pipeline, $loopMap);
    }

    @trigger_error('Not implementing \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineJobLookupInterface on a \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface implementation is deprecated in flowdrop:2.6.0 and will be required in flowdrop:3.0.0. See https://www.drupal.org/project/flowdrop/issues/3592398', E_USER_DEPRECATED);
    return $this->restoreLoopRoundsFromFullHistory($pipeline);
  }

  /**
   * Restores loop rounds by walking the pipeline's history in cheap chunks.
   *
   * **The newest stamp wins — NOT the highest.** A round counter is not
   * monotonic: SG-18 resets every loop nested inside an outer loop when that
   * outer round advances. Taking the maximum would restore an inner loop to the
   * highest round it reached under ANY outer round, so a run that paused in the
   * second outer round would resume with the first outer round's inner budget
   * already spent, and inner round numbers would stop being comparable across
   * outer rounds — the exact property SG-18 exists to provide. Jobs are
   * therefore replayed in creation order and each stamp overwrites the loops it
   * names, which reproduces the counters as they stood when the newest job was
   * created. A job stamped for an outer loop only leaves the inner counters
   * alone, because its stamp does not name them.
   *
   * The replay runs **backwards** and keeps the first stamp it sees per loop,
   * which is the same answer: overwriting oldest-to-newest leaves each loop
   * holding the value from the newest job that named it. Read that way the
   * scan can stop as soon as every loop in the map has been answered —
   * normally within the last round's jobs — instead of reading a history that
   * grows with `rounds x body size` on every execute and every resume
   * (#3592398). A loop no stamp names is never answered and the walk runs to
   * the end for it, exactly as the forward replay did.
   *
   * The pages come from getJobsNewestFirst(), so the ordering and the range
   * are the database's: one indexed `pipeline_id = :id AND id < :last ORDER
   * BY id DESC` query per page, and nothing sorted in PHP. Neither
   * `getJobs()`'s load of the whole set and its sort by priority and created
   * date, nor the read of the pipeline's entire job-id list that paging by
   * hand needed, is paid here.
   *
   * ORC-10's own scheduler-pass budget deliberately resets on resume — that is
   * what makes a paused run resumable at all. This counter is not that one: it
   * bounds a single loop's rounds, and nothing about a pause means the author
   * asked for more of them.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineJobLookupInterface $pipeline
   *   The pipeline being executed.
   * @param \Drupal\flowdrop\DTO\LoopMap $loopMap
   *   The run's loop-extent snapshot. Never empty; the caller checks.
   *
   * @return array<string, int>
   *   Rounds reached, keyed by loop id. Empty on a fresh run, and on any
   *   pipeline whose jobs predate the stamp.
   */
  private function restoreLoopRoundsFromLookup(
    FlowDropPipelineJobLookupInterface $pipeline,
    LoopMap $loopMap,
  ): array {
    // The loops still waiting for an answer. Emptied, the walk can stop.
    $unanswered = array_fill_keys($loopMap->loopIds(), TRUE);
    $rounds = [];

    $before = NULL;
    while (TRUE) {
      $jobs = $pipeline->getJobsNewestFirst(self::LOOP_RESTORE_CHUNK, $before);
      if ($jobs === []) {
        break;
      }
      foreach ($jobs as $jobId => $job) {
        if (!$job instanceof FlowDropJobInterface) {
          continue;
        }
        $stamp = $job->getMetadata()[LoopMap::JOB_METADATA_KEY] ?? NULL;
        if (!is_array($stamp) || $stamp === []) {
          continue;
        }
        foreach ($stamp as $rawLoopId => $round) {
          $loopId = (string) $rawLoopId;
          if (array_key_exists($loopId, $rounds)) {
            // A newer job already answered this loop; older stamps for it are
            // the history the forward replay used to overwrite.
            continue;
          }
          if (!is_int($round)) {
            // Never silent: a stamp that cannot be read is a round counter
            // that silently reverts to zero, which is the runaway this bound
            // exists to stop. Skipping the value is still the right recovery
            // — a half-restored counter is worse than a low one — but it must
            // be visible when it happens. The loop stays unanswered, so an
            // older stamp for it is still read.
            $this->logger->warning("Job @job carries an unreadable loop round for loop @loop; that loop's bound is restored from older stamps and may be low.", [
              "@job" => $jobId,
              "@loop" => $loopId,
            ]);
            continue;
          }
          $rounds[$loopId] = $round;
          unset($unanswered[$loopId]);
        }
      }
      if ($unanswered === []) {
        break;
      }
      // A short page is the end of the history: asking for the next one would
      // be a query guaranteed to come back empty.
      if (count($jobs) < self::LOOP_RESTORE_CHUNK) {
        break;
      }
      $before = (string) array_key_last($jobs);
    }
    return $rounds;
  }

  /**
   * Restores loop rounds the pre-#3592398 way: the whole history, forward.
   *
   * The fallback for a FlowDropPipelineRuntimeInterface implementation that
   * does not also implement FlowDropPipelineJobLookupInterface, so it has
   * nothing cheaper than getJobs() to offer. It exists only to keep such an
   * implementer working while it is deprecated, and is removed in
   * flowdrop:3.0.0 along with the check in restoreLoopRounds() that reaches
   * it — at that point every implementer is required to carry the lookup
   * methods.
   *
   * Same rule as the chunked path — the newest stamp wins, not the highest —
   * reached from the other direction: jobs are read oldest-to-newest in
   * creation order and each stamp overwrites the loops it names, which
   * reproduces the counters as they stood when the newest job was created.
   * There is no early stop here: getJobs() has already paid for the whole
   * set and its sort before this method sees it.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline being executed.
   *
   * @return array<string, int>
   *   Rounds reached, keyed by loop id. Empty on a fresh run, and on any
   *   pipeline whose jobs predate the stamp.
   */
  private function restoreLoopRoundsFromFullHistory(
    FlowDropPipelineRuntimeInterface $pipeline,
  ): array {
    // Creation order, because the newest stamp is the authoritative one and
    // getJobs() sorts by priority and created date rather than by identity.
    $stamps = [];
    foreach ($pipeline->getJobs() as $job) {
      $stamp = $job->getMetadata()[LoopMap::JOB_METADATA_KEY] ?? NULL;
      if (!is_array($stamp) || $stamp === []) {
        continue;
      }
      $stamps[] = [(int) $job->id(), $job->id(), $stamp];
    }
    usort($stamps, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

    $rounds = [];
    foreach ($stamps as [, $jobId, $stamp]) {
      foreach ($stamp as $loopId => $round) {
        if (!is_int($round)) {
          // Never silent: a stamp that cannot be read is a round counter that
          // silently reverts to zero, which is the runaway this bound exists
          // to stop. Skipping the value is still the right recovery — a
          // half-restored counter is worse than a low one — but it must be
          // visible when it happens.
          $this->logger->warning("Job @job carries an unreadable loop round for loop @loop; that loop's bound is restored from older stamps and may be low.", [
            "@job" => $jobId,
            "@loop" => (string) $loopId,
          ]);
          continue;
        }
        $rounds[(string) $loopId] = $round;
      }
    }
    return $rounds;
  }

  /**
   * The round stamp for a node: every loop it is in, at its current round.
   *
   * @param \Drupal\flowdrop\DTO\LoopMap $loopMap
   *   The run's loop-extent snapshot.
   * @param string $nodeId
   *   The node being stamped.
   * @param array<string, int> $loopRounds
   *   Rounds keyed by loop id.
   *
   * @return array<string, int>
   *   Loop id => round, outermost first. Empty for a node in no loop.
   */
  private static function loopStampFor(LoopMap $loopMap, string $nodeId, array $loopRounds): array {
    $stamp = [];
    foreach ($loopMap->loopsForNode($nodeId) as $loopId) {
      $stamp[$loopId] = $loopRounds[$loopId] ?? 0;
    }
    return $stamp;
  }

  /**
   * Finds the original job created for a node.
   *
   * @param string $nodeId
   *   The node ID.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline.
   *
   * @return \Drupal\flowdrop_job\FlowDropJobInterface|null
   *   The original job or NULL.
   */
  private function findOriginalJobForNode(
    string $nodeId,
    FlowDropPipelineRuntimeInterface $pipeline,
  ): ?FlowDropJobInterface {
    $allJobs = $pipeline->getJobs();
    foreach ($allJobs as $job) {
      if ($job->getNodeId() === $nodeId) {
        return $job;
      }
    }
    return NULL;
  }

  /**
   * Creates a new job for a loop iteration.
   *
   * @param string $nodeId
   *   The node ID.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline.
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $originalJob
   *   The original job.
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $sourceJob
   *   The source job.
   * @param int $loopIteration
   *   The loop iteration number.
   * @param \Drupal\flowdrop_stategraph\DTO\GraphState $state
   *   The current graph state.
   * @param array<string, int> $loopStamp
   *   The loops this node is in and the round each is now on.
   */
  private function createLoopIterationJob(
    string $nodeId,
    FlowDropPipelineRuntimeInterface $pipeline,
    FlowDropJobInterface $originalJob,
    FlowDropJobInterface $sourceJob,
    int $loopIteration,
    GraphState $state,
    array $loopStamp = [],
  ): void {
    $originalMetadata = $originalJob->getMetadata();
    // A clone is a new execution: per-execution identity must not leak across
    // loop-iteration boundaries. An inherited interrupt_id would route the
    // clone to resume() with the original iteration's (already resolved)
    // answer — silently auto-approving every HITL gate after iteration 1.
    // execution_time_us is cosmetic: the clone has not run yet.
    unset($originalMetadata["interrupt_id"], $originalMetadata["execution_time_us"]);
    // The round stamp is OVERWRITTEN, never merged: metadata is inherited from
    // the round-0 job (findOriginalJobForNode() returns the first job for the
    // node), so the inherited `loops` value is a template whose rounds are all
    // zero, not this clone's rounds.
    $loopMetadata = array_merge($originalMetadata, [
      "loop_iteration" => $loopIteration,
      "parent_job_id" => $sourceJob->id(),
      "loop_source_node" => $sourceJob->getNodeId(),
      "is_loop_iteration" => TRUE,
      LoopMap::JOB_METADATA_KEY => $loopStamp,
    ]);

    $displayIteration = $loopIteration + 1;

    $originalLabel = $originalJob->label();
    $baseLabel = is_string($originalLabel)
      ? preg_replace("/\\s*#\\d+$/", "", $originalLabel)
      : "Job";

    if ($loopIteration === 1 && is_string($originalLabel) && !preg_match("/#\\d+$/", $originalLabel)) {
      $originalJob->set("label", $baseLabel . " #1");
      $this->jobStorage->save($originalJob);
    }

    $jobValues = [
      "label" => $baseLabel . " #" . $displayIteration,
      "bundle" => "default",
      "metadata" => json_encode($loopMetadata),
      "node_type_id" => $originalMetadata["node_type_id"] ?? "default",
      "status" => JobStatus::Idle->value,
      "priority" => $originalJob->getPriority(),
      "input_data" => json_encode([]),
      "output_data" => json_encode([]),
      "max_retries" => $originalJob->getMaxRetries(),
    ];
    // The clone's own record of the run it belongs to, set at creation so the
    // by-pipeline restore below can see it (#3592398). $pipeline is typed as
    // the runtime interface, and an in-memory pipeline has no entity id to
    // point at.
    if ($pipeline instanceof EntityInterface) {
      $jobValues["pipeline_id"] = $pipeline->id();
    }

    $newJob = $this->jobStorage->create($jobValues);

    $newJob->setNodeId($nodeId);
    $newJob->addDependentJob($sourceJob);
    $this->jobStorage->save($newJob);

    // Listed in memory only; the dispatch loop saves the pipeline once for
    // every clone it mints (#3592449).
    $pipeline->addJob($newJob);

    $this->logger->info("Created loop iteration job @job_id for node @node (#@iter)", [
      "@job_id" => $newJob->id(),
      "@node" => $nodeId,
      "@iter" => $displayIteration,
    ]);
  }

  /**
   * Executes a job with state tracking.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job to execute.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline.
   * @param \Drupal\flowdrop_stategraph\DTO\GraphState $state
   *   The current state.
   * @param string $executionId
   *   The execution ID.
   *
   * @return array{output: array<string, mixed>, stateUpdate: StateUpdate|null, skipped?: true}
   *   The job output and optional state update; `skipped` when the node was
   *   skipped for want of an input (CFG-21) and nothing must follow from it.
   */
  private function executeJobWithState(
    FlowDropJobInterface $job,
    FlowDropPipelineRuntimeInterface $pipeline,
    GraphState $state,
    string $executionId,
  ): array {
    $this->logger->debug("Executing job @job (node: @node) with state", [
      "@job" => $job->id(),
      "@node" => $job->getNodeId(),
    ]);

    try {
      // Started in memory first so the stamp precedes input resolution; the
      // status and the inputs are stored together below (one save, not two —
      // see AbstractOrchestratorBase::executeJob()).
      $job->markAsStarted();

      $metadata = $job->getMetadata();
      $configData = self::stringKeyedOrEmpty($metadata["config"] ?? []);
      $runtimeInputData = $this->buildStateGraphRuntimeInputData($job, $pipeline, $state);

      $interruptId = $metadata["interrupt_id"] ?? NULL;
      if ($interruptId !== NULL) {
        $runtimeInputData["__interrupt_id__"] = $interruptId;
      }

      $filteredInputData = array_filter(
        $runtimeInputData,
        fn(string $key): bool => !str_starts_with($key, "__"),
        ARRAY_FILTER_USE_KEY
      );
      $job->setInputData($filteredInputData);
      $this->recordJob($job, BookkeepingException::STEP_START);

      $context = $this->buildNodeExecutionContext($job, $pipeline);
      $contextMetadata = $context->getMetadata();
      $contextMetadata["graph_state"] = $state->toArray();

      $pipelineSession = SessionContext::bag($pipeline->getExecutionContext());
      if (is_array($pipelineSession) && isset($pipelineSession["session_id"])) {
        $contextMetadata["session_id"] = $pipelineSession["session_id"];
      }
      if (is_array($pipelineSession) && isset($pipelineSession["user_id"])) {
        $contextMetadata["user_id"] = $pipelineSession["user_id"];
      }

      $context = new NodeExecutionContext(
        workflowId: $context->getWorkflowId(),
        pipelineId: $context->getPipelineId(),
        initialData: $context->getInitialData(),
        metadata: $contextMetadata
      );

      $nodeTypeId = $metadata["node_type_id"] ?? "default";
      if (!is_string($nodeTypeId)) {
        $nodeTypeId = "default";
      }

      // Hydrate the tools the run's plan gives this node (empty when it has
      // none); executeNode injects them only if the processor is ToolsAware.
      // Without this, a ToolsAware node running under StateGraph (the
      // agent-loop path) would receive no tools. The plan was decided at
      // pipeline creation; nothing is re-derived from the canvas here.
      $tools = NULL;
      $toolGraph = $this->toolGraphFor($pipeline);
      if ($this->toolCollectionFactory !== NULL && $toolGraph !== NULL) {
        $tools = $this->toolCollectionFactory->hydrate(
          $this->toolPlanFor($pipeline, $toolGraph),
          $job->getNodeId(),
          $toolGraph,
          $context,
          $executionId,
          // The LIVE pipeline instance: tool calls are recorded as normal
          // pipeline job items appended here; the end-of-run save persists
          // the references.
          $pipeline,
        );
      }

      // Execute the node, retrying transient failures in place per the job's
      // retry budget. The thunk preserves this orchestrator's executeNode
      // argument shape (tool collection + graph-state injector).
      $result = $this->executeNodeWithRetry(
        $job,
        function () use ($executionId, $job, $nodeTypeId, $runtimeInputData, $configData, $context, $tools, $state): NodeExecutionResult {
          return $this->nodeRuntime->executeNode(
            $executionId,
            $job->getNodeId(),
            $nodeTypeId,
            $runtimeInputData,
            $configData,
            $context,
            $tools,
            // Inject the graph state into processors that declare the
            // capability, mirroring the ToolsAware pattern. State-heavy
            // processors implement StateAwareProcessorInterface instead of
            // reading reserved __*__ input parameters.
            static function (object $processor) use ($state): void {
              if ($processor instanceof StateAwareProcessorInterface) {
                $processor->setGraphState($state);
              }
            }
          );
        }
      );

      // A required `when_missing: skip` parameter had nothing to resolve
      // (CFG-21): the job is skipped, not completed or failed, and the caller
      // dispatches nothing from it, so its dependents never become ready.
      if ($result->isSkipped()) {
        $this->recordInputMissingSkip($job, $executionId, $nodeTypeId, $result);
        return [
          "output" => [],
          "stateUpdate" => NULL,
          "skipped" => TRUE,
        ];
      }

      // First-class node failure: an error-status Output must fail the job,
      // not silently complete. Node processor failures are swallowed into the
      // Output by NodeRuntimeService. Two outcomes once retries are exhausted:
      // - The node has an outgoing error edge → route the failure down it
      //   (mark FAILED + error_routed, emit the error payload) and continue
      //   the run so the error handler can pick it up.
      // - No error edge → re-raise to fail the run via the catch path below
      //   (status-quo behaviour).
      $output = $result->getOutput();
      if ($output->isError()) {
        if ($this->nodeHasErrorEdge($job)) {
          $errorOutput = $this->routeNodeError($job, $pipeline, $output, $result->getExecutionTime(), $executionId);
          return [
            "output" => $errorOutput,
            "stateUpdate" => NULL,
          ];
        }
        throw new NodeProcessingException(
          $output->getErrorMessage() ?? "Node {$job->getNodeId()} reported an error"
        );
      }

      $outputData = $output->toArray();
      $job->markAsCompleted($outputData);

      // Stamp execution_order (and execution_time_us) so that multi-source
      // input ports resolve to the latest executor — see
      // buildStateGraphRuntimeInputData(). Each loop re-execution completes
      // later and so receives a higher order, which is exactly the resolution
      // we want inside loops.
      $this->updateJobExecutionMetadata($job, $pipeline, $result->getExecutionTime());
      $this->recordJob($job, BookkeepingException::STEP_COMPLETION);

      // Dispatch here rather than via AbstractOrchestratorBase::executeJob()
      // because this orchestrator bypasses that method entirely and manages its
      // own execution loop via executeJobWithState().
      $this->dispatchJobCompleted($job, $pipeline, $executionId);

      $stateUpdate = NULL;
      if (isset($outputData["state_update"]) && is_array($outputData["state_update"])) {
        $stateUpdate = StateUpdate::create(self::stringKeyedOrEmpty($outputData["state_update"]))
          ->withSourceNode($job->getNodeId());
      }

      return [
        "output" => $outputData,
        "stateUpdate" => $stateUpdate,
      ];
    }
    catch (InterruptExceptionInterface $e) {
      // For message-shape interrupts the flowdrop_interrupt subscriber has
      // already persisted the entity and called markAsInterrupted on the
      // job by the time we land here — so `$e->getInterruptId()` would
      // throw a LogicException (no entity on the exception). Reload the
      // job and trust its metadata; only fall back to the exception for
      // legacy entity-shape interrupts that the subscriber didn't touch.
      $jobId = $job->id();
      $reloadedJob = $jobId !== NULL ? $this->jobStorage->load($jobId) : NULL;
      if ($reloadedJob instanceof FlowDropJobInterface) {
        $job = $reloadedJob;
      }

      if ($job->getStatus() === JobStatus::Interrupted->value) {
        $storedInterruptId = $job->getMetadata()['interrupt_id'] ?? '';
        $interruptId = is_scalar($storedInterruptId) || $storedInterruptId instanceof \Stringable
          ? (string) $storedInterruptId
          : '';
      }
      else {
        $interruptId = $this->getInterruptIdFromException($e);
        $job->markAsInterrupted($interruptId, $e->getMessage());
        $this->jobStorage->save($job);
      }

      $this->logger->info("Job @job interrupted. Interrupt ID: @interrupt_id", [
        "@job" => $job->id(),
        "@interrupt_id" => $interruptId,
      ]);

      throw $e;
    }
    catch (WorkflowStopException $e) {
      // A terminal node signals a clean stop, not a job failure. Mark this job
      // completed with the terminal payload, then re-throw — before the generic
      // \Exception catch below — so the execution loop halts scheduling and
      // completes the run.
      $job->markAsCompleted($e->getResult());
      $this->jobStorage->save($job);
      $this->dispatchJobCompleted($job, $pipeline, $executionId);

      $this->logger->info("Job @job stopped the workflow", [
        "@job" => $job->id(),
      ]);

      throw $e;
    }
    catch (\Exception $e) {
      // Fail-safe: the status transition must land even if the message
      // cannot be stored, and the ORIGINAL exception is what propagates
      // (#3592447).
      $this->failureRecorder->markFailed($job, fn () => $this->jobStorage->save($job), $e->getMessage(), $e);

      // See comment in the success branch above.
      $this->dispatchJobCompleted($job, $pipeline, $executionId);

      $this->logger->error("Job @job failed: @message", [
        "@job" => $job->id(),
        "@message" => $e->getMessage(),
      ]);

      throw $e;
    }
  }

  /**
   * Builds runtime input data for a StateGraph job.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline.
   * @param \Drupal\flowdrop_stategraph\DTO\GraphState $state
   *   The current state.
   *
   * @return array<string, mixed>
   *   The runtime input data.
   */
  private function buildStateGraphRuntimeInputData(
    FlowDropJobInterface $job,
    FlowDropPipelineRuntimeInterface $pipeline,
    GraphState $state,
  ): array {
    $runtimeData = [];

    // Add state data to inputs.
    $runtimeData["__state__"] = $state->toArray();
    $runtimeData["__messages__"] = array_map(
      fn($m) => $m->toArray(),
      $state->messages
    );
    $runtimeData["__data__"] = $state->data;

    if ($state->iterator !== NULL) {
      $runtimeData["__iterator__"] = $state->iterator->toArray();
      $runtimeData["__current_item__"] = $state->iterator->currentItem;
    }

    $metadata = $job->getMetadata();
    $nodeTypeId = $metadata["node_type_id"] ?? "";
    if ($nodeTypeId === "foreach" && $state->iterator !== NULL) {
      $runtimeData["__iterator__"] = $state->iterator->toArray();
    }

    // Get data from completed upstream jobs.
    $incomingEdges = $metadata["incoming_edges"] ?? [];
    if (!is_array($incomingEdges)) {
      $incomingEdges = [];
    }
    $completedJobs = $pipeline->getJobsByStatus(JobStatus::Completed->value);

    // For each source node keep its latest completed job. Inside loops a node
    // runs multiple times; the highest job ID is the most recent run.
    $completedJobsMap = [];
    foreach ($completedJobs as $completedJob) {
      $sourceNodeId = $completedJob->getNodeId();
      $jobId = (int) $completedJob->id();

      if (!isset($completedJobsMap[$sourceNodeId])) {
        $completedJobsMap[$sourceNodeId] = $completedJob;
      }
      else {
        $existingJobId = (int) $completedJobsMap[$sourceNodeId]->id();
        if ($jobId > $existingJobId) {
          $completedJobsMap[$sourceNodeId] = $completedJob;
        }
      }
    }

    // Map each source node to its execution order so multi-source ports can be
    // resolved last-executor-wins, consistent with the other orchestrators.
    $executionOrderMap = [];
    foreach ($completedJobsMap as $sourceNodeId => $completedJob) {
      $order = $completedJob->getMetadata()["execution_order"] ?? 0;
      if ($order > 0) {
        $executionOrderMap[$sourceNodeId] = $order;
      }
    }

    // Convert to typed edges once, then sort latest-execution-order first so
    // the first value written to a port (below) comes from the most recently
    // executed source. A malformed (non-array) edge record is skipped.
    $edges = [];
    foreach ($incomingEdges as $rawEdge) {
      if (is_array($rawEdge)) {
        $edges[] = ExecutionEdge::fromMetadata(self::stringKeyedOrEmpty($rawEdge));
      }
    }
    usort($edges, function (ExecutionEdge $a, ExecutionEdge $b) use ($executionOrderMap): int {
      $orderA = $executionOrderMap[$a->getSource()] ?? 0;
      $orderB = $executionOrderMap[$b->getSource()] ?? 0;

      if ($orderA > 0 && $orderB > 0) {
        return $orderB <=> $orderA;
      }
      if ($orderA > 0) {
        return -1;
      }
      if ($orderB > 0) {
        return 1;
      }
      return strcmp($a->getSource(), $b->getSource());
    });

    // Handled failures (FAILED + error_routed) feed their error payload to an
    // error handler; a routed-failure source is never in completedJobsMap.
    $errorRoutedMap = $this->buildErrorRoutedMap($pipeline);

    // Last-executor-wins: keep the first value written to each port (the latest
    // executor) and ignore earlier-executed sources targeting the same port —
    // one value per port, never an aggregated array.
    $portSources = [];

    foreach ($edges as $edge) {
      if ($edge->isTrigger()) {
        continue;
      }

      // Error edge: feed the source's routed error payload to the handler.
      if (EdgePortClassifier::isErrorEdge($edge)) {
        $this->mapErrorEdgeInput($edge, $errorRoutedMap, $runtimeData, $portSources);
        continue;
      }

      $sourceNodeId = $edge->getSource();
      if (!isset($completedJobsMap[$sourceNodeId])) {
        continue;
      }

      $sourceJob = $completedJobsMap[$sourceNodeId];
      $sourceOutput = $sourceJob->getOutputData();

      $sourceHandle = $edge->getSourceHandle();
      $targetHandle = $edge->getTargetHandle();

      $sourcePortName = $this->extractPortName($sourceHandle, "output");
      $targetPortName = $this->extractPortName($targetHandle, "input");

      if ($sourcePortName !== NULL && $targetPortName !== NULL && array_key_exists($sourcePortName, $sourceOutput)) {
        if (isset($portSources[$targetPortName])) {
          // Parity with the sync/async orchestrators: surface the discarded
          // source so a fan-in into a single-value port is debuggable.
          $this->logger->warning(
            "Multiple sources target port '@port' on node '@node'; keeping value " .
            "from latest executor '@kept', ignoring '@ignored'.",
            [
              "@port" => $targetPortName,
              "@node" => $edge->getTarget(),
              "@kept" => $portSources[$targetPortName],
              "@ignored" => $sourceNodeId,
            ]
          );
          continue;
        }
        $runtimeData[$targetPortName] = $sourceOutput[$sourcePortName];
        $portSources[$targetPortName] = $sourceNodeId;
      }
    }

    return $runtimeData;
  }

  /**
   * Builds the run's tool plan from its graph and stamps it on the pipeline.
   *
   * Called once per run, before job generation. A wiring error here refuses
   * the run before any node executes: the caller's generic catch fails the
   * pipeline with the message, which is the honest record — the alternative
   * (what this engine did until now) was to run with the tools silently
   * dropped or an incomplete set.
   *
   * Tools the caller bound to an exposed tool port ride in on the request
   * options (`tool_binding`, the array form of a ToolPlanBinding) and join
   * the plan here.
   *
   * The plan is set, not saved: generateJobs() reads it off this same object
   * for tool readiness and its one save, with the jobs, writes it before the
   * run starts (#3592449).
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The freshly created pipeline.
   * @param array<string, mixed> $options
   *   The orchestration request options.
   *
   * @throws \Drupal\flowdrop_runtime\Exception\OrchestrationException
   *   When the tool wiring or the binding is invalid.
   */
  private function stampToolPlan(FlowDropPipelineRuntimeInterface $pipeline, array $options): void {
    if ($this->toolPlanBuilder === NULL) {
      return;
    }
    $graph = $this->toolGraphFor($pipeline);
    if ($graph === NULL) {
      return;
    }
    $binding = NULL;
    $rawBinding = $options['tool_binding'] ?? NULL;
    if (is_array($rawBinding)) {
      $binding = ToolPlanBinding::fromArray(self::stringKeyedOrEmpty($rawBinding));
    }
    try {
      $plan = $this->toolPlanBuilder->build($graph, $pipeline->getWorkflow()?->getInputPorts() ?? [], $binding);
    }
    catch (ToolWiringException $e) {
      throw new OrchestrationException('Tool wiring refused: ' . $e->getMessage(), 0, $e);
    }
    $pipeline->setToolPlan($plan->toArray());
    self::remember($this->toolPlanCache, (string) $pipeline->id(), $plan);
  }

  /**
   * Puts a value in a bounded per-service cache, evicting the oldest entry.
   *
   * @param array<string, T> $cache
   *   The cache, by reference.
   * @param string $key
   *   The key.
   * @param T $value
   *   The value.
   *
   * @template T
   */
  private static function remember(array &$cache, string $key, mixed $value): void {
    unset($cache[$key]);
    $cache[$key] = $value;
    while (count($cache) > self::CACHE_LIMIT) {
      unset($cache[array_key_first($cache)]);
    }
  }

  /**
   * The run's tool plan: read from the pipeline, or built once and stamped.
   *
   * A pipeline created before plans existed (or by a door that does not
   * stamp one) carries NULL; it gets a plan built from its graph on first
   * use and stamped for the rest of the run — never the old per-job
   * re-derivation. Two workers racing here compute the same plan from the
   * same graph, so last-write-wins is harmless.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The running pipeline.
   * @param \Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph $graph
   *   The run's dependency graph.
   *
   * @return \Drupal\flowdrop\DTO\Tool\ToolPlan
   *   The plan (empty when the run has no tool wiring and no builder).
   *
   * @throws \Drupal\flowdrop_runtime\Exception\OrchestrationException
   *   When the stamped plan is unreadable — written by this module, so an
   *   unreadable one is a bug or a downgrade, and running the consumer with
   *   a guessed tool set would hide it.
   */
  private function toolPlanFor(FlowDropPipelineRuntimeInterface $pipeline, DependencyGraph $graph): ToolPlan {
    $key = (string) $pipeline->id();
    if (isset($this->toolPlanCache[$key])) {
      return $this->toolPlanCache[$key];
    }
    $stored = $pipeline->getToolPlan();
    if ($stored !== NULL) {
      try {
        $plan = ToolPlan::fromArray($stored);
      }
      catch (\InvalidArgumentException $e) {
        throw new OrchestrationException(sprintf('Pipeline %s carries an unreadable tool plan: %s', $key, $e->getMessage()), 0, $e);
      }
      self::remember($this->toolPlanCache, $key, $plan);
      return $plan;
    }
    if ($this->toolPlanBuilder === NULL) {
      $plan = new ToolPlan();
    }
    else {
      $plan = $this->toolPlanBuilder->build($graph);
      $pipeline->setToolPlan($plan->toArray());
      $this->getPipelineStorage()->save($pipeline);
    }
    self::remember($this->toolPlanCache, $key, $plan);
    return $plan;
  }

  /**
   * Builds (and caches) the dependency graph used for tool projection.
   *
   * StateGraph runs off a pipeline rather than a compiled workflow, so it has
   * no DependencyGraph on hand. We derive one from the pipeline's workflow
   * graph data — the same source outgoingEdges() reads — and memoise
   * it per workflow, since the execution loop revisits nodes (loops
   * re-dispatch).
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The running pipeline.
   *
   * @return \Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph|null
   *   The dependency graph, or NULL when no projector is wired or the pipeline
   *   has no workflow.
   */
  private function toolGraphFor(FlowDropPipelineRuntimeInterface $pipeline): ?DependencyGraph {
    if ($this->toolCollectionFactory === NULL && $this->toolPlanBuilder === NULL) {
      return NULL;
    }
    $workflow = $pipeline->getWorkflow();
    if ($workflow === NULL) {
      return NULL;
    }
    $key = $pipeline->getWorkflowId() . ':' . $workflow->getChanged();
    if (!isset($this->toolGraphCache[$key])) {
      $graphData = $workflow->getGraphData();
      // Re-inject fresh metadata from the live node type so the projected tool
      // graph reflects the authoritative definition, not the stored cache.
      if ($this->nodeMetadataResolver !== NULL) {
        $graphData = $this->nodeMetadataResolver->enrichWorkflow($graphData);
      }
      self::remember($this->toolGraphCache, $key, DependencyGraph::fromWorkflow(
        WorkflowDTO::fromArray($graphData)
      ));
    }
    return $this->toolGraphCache[$key];
  }

  /**
   * The edges leaving a node, in authored order.
   *
   * Every outgoing edge is a route. Routing used to run through
   * ConditionalEdgeEvaluator, which could drop an edge whose
   * `data.condition` expression evaluated FALSE against the graph state;
   * that mechanism is gone, and an edge's own ports now say everything
   * about whether it is followed.
   *
   * @param string $sourceNodeId
   *   The source node ID.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The running pipeline.
   *
   * @return list<\Drupal\flowdrop\DTO\JsApi\Edge>
   *   The outgoing transport edges.
   */
  private function outgoingEdges(
    string $sourceNodeId,
    FlowDropPipelineRuntimeInterface $pipeline,
  ): array {
    $workflow = $pipeline->getWorkflow();
    if ($workflow === NULL) {
      $this->logger->warning("Workflow not found for pipeline @id", [
        "@id" => $pipeline->id(),
      ]);
      return [];
    }

    $graphData = $workflow->getGraphData();
    $edges = $graphData["edges"] ?? [];

    $outgoing = [];
    foreach ($edges as $edge) {
      if (!is_array($edge)) {
        continue;
      }
      $transportEdge = TransportEdge::fromArray($edge);
      if ($transportEdge->getSource() !== $sourceNodeId) {
        continue;
      }

      // A condition left on a stored edge no longer routes. Say so once per
      // edge rather than changing its behaviour in silence: before removal
      // this expression could keep the edge from being followed at all.
      $condition = $edge["data"]["condition"] ?? NULL;
      if (is_string($condition) && $condition !== "") {
        $this->logger->warning(
          "Edge @edge carries a removed data.condition ('@condition'); it is ignored and the edge always routes. Express the decision with a gateway node instead.",
          [
            "@edge" => $transportEdge->getId(),
            "@condition" => $condition,
          ]
        );
      }

      $outgoing[] = $transportEdge;
    }

    return $outgoing;
  }

  /**
   * Extracts the branch name an edge leaves its source node by.
   *
   * Mirrors the pipeline job loop's rule: the source port name is a branch
   * name unless it is the constant trigger port, which signals rather than
   * branches.
   *
   * @param \Drupal\flowdrop\DTO\JsApi\Edge $edge
   *   The transport edge.
   *
   * @return string
   *   The branch name, or '' when the edge leaves no branch port.
   */
  private static function loopbackBranchName(TransportEdge $edge): string {
    $candidate = EdgePortClassifier::portName(
      $edge->getSourceHandle(),
      ReservedName::PORT_OUTPUT,
    );

    return $candidate === ReservedName::PORT_TRIGGER ? '' : $candidate;
  }

  /**
   * Whether a loopback edge leaves a branch its source actually activated.
   *
   * Loop re-entry is the one routing decision that had no branch gating: a
   * loopback edge leaving a gateway's inactive branch was followed anyway, so
   * loop termination could not be expressed by wiring a gateway into the
   * loop — it had to be hidden in an edge's `data.condition`. Honouring
   * `active_branches` here lets the termination rule be a node on the canvas.
   *
   * Answers for ONE edge. Several loopback edges may reach the same target
   * and one active branch among them is enough to re-enter, but that OR now
   * falls out of the dispatch loop visiting each edge in turn — it is not
   * this helper's business.
   *
   * @param string $branchName
   *   The branch name the loopback edge leaves its source by, or '' when it
   *   leaves no branch port.
   * @param array<string, mixed> $sourceOutput
   *   Output of the node that just executed.
   * @param list<string>|null $declaredBranches
   *   The source node's configured branch names, or NULL when it declares none.
   *
   * @return bool
   *   TRUE when the loop should re-enter over this edge.
   */
  private static function isLoopbackBranchActive(
    string $branchName,
    array $sourceOutput,
    ?array $declaredBranches = NULL,
  ): bool {
    if (!BranchActivation::declaresBranches($sourceOutput)) {
      // Not a gateway: nothing to gate on, behave exactly as before.
      return TRUE;
    }

    return BranchActivation::isActive($branchName, $sourceOutput, $declaredBranches);
  }

  /**
   * The configured branch names of the node a job belongs to.
   *
   * Reads the branch definitions snapshotted into job metadata at generation,
   * the same authority the pipeline job loop uses.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job that just executed.
   *
   * @return list<string>|null
   *   Configured branch names, or NULL when the node declares no `branches`.
   */
  private static function declaredBranchesFor(FlowDropJobInterface $job): ?array {
    $config = $job->getMetadataValue("config");
    if (!is_array($config) || !array_key_exists(ReservedName::BRANCHES, $config)) {
      return NULL;
    }

    return GatewayBranches::names($config[ReservedName::BRANCHES]);
  }

  /**
   * Checks if the loop should continue based on iterator state.
   *
   * @param \Drupal\flowdrop_stategraph\DTO\GraphState $state
   *   The current graph state.
   *
   * @return bool
   *   TRUE if the loop should continue.
   */
  private function shouldContinueLoop(GraphState $state): bool {
    if ($state->iterator === NULL) {
      return FALSE;
    }
    return $state->iterator->hasMore === TRUE;
  }

  /**
   * Decides whether a loopback edge should be followed (target re-dispatched).
   *
   * Two kinds of loop are supported:
   * - Iterator-driven loops (e.g. ForEach): re-dispatch only while the active
   *   iterator reports more items, preserving the existing semantics via
   *   {@see self::shouldContinueLoop()}.
   * - Branch-driven loops (e.g. an agent reason/act loop): no iterator exists.
   *   Continuation is decided upstream by a gateway, so the loopback edge only
   *   surfaces as an active next-node when the loop should continue; the loop
   *   ends naturally once the gateway stops routing into it. Follow the edge,
   *   bounded by the LOOP's round count as a runaway backstop (the global
   *   max-iterations guard on the outer loop is the final safety net).
   *
   * The bound is per-loop, not per-node. Those coincide on a body where every
   * node runs every round, but diverge on a body with a conditional arm: a node
   * that only runs on some rounds has a lagging execution count, and gating on
   * it let the loop keep re-entering after the author's budget was spent.
   * `maxIterations` has always read as a number of rounds; now it is one.
   *
   * The comparison counts rounds RUN, which is `$loopRounds` plus one, and the
   * `+ 1` is load-bearing rather than a fencepost nicety. `$loopRounds` counts
   * re-entries, so it is still 0 while the first round is executing; the
   * per-node count it replaced was incremented before the gate ran, so it
   * already included the round in progress. Comparing the raw re-entry count
   * against the cap would grant every branch-driven loop one extra round over
   * the behaviour this replaced — a silent loosening of a runaway backstop.
   *
   * @param \Drupal\flowdrop_stategraph\DTO\GraphState $state
   *   The current graph state.
   * @param string $targetNodeId
   *   The loopback target — the node that would be re-dispatched.
   * @param \Drupal\flowdrop\DTO\LoopMap $loopMap
   *   The run's loop-extent snapshot.
   * @param array<string, int> $loopRounds
   *   Rounds so far, keyed by loop id.
   * @param array<string, int> $nodeIterationCounts
   *   Per-node execution counts so far, keyed by node ID. Only consulted when
   *   the snapshot knows no loop for this head.
   * @param int $maxIterations
   *   The configured iteration cap.
   *
   * @return bool
   *   TRUE if the loopback target should be re-dispatched.
   */
  private function shouldFollowLoopbackEdge(
    GraphState $state,
    string $targetNodeId,
    LoopMap $loopMap,
    array $loopRounds,
    array $nodeIterationCounts,
    int $maxIterations,
  ): bool {
    // Iterator-driven loop: keep the existing ForEach behavior exactly.
    if ($state->iterator !== NULL) {
      return $this->shouldContinueLoop($state);
    }

    $loopId = $loopMap->loopIdForHead($targetNodeId);
    if ($loopId === NULL) {
      // No snapshot for this head — a pipeline whose jobs were generated before
      // extent existed, resuming under the new code. Fall back to the per-node
      // bound this replaced, so an in-flight run keeps its old behaviour rather
      // than losing its backstop.
      return ($nodeIterationCounts[$targetNodeId] ?? 0) < $maxIterations;
    }

    // Rounds run = re-entries so far + the round currently executing.
    return (($loopRounds[$loopId] ?? 0) + 1) < $maxIterations;
  }

  /**
   * Generates a WorkflowSnapshot from StateGraph execution.
   *
   * @param string $executionId
   *   The execution ID.
   * @param \Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest $request
   *   The orchestration request.
   * @param \Drupal\flowdrop_stategraph\DTO\GraphState $state
   *   The final graph state.
   * @param array<string, mixed> $results
   *   The execution results.
   *
   * @return \Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot|null
   *   The generated snapshot or NULL.
   */
  private function generateStateGraphSnapshot(
    string $executionId,
    OrchestrationRequest $request,
    GraphState $state,
    array $results,
  ): ?WorkflowSnapshot {
    if ($this->workflowStateManager === NULL) {
      return NULL;
    }

    try {
      return $this->convertToWorkflowSnapshot(
        $state,
        $request->getWorkflowId(),
        $request->getWorkflow(),
        $results,
      );
    }
    catch (\Exception $e) {
      $this->logger->error("Failed to generate workflow snapshot: @error", [
        "@error" => $e->getMessage(),
        "@exec" => $executionId,
      ]);
      return NULL;
    }
  }

  /**
   * Converts a GraphState to a WorkflowSnapshot.
   *
   * @param \Drupal\flowdrop_stategraph\DTO\GraphState $graphState
   *   The GraphState to convert.
   * @param string $workflowId
   *   The workflow ID.
   * @param array<string, mixed> $workflowDefinition
   *   The workflow definition.
   * @param array<string, mixed> $nodeOutputs
   *   Map of node ID to output data (each entry a node's output array).
   *
   * @return \Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot
   *   The equivalent WorkflowSnapshot.
   */
  public function convertToWorkflowSnapshot(
    GraphState $graphState,
    string $workflowId,
    array $workflowDefinition,
    array $nodeOutputs = [],
  ): WorkflowSnapshot {
    $nodeStates = [];
    $executionOrder = 1;

    foreach ($nodeOutputs as $nodeId => $output) {
      $nodeStates[$nodeId] = new NodeSnapshot(
        nodeId: $nodeId,
        status: NodeSnapshot::STATUS_COMPLETED,
        output: self::stringKeyedOrEmpty($output),
        error: NULL,
        injected: FALSE,
        executionOrder: $executionOrder++,
        metadata: [],
      );
    }

    $workflowVersion = $this->workflowStateManager !== NULL
      ? $this->workflowStateManager->computeWorkflowVersion($workflowDefinition)
      : md5(json_encode($workflowDefinition) ?: "");

    // The state's own outcome wins; a state that carries none (any payload
    // written before the status field existed) falls back to the legacy
    // error/isComplete derivation inside the DTO.
    $status = $graphState->resolveSnapshotStatus();

    $snapshotData = $graphState->toSnapshotData();

    return new WorkflowSnapshot(
      workflowId: $workflowId,
      workflowVersion: $workflowVersion,
      executionId: $graphState->threadId ?: $this->generateExecutionId(),
      status: $status,
      nodeStates: $nodeStates,
      initialInput: $snapshotData["initialInput"],
      messages: $snapshotData["messages"],
      iterator: $snapshotData["iterator"],
      iterationCount: $snapshotData["iterationCount"],
      threadId: $snapshotData["threadId"],
      error: $snapshotData["error"],
      metadata: array_merge($snapshotData["metadata"], [
        "orchestrator_type" => $this->getType(),
        "converted_from" => "GraphState",
      ]),
      createdAt: time(),
      updatedAt: time(),
    );
  }

  /**
   * Converts a WorkflowSnapshot to a GraphState.
   *
   * @param \Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot $snapshot
   *   The WorkflowSnapshot to convert.
   * @param string|null $threadId
   *   Optional thread ID override.
   *
   * @return \Drupal\flowdrop_stategraph\DTO\GraphState
   *   The equivalent GraphState.
   */
  public function convertFromWorkflowSnapshot(
    WorkflowSnapshot $snapshot,
    ?string $threadId = NULL,
  ): GraphState {
    return GraphState::fromWorkflowSnapshot($snapshot, $threadId);
  }

  /**
   * Narrows a decoded value to a string-keyed array.
   *
   * Byte-identical copy for well-formed input (numeric string keys are ints
   * in PHP either way); non-array input narrows to []. Local narrowing
   * helper — consolidate into the shared JsonHelper once it exists (level-9
   * plan, S1).
   *
   * @param mixed $value
   *   The value to narrow.
   *
   * @return array<string, mixed>
   *   The string-keyed array, or [] when not an array.
   */
  private static function stringKeyedOrEmpty(mixed $value): array {
    if (!is_array($value)) {
      return [];
    }
    $result = [];
    foreach ($value as $key => $item) {
      $result[(string) $key] = $item;
    }
    return $result;
  }

}
