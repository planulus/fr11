<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Service\Orchestrator;

use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\DTO\Output;
use Drupal\flowdrop\DTO\OutputInterface;
use Drupal\flowdrop\Exception\NodeProcessingException;
use Drupal\flowdrop\Exception\WorkflowStopException;
use Drupal\flowdrop\Utility\BranchActivation;
use Drupal\flowdrop\Utility\EdgePortClassifier;
use Drupal\flowdrop\Utility\GatewayBranches;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Drupal\flowdrop_runtime\Constants\ExecutionStatus;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyEdge;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionResult;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_pipeline\Service\FailureRecorderInterface;
use Drupal\flowdrop_workflow\DTO\WorkflowDTO;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeServiceInterface;
use Drupal\flowdrop\DTO\Tool\ToolPlanBinding;
use Drupal\flowdrop_runtime\Service\Tool\ToolCollectionFactoryInterface;
use Drupal\flowdrop_runtime\Service\Runtime\ExecutionContext;
use Drupal\flowdrop_runtime\Service\RealTime\RealTimeManagerInterface;
use Drupal\flowdrop_runtime\Service\Compiler\WorkflowCompilerInterface;
use Drupal\flowdrop_runtime\Service\Logging\ExecutionLoggerInterface;
use Drupal\flowdrop_runtime\Service\WorkflowState\WorkflowStateManagerInterface;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationResponse;
use Drupal\flowdrop_orchestration\Exception\InterruptExceptionInterface;
use Drupal\flowdrop_runtime\Exception\LoopbackWorkflowException;
use Drupal\flowdrop_runtime\Exception\OrchestrationException;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_runtime\Event\NodePostExecuteEvent;
use Drupal\flowdrop_runtime\Event\NodePreExecuteEvent;
use Drupal\flowdrop_runtime\Event\NodeSkippedEvent;
use Drupal\flowdrop_runtime\Event\WorkflowCompletedEvent;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Synchronous workflow orchestrator with real-time updates.
 *
 * Executes workflows directly without requiring pipeline entities. Uses the
 * ExecutionGraph for determining execution order and the DependencyGraph for
 * data resolution at runtime.
 *
 * Workflow and node execution logging is handled via ExecutionLoggerInterface
 * for centralized verbosity control. Debug logs use a regular PSR logger.
 *
 * Extends the job-free AbstractOrchestratorCore: the shared collaborators,
 * pipeline storage resolution, pipeline creation and interrupt handling are
 * inherited; only the direct graph-walk execution model lives here.
 *
 * For pipeline-based execution with job tracking, use
 * SynchronousPipelineOrchestrator.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class SynchronousOrchestrator extends AbstractOrchestratorCore {

  /**
   * Constructs a new SynchronousOrchestrator.
   *
   * @param \Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeServiceInterface $nodeRuntime
   *   The node runtime service.
   * @param \Drupal\flowdrop_runtime\Service\Runtime\ExecutionContext $executionContext
   *   The execution context service.
   * @param \Drupal\flowdrop_runtime\Service\RealTime\RealTimeManagerInterface $realTimeManager
   *   The real-time manager (required by this strategy; the shared core
   *   stores it as nullable).
   * @param \Drupal\flowdrop_runtime\Service\Compiler\WorkflowCompilerInterface $workflowCompiler
   *   The workflow compiler.
   * @param \Drupal\flowdrop_runtime\Service\Logging\ExecutionLoggerInterface $executionLogger
   *   The centralized execution logger.
   * @param \Symfony\Component\EventDispatcher\EventDispatcherInterface $eventDispatcher
   *   The event dispatcher.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $loggerFactory
   *   The logger factory for pipeline/debug logs.
   * @param \Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface $pipelineStorageRegistry
   *   The pipeline storage registry.
   * @param \Drupal\flowdrop_runtime\Service\WorkflowState\WorkflowStateManagerInterface|null $workflowStateManager
   *   The workflow state manager (optional for backward compatibility).
   * @param \Drupal\flowdrop_runtime\Service\Tool\ToolCollectionFactoryInterface|null $toolCollectionFactory
   *   Hydrates a consumer's entry of the compiled tool plan into live tool
   *   bindings right before the consumer runs. Omitted in dependency-light
   *   unit tests, where ToolsAware nodes then receive no tools.
   * @param \Drupal\flowdrop_node_type\Service\NodeMetadataResolver|null $nodeMetadataResolver
   *   Re-injects fresh node metadata from the live node type before the
   *   workflow is parsed, so execution is driven by the authoritative
   *   definition rather than the stored metadata cache. Optional; when omitted
   *   (dependency-light tests) the stored metadata is used as-is.
   * @param \Drupal\flowdrop_pipeline\Service\FailureRecorderInterface|null $failureRecorder
   *   The failure recorder (optional; defaults to the built-in one).
   */
  public function __construct(
    NodeRuntimeServiceInterface $nodeRuntime,
    private readonly ExecutionContext $executionContext,
    RealTimeManagerInterface $realTimeManager,
    private readonly WorkflowCompilerInterface $workflowCompiler,
    private readonly ExecutionLoggerInterface $executionLogger,
    EventDispatcherInterface $eventDispatcher,
    LoggerChannelFactoryInterface $loggerFactory,
    PipelineStorageRegistryInterface $pipelineStorageRegistry,
    ?WorkflowStateManagerInterface $workflowStateManager = NULL,
    private readonly ?ToolCollectionFactoryInterface $toolCollectionFactory = NULL,
    private readonly ?NodeMetadataResolver $nodeMetadataResolver = NULL,
    ?FailureRecorderInterface $failureRecorder = NULL,
  ) {
    parent::__construct(
      $pipelineStorageRegistry,
      $nodeRuntime,
      $eventDispatcher,
      $loggerFactory->get("flowdrop_runtime"),
      $workflowStateManager,
      $realTimeManager,
      $failureRecorder,
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getType(): string {
    return OrchestratorHelperInterface::SYNCHRONOUS;
  }

  /**
   * {@inheritdoc}
   */
  public function getPreferredPipelineBundle(): string {
    return PipelineStorageRegistryInterface::BUNDLE_IN_MEMORY;
  }

  /**
   * Executes a workflow using WorkflowInterface.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow to execute.
   * @param array<string, mixed> $initialContext
   *   Initial context data for the workflow execution.
   *
   * @return \Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationResponse
   *   The orchestration response.
   *
   * @throws \Drupal\flowdrop_runtime\Exception\OrchestrationException
   *   When orchestration fails.
   */
  public function executeWorkflow(WorkflowDefinitionInterface $workflow, array $initialContext = []): OrchestrationResponse {
    // Convert workflow interface to array format for orchestration.
    $workflowData = [
      "id" => $workflow->id(),
      "label" => $workflow->getLabel(),
      "description" => $workflow->getDescription(),
      "nodes" => $workflow->getNodes(),
      "edges" => $workflow->getEdges(),
      "metadata" => $workflow->getMetadata(),
    ];

    // Create orchestration request.
    $workflowId = (string) $workflow->id();
    $request = new OrchestrationRequest(
      workflowId: $workflowId,
      pipelineId: OrchestrationRequest::generatePipelineId($workflowId),
      workflow: $workflowData,
      initialData: $initialContext,
      options: [],
    );

    return $this->orchestrate($request);
  }

  /**
   * {@inheritdoc}
   */
  public function orchestrate(OrchestrationRequest $request): OrchestrationResponse {
    // This engine cannot consume execution snapshots: it has no mechanism
    // to seed nodes the snapshot already recorded as done. Silently
    // discarding the snapshot would restart from scratch and re-fire
    // side-effecting nodes, so an attached snapshot is refused loudly.
    $attachedSnapshot = $request->getInitialSnapshot();
    if ($attachedSnapshot !== NULL) {
      throw new OrchestrationException(sprintf(
        'The synchronous orchestrator cannot resume from snapshot "%s" (workflow "%s"): this engine does not consume snapshots, and silently restarting would re-fire nodes the snapshot recorded as completed. Use a snapshot-capable orchestrator, or start a fresh run without a snapshot.',
        $attachedSnapshot->executionId,
        $request->getWorkflowId(),
      ));
    }

    $workflowData = $request->getWorkflow();

    // This strategy requires the real-time manager (non-optional constructor
    // argument); the shared core stores it as nullable, so narrow it once
    // for the whole run.
    $realTimeManager = $this->getRealTimeManager();

    $pipeline = $this->createPipelineFromWorkflow(
      $request->getWorkflow(),
      $request->getInitialData(),
      $request->getOptions(),
    );
    if ($pipeline === NULL) {
      throw new OrchestrationException("Failed to create pipeline from workflow");
    }
    $pipeline->markAsStarted();
    $this->getPipelineStorage()->save($pipeline);
    $executionId = (string) $pipeline->id();

    try {
      // Re-inject fresh metadata from the live node type so the DTO (and the
      // compiler it is handed to) resolve behaviour from the authoritative
      // definition, not the stored metadata cache. Idempotent.
      if ($this->nodeMetadataResolver !== NULL) {
        $workflowData = $this->nodeMetadataResolver->enrichWorkflow($workflowData);
      }
      // Convert to WorkflowDTO for normalized access to properties.
      $workflowDTO = WorkflowDTO::fromArray($workflowData);

      // Compile workflow - produces DependencyGraph, ExecutionGraph and the
      // ToolPlan (every tool consumer's resolved set, validated once). Tools
      // the caller bound to an exposed tool port ride in on the request
      // options and join the plan here.
      $compiledWorkflow = $this->workflowCompiler->compile(
        $workflowDTO,
        $pipeline->getWorkflow()?->getInputPorts() ?? [],
        self::toolBindingFromOptions($request->getOptions()),
      );
      $dependencyGraph = $compiledWorkflow->getDependencyGraph();
      $executionGraph = $compiledWorkflow->getExecutionGraph();
      $nodeMappings = $compiledWorkflow->getNodeMappings();
      $toolPlan = $compiledWorkflow->getToolPlan();

      // The plan is the run's audit record of which tools each consumer had,
      // so it is stamped on the pipeline here exactly as the Job-mode path
      // stamps it at launch — one place to read a run's tool set, whichever
      // engine ran it.
      $pipeline->setToolPlan($toolPlan->toArray());
      $this->getPipelineStorage()->save($pipeline);

      // Refuse a workflow whose compiled graph carries a loopback edge,
      // before any node executes. This engine walks the compiled order
      // exactly once and never re-enters a node (ORC-7), so a loopback
      // edge would otherwise be silently inert: the loop body runs once
      // and the run reports success as if the loop never existed.
      // Per INT-15's refuse-don't-degrade principle (OPEN-13), refuse
      // loudly instead. The compiled DependencyGraph is authoritative for
      // edge classification (EDGE-5) and is exactly the set CMP-5 exempts
      // from cycle detection, so presence here — not reachability — is
      // the rule.
      $this->refuseLoopbackWorkflow($dependencyGraph, $request->getWorkflowId());

      // Log workflow start via centralized logger.
      $this->executionLogger->logWorkflowStart(
        $executionId,
        $request->getWorkflowId(),
        $executionGraph->getNodeCount()
      );

      // Start real-time monitoring.
      $realTimeManager->startMonitoring($executionId, $workflowDTO->toCompilerArray());

      // Update execution status to running.
      $realTimeManager->updateExecutionStatus($executionId, WorkflowSnapshot::STATUS_RUNNING, [
        "workflow_id" => $request->getWorkflowId(),
        "pipeline_id" => $request->getPipelineId(),
        "executable_nodes" => $executionGraph->getNodeCount(),
        "excluded_nodes" => $executionGraph->getExcludedCount(),
        "start_time" => time(),
      ]);

      // Create execution context.
      $context = $this->executionContext->createContext(
        $request->getWorkflowId(),
        $request->getPipelineId(),
        $request->getInitialData()
      );

      // Get execution order from ExecutionGraph.
      $executionOrder = $executionGraph->getExecutionOrder();

      // Every trigger node is in the order. The one that fired has its
      // event on its `event` input; every other one has nothing to resolve
      // there and skips itself, with its branch (CFG-21).
      $results = [];
      $skippedNodes = [];
      // Nodes left out for want of an input (CFG-21), and every node skipped
      // only because one of those never ran. Keyed by node ID.
      $starvedNodes = [];
      // CFG-21 skip details per node ID, for the snapshot.
      $skipDetails = [];
      $gatewayOutputs = [];
      $gatewayBranches = [];
      $startTime = microtime(TRUE);

      // Execute nodes in order determined by ExecutionGraph.
      foreach ($executionOrder as $nodeId) {
        $execNode = $executionGraph->getNode($nodeId);
        $nodeMapping = $nodeMappings[$nodeId] ?? NULL;
        $nodeDTO = $workflowDTO->getNode($nodeId);

        if ($execNode === NULL || $nodeMapping === NULL || $nodeDTO === NULL) {
          throw new OrchestrationException("Node $nodeId not found in compiled workflow");
        }

        // NodeRuntimeService::executeNode() loads the node type from storage
        // by its config-entity ID, then derives the executor plugin from it —
        // so it needs the node-type entity ID (the metadata.node_type_id
        // anchor), NOT the executor plugin ID that getProcessorId() returns.
        // Passing the processor ID here makes every entity load fail with
        // "Node type '<executor-plugin-id>' not found".
        $nodeType = $nodeMapping->getNodeTypeId();

        // Check if this node should execute based on gateway outputs.
        $executedNodeIds = array_keys($results);
        $shouldExecute = $this->shouldExecuteNode(
          $nodeId,
          $gatewayOutputs,
          $dependencyGraph,
          $executedNodeIds,
          $gatewayBranches
        );

        // A data-only node whose input port can be filled only by nodes left
        // out for want of an input is never ready (DATA-4), so it is skipped
        // the way an untaken branch is. Narrowed to that cause on purpose:
        // this strategy otherwise runs a node with no trigger edge whatever
        // its data sources did (BR-7), and that stays as it was.
        // A node with a trigger edge is ready on its triggers alone and its
        // data ports are not evaluated (DATA-4), so it is left to the trigger
        // check above.
        $starvedPort = $shouldExecute && $starvedNodes !== []
          && $dependencyGraph->getIncomingEdges($nodeId, DependencyEdge::TYPE_TRIGGER) === []
          && $this->hasPortFedOnlyBy($nodeId, $dependencyGraph, $starvedNodes);
        if ($starvedPort) {
          $shouldExecute = FALSE;
        }

        if (!$shouldExecute) {
          // A node skipped because a starved node never ran is starved too:
          // the cascade follows trigger edges as well as data ports.
          if ($starvedPort || $this->hasTriggerSourceIn($nodeId, $dependencyGraph, $starvedNodes)) {
            $starvedNodes[$nodeId] = TRUE;
          }

          // Log via centralized logger.
          $this->executionLogger->logNodeSkipped(
            $executionId,
            $nodeId,
            $nodeType,
            "branch not active"
          );
          $skippedNodes[] = $nodeId;

          // Report the skip on the real-time channel too. The node keeps its
          // initial IDLE status otherwise, which the live canvas cannot tell
          // apart from "not reached yet" and so renders as pending forever.
          $realTimeManager->updateNodeStatus(
            $executionId,
            $nodeId,
            ExecutionStatus::SKIPPED,
            [
              "node_type_id" => $nodeType,
              "reason" => NodeExecutionResult::SKIP_REASON_BRANCH_NOT_ACTIVE,
            ]
          );

          // Emit node skipped event.
          $this->eventDispatcher->dispatch(
            new NodeSkippedEvent(
              nodeData: $nodeDTO->toArray(),
              executionId: $executionId,
              workflowId: $request->getWorkflowId(),
              reason: NodeExecutionResult::SKIP_REASON_BRANCH_NOT_ACTIVE,
            ),
            NodeSkippedEvent::NAME
          );
          continue;
        }

        // Node start/complete logging is handled by NodeRuntimeService.
        // Emit pre-execute event.
        $this->eventDispatcher->dispatch(
          new NodePreExecuteEvent(
            nodeData: $nodeDTO->toArray(),
            executionId: $executionId,
            workflowId: $request->getWorkflowId(),
            context: $context,
          ),
          NodePreExecuteEvent::NAME
        );

        try {
          // Resolve inputs using DependencyGraph.
          // Context is passed separately via NodeExecutionContext.
          $nodeInputs = $this->resolveNodeInputs(
            $nodeId,
            $dependencyGraph,
            $context,
            $executionId,
            $request->getWorkflowId(),
            $request->getPipelineId()
          );
          $nodeConfig = $nodeMapping->getConfig();

          // Hydrate the tools the compiled plan gives this node (empty/NULL
          // when it has none); executeNode injects them only if the processor
          // is ToolsAware.
          $tools = $this->toolCollectionFactory?->hydrate(
            $toolPlan,
            $nodeId,
            $dependencyGraph,
            $context,
            $executionId
          );
          $result = $this->nodeRuntime->executeNode(
            $executionId,
            $nodeId,
            $nodeType,
            $nodeInputs,
            $nodeConfig,
            $context,
            $tools
          );

          // A required `when_missing: skip` parameter had nothing to resolve
          // (CFG-21): no processor ran. Record the node as skipped, the same
          // way and with the same reason as an untaken branch, and let its
          // dependents follow it out through the checks above.
          if ($result->isSkipped()) {
            $this->announceInputMissingSkip($executionId, $request->getWorkflowId(), $nodeType, $nodeDTO->toArray(), $result);
            $skippedNodes[] = $nodeId;
            $starvedNodes[$nodeId] = TRUE;
            $skipDetails[$nodeId] = $result->skipDetails();
            continue;
          }

          // First-class node failure: an error-status Output must never be
          // recorded as an ordinary result — every orchestrator strategy
          // routes error Outputs the same way. Node processor failures are
          // swallowed into an error-status Output by NodeRuntimeService, so
          // there is no exception to catch here. Two outcomes:
          // - The node has an outgoing error edge → route the failure down it:
          //   the node's normal outputs are discarded and replaced by the
          //   shared {error: {...}} envelope, and the run continues so the
          //   error handler can pick it up.
          // - No error edge → re-raise to fail the run via the catch path
          //   below.
          $output = $result->getOutput();
          if ($output->isError()) {
            if (!$this->nodeHasErrorEdge($nodeId, $dependencyGraph)) {
              throw new NodeProcessingException(
                $output->getErrorMessage() ?? "Node {$nodeId} reported an error"
              );
            }
            $result = $this->routeNodeErrorDirect($result, $nodeId, $output);
          }

          $results[$nodeId] = $result;

          // Update context with result.
          // The execution counter is automatically incremented and
          // stored for conflict resolution when multiple sources target
          // the same input port.
          $this->executionContext->updateContext(
            $context,
            $nodeId,
            $result->getOutput()
          );

          // Capture gateway outputs for downstream branch decisions. The whole
          // output is kept, not just the active-branches value: distinguishing
          // a branch port from a value port that shares its name needs the
          // rest of the payload (see BranchActivation).
          $outputData = $result->getOutput()->toArray();
          if (isset($outputData[ReservedName::ACTIVE_BRANCHES])) {
            $gatewayOutputs[$nodeId] = $outputData;
            // Its configured branches are exactly its branch ports; every
            // other output port carries a value and must not be gated.
            $config = $nodeDTO->getConfig();
            $gatewayBranches[$nodeId] = array_key_exists(ReservedName::BRANCHES, $config)
              ? GatewayBranches::names($config[ReservedName::BRANCHES])
              : NULL;
          }

          // Node completion is logged by NodeRuntimeService.
          // Emit post-execute event.
          $this->eventDispatcher->dispatch(
            new NodePostExecuteEvent(
              nodeData: $nodeDTO->toArray(),
              executionId: $executionId,
              workflowId: $request->getWorkflowId(),
              context: $context,
              result: $result,
            ),
            NodePostExecuteEvent::NAME
          );
        }
        catch (WorkflowStopException $e) {
          // A terminal node reached: stop the run cleanly, abandoning any
          // nodes after it in the execution order. Emit a neutral post-execute
          // event (this is a completion, not an error) and break so the normal
          // completion path below runs and returns STATUS_COMPLETED.
          $this->eventDispatcher->dispatch(
            new NodePostExecuteEvent(
              nodeData: $nodeDTO->toArray(),
              executionId: $executionId,
              workflowId: $request->getWorkflowId(),
              context: $context,
            ),
            NodePostExecuteEvent::NAME
          );
          $this->logger->debug("Workflow @workflow stopped by terminal node @node", [
            "@workflow" => $request->getWorkflowId(),
            "@node" => $nodeId,
          ]);
          break;
        }
        catch (\Exception $e) {
          // Node failure is logged by NodeRuntimeService.
          // Emit post-execute event with error.
          $this->eventDispatcher->dispatch(
            new NodePostExecuteEvent(
              nodeData: $nodeDTO->toArray(),
              executionId: $executionId,
              workflowId: $request->getWorkflowId(),
              context: $context,
              error: $e->getMessage(),
            ),
            NodePostExecuteEvent::NAME
          );

          throw $e;
        }
      }

      $totalTime = microtime(TRUE) - $startTime;

      // Update execution status to completed.
      $realTimeManager->updateExecutionStatus($executionId, WorkflowSnapshot::STATUS_COMPLETED, [
        "total_execution_time" => $totalTime,
        "nodes_executed" => count($results),
        "nodes_skipped" => count($skippedNodes),
        "end_time" => time(),
      ]);

      // Log workflow completion via centralized logger.
      $this->executionLogger->logWorkflowComplete(
        $executionId,
        $request->getWorkflowId(),
        count($results),
        count($skippedNodes),
        $totalTime
      );

      // Generate workflow snapshot for potential handover.
      $snapshot = $this->generateSnapshot(
        $executionId,
        $request,
        $workflowData,
        $results,
        $skippedNodes,
        WorkflowSnapshot::STATUS_COMPLETED,
        $skipDetails,
      );

      // Save the snapshot to persistent storage.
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
      }

      // Emit workflow completed event.
      $this->eventDispatcher->dispatch(
        new WorkflowCompletedEvent(
          workflowData: $workflowDTO->toCompilerArray(),
          executionId: $executionId,
          workflowId: $request->getWorkflowId(),
          results: $results,
          skippedNodes: $skippedNodes,
          executionTime: $totalTime,
          context: $context,
          snapshot: $snapshot,
        ),
        WorkflowCompletedEvent::NAME
      );

      $pipeline->markAsCompleted(['results' => array_keys($results)]);
      $this->getPipelineStorage()->save($pipeline);

      return new OrchestrationResponse(
        executionId: $executionId,
        status: WorkflowSnapshot::STATUS_COMPLETED,
        results: $results,
        executionTime: $totalTime,
        metadata: [
          "orchestrator_type" => $this->getType(),
          "nodes_executed" => count($results),
          "nodes_skipped" => count($skippedNodes),
          "nodes_excluded" => $executionGraph->getExcludedCount(),
          "skipped_node_ids" => $skippedNodes,
          "excluded_node_ids" => array_keys($executionGraph->getExcludedNodes()),
          "compiled_workflow_id" => $compiledWorkflow->getWorkflowId(),
          "snapshot" => $snapshot?->toArray(),
        ]
      );
    }
    catch (InterruptExceptionInterface $e) {
      // Use the InterruptHandlingTrait for standardized interrupt handling.
      return $this->handleInterruptException(
        $e,
        $executionId,
        $request->getWorkflowId(),
        $startTime ?? microtime(TRUE),
        $results ?? [],
      );
    }
    catch (LoopbackWorkflowException $e) {
      // A typed launch-time refusal, not an execution failure: record it on
      // the pipeline and real-time channel exactly like any other failure,
      // but re-throw the ORIGINAL typed exception rather than the generic
      // OrchestrationException below — an API boundary needs to place a
      // catch for THIS type ahead of its backstop to answer 422 instead of
      // 500 (API-1/API-7), which a rewrap into a same-shaped generic
      // OrchestrationException would defeat.
      $this->failureRecorder->markFailed($pipeline, fn () => $this->getPipelineStorage()->save($pipeline), $e->getMessage(), $e);

      $realTimeManager->updateExecutionStatus($executionId, WorkflowSnapshot::STATUS_FAILED, [
        "error" => $e->getMessage(),
        "end_time" => time(),
      ]);

      $this->executionLogger->logWorkflowFailure(
        $executionId,
        $request->getWorkflowId(),
        $e
      );

      throw $e;
    }
    catch (\Exception $e) {
      // Fail-safe: the status transition must land even if the message
      // cannot be stored, so the snapshot update, failure log and the
      // OrchestrationException below always follow (#3592447).
      $this->failureRecorder->markFailed($pipeline, fn () => $this->getPipelineStorage()->save($pipeline), $e->getMessage(), $e);

      // Update execution status to failed.
      $realTimeManager->updateExecutionStatus($executionId, WorkflowSnapshot::STATUS_FAILED, [
        "error" => $e->getMessage(),
        "end_time" => time(),
      ]);

      // Log workflow failure via centralized logger.
      $this->executionLogger->logWorkflowFailure(
        $executionId,
        $request->getWorkflowId(),
        $e
      );

      throw new OrchestrationException(
        "Synchronous orchestration failed: " . $e->getMessage(),
        0,
        $e
      );
    }
  }

  /**
   * Reads a caller's tool binding off the orchestration options.
   *
   * @param array<string, mixed> $options
   *   The request options.
   *
   * @return \Drupal\flowdrop\DTO\Tool\ToolPlanBinding|null
   *   The binding, or NULL when the caller bound nothing.
   */
  private static function toolBindingFromOptions(array $options): ?ToolPlanBinding {
    $raw = $options['tool_binding'] ?? NULL;
    if (!is_array($raw)) {
      return NULL;
    }
    $data = [];
    foreach ($raw as $key => $value) {
      $data[(string) $key] = $value;
    }
    return ToolPlanBinding::fromArray($data);
  }

  /**
   * Refuses a workflow whose compiled graph carries a loopback edge.
   *
   * Direct sync (this engine) walks the compiled execution order exactly
   * once and never re-enters a node (ORC-7): a loopback edge would
   * otherwise run its loop body once and report success, silently dropping
   * the author's intent. Loops require a pipeline engine — every ready-job
   * loop engine (`flowdrop_runtime:synchronous_pipeline`,
   * `flowdrop_runtime:asynchronous`, `flowdrop_stategraph:stategraph`)
   * re-enters a node across scheduler passes and iterates the loop for
   * real (ORC-9).
   *
   * @param \Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph $dependencyGraph
   *   The compiled dependency graph.
   * @param string $workflowId
   *   The workflow being launched, for the refusal message.
   *
   * @throws \Drupal\flowdrop_runtime\Exception\LoopbackWorkflowException
   *   When the compiled graph carries at least one loopback edge.
   */
  private function refuseLoopbackWorkflow(DependencyGraph $dependencyGraph, string $workflowId): void {
    $loopbackEdges = $dependencyGraph->getEdgesByType(DependencyEdge::TYPE_LOOPBACK);
    if ($loopbackEdges === []) {
      return;
    }

    $edgeDescriptions = array_map(
      static fn (DependencyEdge $edge): string => sprintf(
        '%s (%s -> %s)',
        $edge->getId(),
        $edge->getSource(),
        $edge->getTarget(),
      ),
      array_values($loopbackEdges),
    );

    throw new LoopbackWorkflowException(sprintf(
      'Workflow "%s" cannot be launched on the synchronous direct-execution engine: '
      . 'its compiled graph carries %d loopback edge(s) [%s], and this engine walks '
      . 'the execution order exactly once, so the loop would silently run its body '
      . 'once and report success. Launch it with a pipeline engine that iterates '
      . '(flowdrop_runtime:synchronous_pipeline, flowdrop_runtime:asynchronous, or '
      . 'flowdrop_stategraph:stategraph) instead.',
      $workflowId,
      count($loopbackEdges),
      implode(', ', $edgeDescriptions),
    ));
  }

  /**
   * Resolves inputs for a node using the DependencyGraph.
   *
   * Gets data from upstream nodes based on data edges in the
   * dependency graph. Context is passed separately via
   * NodeExecutionContext to NodeRuntimeService, which injects it into
   * processors implementing ExecutionContextAwareInterface.
   *
   * @param string $nodeId
   *   The node ID.
   * @param \Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph $dependencyGraph
   *   The dependency graph.
   * @param \Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext $context
   *   The execution context.
   * @param string $executionId
   *   The current execution ID.
   * @param string $workflowId
   *   The workflow ID being executed.
   * @param string $pipelineId
   *   The pipeline ID being executed.
   *
   * @return array<string, mixed>
   *   The resolved node inputs from upstream nodes.
   */
  private function resolveNodeInputs(
    string $nodeId,
    DependencyGraph $dependencyGraph,
    NodeExecutionContext $context,
    string $executionId,
    string $workflowId,
    string $pipelineId,
  ): array {
    $inputData = [];

    // Get data dependencies from DependencyGraph.
    $dataParents = $dependencyGraph->getParents($nodeId, DependencyEdge::TYPE_DATA);

    // Track which target ports have been set and by which sources.
    // This helps detect conflicts when multiple sources target the same port.
    $portSources = [];

    // Get execution order from context metadata for sorting by "latest".
    $metadata = $context->getMetadata();
    $executionOrder = is_array($metadata["node_execution_order"] ?? NULL)
      ? $metadata["node_execution_order"]
      : [];

    // Sort parents by execution order (latest first = higher counter),
    // then by node ID as fallback.
    // This ensures that when multiple sources target the same port,
    // the most recently executed node's value is used, which is more
    // intuitive than alphabetical ordering.
    // The execution counter increments with each node completion,
    // avoiding timestamp collisions.
    usort($dataParents, function (array $a, array $b) use ($executionOrder): int {
      $orderA = $executionOrder[$a["nodeId"]] ?? 0;
      $orderB = $executionOrder[$b["nodeId"]] ?? 0;

      // If both have execution order, sort by latest
      // (descending = higher counter first).
      if ($orderA > 0 && $orderB > 0) {
        return $orderB <=> $orderA;
      }

      // If only one has execution order, prioritize it.
      if ($orderA > 0) {
        return -1;
      }
      if ($orderB > 0) {
        return 1;
      }

      // Fallback to alphabetical by node ID if no execution order available.
      return strcmp($a["nodeId"], $b["nodeId"]);
    });

    foreach ($dataParents as $parent) {
      $parentOutput = $context->getNodeOutput($parent["nodeId"]);
      if ($parentOutput !== NULL) {
        // Merge parent output into input data.
        // Use port names for precise mapping if available.
        $outputArray = $parentOutput->toArray();
        $sourcePort = $parent["sourcePortName"] ?? "";
        $targetPort = $parent["targetPortName"] ?? "";

        // Presence = array_key_exists, never isset(): an explicit NULL
        // emitted on the wire is a real value and must reach the parameter
        // resolver (spec-registry CFG-7).
        if (!empty($sourcePort) && !empty($targetPort) && array_key_exists($sourcePort, $outputArray)) {
          // Last-executor-wins: $dataParents is sorted latest-execution-order
          // first, so the first value written to a port comes from the most
          // recently executed source. Keep it and ignore earlier-executed
          // sources targeting the same port — one value per port, never an
          // aggregated array.
          if (isset($portSources[$targetPort])) {
            $keptSource = $portSources[$targetPort];
            $keptOrder = $executionOrder[$keptSource] ?? 0;
            $keptOrder = is_numeric($keptOrder) ? (int) $keptOrder : 0;
            $ignoredOrder = $executionOrder[$parent["nodeId"]] ?? 0;
            $ignoredOrder = is_numeric($ignoredOrder) ? (int) $ignoredOrder : 0;

            $this->logger->warning(
              "Multiple sources target the same input port '@target_port' on node '@node_id'. " .
              "Keeping value from '@kept_source' (execution order: @kept_order, the most recent executor); " .
              "ignoring '@ignored_source' (execution order: @ignored_order).",
              [
                "@target_port" => $targetPort,
                "@node_id" => $nodeId,
                "@kept_source" => $keptSource,
                "@kept_order" => $keptOrder > 0 ? (string) $keptOrder : "N/A",
                "@ignored_source" => $parent["nodeId"],
                "@ignored_order" => $ignoredOrder > 0 ? (string) $ignoredOrder : "N/A",
              ]
            );
            continue;
          }
          $inputData[$targetPort] = $outputArray[$sourcePort];
          $portSources[$targetPort] = $parent["nodeId"];
        }
        else {
          // Merge all outputs.
          // When port names are not specified, merge all outputs.
          // Note: This can also cause overwrites if multiple parents have
          // the same output keys. This is expected behavior for unkeyed merges.
          $inputData = array_merge($inputData, $outputArray);
        }
      }
    }

    // Context is now passed directly via NodeExecutionContext to
    // NodeRuntimeService, which injects it into processors
    // implementing ExecutionContextAwareInterface.
    return $inputData;
  }

  /**
   * Whether an input port of a node can be filled only by the given nodes.
   *
   * Data edges are grouped by target port, as DATA-4 groups them: a port is
   * starved when every source on it is in the set, since none of those will
   * ever deliver a value. Trigger edges carry no value and are not looked at
   * (see hasTriggerSourceIn()).
   *
   * @param string $nodeId
   *   The node to check.
   * @param \Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph $dependencyGraph
   *   The compiled dependency graph.
   * @param array<string, true> $nodeIds
   *   The nodes that will never deliver, keyed by node ID.
   *
   * @return bool
   *   TRUE when at least one input port has sources, all of them in the set.
   */
  private function hasPortFedOnlyBy(string $nodeId, DependencyGraph $dependencyGraph, array $nodeIds): bool {
    $starvedByPort = [];
    foreach ($dependencyGraph->getIncomingEdges($nodeId, DependencyEdge::TYPE_DATA) as $edge) {
      $port = $edge->getTargetPortName();
      $starvedByPort[$port] = ($starvedByPort[$port] ?? TRUE) && isset($nodeIds[$edge->getSource()]);
    }
    return in_array(TRUE, $starvedByPort, TRUE);
  }

  /**
   * Whether any trigger edge into a node comes from one of the given nodes.
   *
   * @param string $nodeId
   *   The node to check.
   * @param \Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph $dependencyGraph
   *   The compiled dependency graph.
   * @param array<string, true> $nodeIds
   *   The nodes to look for, keyed by node ID.
   *
   * @return bool
   *   TRUE when a trigger edge's source is in the set.
   */
  private function hasTriggerSourceIn(string $nodeId, DependencyGraph $dependencyGraph, array $nodeIds): bool {
    if ($nodeIds === []) {
      return FALSE;
    }
    foreach ($dependencyGraph->getIncomingEdges($nodeId, DependencyEdge::TYPE_TRIGGER) as $edge) {
      if (isset($nodeIds[$edge->getSource()])) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Determines if a node should execute based on gateway outputs.
   *
   * Uses DependencyGraph to check trigger edges and branch activation.
   *
   * @param string $nodeId
   *   The node ID to check.
   * @param array<string, array<string, mixed>> $gatewayOutputs
   *   Map of gateway node IDs to their full output payload.
   * @param \Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph $dependencyGraph
   *   The dependency graph.
   * @param array<string> $executedNodeIds
   *   Array of node IDs that have been executed so far.
   * @param array<string, list<string>|null> $gatewayBranches
   *   Configured branch names per gateway node ID — exactly its branch ports.
   *   A NULL entry means that node declares no `branches`.
   *
   * @return bool
   *   TRUE if the node should execute, FALSE if it should be skipped.
   */
  private function shouldExecuteNode(
    string $nodeId,
    array $gatewayOutputs,
    DependencyGraph $dependencyGraph,
    array $executedNodeIds,
    array $gatewayBranches = [],
  ): bool {
    // Get trigger edges from DependencyGraph.
    $triggerEdges = $dependencyGraph->getIncomingEdges($nodeId, DependencyEdge::TYPE_TRIGGER);

    // If no trigger edges, node executes based on data dependencies only.
    if (empty($triggerEdges)) {
      return TRUE;
    }

    // With trigger edges, at least ONE trigger must be satisfied.
    foreach ($triggerEdges as $edge) {
      $sourceId = $edge->getSource();
      $branchName = $edge->getMetadataValue("branchName", "");
      if (!is_string($branchName)) {
        $branchName = "";
      }

      // Check if source is a gateway that has been executed.
      if (isset($gatewayOutputs[$sourceId])) {
        // Gate on branch membership, by the same rule the job loop uses. An
        // unnamed port and a value port that shares a branch's name both
        // satisfy — BranchActivation owns those cases.
        if (BranchActivation::isActive(
          $branchName,
          $gatewayOutputs[$sourceId],
          $gatewayBranches[$sourceId] ?? NULL,
        )) {
          $this->logger->debug("Trigger satisfied for node @node_id: branch @branch is active", [
            "@node_id" => $nodeId,
            "@branch" => $branchName !== "" ? $branchName : "(none required)",
          ]);
          return TRUE;
        }
      }
      else {
        // Source is NOT a gateway - trigger is
        // satisfied if source was executed.
        if (in_array($sourceId, $executedNodeIds, TRUE)) {
          $this->logger->debug("Trigger satisfied for node @node_id: non-gateway source @source was executed", [
            "@node_id" => $nodeId,
            "@source" => $sourceId,
          ]);
          return TRUE;
        }
      }
    }

    // No trigger was satisfied.
    $this->logger->debug("No triggers satisfied for node @node_id", [
      "@node_id" => $nodeId,
    ]);
    return FALSE;
  }

  /**
   * Whether a node has an outgoing error edge in the compiled graph.
   *
   * An error edge ("{nodeId}-output-error" → handler) means the workflow
   * author declared an alternate path for this node's failure. The direct
   * sync path has no job entities, so this reads the dependency graph — the
   * same source-handle rule the job engines read from job metadata.
   *
   * @param string $nodeId
   *   The node ID to check.
   * @param \Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph $dependencyGraph
   *   The compiled dependency graph.
   *
   * @return bool
   *   TRUE when at least one outgoing edge emits from the error port.
   */
  private function nodeHasErrorEdge(string $nodeId, DependencyGraph $dependencyGraph): bool {
    foreach ($dependencyGraph->getOutgoingEdges($nodeId) as $edge) {
      if (EdgePortClassifier::isReservedOutputPort($edge->getSourceHandle(), ReservedName::PORT_ERROR)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Routes a node's failure down its error edge (direct sync path).
   *
   * Mirrors AbstractOrchestratorBase::routeNodeError for the job-free
   * execution model: the node's normal outputs are discarded and replaced by
   * the shared {error: {message, code, node_id, retryable}} envelope on the
   * reserved `error` output port, so only an error-edge consumer receives a
   * value from this node. The run continues so the error handler executes.
   *
   * @param \Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionResult $result
   *   The failing node's execution result.
   * @param string $nodeId
   *   The failing node's ID.
   * @param \Drupal\flowdrop\DTO\OutputInterface $output
   *   The error-status output the node produced.
   *
   * @return \Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionResult
   *   A result carrying only the routed error envelope.
   */
  private function routeNodeErrorDirect(NodeExecutionResult $result, string $nodeId, OutputInterface $output): NodeExecutionResult {
    $payload = $this->buildErrorEdgePayload($output, $nodeId);

    $this->logger->info("Node @node_id failed and routed its error down the error edge: @message", [
      "@node_id" => $nodeId,
      "@message" => $payload["message"],
    ]);

    return new NodeExecutionResult(
      nodeId: $nodeId,
      output: new Output(["error" => $payload]),
      status: "error",
      executionTime: $result->getExecutionTime(),
      nodeType: $result->getNodeType(),
      timestamp: $result->getTimestamp(),
      context: $result->getContext(),
      metadata: $result->getMetadata() + ["error_routed" => TRUE],
    );
  }

  /**
   * Generates a workflow snapshot from execution results.
   *
   * Creates a WorkflowSnapshot that captures the complete state of the
   * workflow execution, including all completed node outputs. This snapshot
   * can be used for:
   * - Orchestrator handover (sync-to-async).
   * - Workflow resume from checkpoints.
   * - State inspection and debugging.
   *
   * @param string $executionId
   *   The execution ID.
   * @param \Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest $request
   *   The orchestration request.
   * @param array<string, mixed> $workflowData
   *   The workflow definition.
   * @param array<string, \Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionResult> $results
   *   Map of node ID to execution result.
   * @param array<string> $skippedNodes
   *   Array of skipped node IDs.
   * @param string $status
   *   The workflow status (completed|failed|paused).
   * @param array<string, array<string, string>> $skipDetails
   *   CFG-21 skip details (cause, parameter) per skipped node ID, recorded in
   *   the node's snapshot metadata beside the BR-7 reason.
   *
   * @return \Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot|null
   *   The generated snapshot, or NULL if state manager not available.
   */
  private function generateSnapshot(
    string $executionId,
    OrchestrationRequest $request,
    array $workflowData,
    array $results,
    array $skippedNodes,
    string $status,
    array $skipDetails = [],
  ): ?WorkflowSnapshot {
    // If no state manager is available, skip snapshot generation.
    if ($this->workflowStateManager === NULL) {
      return NULL;
    }

    try {
      // Compute workflow version hash.
      $workflowVersion = $this->workflowStateManager->computeWorkflowVersion($workflowData);

      // Create the base snapshot.
      $snapshot = WorkflowSnapshot::create(
        workflowId: $request->getWorkflowId(),
        workflowVersion: $workflowVersion,
        initialInput: $request->getInitialData(),
        metadata: [
          "orchestrator_type" => $this->getType(),
          "source_execution_id" => $executionId,
          "generated_at" => time(),
        ],
      );

      // Initialize nodes from workflow definition.
      $rawNodes = $workflowData["nodes"] ?? [];
      /** @var list<array<string, mixed>> $nodes */
      $nodes = is_array($rawNodes) ? array_values(array_filter($rawNodes, 'is_array')) : [];
      $snapshot = $snapshot->withInitializedNodes($nodes);

      // Update status.
      $snapshot = $snapshot->withStatus($status);

      // Add completed nodes from results.
      $executionOrder = 1;
      foreach ($results as $nodeId => $result) {
        $outputArray = $result->getOutput()->toArray();
        $snapshot = $snapshot->withNodeCompleted(
          nodeId: $nodeId,
          output: $outputArray,
          executionOrder: $executionOrder++,
          injected: FALSE,
        );
      }

      // Mark skipped nodes.
      foreach ($skippedNodes as $nodeId) {
        $snapshot = $snapshot->withNodeSkipped($nodeId, NodeExecutionResult::SKIP_REASON_BRANCH_NOT_ACTIVE, $skipDetails[$nodeId] ?? []);
      }

      $this->logger->debug("Generated workflow snapshot for execution @exec", [
        "@exec" => $executionId,
        "@nodes_completed" => count($results),
        "@nodes_skipped" => count($skippedNodes),
      ]);

      return $snapshot;
    }
    catch (\Exception $e) {
      $this->logger->error("Failed to generate workflow snapshot: @error", [
        "@error" => $e->getMessage(),
        "@exec" => $executionId,
      ]);
      return NULL;
    }
  }

}
