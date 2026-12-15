<?php

declare(strict_types=1);

namespace Drupal\flowdrop_interrupt\EventSubscriber;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop\Service\Tool\ToolArtifactCollectorInterface;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Constants\PausedReason;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_interrupt\Event\InterruptResolvedEvent;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationResponse;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_workflow\Service\WorkflowSchemaResolverInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Constants\MessageStatus;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Event\SessionTurnFailedEvent;
use Drupal\flowdrop_session\Event\SessionTurnResultsEvent;
use Drupal\flowdrop_session\Room\MessageQuery;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\flowdrop_session\Service\InterruptPresentationMetadata;
use Drupal\flowdrop_session\Service\ToolArtifactParking;
use Drupal\flowdrop_session\Service\ToolArtifactParkingInterface;
use Drupal\flowdrop_session\Room\RoomReader;
use Drupal\flowdrop_session\Event\SessionTurnCompletedEvent;
use Drupal\flowdrop_session\Turn\InterruptHandOff;
use Drupal\flowdrop_session\Turn\InterfaceTurnBindingResolver;
use Drupal\flowdrop_session\Turn\TurnReplyMapper;
use Drupal\flowdrop_runtime\Service\Orchestrator\PipelineExecutorResolver;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Event subscriber for resolved interrupts in sessions.
 *
 * It resumes the session's paused pipeline and stops there: the end of the
 * resumed stop is the session's own, the same as a turn's — the replies
 * (TurnReplyMapper), the hand-off on the next interrupt (InterruptHandOff),
 * the results event and, for a top-level run, the turn-completed event.
 * What is left here is the resolution bookkeeping: the question row marked
 * answered, the interrupted job reset, the pipeline's pending slot cleared,
 * the session status.
 *
 * It runs with higher priority than the generic subscriber and stops
 * propagation to prevent duplicate pipeline execution.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class SessionInterruptResolvedSubscriber implements EventSubscriberInterface {

  /**
   * Writes the resumed stop's replies (the turn's own implementation).
   */
  protected readonly TurnReplyMapper $replyMapper;

  /**
   * Records a resumed run's stop on the next interrupt.
   */
  protected readonly InterruptHandOff $interruptHandOff;

  /**
   * Constructs a SessionInterruptResolvedSubscriber.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\flowdrop_session\Room\RoomWriterInterface $roomWriter
   *   Writes the room, for the default reply mapper and hand-off.
   * @param \Drupal\flowdrop_runtime\Service\Orchestrator\PipelineExecutorResolver $pipelineExecutorResolver
   *   Resolves the executor matching the pipeline's declared orchestrator.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger.
   * @param \Drupal\flowdrop\Service\Tool\ToolArtifactCollectorInterface|null $toolArtifactCollector
   *   The tool-artifact collector. A resumed run invokes tools of its own,
   *   so this subscriber is that run's collection owner: it registers the
   *   pipeline id with expect() before resuming (the reply mapper drains it
   *   onto the resumed run's last reply) and releases in a finally
   *   (optional; NULL disables collection but never breaks the resume).
   * @param \Drupal\flowdrop_session\Service\InterruptPresentationMetadata|null $presentationMetadata
   *   Builds the frontend-facing metadata for the next interrupt's bubble,
   *   for the default hand-off (optional).
   * @param \Drupal\flowdrop_session\Service\ToolArtifactParkingInterface|null $toolArtifactParking
   *   Parks the resumed run's tool artifacts across a further pause, for the
   *   default reply mapper (optional).
   * @param \Symfony\Contracts\EventDispatcher\EventDispatcherInterface|null $eventDispatcher
   *   Announces the resumed run's stop (SessionTurnResultsEvent, and
   *   SessionTurnCompletedEvent for a top-level run) and a resume that threw
   *   (SessionTurnFailedEvent); optional so existing direct instantiations
   *   keep working.
   * @param \Drupal\flowdrop_workflow\Service\WorkflowSchemaResolverInterface|null $schemaResolver
   *   Reads the declared outputs for that event (optional).
   * @param \Drupal\flowdrop_session\Turn\TurnReplyMapper|null $replyMapper
   *   Writes the resumed stop's replies (optional; defaults to a mapper
   *   built from the arguments above).
   * @param \Drupal\flowdrop_session\Turn\InterruptHandOff|null $interruptHandOff
   *   Records a stop on the next interrupt (optional; defaults likewise).
   */
  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly RoomWriterInterface $roomWriter,
    protected readonly PipelineExecutorResolver $pipelineExecutorResolver,
    protected readonly LoggerInterface $logger,
    protected readonly ?ToolArtifactCollectorInterface $toolArtifactCollector = NULL,
    ?InterruptPresentationMetadata $presentationMetadata = NULL,
    ?ToolArtifactParkingInterface $toolArtifactParking = NULL,
    protected readonly ?EventDispatcherInterface $eventDispatcher = NULL,
    protected readonly ?WorkflowSchemaResolverInterface $schemaResolver = NULL,
    ?TurnReplyMapper $replyMapper = NULL,
    ?InterruptHandOff $interruptHandOff = NULL,
  ) {
    $this->replyMapper = $replyMapper ?? new TurnReplyMapper(
      $roomWriter,
      $toolArtifactParking ?? new ToolArtifactParking(new RoomReader($entityTypeManager), $logger),
      new InterfaceTurnBindingResolver($logger),
      $logger,
      $toolArtifactCollector,
    );
    $this->interruptHandOff = $interruptHandOff ?? new InterruptHandOff(
      $entityTypeManager,
      $roomWriter,
      $presentationMetadata ?? new InterruptPresentationMetadata(),
      $logger,
    );
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      "flowdrop_interrupt.resolved" => ["onInterruptResolved", 10],
    ];
  }

  /**
   * Handles the interrupt resolved event for sessions.
   *
   * @param \Drupal\flowdrop_interrupt\Event\InterruptResolvedEvent $event
   *   The event containing the resolved interrupt.
   */
  public function onInterruptResolved(InterruptResolvedEvent $event): void {
    $interrupt = $event->interrupt;

    if (!$interrupt instanceof FlowDropInterruptInterface) {
      return;
    }

    $this->logger->info("SessionInterruptResolvedSubscriber: Received interrupt @id (type: @type, node: @node)", [
      "@id" => $interrupt->uuid(),
      "@type" => $interrupt->getType()->value,
      "@node" => $interrupt->getNodeId(),
    ]);

    $sessionId = $interrupt->getSessionId();
    if ($sessionId === NULL) {
      $this->logger->debug("Interrupt @id resolved but has no session ID", [
        "@id" => $interrupt->uuid(),
      ]);
      return;
    }

    $sessionStorage = $this->entityTypeManager->getStorage("flowdrop_session");
    $session = $sessionStorage->load($sessionId);

    if (!$session instanceof FlowDropSessionInterface) {
      $this->logger->warning("Interrupt @id has invalid session @session", [
        "@id" => $interrupt->uuid(),
        "@session" => $sessionId,
      ]);
      return;
    }

    // Pipeline carries the pending-interrupt slot now. Look it up via the
    // interrupt's pipeline id rather than session metadata, so concurrent
    // sub-pipelines paused in the same session don't collide on a single
    // session-level slot.
    $pendingPipelineId = $interrupt->getEffectivePipelineId();
    $pendingPipeline = $pendingPipelineId !== NULL ? $this->loadPipeline($pendingPipelineId) : NULL;
    $pendingInterruptId = $pendingPipeline?->getPendingInterruptId();
    $this->logger->info("SessionInterruptResolvedSubscriber: Session @session status=@status, pipeline=@pipeline, pipeline.pending=@pending", [
      "@session" => $sessionId,
      "@status" => $session->getStatus(),
      "@pipeline" => $pendingPipelineId ?? "(null)",
      "@pending" => $pendingInterruptId ?? "(null)",
    ]);

    if ($session->getStatus() !== SessionStatus::AwaitingInput->value) {
      $this->logger->debug("Session @session is not awaiting input (status: @status)", [
        "@session" => $sessionId,
        "@status" => $session->getStatus(),
      ]);
      return;
    }

    if ($pendingInterruptId !== $interrupt->uuid()) {
      $this->logger->warning("Interrupt @id does not match pending @pending on pipeline @pipeline (session @session)", [
        "@id" => $interrupt->uuid(),
        "@pending" => $pendingInterruptId,
        "@pipeline" => $pendingPipelineId,
        "@session" => $sessionId,
      ]);
      return;
    }

    $event->stopPropagation();

    try {
      $this->resumeWorkflowExecution($session, $interrupt);
    }
    catch (\Throwable $e) {
      $this->logger->error("Failed to resume workflow for session @session: @message", [
        "@session" => $sessionId,
        "@message" => $e->getMessage(),
      ]);

      // Say so before the session is released, so a subscriber's row (the
      // Playground's "Execution failed") lands before a polling client sees
      // the session idle. The room gets no row from here (#3592467).
      $this->eventDispatcher?->dispatch(
        new SessionTurnFailedEvent(
          sessionId: (string) $session->id(),
          turnId: NULL,
          reason: SessionTurnFailedEvent::REASON_RESUME_ERROR,
          interruptId: (string) $interrupt->uuid(),
        ),
        SessionTurnFailedEvent::NAME,
      );

      $session->setStatus(SessionStatus::Completed->value);
      $session->save();
    }
  }

  /**
   * Resumes workflow execution after an interrupt is resolved.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   * @param \Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface $interrupt
   *   The resolved interrupt.
   */
  protected function resumeWorkflowExecution(
    FlowDropSessionInterface $session,
    FlowDropInterruptInterface $interrupt,
  ): void {
    $this->logger->info("Resuming workflow for session @session after interrupt @interrupt", [
      "@session" => $session->id(),
      "@interrupt" => $interrupt->uuid(),
    ]);

    $session->setStatus(SessionStatus::Running->value);
    $session->save();

    $this->markInterruptMessageAsCompleted($session, $interrupt);

    $workflow = $session->getWorkflow();
    if ($workflow === NULL) {
      throw new \RuntimeException("Session has no associated workflow");
    }

    // Use effective pipeline ID so inward Pause signals (which carry the
    // pipeline in target_pipeline_id, not pipeline_id) resume correctly
    // when resolved through the inbox.
    $pipelineId = $interrupt->getEffectivePipelineId();
    if ($pipelineId === NULL) {
      throw new \RuntimeException("Interrupt has no pipeline ID");
    }

    $pipeline = $this->loadPipeline($pipelineId);
    if ($pipeline === NULL) {
      throw new \RuntimeException("Pipeline {$pipelineId} not found");
    }

    $this->logger->info("ResumeWorkflow: Pipeline @id status=@status before execution", [
      "@id" => $pipelineId,
      "@status" => $pipeline->getStatus(),
    ]);

    if ($pipeline->getStatus() !== PipelineStatus::Paused->value) {
      $this->logger->warning("Pipeline @id is not paused (status: @status)", [
        "@id" => $pipelineId,
        "@status" => $pipeline->getStatus(),
      ]);
    }

    $this->resetInterruptedJobToPending($pipeline, $interrupt);

    $this->logger->info("ResumeWorkflow: Executing pipeline @id", [
      "@id" => $pipeline->id(),
    ]);
    // Own the artifact collection for the resumed run: tool calls made
    // after the resume collect only while this pipeline id is expected,
    // and the finally makes sure a throw cannot strand them.
    $this->toolArtifactCollector?->expect((string) $pipeline->id());
    try {
      // executionId defaults to pipeline id inside the orchestrator; pass it
      // explicitly so existing log breadcrumbs keep showing the same value.
      // Resume under the orchestrator the pipeline's workflow declared — a
      // stategraph pipeline must not resume through the plain sync loop.
      $response = $this->pipelineExecutorResolver
        ->getExecutorForPipeline($pipeline)
        ->executePipeline($pipeline, 100, NULL, (string) $pipeline->id());
      $this->logger->info("ResumeWorkflow: Pipeline execution returned status @status", [
        "@status" => $response->getStatus(),
      ]);

      // The end of the stop is the session's, the same as a turn's: the
      // replies of the workflow that ran (a nested pipeline runs its own),
      // then the results event, before the session is released below.
      $stop = $this->resumedStop($session, $pipeline, $workflow, $response);
      $this->replyMapper->map(
        $session,
        $stop['workflow'],
        (string) $pipeline->id(),
        $response->getResults(),
        $stop['turnId'] !== NULL ? (int) $stop['turnId'] : NULL,
        $stop['nested'],
        NULL,
        ['source' => 'workflow_resume', 'interrupt_id' => $interrupt->uuid()],
      );
      $this->dispatchResumedResults($session, $pipeline, $response, $stop);
    }
    finally {
      $this->toolArtifactCollector?->release((string) $pipeline->id());
    }

    if ($response->getStatus() === WorkflowSnapshot::STATUS_INTERRUPTED) {
      $this->interruptHandOff->record(NULL, $session, $response);
      $this->dispatchResumedTurnCompleted($session, $pipeline, $stop);
      return;
    }

    // Clear the pipeline's pending-interrupt slot; the pipeline is no
    // longer paused on this interrupt. Re-read the pipeline first: the
    // orchestrator reloads and saves its own instance when stamping the
    // final status, so the reference taken before executePipeline() is
    // stale — saving it would overwrite the just-persisted terminal
    // status (completed regressing to running).
    $this->entityTypeManager->getStorage("flowdrop_pipeline")
      ->resetCache([(string) $pipeline->id()]);
    $pipeline = $this->loadPipeline((string) $pipeline->id()) ?? $pipeline;
    $pipeline->setPendingInterruptId(NULL);
    $pipeline->setPendingInterruptType(NULL);
    $pipeline->save();

    // A failed stop was announced above (SessionTurnResultsEvent, status
    // failed); the room gets no row from here (#3592467).
    $status = $response->getStatus();
    $session->setStatus(SessionStatus::Completed->value);
    $session->save();
    $this->dispatchResumedTurnCompleted($session, $pipeline, $stop);

    $this->logger->info("Workflow resumed successfully for session @session, status: @status", [
      "@session" => $session->id(),
      "@status" => $status,
    ]);
  }

  /**
   * What the stop of a resumed run is: its workflow, turn and status.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline
   *   The resumed pipeline.
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $sessionWorkflow
   *   The session's workflow, used when the pipeline's own cannot be loaded.
   * @param \Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationResponse $response
   *   The resumed run's response.
   *
   * @return array{workflow: \Drupal\flowdrop_workflow\WorkflowDefinitionInterface, turnId: string|null, nested: bool, status: string, pausedReason: string|null}
   *   The workflow that ran, the id of the run's trigger row (the turn),
   *   whether the run is a nested child, and the turn status of the stop.
   */
  protected function resumedStop(
    FlowDropSessionInterface $session,
    FlowDropPipelineInterface $pipeline,
    WorkflowDefinitionInterface $sessionWorkflow,
    OrchestrationResponse $response,
  ): array {
    $pipelineId = (string) $pipeline->id();
    // The run's own state as it stopped: the orchestrator saved its own
    // instance, so read it fresh.
    $stored = $this->entityTypeManager->getStorage('flowdrop_pipeline')->loadUnchanged($pipelineId);
    $stored = $stored instanceof FlowDropPipelineInterface ? $stored : $pipeline;

    $runStatus = $response->getStatus();
    $pausedReason = NULL;
    if ($runStatus === PipelineStatus::Paused->value) {
      $raw = $stored->getExecutionContext()[PausedReason::CONTEXT_KEY] ?? NULL;
      $pausedReason = is_string($raw) ? $raw : NULL;
    }

    // The workflow that ran: a nested sub-workflow pipeline runs its own,
    // not the session's.
    $workflow = $this->entityTypeManager->getStorage('flowdrop_workflow')->load($stored->getWorkflowId());
    $workflow = $workflow instanceof WorkflowDefinitionInterface ? $workflow : $sessionWorkflow;

    // The run's trigger row: the oldest user-role row of this execution.
    $trigger = (new RoomReader($this->entityTypeManager))->read(
      $session,
      MessageQuery::earliest(1)->roles(MessageRole::USER)->execution($pipelineId),
    );

    return [
      'workflow' => $workflow,
      'turnId' => $trigger !== [] ? (string) $trigger[0]->id() : NULL,
      'nested' => $stored->getParentPipelineId() !== NULL,
      'status' => SessionTurnResultsEvent::statusFor($runStatus, $pausedReason),
      'pausedReason' => $pausedReason,
    ];
  }

  /**
   * Announces the stop of a resumed run (SessionTurnResultsEvent).
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline
   *   The resumed pipeline.
   * @param \Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationResponse $response
   *   The resumed run's response.
   * @param array{workflow: \Drupal\flowdrop_workflow\WorkflowDefinitionInterface, turnId: string|null, nested: bool, status: string, pausedReason: string|null} $stop
   *   The stop, from resumedStop().
   */
  protected function dispatchResumedResults(
    FlowDropSessionInterface $session,
    FlowDropPipelineInterface $pipeline,
    OrchestrationResponse $response,
    array $stop,
  ): void {
    $this->eventDispatcher?->dispatch(
      SessionTurnResultsEvent::forStop(
        $this->schemaResolver,
        sessionId: (string) $session->id(),
        turnId: $stop['turnId'],
        pipelineId: (string) $pipeline->id(),
        workflow: $stop['workflow'],
        status: $stop['status'],
        results: $response->getResults(),
        nested: $stop['nested'],
        resumed: TRUE,
        pausedReason: $stop['pausedReason'],
      ),
      SessionTurnResultsEvent::NAME,
    );
  }

  /**
   * Announces that the turn a resumed run belongs to stopped again.
   *
   * The turn the run started with stops once more when its resumed run
   * stops, so SessionTurnCompletedEvent fires again, under the same turn id,
   * with the stop's status and every reply the run has written. Top-level
   * runs only, like on the turn path; a run whose trigger row cannot be
   * found has no turn to name.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline
   *   The resumed pipeline.
   * @param array{workflow: \Drupal\flowdrop_workflow\WorkflowDefinitionInterface, turnId: string|null, nested: bool, status: string, pausedReason: string|null} $stop
   *   The stop, from resumedStop().
   */
  protected function dispatchResumedTurnCompleted(
    FlowDropSessionInterface $session,
    FlowDropPipelineInterface $pipeline,
    array $stop,
  ): void {
    if ($this->eventDispatcher === NULL || $stop['nested'] || $stop['turnId'] === NULL) {
      return;
    }
    $pipelineId = (string) $pipeline->id();
    $replies = (new RoomReader($this->entityTypeManager))->read(
      $session,
      MessageQuery::latest(MessageQuery::MAX_LIMIT)->roles(MessageRole::ASSISTANT)->execution($pipelineId),
    );
    $this->eventDispatcher->dispatch(
      new SessionTurnCompletedEvent(
        sessionId: (string) $session->id(),
        turnId: $stop['turnId'],
        pipelineId: $pipelineId,
        status: $stop['status'],
        assistantMessageIds: array_map(static fn (FlowDropSessionMessageInterface $row): string => (string) $row->id(), $replies),
        pausedReason: $stop['status'] === SessionTurnCompletedEvent::STATUS_PAUSED ? $stop['pausedReason'] : NULL,
      ),
      SessionTurnCompletedEvent::NAME,
    );
  }

  /**
   * Resets the interrupted job to "pending" status.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline
   *   The pipeline containing the job.
   * @param \Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface $interrupt
   *   The resolved interrupt.
   */
  protected function resetInterruptedJobToPending(
    FlowDropPipelineInterface $pipeline,
    FlowDropInterruptInterface $interrupt,
  ): void {
    $nodeId = $interrupt->getNodeId();
    $interruptId = $interrupt->uuid();

    // Phase 2 fast-path: when the interrupt carries a job_id, load and
    // reset the job in O(1) without scanning the pipeline's job list.
    $jobId = $interrupt->getJobId();
    if ($jobId !== NULL) {
      $directJob = $this->entityTypeManager->getStorage('flowdrop_job')->load($jobId);
      if ($directJob instanceof FlowDropJobInterface && $directJob->getStatus() === JobStatus::Interrupted->value) {
        $metadata = $directJob->getMetadata();
        $jobInterruptId = $metadata['interrupt_id'] ?? NULL;
        if ($jobInterruptId === $interruptId || $jobInterruptId === NULL) {
          $this->logger->info("Resetting interrupted job @job_id via O(1) job_id lookup (interrupt_id: @interrupt_id)", [
            "@job_id" => $directJob->id(),
            "@interrupt_id" => $interruptId,
          ]);
          unset($metadata['interrupt_message']);
          $directJob->setMetadata($metadata);
          $directJob->markAsPending();
          $directJob->save();
          return;
        }
      }
    }

    $this->logger->info("resetInterruptedJobToPending: Looking for job with nodeId=@nodeId, interruptId=@interruptId", [
      "@nodeId" => $nodeId,
      "@interruptId" => $interruptId,
    ]);

    $jobs = $pipeline->getJobs();

    foreach ($jobs as $job) {
      $this->logger->debug("resetInterruptedJobToPending: Job @id nodeId=@nodeId status=@status", [
        "@id" => $job->id(),
        "@nodeId" => $job->getNodeId(),
        "@status" => $job->getStatus(),
      ]);
    }

    foreach ($jobs as $job) {
      if ($job->getNodeId() === $nodeId && $job->getStatus() === JobStatus::Interrupted->value) {
        $metadata = $job->getMetadata();
        $jobInterruptId = $metadata["interrupt_id"] ?? NULL;

        if ($jobInterruptId === $interruptId || $jobInterruptId === NULL) {
          $this->logger->info("Resetting interrupted job @job_id to pending (interrupt_id: @interrupt_id)", [
            "@job_id" => $job->id(),
            "@interrupt_id" => $interruptId,
          ]);

          unset($metadata["interrupt_message"]);
          $job->setMetadata($metadata);
          $job->markAsPending();
          $job->save();

          return;
        }
      }
    }

    $this->logger->warning("No interrupted job found for node @node_id in pipeline @pipeline_id", [
      "@node_id" => $nodeId,
      "@pipeline_id" => $pipeline->id(),
    ]);
  }

  /**
   * Loads a pipeline by ID.
   *
   * @param string $pipeline_id
   *   The pipeline ID (can be entity ID or execution ID).
   *
   * @return \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface|null
   *   The pipeline entity, or NULL if not found.
   */
  protected function loadPipeline(string $pipeline_id): ?FlowDropPipelineInterface {
    $pipelineStorage = $this->entityTypeManager->getStorage("flowdrop_pipeline");

    $pipeline = $pipelineStorage->load($pipeline_id);
    if ($pipeline instanceof FlowDropPipelineInterface) {
      return $pipeline;
    }

    $entities = $pipelineStorage->loadByProperties(["execution_id" => $pipeline_id]);
    $pipeline = reset($entities);

    return $pipeline instanceof FlowDropPipelineInterface ? $pipeline : NULL;
  }

  /**
   * Marks the interrupt request message as completed.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   * @param \Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface $interrupt
   *   The resolved interrupt.
   */
  protected function markInterruptMessageAsCompleted(
    FlowDropSessionInterface $session,
    FlowDropInterruptInterface $interrupt,
  ): void {
    $interruptId = $interrupt->uuid();
    $sessionId = $session->id();

    if ($sessionId === NULL) {
      return;
    }

    $messageStorage = $this->entityTypeManager->getStorage("flowdrop_session_message");

    $query = $messageStorage->getQuery()
      // Access bypassed: internal event subscriber;
      // access enforced at event dispatch layer.
      ->accessCheck(FALSE)
      ->condition("session_id", $sessionId)
      ->condition("role", MessageRole::SYSTEM)
      ->sort("timestamp", "DESC");

    $messageIds = $query->execute();

    if (empty($messageIds)) {
      $this->logger->debug("No system messages found for session @session", [
        "@session" => $sessionId,
      ]);
      return;
    }

    $messages = $messageStorage->loadMultiple($messageIds);

    foreach ($messages as $message) {
      if (!$message instanceof FlowDropSessionMessageInterface) {
        continue;
      }

      $metadata = $message->getMessageMetadata();
      $messageInterruptId = $metadata["interrupt_id"] ?? NULL;

      if ($messageInterruptId === $interruptId) {
        $resolvedByUserId = $interrupt->getResolvedBy();
        if ($resolvedByUserId !== NULL) {
          $userStorage = $this->entityTypeManager->getStorage("user");
          $resolvedByUser = $userStorage->load($resolvedByUserId);
          if ($resolvedByUser !== NULL) {
            $metadata["resolvedByUserName"] = $resolvedByUser->getDisplayName();
            $metadata["resolvedByUserId"] = $resolvedByUserId;
          }
        }

        $responseData = $interrupt->getResponseData();
        if ($responseData !== NULL) {
          $metadata["response_value"] = $responseData;
        }

        $message->setMessageMetadata($metadata);
        $message->setStatus(MessageStatus::Completed->value);
        $message->save();

        $this->logger->info("Marked interrupt message @message as completed for interrupt @interrupt", [
          "@message" => $message->id(),
          "@interrupt" => $interruptId,
        ]);
        return;
      }
    }

    $this->logger->debug("No message found with interrupt_id @interrupt in session @session", [
      "@interrupt" => $interruptId,
      "@session" => $sessionId,
    ]);
  }

}
