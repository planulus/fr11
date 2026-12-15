<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow_executor\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueInterface;
use Drupal\flowdrop\DTO\Tool\ToolPlanBinding;
use Drupal\flowdrop\Service\PayloadSealer;
use Drupal\flowdrop\Service\PayloadSealerInterface;
use Drupal\flowdrop_workflow_executor\Exception\ToolBindingRefusedException;
use Drupal\Core\State\StateInterface;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_workflow_executor\DTO\WorkflowExecutionResult;
use Drupal\flowdrop_workflow_executor\Enum\WorkflowExecutionMode;
use Drupal\flowdrop_workflow_executor\Enum\WorkflowExecutionStatus;
use Drupal\flowdrop\Service\EntitySerializer;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Constants\Origin;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Service\MessageProcessorInterface;
use Drupal\flowdrop_session\Room\MessageDraft;
use Drupal\flowdrop_session\Room\RoomRepository;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use Drupal\flowdrop_session\Room\RoomSpec;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\flowdrop_interrupt\DTO\ExecutionStamp;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_interrupt\Message\InwardSignalMessage;
use Drupal\flowdrop_interrupt\Service\InterruptManagerInterface;
use Drupal\flowdrop_interrupt\Service\InterruptMessageBusInterface;
use Psr\Log\LoggerInterface;

/**
 * Service for executing FlowDrop workflows programmatically.
 *
 * This service provides methods to execute workflows with different modes:
 * - job: Create session, trigger execution, wait for completion
 * - job_async: Create session, trigger execution, return immediately
 * - job_fire_forget: Queue for later execution (truly async, no blocking)
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class WorkflowExecutionService implements WorkflowExecutionServiceInterface {

  /**
   * Maximum execution depth to prevent infinite recursion.
   */
  private const MAX_EXECUTION_DEPTH = 5;

  /**
   * Metadata key for workflow executor input data.
   */
  private const INPUT_METADATA_KEY = "workflow_executor_input";

  /**
   * Metadata key for parent context.
   */
  private const PARENT_CONTEXT_KEY = "workflow_executor_parent_context";

  /**
   * Queue name for fire-and-forget workflow execution.
   */
  public const QUEUE_NAME = "workflow_executor_queue";

  /**
   * The permission a caller needs to bind tools through this door.
   */
  public const BIND_TOOLS_PERMISSION = ToolBindingAuthorizerInterface::PERMISSION;

  /**
   * Trigger-message metadata key carrying the caller's tool binding.
   *
   * The session path builds the pipeline from the trigger message (possibly in
   * a queue worker, for async modes), so the binding rides on the message and
   * SessionExecutionService lifts it into the orchestration options. The value
   * is SEALED (PayloadSealerInterface): the permission is checked here, once,
   * and the seal is what lets the session path trust that the record it reads
   * back was written by this door and not by whoever else can write message
   * metadata.
   */
  public const TOOL_BINDING_METADATA_KEY = "tool_binding";

  /**
   * Seals the tool binding for its trip on the trigger message.
   */
  protected readonly PayloadSealerInterface $payloadSealer;

  /**
   * The logger instance.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected LoggerInterface $logger;

  /**
   * Creates the run's session.
   */
  protected readonly RoomRepositoryInterface $roomRepository;

  /**
   * The queue for fire-and-forget execution.
   *
   * @var \Drupal\Core\Queue\QueueInterface
   */
  protected QueueInterface $queue;

  /**
   * Constructs a WorkflowExecutionService object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\flowdrop_session\Room\RoomWriterInterface $roomWriter
   *   Posts the trigger message.
   * @param \Drupal\flowdrop\Service\EntitySerializer $entitySerializer
   *   The entity serializer.
   * @param \Drupal\flowdrop_session\Service\MessageProcessorInterface $messageProcessor
   *   The message processor for workflow execution.
   * @param \Drupal\Core\State\StateInterface $state
   *   The state service.
   * @param \Drupal\Core\Queue\QueueFactory $queueFactory
   *   The queue factory.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $loggerFactory
   *   The logger factory.
   * @param \Drupal\flowdrop_interrupt\Service\InterruptManagerInterface|null $interruptManager
   *   The interrupt manager, if available.
   * @param \Drupal\flowdrop_interrupt\Service\InterruptMessageBusInterface|null $messageBus
   *   The interrupt message bus, if available.
   * @param \Drupal\flowdrop_workflow_executor\Service\ToolBindingAuthorizerInterface|null $toolBindingAuthorizer
   *   Decides whether a caller may bind the tools it binds. NULL (dependency-
   *   light unit tests) refuses every binding.
   * @param \Drupal\flowdrop\Service\PayloadSealerInterface|null $payloadSealer
   *   Seals the binding for its trip on the trigger message; defaults to the
   *   site-keyed sealer.
   * @param \Drupal\flowdrop_session\Room\RoomRepositoryInterface|null $roomRepository
   *   Creates the run's session (optional; defaults to the entity-backed
   *   repository).
   */
  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly RoomWriterInterface $roomWriter,
    protected readonly EntitySerializer $entitySerializer,
    protected readonly MessageProcessorInterface $messageProcessor,
    protected readonly StateInterface $state,
    QueueFactory $queueFactory,
    LoggerChannelFactoryInterface $loggerFactory,
    protected readonly ?InterruptManagerInterface $interruptManager = NULL,
    protected readonly ?InterruptMessageBusInterface $messageBus = NULL,
    protected readonly ?ToolBindingAuthorizerInterface $toolBindingAuthorizer = NULL,
    ?PayloadSealerInterface $payloadSealer = NULL,
    ?RoomRepositoryInterface $roomRepository = NULL,
  ) {
    $this->queue = $queueFactory->get(self::QUEUE_NAME);
    $this->logger = $loggerFactory->get("workflow_executor");
    $this->payloadSealer = $payloadSealer ?? new PayloadSealer();
    $this->roomRepository = $roomRepository ?? new RoomRepository($entityTypeManager, $loggerFactory->get("flowdrop_session"));
  }

  /**
   * {@inheritdoc}
   */
  public function execute(
    WorkflowDefinitionInterface $workflow,
    array $inputData = [],
    WorkflowExecutionMode $mode = WorkflowExecutionMode::Job,
    int $timeout = 300,
    int $pollIntervalMs = 2000,
    array $parentContext = [],
    ?ToolPlanBinding $tools = NULL,
  ): WorkflowExecutionResult {
    $startTime = microtime(TRUE);
    // Executable workflows are saved entities, so the id is never NULL.
    $workflowId = (string) $workflow->id();

    try {
      // Authority is decided here, once, before anything is created: a parent
      // run forwarding its wired tools is verified against the parent's own
      // plan; every other caller binds on the acting user's authority (see
      // ToolBindingAuthorizer). An API binding records the acting user so the
      // run says who bound the tools.
      if ($tools !== NULL) {
        try {
          $tools = $this->authorizeToolBinding($tools, $parentContext);
        }
        catch (ToolBindingRefusedException $e) {
          $this->logger->warning("Refused a tool binding: @reason", ["@reason" => $e->getMessage()]);
          return WorkflowExecutionResult::failure($e->getMessage());
        }
      }

      // Check execution depth to prevent infinite recursion.
      $rawDepth = $parentContext["execution_depth"] ?? 0;
      $currentDepth = (is_numeric($rawDepth) ? (int) $rawDepth : 0) + 1;
      if ($currentDepth > self::MAX_EXECUTION_DEPTH) {
        return WorkflowExecutionResult::failure(
          "Maximum execution depth (" . self::MAX_EXECUTION_DEPTH . ") exceeded. Possible infinite recursion detected."
        );
      }

      // Check for self-reference.
      $workflowChain = $parentContext["workflow_chain"] ?? [];
      if (!is_array($workflowChain)) {
        $workflowChain = [];
      }
      if (in_array($workflowId, $workflowChain, TRUE)) {
        return WorkflowExecutionResult::failure(
          "Circular workflow reference detected: workflow '{$workflowId}' is already in the execution chain."
        );
      }

      // For fire-and-forget mode, queue the execution and return immediately.
      // This avoids blocking because Flowdrop uses synchronous_pipeline.
      if ($mode === WorkflowExecutionMode::JobFireForget) {
        return $this->queueForExecution($workflowId, $inputData, $parentContext, $currentDepth, $tools);
      }

      // For job and job_async modes, execute immediately.
      return $this->executeImmediate($workflow, $inputData, $mode, $timeout, $pollIntervalMs, $parentContext, $currentDepth, $startTime, $tools);
    }
    catch (\Exception $e) {
      $this->logger->error("Workflow execution failed: @message", [
        "@message" => $e->getMessage(),
      ]);
      return WorkflowExecutionResult::failure($e->getMessage());
    }
  }

  /**
   * Authorizes a caller's binding through the shared authorizer.
   *
   * @param \Drupal\flowdrop\DTO\Tool\ToolPlanBinding $tools
   *   The caller's binding.
   * @param array<string, mixed> $parentContext
   *   The caller's parent context, for verifying a parent claim.
   *
   * @return \Drupal\flowdrop\DTO\Tool\ToolPlanBinding
   *   The binding to carry.
   *
   * @throws \Drupal\flowdrop_workflow_executor\Exception\ToolBindingRefusedException
   *   When the caller may not bind these tools — including when no authorizer
   *   is wired: with nobody to ask, the answer is no.
   */
  protected function authorizeToolBinding(ToolPlanBinding $tools, array $parentContext): ToolPlanBinding {
    if ($this->toolBindingAuthorizer === NULL) {
      throw new ToolBindingRefusedException('Tool bindings cannot be authorized: no authorizer is available.');
    }
    return $this->toolBindingAuthorizer->authorize($tools, $parentContext);
  }

  /**
   * Queues a workflow for later execution (fire-and-forget).
   *
   * @param string $workflowId
   *   The workflow ID.
   * @param array<string, mixed> $inputData
   *   Input data for the workflow.
   * @param array<string, mixed> $parentContext
   *   Parent context.
   * @param int $currentDepth
   *   Current execution depth.
   * @param \Drupal\flowdrop\DTO\Tool\ToolPlanBinding|null $tools
   *   The (authorized) tool binding to carry into the queued run, or NULL.
   *
   * @return \Drupal\flowdrop_workflow_executor\DTO\WorkflowExecutionResult
   *   The execution result (pending status).
   */
  protected function queueForExecution(
    string $workflowId,
    array $inputData,
    array $parentContext,
    int $currentDepth,
    ?ToolPlanBinding $tools = NULL,
  ): WorkflowExecutionResult {
    $parentChain = $parentContext["workflow_chain"] ?? [];
    if (!is_array($parentChain)) {
      $parentChain = [];
    }
    $queueItem = [
      "workflow_id" => $workflowId,
      "input_data" => $inputData,
      "parent_context" => [
        "execution_depth" => $currentDepth,
        "workflow_chain" => array_merge($parentChain, [$workflowId]),
      ],
    ];
    if ($tools !== NULL) {
      $queueItem[self::TOOL_BINDING_METADATA_KEY] = $this->payloadSealer->seal($tools->toArray());
    }

    $this->queue->createItem($queueItem);

    $this->logger->info("Queued workflow '@workflow' for fire-and-forget execution.", [
      "@workflow" => $workflowId,
    ]);

    // Return pending with a generated reference ID (no session yet).
    $queueRef = "queued_" . uniqid();
    return WorkflowExecutionResult::pending($queueRef);
  }

  /**
   * Executes a workflow immediately (job or job_async mode).
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   * @param array<string, mixed> $inputData
   *   Input data.
   * @param \Drupal\flowdrop_workflow_executor\Enum\WorkflowExecutionMode $mode
   *   Execution mode.
   * @param int $timeout
   *   Timeout in seconds.
   * @param int $pollIntervalMs
   *   Poll interval in milliseconds.
   * @param array<string, mixed> $parentContext
   *   Parent context.
   * @param int $currentDepth
   *   Current execution depth.
   * @param float $startTime
   *   Start time for timing.
   * @param \Drupal\flowdrop\DTO\Tool\ToolPlanBinding|null $tools
   *   The (authorized) tool binding for the run, or NULL.
   *
   * @return \Drupal\flowdrop_workflow_executor\DTO\WorkflowExecutionResult
   *   The execution result.
   */
  protected function executeImmediate(
    WorkflowDefinitionInterface $workflow,
    array $inputData,
    WorkflowExecutionMode $mode,
    int $timeout,
    int $pollIntervalMs,
    array $parentContext,
    int $currentDepth,
    float $startTime,
    ?ToolPlanBinding $tools = NULL,
  ): WorkflowExecutionResult {
    // Executable workflows are saved entities, so the id is never NULL.
    $workflowId = (string) $workflow->id();

    // Build metadata for the session.
    $metadata = $this->buildSessionMetadata($inputData, $parentContext, $workflowId, $currentDepth);

    // Resolve target session: reuse the parent's when one was plumbed
    // through parentContext and the caller shares it (synchronous
    // sub-workflow on a shared session), otherwise spin up a fresh session.
    // The parent session id is stamped by WorkflowNode::process() from the
    // parent pipeline's typed session_id column, the `share_session` flag
    // from the node's config or the site default (D9); a caller that states
    // no flag shares, as every caller did before the flag existed. Async
    // dispatches never share — their later resume goes through a queued
    // message that resolves the workflow from the session.
    $parentSessionId = $this->resolveParentSessionId($parentContext);
    $sharedSession = NULL;
    if ($parentSessionId !== NULL && $mode === WorkflowExecutionMode::Job && ($parentContext['share_session'] ?? TRUE) !== FALSE) {
      $sharedSession = $this->loadSession($parentSessionId);
      if ($sharedSession === NULL) {
        $this->logger->warning(
          "Parent session @id not found; falling back to a new session for sub-workflow @workflow.",
          ["@id" => $parentSessionId, "@workflow" => $workflowId]
        );
      }
    }

    if ($sharedSession !== NULL) {
      return $this->runInParentRoom($sharedSession, $workflow, $inputData, $parentContext, $startTime, $tools);
    }

    $sessionName = "WorkflowExecutor: {$workflow->label()}";
    $session = $this->createSession($workflow, $sessionName, $metadata);
    if ($session === NULL) {
      return WorkflowExecutionResult::failure("Failed to create playground session");
    }

    $sessionId = (string) $session->id();

    // The run's own session: the trigger is that session's first turn.
    $message = $this->createTriggerMessage($session, $inputData, $tools);

    $this->logger->info("Triggered workflow '@workflow' in mode '@mode' (session: @session, shared: no)", [
      "@workflow" => $workflow->label(),
      "@mode" => $mode,
      "@session" => $sessionId,
    ]);

    // Handle execution modes.
    if ($mode === WorkflowExecutionMode::JobAsync) {
      // Return immediately with session ID for later retrieval.
      return WorkflowExecutionResult::pending($sessionId);
    }

    // Job mode: process message synchronously if available.
    if ($message !== NULL) {
      try {
        // A fresh session spawned by a parent run (a parent launched without
        // a session, e.g. by the launcher or cron, or a Run Workflow node
        // that does not share) still carries lineage in parentContext.
        // processMessage() cannot take it, so the sub-run would be recorded
        // without its parent_pipeline_id; route it through the explicit
        // entry point, un-nested, so the new session's own turn lifecycle
        // still runs.
        if ($parentContext !== []) {
          $this->messageProcessor->executeWorkflowOnSession($message, $session, $workflow, FALSE, $parentContext);
        }
        else {
          $this->messageProcessor->processMessage($message);
        }

        // Reload session to get updated status after processing.
        $session = $this->loadSession($sessionId);
        if ($session === NULL) {
          return WorkflowExecutionResult::failure("Session lost after processing", $sessionId);
        }

        // The sub-pipeline id is what the cascade subscriber matches
        // sentinels on. processMessage stamps it on the message's
        // execution_id and on the session's current_pipeline_id.
        $subPipelineId = (string) ($message->getExecutionId() ?? '');
        if ($subPipelineId === '') {
          $subPipelineId = (string) ($session->getCurrentPipelineId() ?? '');
        }

        $sessionStatus = $session->getStatus();

        if ($sessionStatus === SessionStatus::Completed->value
          || $sessionStatus === SessionStatus::Idle->value) {
          // Workflow completed successfully. processMessage() releases the
          // session on the happy path, so reaching here in sync mode means
          // the sub-pipeline finished. IDLE is accepted for sessions
          // written before the release status became COMPLETED.
          $outputs = $this->extractOutputs($session, $subPipelineId);
          $executionTimeMs = (int) ((microtime(TRUE) - $startTime) * 1000);
          return WorkflowExecutionResult::success(
            sessionId: $sessionId,
            outputs: $outputs,
            executionTimeMs: $executionTimeMs,
            pipelineId: $subPipelineId,
          );
        }

        if ($sessionStatus === SessionStatus::Failed->value) {
          return WorkflowExecutionResult::failure("Workflow execution failed", $sessionId);
        }

        if ($sessionStatus === SessionStatus::AwaitingInput->value) {
          // Sub-workflow paused on a HITL interrupt. Don't poll — the
          // caller (WorkflowNode) is responsible for converting this
          // into a linked interrupt on the parent pipeline so the
          // parent pauses too instead of blocking the HTTP request
          // until the user responds.
          return WorkflowExecutionResult::paused($sessionId, $subPipelineId);
        }
      }
      catch (\Exception $e) {
        return WorkflowExecutionResult::failure($e->getMessage(), $sessionId);
      }
    }

    // Fallback: wait for completion (message creation failure path).
    return $this->waitForCompletion($sessionId, $timeout, $pollIntervalMs, $startTime);
  }

  /**
   * Runs a synchronous child in the parent run's session (D9, D17).
   *
   * No row is written to start it: the child's pipeline is the record of the
   * run (its session_id, input_data, status and lineage), so the parent's
   * conversation shows only what the child itself says. The outcome is read
   * from that pipeline, never from a message.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $room
   *   The parent run's session.
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The child workflow.
   * @param array<string, mixed> $inputData
   *   The child's node-keyed input data, as the Run Workflow node resolved it
   *   from the child's declared inputs.
   * @param array<string, mixed> $parentContext
   *   The parent's lineage (see WorkflowExecutionServiceInterface::execute()).
   * @param float $startTime
   *   Start time for timing.
   * @param \Drupal\flowdrop\DTO\Tool\ToolPlanBinding|null $tools
   *   The (authorized) tool binding for the run, or NULL. Handed over in this
   *   request, so it is never stored and needs no seal.
   *
   * @return \Drupal\flowdrop_workflow_executor\DTO\WorkflowExecutionResult
   *   The execution result.
   */
  protected function runInParentRoom(
    FlowDropSessionInterface $room,
    WorkflowDefinitionInterface $workflow,
    array $inputData,
    array $parentContext,
    float $startTime,
    ?ToolPlanBinding $tools = NULL,
  ): WorkflowExecutionResult {
    $sessionId = (string) $room->id();
    $this->logger->info("Running workflow '@workflow' in the parent's session @session", [
      "@workflow" => $workflow->label(),
      "@session" => $sessionId,
    ]);

    try {
      $pipelineId = $this->messageProcessor->runNested($room, $workflow, $inputData, $parentContext, $tools);
    }
    catch (\Exception $e) {
      return WorkflowExecutionResult::failure($e->getMessage(), $sessionId);
    }

    $storage = $this->entityTypeManager->getStorage('flowdrop_pipeline');
    $pipeline = $storage->loadUnchanged($pipelineId);
    $status = $pipeline instanceof FlowDropPipelineInterface ? $pipeline->getStatus() : NULL;

    if ($status === PipelineStatus::Completed->value) {
      return WorkflowExecutionResult::success(
        sessionId: $sessionId,
        outputs: $this->extractOutputs($room, $pipelineId),
        executionTimeMs: (int) ((microtime(TRUE) - $startTime) * 1000),
        pipelineId: $pipelineId,
      );
    }
    if ($status === PipelineStatus::Paused->value) {
      // Waiting for a person or for a resumable budget/signal pause. The
      // Run Workflow node turns this into a linked interrupt on the parent
      // so the parent pauses until the child completes.
      return WorkflowExecutionResult::paused($sessionId, $pipelineId);
    }
    return WorkflowExecutionResult::failure(
      sprintf('Workflow execution did not complete (status: %s)', $status ?? 'unknown'),
      $sessionId,
    );
  }

  /**
   * Reads the parent session id from parentContext when shareable.
   *
   * Returns NULL when no parent session is available — the caller falls
   * back to creating a fresh playground session.
   *
   * @param array<string, mixed> $parentContext
   *   Parent context plumbed in by WorkflowNode.
   */
  private function resolveParentSessionId(array $parentContext): ?string {
    $candidate = $parentContext["session_id"] ?? NULL;
    if (!is_string($candidate)) {
      return NULL;
    }
    return $candidate !== "" ? $candidate : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getResults(
    string $sessionId,
    bool $waitForCompletion = TRUE,
    int $timeout = 300,
    int $pollIntervalMs = 2000,
  ): WorkflowExecutionResult {
    $startTime = microtime(TRUE);

    try {
      if ($waitForCompletion) {
        return $this->waitForCompletion($sessionId, $timeout, $pollIntervalMs, $startTime);
      }

      // Just check current status without waiting.
      $session = $this->loadSession($sessionId);
      if ($session === NULL) {
        return WorkflowExecutionResult::failure("Session not found: {$sessionId}");
      }

      $status = $this->getSessionStatus($session);

      if ($status === WorkflowExecutionStatus::Completed) {
        $outputs = $this->extractOutputs($session);
        $executionTimeMs = (int) ((microtime(TRUE) - $startTime) * 1000);
        return WorkflowExecutionResult::success($sessionId, $outputs, $executionTimeMs);
      }

      if ($status === WorkflowExecutionStatus::Failed) {
        return WorkflowExecutionResult::failure("Workflow execution failed", $sessionId);
      }

      return WorkflowExecutionResult::running($sessionId);
    }
    catch (\Exception $e) {
      return WorkflowExecutionResult::failure($e->getMessage(), $sessionId);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function isComplete(string $sessionId): bool {
    $session = $this->loadSession($sessionId);
    if ($session === NULL) {
      return FALSE;
    }

    $status = $this->getSessionStatus($session);
    return $status === WorkflowExecutionStatus::Completed
      || $status === WorkflowExecutionStatus::Failed;
  }

  /**
   * {@inheritdoc}
   */
  public function getStatus(string $sessionId): WorkflowExecutionStatus {
    $session = $this->loadSession($sessionId);
    if ($session === NULL) {
      return WorkflowExecutionStatus::Failed;
    }

    return $this->getSessionStatus($session);
  }

  /**
   * {@inheritdoc}
   */
  public function cancelExecution(
    string $sessionId,
    ?string $reason = NULL,
    ?int $initiatorUid = NULL,
  ): bool {
    if ($this->interruptManager === NULL) {
      $this->logger->warning(
        'cancelExecution called for session @session but InterruptManager is unavailable.',
        ['@session' => $sessionId],
      );
      return FALSE;
    }
    $pipelineId = $this->findActiveSubPipelineForSession($sessionId);
    if ($pipelineId === NULL) {
      $this->logger->info(
        'cancelExecution: no active sub-pipeline for session @session; nothing to cancel.',
        ['@session' => $sessionId],
      );
      return FALSE;
    }
    return $this->cancelPipeline($pipelineId, $reason, $initiatorUid);
  }

  /**
   * {@inheritdoc}
   *
   * Cascade entry point — invoked from `WorkflowNode::cancel()` when a
   * parent pipeline is cancelled and its WorkflowExecution interrupt
   * context carries `sub_pipeline_id`.
   */
  public function cancelPipeline(
    string $pipelineId,
    ?string $reason = NULL,
    ?int $initiatorUid = NULL,
  ): bool {
    if ($pipelineId === '') {
      return FALSE;
    }
    if ($this->interruptManager === NULL) {
      $this->logger->warning(
        'cancelPipeline called for pipeline @pipeline but InterruptManager is unavailable.',
        ['@pipeline' => $pipelineId],
      );
      return FALSE;
    }
    // Bail if a Cancel signal is already pending — prevents redundant
    // cascade signals when multiple parents target the same sub-pipeline.
    if ($this->interruptManager->findPendingInwardSignal($pipelineId) !== NULL) {
      $this->logger->debug(
        'cancelPipeline: pipeline @pipeline already has a pending inward signal; skipping.',
        ['@pipeline' => $pipelineId],
      );
      return FALSE;
    }
    if ($this->messageBus === NULL) {
      $this->logger->warning(
        'cancelPipeline: message bus unavailable; cannot create cascade signal.',
      );
      return FALSE;
    }

    // Look up the pipeline's workflow id for the execution stamp. Best
    // effort — the cascade still works if it can't be resolved.
    $workflowId = '';
    try {
      $pipeline = $this->entityTypeManager
        ->getStorage('flowdrop_pipeline')
        ->load($pipelineId);
      if ($pipeline instanceof FlowDropPipelineInterface) {
        $workflowId = $pipeline->getWorkflowId();
      }
    }
    catch (\Exception $e) {
      // Non-fatal — fall through with empty workflowId.
    }

    $interrupt = $this->messageBus->dispatch(
      new InwardSignalMessage(
        type: InterruptType::Cancel,
        message: $reason !== NULL && $reason !== ''
          ? 'Cascaded cancel: ' . $reason
          : 'Cascaded cancel from parent workflow',
        targetPipelineId: $pipelineId,
        initiatorUid: $initiatorUid,
        reason: $reason,
      ),
      new ExecutionStamp(
        workflowId: $workflowId,
        nodeId: 'signal:cancel:cascade',
      ),
    );

    $this->logger->info(
      'Cascade Cancel signal @uuid created on sub-pipeline @pipeline.',
      [
        '@uuid' => $interrupt->uuid(),
        '@pipeline' => $pipelineId,
      ],
    );
    return TRUE;
  }

  /**
   * Finds the most-recent active sub-pipeline bound to a session.
   *
   * "Active" means not in a terminal status (completed/failed/cancelled).
   * Used as a fallback when only a session id is available — newer
   * dispatches stamp sub_pipeline_id on the interrupt context and use
   * cancelPipeline() directly.
   *
   * @param string $sessionId
   *   The session id.
   *
   * @return string|null
   *   The pipeline id, or NULL if no active sub-pipeline is bound to
   *   the session.
   */
  protected function findActiveSubPipelineForSession(string $sessionId): ?string {
    try {
      $ids = $this->entityTypeManager
        ->getStorage('flowdrop_pipeline')
        ->getQuery()
        ->accessCheck(FALSE)
        ->condition('session_id', $sessionId)
        ->condition('status', PipelineStatus::terminalStatuses(), 'NOT IN')
        ->sort('id', 'DESC')
        ->range(0, 1)
        ->execute();
      if (empty($ids)) {
        return NULL;
      }
      return (string) reset($ids);
    }
    catch (\Exception $e) {
      $this->logger->warning(
        'findActiveSubPipelineForSession failed for session @id: @msg',
        ['@id' => $sessionId, '@msg' => $e->getMessage()],
      );
      return NULL;
    }
  }

  /**
   * Builds metadata for the session.
   *
   * @param array<string, mixed> $inputData
   *   Input data for the workflow.
   * @param array<string, mixed> $parentContext
   *   Parent context for recursion tracking.
   * @param string $workflowId
   *   The workflow ID.
   * @param int $currentDepth
   *   Current execution depth.
   *
   * @return array<string, mixed>
   *   The metadata array.
   */
  protected function buildSessionMetadata(
    array $inputData,
    array $parentContext,
    string $workflowId,
    int $currentDepth,
  ): array {
    // Build workflow chain for circular reference detection.
    $workflowChain = $parentContext["workflow_chain"] ?? [];
    if (!is_array($workflowChain)) {
      $workflowChain = [];
    }
    $workflowChain[] = $workflowId;

    return [
      self::INPUT_METADATA_KEY => $inputData,
      self::PARENT_CONTEXT_KEY => [
        "execution_depth" => $currentDepth,
        "workflow_chain" => $workflowChain,
        "parent_session_id" => $parentContext["session_id"] ?? NULL,
      ],
    ];
  }

  /**
   * Creates a playground session for workflow execution.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   * @param string $sessionName
   *   The session name.
   * @param array<string, mixed> $metadata
   *   Session metadata.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionInterface|null
   *   The created session or NULL on failure.
   */
  protected function createSession(
    WorkflowDefinitionInterface $workflow,
    string $sessionName,
    array $metadata,
  ): ?FlowDropSessionInterface {
    try {
      return $this->roomRepository->create(
        RoomSpec::forWorkflow($workflow)->named($sessionName)->meta($metadata),
      );
    }
    catch (\Exception $e) {
      $this->logger->error("Failed to create session: @message", [
        "@message" => $e->getMessage(),
      ]);
      return NULL;
    }
  }

  /**
   * Creates the first turn of a session the executor created for a run.
   *
   * Only for a run in a session of its own: a child sharing its parent's
   * session gets no row (see runInParentRoom()).
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   * @param array<string, mixed> $inputData
   *   Input data for the workflow.
   * @param \Drupal\flowdrop\DTO\Tool\ToolPlanBinding|null $tools
   *   The tool binding to carry on the message, or NULL. The session path
   *   builds the run's pipeline from this message, so this is how the binding
   *   reaches the plan builder — in this request or in a queue worker.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface|null
   *   The created message entity, or NULL on failure.
   */
  protected function createTriggerMessage(
    FlowDropSessionInterface $session,
    array $inputData,
    ?ToolPlanBinding $tools = NULL,
  ): ?FlowDropSessionMessageInterface {
    try {
      $messageContent = !empty($inputData)
        ? "Execute workflow with input data"
        : "Execute workflow";

      // Route through the room writer so trigger rows get the same
      // entity-id-as-sequence_number treatment every other message does.
      $metadata = [
        "inputs" => $inputData,
        "triggered_by" => "workflow_executor",
      ];
      if ($tools !== NULL) {
        $metadata[self::TOOL_BINDING_METADATA_KEY] = $this->payloadSealer->seal($tools->toArray());
      }
      // No person typed this row: it is the engine's. It is a user row in a
      // session this request just created for the acting user, so it carries
      // the owner's name like a typed message does.
      $ownerName = $session->getOwner()?->getDisplayName();
      if ($ownerName !== NULL) {
        $metadata["userName"] = $ownerName;
      }
      return $this->roomWriter->post($session, MessageDraft::user($messageContent)->from(Origin::Engine)->meta($metadata));
    }
    catch (\Exception $e) {
      $this->logger->error("Failed to create trigger message: @message", [
        "@message" => $e->getMessage(),
      ]);
      return NULL;
    }
  }

  /**
   * Waits for workflow completion with polling.
   *
   * @param string $sessionId
   *   The session ID.
   * @param int $timeout
   *   Timeout in seconds.
   * @param int $pollIntervalMs
   *   Polling interval in milliseconds.
   * @param float $startTime
   *   Start time for timing calculation.
   *
   * @return \Drupal\flowdrop_workflow_executor\DTO\WorkflowExecutionResult
   *   The execution result.
   */
  protected function waitForCompletion(
    string $sessionId,
    int $timeout,
    int $pollIntervalMs,
    float $startTime,
  ): WorkflowExecutionResult {
    $timeoutMs = $timeout * 1000;
    $elapsed = 0;

    while ($elapsed < $timeoutMs) {
      $session = $this->loadSession($sessionId);
      if ($session === NULL) {
        return WorkflowExecutionResult::failure("Session not found: {$sessionId}");
      }

      $status = $this->getSessionStatus($session);

      if ($status === WorkflowExecutionStatus::Completed) {
        $outputs = $this->extractOutputs($session);
        $executionTimeMs = (int) ((microtime(TRUE) - $startTime) * 1000);
        return WorkflowExecutionResult::success($sessionId, $outputs, $executionTimeMs);
      }

      if ($status === WorkflowExecutionStatus::Failed) {
        $executionTimeMs = (int) ((microtime(TRUE) - $startTime) * 1000);
        return WorkflowExecutionResult::failure("Workflow execution failed", $sessionId);
      }

      // Sleep and continue polling.
      usleep($pollIntervalMs * 1000);
      $elapsed = (int) ((microtime(TRUE) - $startTime) * 1000);
    }

    // Timeout reached.
    $executionTimeMs = (int) ((microtime(TRUE) - $startTime) * 1000);
    return WorkflowExecutionResult::timeout($sessionId, $executionTimeMs);
  }

  /**
   * Loads a session by ID.
   *
   * @param string $sessionId
   *   The session ID.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionInterface|null
   *   The session or NULL if not found.
   */
  protected function loadSession(string $sessionId): ?FlowDropSessionInterface {
    try {
      $session = $this->entityTypeManager
        ->getStorage("flowdrop_session")
        ->load($sessionId);

      if ($session instanceof FlowDropSessionInterface) {
        return $session;
      }
    }
    catch (\Exception $e) {
      $this->logger->error("Failed to load session @id: @message", [
        "@id" => $sessionId,
        "@message" => $e->getMessage(),
      ]);
    }

    return NULL;
  }

  /**
   * Gets the status of a session.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   *
   * @return \Drupal\flowdrop_workflow_executor\Enum\WorkflowExecutionStatus
   *   The execution status.
   */
  protected function getSessionStatus(FlowDropSessionInterface $session): WorkflowExecutionStatus {
    $status = $session->getStatus();
    // Map the session status onto the execution vocabulary.
    // LEGACY READ: "idle" also maps to Completed. Sessions written before the
    // end-of-turn status became "completed" were released back to "idle" after
    // a successful execution, so for those rows "idle" reached here meaning
    // "execution finished" (e.g. after human-in-loop completion). New writers
    // stamp "completed"; this arm stays until the old rows are migrated or age
    // out, and removing it would silently report finished sessions as Pending.
    return match ($status) {
      SessionStatus::Idle->value, SessionStatus::Completed->value, "finished" => WorkflowExecutionStatus::Completed,
      SessionStatus::Failed->value, "error" => WorkflowExecutionStatus::Failed,
      SessionStatus::Running->value, "processing" => WorkflowExecutionStatus::Running,
      SessionStatus::AwaitingInput->value => WorkflowExecutionStatus::Paused,
      default => WorkflowExecutionStatus::Pending,
    };
  }

  /**
   * Extracts outputs from a completed session.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   *
   * @return array<string, mixed>
   *   The outputs array.
   */

  /**
   * Finds the most recent pipeline run in a session.
   *
   * Reads the pipeline's typed `session_id` column, which every session run
   * writes on creation (SessionExecutionService, WorkflowLauncher). Pipelines
   * stored before the column existed were stamped from their execution
   * context by the post-update
   * flowdrop_pipeline_post_update_backfill_session_and_pending_interrupt(),
   * so no row needs the old LIKE probe on the serialized context.
   */
  protected function findPipelineForSession(FlowDropSessionInterface $session): ?FlowDropPipelineInterface {
    $sessionId = $session->id();
    if ($sessionId === NULL) {
      return NULL;
    }
    try {
      $storage = $this->entityTypeManager->getStorage('flowdrop_pipeline');
      $ids = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('session_id', $sessionId)
        ->sort('id', 'DESC')
        ->range(0, 1)
        ->execute();
      if (empty($ids)) {
        return NULL;
      }
      $pipeline = $storage->load(reset($ids));
      return $pipeline instanceof FlowDropPipelineInterface ? $pipeline : NULL;
    }
    catch (\Exception $e) {
      $this->logger->warning('Failed to locate pipeline for session @id: @msg', [
        '@id' => $sessionId,
        '@msg' => $e->getMessage(),
      ]);
      return NULL;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getPipelineOutputs(string $pipelineId): array {
    if ($pipelineId === '') {
      return [];
    }
    try {
      $pipeline = $this->entityTypeManager
        ->getStorage('flowdrop_pipeline')
        ->load($pipelineId);
    }
    catch (\Exception $e) {
      $this->logger->warning('getPipelineOutputs failed to load pipeline @id: @msg', [
        '@id' => $pipelineId,
        '@msg' => $e->getMessage(),
      ]);
      return [];
    }
    if (!$pipeline instanceof FlowDropPipelineInterface) {
      return [];
    }
    // The session is needed for the assistant-message backwards-compat
    // aggregation inside extractOutputs. Resolve it from the pipeline's
    // typed session_id column (Phase A) when present.
    $session = NULL;
    $sessionId = $pipeline->getSessionId();
    if ($sessionId !== NULL && $sessionId !== '') {
      $session = $this->loadSession($sessionId);
    }
    if ($session === NULL) {
      // Fabricate a minimal session-less path: extractOutputs only needs
      // session->id() for the assistant-message query, and that query is
      // scoped further by execution_id when pipelineId is non-empty.
      // Returning [] here would lose the job outputs entirely; instead
      // walk the completed-jobs directly.
      $outputs = [];
      foreach ($pipeline->getJobsByStatus(JobStatus::Completed->value) as $job) {
        $nodeId = (string) $job->getNodeId();
        if ($nodeId !== '') {
          $outputs[$nodeId] = $job->getOutputData();
        }
      }
      return $outputs;
    }
    return $this->extractOutputs($session, $pipelineId);
  }

  /**
   * Extracts outputs from a session, scoped to a pipeline when provided.
   *
   * @return array<string, mixed>
   *   The extracted outputs, keyed by node ID.
   */
  protected function extractOutputs(FlowDropSessionInterface $session, string $pipelineId = ''): array {
    $outputs = [];

    try {
      // Per-node outputs from completed jobs. When a specific pipeline id
      // is provided (sub-pipelines sharing the parent's session), load
      // that one directly. Otherwise fall back to discovery for legacy
      // one-pipeline-per-session callers.
      $pipeline = NULL;
      if ($pipelineId !== '') {
        $loaded = $this->entityTypeManager->getStorage('flowdrop_pipeline')->load($pipelineId);
        if ($loaded instanceof FlowDropPipelineInterface) {
          $pipeline = $loaded;
        }
      }
      if ($pipeline === NULL) {
        $pipeline = $this->findPipelineForSession($session);
      }
      if ($pipeline !== NULL) {
        foreach ($pipeline->getJobsByStatus(JobStatus::Completed->value) as $job) {
          $nodeId = (string) $job->getNodeId();
          if ($nodeId !== '') {
            $outputs[$nodeId] = $job->getOutputData();
          }
        }
      }

      // Backwards-compat: aggregate assistant message content and any flat
      // metadata outputs so non-schema callers (e.g. ChatService) keep
      // working. Scope to the specific pipeline when known so concurrent
      // sub-pipelines in the same session don't bleed outputs into each
      // other.
      $messageQuery = [
        "session_id" => $session->id(),
        "role" => MessageRole::ASSISTANT,
      ];
      if ($pipelineId !== '') {
        $messageQuery['execution_id'] = $pipelineId;
      }
      $messages = $this->entityTypeManager
        ->getStorage("flowdrop_session_message")
        ->loadByProperties($messageQuery);

      foreach ($messages as $message) {
        if (!$message instanceof FlowDropSessionMessageInterface) {
          continue;
        }
        // Extract content and metadata from message.
        $outputs["content"] = $message->getContent();
        $metadata = $message->getMessageMetadata();
        $metadataOutputs = $metadata["outputs"] ?? NULL;
        if (is_array($metadataOutputs) && $metadataOutputs !== []) {
          $outputs = array_merge($outputs, $metadataOutputs);
        }
      }
    }
    catch (\Exception $e) {
      $this->logger->error("Failed to extract outputs: @message", [
        "@message" => $e->getMessage(),
      ]);
    }

    return $outputs;
  }

}
