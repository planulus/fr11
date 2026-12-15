<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\flowdrop_runtime\Event\SessionContext;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_orchestration\Plugin\Orchestrator\OrchestratorPluginInterface;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_pipeline\Constants\PausedReason;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_pipeline\Service\FailureRecorder;
use Drupal\flowdrop_pipeline\Service\FailureRecorderInterface;
use Drupal\flowdrop_pipeline\Service\WorkflowStamp;
use Drupal\flowdrop\Service\Tool\ToolArtifactCollectorInterface;
use Drupal\flowdrop_runtime\Service\Observer\JobObserverRegistryInterface;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Constants\MessageStatus;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Room\MessageQuery;
use Drupal\flowdrop_session\Room\RoomReader;
use Drupal\flowdrop_session\Room\RoomReaderInterface;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\flowdrop_session\Event\SessionTurnCompletedEvent;
use Drupal\flowdrop_session\Event\SessionTurnResultsEvent;
use Drupal\flowdrop_session\Event\SessionTurnStartedEvent;
use Drupal\flowdrop_session\Turn\Filler\HistoryFiller;
use Drupal\flowdrop_session\Turn\Filler\MessageFiller;
use Drupal\flowdrop_session\Turn\Filler\MessageIdFiller;
use Drupal\flowdrop_session\Turn\Filler\SessionIdFiller;
use Drupal\flowdrop_session\Turn\InterruptHandOff;
use Drupal\flowdrop_session\Turn\InterfaceTurnBindingResolver;
use Drupal\flowdrop_session\Turn\TurnInputBuilder;
use Drupal\flowdrop_session\Turn\TurnReplyMapper;
use Drupal\flowdrop\DTO\Tool\ToolPlanBinding;
use Drupal\flowdrop\Service\PayloadSealer;
use Drupal\flowdrop\Service\PayloadSealerInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\flowdrop_workflow\Service\WorkflowSchemaResolverInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Handles workflow execution for session messages.
 *
 * The turn's run path: initial data from the workflow interface
 * (TurnInputBuilder), the pipeline and its orchestration, the stop's replies
 * (TurnReplyMapper), the hand-off on an interrupt (InterruptHandOff), the
 * status transitions and the turn events.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class SessionExecutionService implements MessageProcessorInterface {

  /**
   * The logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected LoggerInterface $logger;

  /**
   * Records pipeline failures so the status change survives a refused save.
   */
  protected readonly FailureRecorderInterface $failureRecorder;

  /**
   * The pipeline storage registry.
   *
   * @var \Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface
   */
  protected readonly PipelineStorageRegistryInterface $pipelineStorageRegistry;

  /**
   * The time service.
   *
   * @var \Drupal\Component\Datetime\TimeInterface
   */
  protected readonly TimeInterface $time;

  /**
   * Verifies the seal on a tool binding read back from a trigger message.
   */
  protected readonly PayloadSealerInterface $payloadSealer;

  /**
   * Reads the room's rows (history, the run's replies).
   */
  protected readonly RoomReaderInterface $roomReader;

  /**
   * Parks the run's tool artifacts across a pause.
   */
  protected readonly ToolArtifactParkingInterface $toolArtifactParking;

  /**
   * Builds a top-level turn's initial data from the workflow interface.
   */
  protected readonly TurnInputBuilder $turnInputBuilder;

  /**
   * Writes a stop's replies.
   */
  protected readonly TurnReplyMapper $replyMapper;

  /**
   * Records a stop on an interrupt.
   */
  protected readonly InterruptHandOff $interruptHandOff;

  /**
   * Constructs a new SessionExecutionService.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $loggerFactory
   *   The logger factory.
   * @param \Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface $orchestratorHelper
   *   The orchestrator helper service.
   * @param \Drupal\flowdrop_session\Room\RoomWriterInterface $roomWriter
   *   Posts the run's rows to the room.
   * @param \Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface $pipelineStorageRegistry
   *   The pipeline storage registry.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Symfony\Contracts\EventDispatcher\EventDispatcherInterface $eventDispatcher
   *   The event dispatcher, for the session turn lifecycle events.
   * @param \Drupal\flowdrop_workflow\Service\WorkflowSchemaResolverInterface|null $schemaResolver
   *   The workflow schema resolver, if available.
   * @param \Drupal\flowdrop_runtime\Service\Observer\JobObserverRegistryInterface|null $observerRegistry
   *   The request-scoped job-completion observer registry, used to honor
   *   an optional TurnOptions::$onJobCompleted callable on the wait path
   *   (optional; NULL disables the feature but never breaks execution).
   * @param \Drupal\flowdrop\Service\Tool\ToolArtifactCollectorInterface|null $toolArtifactCollector
   *   The tool-artifact collector that ToolInvoke feeds while a run's tool
   *   calls execute. Opt-in per run: this service registers the pipeline id
   *   with expect() before orchestrating, drains onto the run's last
   *   assistant message once execution results are processed, and releases
   *   in a finally (optional; NULL disables collection and persistence but
   *   never breaks execution).
   * @param \Drupal\flowdrop_session\Service\InterruptPresentationMetadata|null $presentationMetadata
   *   Builds the frontend-facing metadata for a HITL interrupt's bubble.
   *   Optional for backwards compatibility; a plain instance is used when
   *   not injected, since the builder is stateless.
   * @param \Drupal\flowdrop\Service\PayloadSealerInterface|null $payloadSealer
   *   Verifies the seal on a tool binding read back from a trigger message;
   *   defaults to the site-keyed sealer.
   * @param \Drupal\flowdrop_pipeline\Service\FailureRecorderInterface|null $failureRecorder
   *   Records a pipeline failure so the status change survives a refused
   *   save (optional; defaults to the built-in recorder on this channel).
   * @param \Drupal\flowdrop_session\Room\RoomReaderInterface|null $roomReader
   *   Reads the room's rows (optional; defaults to the entity-backed reader).
   * @param \Drupal\flowdrop_session\Service\ToolArtifactParkingInterface|null $toolArtifactParking
   *   Parks the run's tool artifacts across a pause (optional; defaults to
   *   the built-in parking on this channel).
   * @param \Drupal\flowdrop_session\Turn\TurnInputBuilder|null $turnInputBuilder
   *   Builds a turn's initial data from the workflow interface (optional;
   *   defaults to one with the shipped turn port fillers).
   * @param \Drupal\flowdrop_session\Turn\TurnReplyMapper|null $replyMapper
   *   Writes a stop's replies (optional; defaults to the built-in mapper).
   * @param \Drupal\flowdrop_session\Turn\InterruptHandOff|null $interruptHandOff
   *   Records a stop on an interrupt (optional; defaults to the built-in
   *   hand-off).
   */
  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    LoggerChannelFactoryInterface $loggerFactory,
    protected readonly OrchestratorHelperInterface $orchestratorHelper,
    protected readonly RoomWriterInterface $roomWriter,
    PipelineStorageRegistryInterface $pipelineStorageRegistry,
    TimeInterface $time,
    protected readonly EventDispatcherInterface $eventDispatcher,
    protected readonly ?WorkflowSchemaResolverInterface $schemaResolver = NULL,
    protected readonly ?JobObserverRegistryInterface $observerRegistry = NULL,
    protected readonly ?ToolArtifactCollectorInterface $toolArtifactCollector = NULL,
    protected readonly ?InterruptPresentationMetadata $presentationMetadata = NULL,
    ?PayloadSealerInterface $payloadSealer = NULL,
    ?FailureRecorderInterface $failureRecorder = NULL,
    ?RoomReaderInterface $roomReader = NULL,
    ?ToolArtifactParkingInterface $toolArtifactParking = NULL,
    ?TurnInputBuilder $turnInputBuilder = NULL,
    ?TurnReplyMapper $replyMapper = NULL,
    ?InterruptHandOff $interruptHandOff = NULL,
  ) {
    $this->payloadSealer = $payloadSealer ?? new PayloadSealer();
    $this->pipelineStorageRegistry = $pipelineStorageRegistry;
    $this->time = $time;
    $this->logger = $loggerFactory->get('flowdrop_session');
    $this->failureRecorder = $failureRecorder ?? new FailureRecorder($this->logger);
    $this->roomReader = $roomReader ?? new RoomReader($entityTypeManager);
    $this->toolArtifactParking = $toolArtifactParking ?? new ToolArtifactParking($this->roomReader, $this->logger);
    // The binding the fallback builder and mapper share.
    $bindingResolver = new InterfaceTurnBindingResolver($this->logger);
    $this->turnInputBuilder = $turnInputBuilder ?? new TurnInputBuilder(
      [new MessageFiller(), new HistoryFiller($this->roomReader), new SessionIdFiller(), new MessageIdFiller()],
      $bindingResolver,
      $schemaResolver,
    );
    $this->replyMapper = $replyMapper ?? new TurnReplyMapper($roomWriter, $this->toolArtifactParking, $bindingResolver, $this->logger, $toolArtifactCollector);
    $this->interruptHandOff = $interruptHandOff ?? new InterruptHandOff($entityTypeManager, $roomWriter, $presentationMetadata ?? new InterruptPresentationMetadata(), $this->logger);
  }

  /**
   * {@inheritdoc}
   */
  public function processMessage(FlowDropSessionMessageInterface $message, ?callable $onJobCompleted = NULL): void {
    $session = $message->getSession();
    if ($session === NULL) {
      throw new \RuntimeException('Message has no associated session');
    }

    $workflow = $session->getWorkflow();
    if ($workflow === NULL) {
      throw new \RuntimeException('Session has no associated workflow');
    }

    $this->executeWorkflowOnSession($message, $session, $workflow, onJobCompleted: $onJobCompleted);
  }

  /**
   * {@inheritdoc}
   */
  public function executeWorkflowOnSession(
    FlowDropSessionMessageInterface $message,
    FlowDropSessionInterface $session,
    WorkflowDefinitionInterface $workflow,
    bool $nested = FALSE,
    array $parentContext = [],
    ?callable $onJobCompleted = NULL,
  ): void {
    $this->run($message, $session, $workflow, $nested, $parentContext, $onJobCompleted);
  }

  /**
   * {@inheritdoc}
   */
  public function runNested(
    FlowDropSessionInterface $room,
    WorkflowDefinitionInterface $workflow,
    array $initialData,
    array $parentContext = [],
    ?ToolPlanBinding $tools = NULL,
  ): string {
    return $this->run(NULL, $room, $workflow, TRUE, $parentContext, NULL, $initialData, $tools);
  }

  /**
   * Runs a workflow on a session: the turn's run path and the nested one.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface|null $message
   *   The message that started the run, or NULL for a child running in its
   *   parent's room (runNested()), which starts without a row: the pipeline
   *   is the record of the run.
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session to run on.
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow to execute.
   * @param bool $nested
   *   Whether the run is a child inside its parent's session.
   * @param array<string, mixed> $parentContext
   *   Inherited lineage (see MessageProcessorInterface).
   * @param callable(\Drupal\flowdrop_runtime\Event\JobCompletedEvent): void|null $onJobCompleted
   *   Optional per-run job-completion observer.
   * @param array<string, mixed> $nestedInitialData
   *   Without a message: the run's node-keyed initial data, exactly.
   * @param \Drupal\flowdrop\DTO\Tool\ToolPlanBinding|null $tools
   *   Without a message: the authorized tool binding, or NULL.
   *
   * @return string
   *   The pipeline id. A run that fails throws instead.
   */
  private function run(
    ?FlowDropSessionMessageInterface $message,
    FlowDropSessionInterface $session,
    WorkflowDefinitionInterface $workflow,
    bool $nested,
    array $parentContext,
    ?callable $onJobCompleted,
    array $nestedInitialData = [],
    ?ToolPlanBinding $tools = NULL,
  ): string {
    // Every row this run writes is stamped with the workflow that wrote it
    // (`workflow_id`), so a child sharing its parent's room says which
    // workflow spoke without anybody comparing it to the room's workflow.
    $workflowId = (string) $workflow->id();

    // The person's message this run answers: the starting message, or for a
    // child in its parent's room the parent turn's message.
    $turnMessageId = $message?->id() ?? ($parentContext['message_id'] ?? NULL);
    $turnMessageId = (is_int($turnMessageId) || (is_string($turnMessageId) && ctype_digit($turnMessageId)))
      ? (int) $turnMessageId
      : NULL;

    // Hierarchy seed: inherit from parent (sub-workflow case) and append
    // the current workflow as the next crumb. $workflow is already in
    // scope as a loaded entity, so label() does not trigger a load.
    $hierarchy = $this->buildHierarchy($parentContext, $workflow);

    // Whether this stop's SessionTurnResultsEvent went out with its own
    // status (the catch then announces the failure with no results).
    $resultsDispatched = FALSE;

    // Update status to processing.
    $message?->setStatus(MessageStatus::Processing->value)->save();
    // Nested invocations (sub-workflow inside a parent's session) leave the
    // outer session status alone — the parent's processMessage owns the
    // RUNNING→IDLE transitions. Touching it here would briefly flip the
    // session to IDLE between sub-completion and parent-continuation and a
    // polling frontend could see a false terminal state.
    if (!$nested) {
      $session->setStatus(SessionStatus::Running->value)->save();
    }

    try {
      // A child in its parent's room receives exactly the initial data its
      // caller resolved from the child's declared inputs: there is no message
      // of its own, so nothing from the parent's turn is injected (#3592465).
      if ($message === NULL) {
        $initialData = $nestedInitialData;
      }
      else {
        // A turn is a call against the workflow's interface: named inputs
        // resolved, declared turn ports filled (or, for a workflow that
        // declares none, the deprecated guess).
        $initialData = $this->turnInputBuilder->build($message, $session, $workflow);
      }

      // Get orchestrator settings (session overrides workflow).
      $orchestratorSettings = $this->getOrchestratorSettings($session, $workflow);
      $orchestrator = $this->getOrchestrator($orchestratorSettings);

      // Build orchestration options.
      $orchestrationOptions = $this->buildOrchestrationOptions($orchestratorSettings, $session, $message, $hierarchy, $turnMessageId, $tools);

      // Resolve the bundle and storage via the registry.
      $bundle = $this->pipelineStorageRegistry->getBundleForOrchestrator($orchestrator);
      $storage = $this->pipelineStorageRegistry->getStorage($bundle);

      // Create the pipeline entity upfront so its ID is the executionId for
      // all messages in this run. Use gmdate() so the label is always UTC.
      $timestamp = $this->time->getCurrentTime();
      $pipeline = $storage->create([
        'bundle'      => $bundle,
        'label'       => 'Session ' . $session->id() . ' - ' . gmdate('Y-m-d H:i:s', $timestamp),
        'workflow_id' => (string) $workflow->id(),
        'input_data'  => $initialData,
        'status'      => PipelineStatus::Pending->value,
        'session_id'  => $session->id(),
        // Lineage. For a nested (shared-session sub-workflow) run, inherit the
        // spawning pipeline and the run's root from parentContext (stamped by
        // WorkflowNode). For a top-level run both are NULL and the pipeline
        // self-roots in FlowDropPipeline::postSave() once its id is assigned.
        'parent_pipeline_id' => $parentContext['parent_pipeline_id'] ?? NULL,
        'root_pipeline_id'   => $parentContext['root_pipeline_id'] ?? NULL,
      ]);
      // Set the session context so event subscribers (the Playground's job
      // log and run outcome observers) can look up the session. The
      // pipeline_entity_id option causes the orchestrator trait to reuse this
      // pre-created entity and skip buildPipelineExecutionContext(), so the
      // context must be set here before the entity is saved.
      $executionContext = [];
      if (!empty($orchestrationOptions[SessionContext::CONTEXT_KEY])) {
        $executionContext[SessionContext::CONTEXT_KEY] = $orchestrationOptions[SessionContext::CONTEXT_KEY];
      }
      // Stamp the run with the workflow as it is now, so "which version ran"
      // and "which nodes were edited since" can be answered later (the run
      // read model, the Assistant's run tools).
      $executionContext[WorkflowStamp::CONTEXT_KEY] = WorkflowStamp::of($workflow);
      $pipeline->setExecutionContext($executionContext);
      $storage->save($pipeline);
      $executionId = (string) $pipeline->id();

      $message?->setExecutionId($executionId)->save();

      // Register the wait-path observer now that the pipeline id (this
      // run's executionId) is known — before the orchestration request is
      // built, so it is in place for the very first job. Never persisted:
      // this is a request-scoped registry lookup, not an orchestration
      // option, so it cannot ride into $orchestrationOptions or the
      // pipeline entity's stored options. Released in the finally below on
      // every exit path (return, throw).
      if ($onJobCompleted !== NULL && $this->observerRegistry !== NULL) {
        $this->observerRegistry->register($executionId, $onJobCompleted);
      }

      // Same shape, same place, same finally: opt this run's pipeline id
      // into artifact collection. Collection is opt-in precisely so the
      // paths that never drain (triggers, playground direct runs, drush,
      // queued asynchronous jobs) retain nothing — being the drain owner is
      // what earns the right to accumulate.
      $this->toolArtifactCollector?->expect($executionId);

      // The turn id is the trigger message id; the pipeline carries it in
      // its execution context (session.message_id, set above) so
      // pipeline-side subscribers can map back to the turn. Top-level only:
      // nested sub-workflow invocations do not start a turn.
      if (!$nested && $message !== NULL) {
        $this->eventDispatcher->dispatch(
          new SessionTurnStartedEvent(
            sessionId: (string) $session->id(),
            turnId: (string) $message->id(),
            pipelineId: $executionId,
            workflowId: (string) $workflow->id(),
          ),
          SessionTurnStartedEvent::NAME,
        );
      }

      // Build orchestration request. Pass pipeline_entity_id so the
      // orchestrator's trait guard reuses this entity instead of creating
      // a second one.
      $request = new OrchestrationRequest(
        workflowId: (string) $workflow->id(),
        pipelineId: $executionId,
        workflow: $this->workflowToArray($workflow),
        initialData: $initialData,
        options: array_merge($orchestrationOptions, ['pipeline_entity_id' => $pipeline->id()]),
      );

      // Execute (direct return, like triggers).
      $response = $orchestrator->orchestrate($request);

      // Replies FIRST: a reply port that produced its value before an
      // interrupt is shown even though the run paused. $workflow is the one
      // that ran — on a shared session the session's own workflow is the
      // parent's.
      $this->replyMapper->map($session, $workflow, $executionId, $response->getResults(), $turnMessageId, $nested, $message);

      // StateGraph surfaces HITL as a graceful pause: interrupted jobs
      // pause the pipeline and the response status is 'paused' — no
      // STATUS_INTERRUPTED, no interrupt metadata. Discriminator (see
      // StateGraphOrchestrator): only a budget/signal pause stamps a
      // PausedReason on the pipeline context; the HITL pause deliberately
      // carries none.
      $responseStatus = $response->getStatus();
      $pausedReasonRaw = NULL;
      if ($responseStatus === PipelineStatus::Paused->value) {
        $pausedPipeline = $this->entityTypeManager
          ->getStorage('flowdrop_pipeline')
          ->loadUnchanged((string) $pipeline->id());
        $pausedReasonRaw = $pausedPipeline instanceof FlowDropPipelineInterface
          ? ($pausedPipeline->getExecutionContext()[PausedReason::CONTEXT_KEY] ?? NULL)
          : NULL;
      }
      $pausedReason = is_string($pausedReasonRaw) ? $pausedReasonRaw : NULL;

      // The results of this stop, before the session is released. A failed
      // response throws below and is announced from the catch.
      if ($responseStatus !== PipelineStatus::Failed->value) {
        $turnStatus = $responseStatus === PipelineStatus::Paused->value
          ? ($pausedReasonRaw === NULL ? SessionTurnCompletedEvent::STATUS_AWAITING_INPUT : SessionTurnCompletedEvent::STATUS_PAUSED)
          : SessionTurnResultsEvent::statusFor($responseStatus);
        $resultsDispatched = TRUE;
        $this->dispatchTurnResults($turnMessageId, $session, $workflow, $nested, $turnStatus, $executionId, $response->getResults(), $pausedReason);
      }

      // Check for interrupted status (human-in-loop).
      if ($response->getStatus() === WorkflowSnapshot::STATUS_INTERRUPTED) {
        $this->interruptHandOff->record($message, $session, $response);
        $this->dispatchTurnCompleted($message, $session, $nested, SessionTurnCompletedEvent::STATUS_AWAITING_INPUT, $executionId);
        return $executionId;
      }

      // The StateGraph HITL pause (see above). Without this branch the code
      // below marks the session COMPLETED while a question is pending.
      if ($responseStatus === PipelineStatus::Paused->value) {
        if ($pausedReasonRaw === NULL) {
          // HITL pause: same session bookkeeping as the interrupted path.
          $message?->setStatus(MessageStatus::AwaitingInput->value)->save();
          if (!$nested) {
            $session->setStatus(SessionStatus::AwaitingInput->value)->save();
          }
          $this->dispatchTurnCompleted($message, $session, $nested, SessionTurnCompletedEvent::STATUS_AWAITING_INPUT, $executionId);
        }
        else {
          // Reasoned (budget/signal) pause: the turn ends without
          // expecting a user message — the resume is a Pause-signal
          // resolution, not chat input — so the session is released
          // (COMPLETED = this turn is over, not the conversation).
          $message?->setStatus(MessageStatus::Completed->value)->save();
          if (!$nested) {
            $session->setStatus(SessionStatus::Completed->value)->save();
          }
          $this->dispatchTurnCompleted($message, $session, $nested, SessionTurnCompletedEvent::STATUS_PAUSED, $executionId, $pausedReason);
        }
        return $executionId;
      }

      // The synchronous pipeline orchestrator surfaces job failures by
      // returning a 'failed' response (no throw). Without an explicit
      // branch here the code below would mark the message COMPLETED and
      // the session COMPLETED, silently hiding the failure from callers that
      // wrap this in another workflow (WorkflowNode → executeImmediate).
      if ($response->getStatus() === PipelineStatus::Failed->value) {
        $reason = $this->extractFailureReason($pipeline) ?? 'Workflow execution failed';
        throw new \RuntimeException($reason);
      }

      // Update message and session status.
      $message?->setStatus(MessageStatus::Completed->value)->save();
      // See note above about $nested — the outer session is still running
      // when this is a sub-invocation; only the top-level call releases it.
      if (!$nested) {
        $session->setStatus(SessionStatus::Completed->value)->save();
      }
      $this->dispatchTurnCompleted($message, $session, $nested, SessionTurnCompletedEvent::STATUS_COMPLETED, $executionId);

      $this->logger->info('Run @pipeline of workflow @workflow finished', [
        '@pipeline' => $executionId,
        '@workflow' => $workflowId,
      ]);
      return $executionId;
    }
    catch (\Throwable $e) {
      $message?->setStatus(MessageStatus::Failed->value)->save();

      if (isset($pipeline, $storage)) {
        // Record on the STORED pipeline, not on the copy created above: the
        // engine worked on its own reloaded instances — job generation
        // filled job_id, the failure arm stamped the context and marked it
        // failed — and saving the pre-orchestration copy over that row wiped
        // every job reference, orphaning the failed job this failure is
        // about (#3592448). An engine that already recorded the failure
        // leaves nothing to add.
        $pipelineId = $pipeline->id();
        if ($pipelineId !== NULL) {
          $storage->resetCache([(string) $pipelineId]);
          $pipeline = $storage->load($pipelineId) ?? $pipeline;
        }
        if (!in_array($pipeline->getStatus(), PipelineStatus::terminalStatuses(), TRUE)) {
          // Fail-safe: the status transition must land even if the message
          // cannot be stored; the recorder never throws (#3592447).
          $this->failureRecorder->markFailed($pipeline, fn () => $storage->save($pipeline), $e->getMessage(), $e);
        }
      }

      // Announce the failed stop, still before the session is released, so
      // a subscriber's row (the Playground's "Execution failed") lands
      // before a polling client can see the turn as over. The session
      // writes no row for a failure itself (#3592467): TurnResult, this
      // event and the pipeline carry the outcome. It carries whatever the
      // run returned before it failed; a stop already announced with its
      // own status (its bookkeeping threw afterwards) is announced again as
      // failed, without the results it already carried. A subscriber that
      // throws here must not replace the failure being reported.
      try {
        $this->dispatchTurnResults(
          $turnMessageId,
          $session,
          $workflow,
          $nested,
          SessionTurnCompletedEvent::STATUS_FAILED,
          $executionId ?? NULL,
          !$resultsDispatched && isset($response) ? $response->getResults() : [],
          errorType: get_class($e),
        );
      }
      catch (\Throwable $subscriberError) {
        $this->logger->error('A turn results subscriber failed for run @id: @message', [
          '@id' => $executionId ?? '(none)',
          '@message' => $subscriberError->getMessage(),
        ]);
      }

      // Top-level only: release the session before rethrowing. For nested
      // calls the parent's processMessage owns the session status, and the
      // parent's WorkflowNode converts the throw into a sub-workflow
      // failure.
      if (!$nested && $message !== NULL) {
        $session->setStatus(SessionStatus::Completed->value)->save();
      }
      // pipelineId is NULL when execution failed before the pipeline
      // entity was created.
      $this->dispatchTurnCompleted($message, $session, $nested, SessionTurnCompletedEvent::STATUS_FAILED, $executionId ?? NULL);
      throw $e;
    }
    finally {
      // Release regardless of how the try block exited (completed, paused,
      // interrupted, failed) — a stale registration must not outlive this
      // call. $executionId may be unset if execution failed before the
      // pipeline entity existed, in which case nothing was registered.
      if ($onJobCompleted !== NULL && $this->observerRegistry !== NULL && isset($executionId)) {
        $this->observerRegistry->release($executionId);
      }
      // Same guard: a run that threw before processExecutionResults() had a
      // chance to drain must not leave collected artifacts stranded for the
      // rest of the request's lifetime.
      if ($this->toolArtifactCollector !== NULL && isset($executionId)) {
        $this->toolArtifactCollector->release($executionId);
      }
    }
  }

  /**
   * Dispatches the turn-completed event for a top-level execution stop.
   *
   * A turn is the user-message-initiated unit and ends at any pipeline
   * stop; the status says why. Nested sub-workflow invocations are not
   * turns and dispatch nothing.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface|null $message
   *   The trigger message (its id is the turn id); NULL for a child in its
   *   parent's room, which is not a turn.
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session the turn ran on.
   * @param bool $nested
   *   Whether this is a nested sub-workflow invocation.
   * @param string $status
   *   One of the SessionTurnCompletedEvent::STATUS_* constants.
   * @param string|null $pipelineId
   *   The pipeline entity id, or NULL when execution failed before the
   *   pipeline entity was created.
   * @param string|null $pausedReason
   *   The PausedReason value for STATUS_PAUSED; NULL otherwise.
   */
  protected function dispatchTurnCompleted(
    ?FlowDropSessionMessageInterface $message,
    FlowDropSessionInterface $session,
    bool $nested,
    string $status,
    ?string $pipelineId,
    ?string $pausedReason = NULL,
  ): void {
    if ($nested || $message === NULL) {
      return;
    }
    $assistantMessageIds = $pipelineId !== NULL
      ? $this->assistantMessageIdsFor($session, $pipelineId)
      : [];
    $this->eventDispatcher->dispatch(
      new SessionTurnCompletedEvent(
        sessionId: (string) $session->id(),
        turnId: (string) $message->id(),
        pipelineId: $pipelineId,
        status: $status,
        assistantMessageIds: $assistantMessageIds,
        pausedReason: $pausedReason,
      ),
      SessionTurnCompletedEvent::NAME,
    );
  }

  /**
   * Dispatches the results of one stop of a run on a session.
   *
   * Every stop, nested runs included (unlike the turn-completed event).
   *
   * @param int|null $turnMessageId
   *   The person's message the run answers (for a child in its parent's
   *   room, the parent turn's message), or NULL when there is none.
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session the run wrote to.
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow that ran.
   * @param bool $nested
   *   Whether this is a nested sub-workflow invocation.
   * @param string $status
   *   One of the SessionTurnCompletedEvent::STATUS_* constants.
   * @param string|null $pipelineId
   *   The pipeline entity id, or NULL when execution failed before the
   *   pipeline entity was created.
   * @param array<mixed> $results
   *   The orchestration response's node-keyed results.
   * @param string|null $pausedReason
   *   The PausedReason value for STATUS_PAUSED; NULL otherwise.
   * @param string|null $errorType
   *   For a failed stop that threw: the throwable's class.
   */
  protected function dispatchTurnResults(
    ?int $turnMessageId,
    FlowDropSessionInterface $session,
    WorkflowDefinitionInterface $workflow,
    bool $nested,
    string $status,
    ?string $pipelineId,
    array $results,
    ?string $pausedReason = NULL,
    ?string $errorType = NULL,
  ): void {
    $this->eventDispatcher->dispatch(
      SessionTurnResultsEvent::forStop(
        $this->schemaResolver,
        sessionId: (string) $session->id(),
        turnId: $turnMessageId !== NULL ? (string) $turnMessageId : NULL,
        pipelineId: $pipelineId,
        workflow: $workflow,
        status: $status,
        results: $results,
        nested: $nested,
        resumed: FALSE,
        pausedReason: $pausedReason,
        errorType: $errorType,
      ),
      SessionTurnResultsEvent::NAME,
    );
  }

  /**
   * Gets orchestrator settings (session overrides workflow).
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session entity.
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow entity.
   *
   * @return array<string, mixed>
   *   The orchestrator settings.
   */
  protected function getOrchestratorSettings(
    FlowDropSessionInterface $session,
    WorkflowDefinitionInterface $workflow,
  ): array {
    // Session settings override workflow defaults.
    $sessionSettings = $session->getOrchestratorSettings();
    if (!empty($sessionSettings)) {
      return $sessionSettings;
    }

    // Fall back to workflow metadata if available.
    $workflowMetadata = $workflow->getMetadata();
    return self::stringKeyed($workflowMetadata['orchestrator_settings'] ?? []);
  }

  /**
   * Gets the orchestrator instance from settings.
   *
   * @param array<string, mixed> $settings
   *   The orchestrator settings.
   *
   * @return \Drupal\flowdrop_orchestration\Plugin\Orchestrator\OrchestratorPluginInterface
   *   The orchestrator instance.
   */
  protected function getOrchestrator(array $settings): OrchestratorPluginInterface {
    // Use StateGraph as default for session (interactive chat workflows).
    return $this->orchestratorHelper->getInstanceFromSettings(
      $settings,
      OrchestratorHelperInterface::STATEGRAPH
    );
  }

  /**
   * Builds orchestration options from settings.
   *
   * @param array<string, mixed> $orchestratorSettings
   *   The orchestrator settings.
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session entity.
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface|null $message
   *   The message that started the run, or NULL for a child in its parent's
   *   room.
   * @param array<int, array{id: string, label: string, icon?: string}> $hierarchy
   *   Resolved workflow → sub-workflow trail to expose to subscribers via
   *   SessionContext. Empty for runs that should not carry a trail.
   * @param int|null $turnMessageId
   *   Without a message: the parent turn's message, stamped as the run's
   *   `message_id`.
   * @param \Drupal\flowdrop\DTO\Tool\ToolPlanBinding|null $tools
   *   Without a message: the authorized binding handed over in this request.
   *
   * @return array<string, mixed>
   *   The orchestration options.
   */
  protected function buildOrchestrationOptions(
    array $orchestratorSettings,
    FlowDropSessionInterface $session,
    ?FlowDropSessionMessageInterface $message,
    array $hierarchy = [],
    ?int $turnMessageId = NULL,
    ?ToolPlanBinding $tools = NULL,
  ): array {
    $options = [];

    // Add StateGraph-specific options if orchestrator is stategraph.
    $orchestratorType = $orchestratorSettings['type'] ?? OrchestratorHelperInterface::STATEGRAPH;
    if (!is_string($orchestratorType)) {
      $orchestratorType = OrchestratorHelperInterface::STATEGRAPH;
    }
    if ($this->orchestratorHelper->isStateGraph($orchestratorType)) {
      // Workflow-declared settings nest StateGraph values under a
      // `stategraph` key (the plugin's configuration shape); session-level
      // settings use flat keys.
      $stategraphSettings = $orchestratorSettings['stategraph'] ?? [];
      $stategraphSettings = is_array($stategraphSettings) ? $stategraphSettings : [];
      $options['stategraph'] = [
        'thread_id' => "playground_session_{$session->id()}",
        'create_checkpoints' => TRUE,
        'max_iterations' => $stategraphSettings['max_iterations']
        ?? $orchestratorSettings['max_iterations']
        ?? 100,
        // Sessions default to the persistent (entity) checkpointer: a HITL
        // interrupt resumes in a LATER REQUEST, where memory-checkpointer
        // state no longer exists — the resumed graph would restart with an
        // empty state channel (an agent loop then re-runs its tool calls to
        // the iteration cap). Sessions are exactly the resumable use-case,
        // so persistence is the only correct default. Only an explicit
        // session-level setting overrides it; the workflow-declared nested
        // value is deliberately NOT consulted, because the StateGraph
        // plugin form persists its `memory` default into every workflow's
        // metadata — honoring it would silently reintroduce the lost-state
        // bug for any workflow saved through the form.
        'checkpointer_type' => $orchestratorSettings['checkpointer_type'] ?? 'entity',
      ];
      // The common `timeout` setting doubles as the stategraph loop's
      // execution-time budget (ExecutionConfig::maxExecutionTime).
      if (isset($orchestratorSettings['timeout']) && is_numeric($orchestratorSettings['timeout'])) {
        $options['stategraph']['timeout'] = $orchestratorSettings['timeout'];
      }
    }

    // Add session-specific metadata, under the `session` option (and so the
    // `session` execution-context key). `hierarchy` lets SessionContext
    // expose the workflow → sub-workflow trail to event subscribers
    // without re-resolving labels.
    // A child in its parent's room has no message of its own: it belongs to
    // the parent's turn, and says so.
    $sessionBag = $message !== NULL
      ? [
        'session_id' => $session->id(),
        'message_id' => $message->id(),
        'sequence_number' => $message->getSequenceNumber(),
      ]
      : array_filter([
        'session_id' => $session->id(),
        'message_id' => $turnMessageId,
      ], static fn (mixed $value): bool => $value !== NULL);

    // `user_id` is the session OWNER — the conversation's user of record —
    // and nothing else. There is deliberately no fallback to the acting
    // user: an anonymous-owned session must not bind its per-user memory
    // to whoever happens to execute a turn. EntityOwnerTrait reports uid 0
    // (never NULL) for anonymous, and uid 0 is not an identity — every
    // anonymous visitor would share one `user:0` memory bucket — so an
    // owner-less session stamps no `user_id` at all and the downstream
    // `user` memory scope refuses (ScopeResolutionTrait).
    $ownerId = (int) $session->getOwnerId();
    if ($ownerId > 0) {
      $sessionBag['user_id'] = (string) $ownerId;
    }
    if ($hierarchy !== []) {
      $sessionBag['hierarchy'] = $hierarchy;
    }
    $options[SessionContext::CONTEXT_KEY] = $sessionBag;

    // Tools the caller bound to one of the workflow's exposed tool ports ride
    // on the trigger message (WorkflowExecutionService stamps them there, in
    // this request or in a queue worker) and reach the plan builder through
    // the orchestration options. The record is SEALED by the writer: the
    // permission was checked where the binding was made, and only a record
    // this site sealed is lifted — a `tool_binding` planted in message
    // metadata by anyone else fails the seal and is ignored, with a warning,
    // so a forged binding can never reach the plan. Opaque beyond that: the
    // array form of a ToolPlanBinding, owned by the runtime.
    if ($message === NULL) {
      // Handed over in this request by the caller that authorized it; it was
      // never stored, so there is no seal to check.
      if ($tools !== NULL) {
        $options['tool_binding'] = $tools->toArray();
      }
      return $options;
    }
    $rawBinding = $message->getMessageMetadata()['tool_binding'] ?? NULL;
    if ($rawBinding !== NULL) {
      $toolBinding = $this->payloadSealer->unseal($rawBinding);
      if ($toolBinding === NULL) {
        $this->logger->warning('Ignored a tool binding on message @id that did not carry a valid seal.', [
          '@id' => (string) $message->id(),
        ]);
      }
      elseif ($toolBinding !== []) {
        $options['tool_binding'] = $toolBinding;
      }
    }

    return $options;
  }

  /**
   * Builds the hierarchy trail to stamp on the pipeline's execution context.
   *
   * Reads the parent's hierarchy from `$parentContext['hierarchy']` when
   * present (sub-workflow case) and appends an entry for `$workflow`.
   * `$workflow` is already a loaded entity supplied by the caller, so
   * resolving its label triggers no additional storage access.
   *
   * @param array<string, mixed> $parentContext
   *   Inherited execution context. May carry a `hierarchy` array.
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow about to execute.
   *
   * @return array<int, array{id: string, label: string, icon?: string}>
   *   The combined trail with the current workflow as the last crumb.
   */
  private function buildHierarchy(array $parentContext, WorkflowDefinitionInterface $workflow): array {
    $hierarchy = [];
    $inherited = $parentContext['hierarchy'] ?? [];
    if (is_array($inherited)) {
      foreach ($inherited as $item) {
        if (!is_array($item)) {
          continue;
        }
        $id = $item['id'] ?? NULL;
        $label = $item['label'] ?? NULL;
        if (!is_string($id) || $id === '' || !is_string($label) || $label === '') {
          continue;
        }
        $entry = ['id' => $id, 'label' => $label];
        $icon = $item['icon'] ?? NULL;
        if (is_string($icon) && $icon !== '') {
          $entry['icon'] = $icon;
        }
        $hierarchy[] = $entry;
      }
    }

    $hierarchy[] = [
      'id' => 'wf:' . $workflow->id(),
      'label' => (string) ($workflow->label() ?? $workflow->id()),
    ];

    return $hierarchy;
  }

  /**
   * Converts workflow entity to array format.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow entity.
   *
   * @return array<string, mixed>
   *   The workflow array.
   */
  protected function workflowToArray(WorkflowDefinitionInterface $workflow): array {
    return [
      'id' => $workflow->id(),
      'label' => $workflow->label(),
      'description' => $workflow->getDescription(),
      'nodes' => $workflow->getNodes(),
      'edges' => $workflow->getEdges(),
      'metadata' => $workflow->getMetadata(),
    ];
  }

  /**
   * Extracts a human-readable failure reason from the failed pipeline.
   *
   * The orchestrator stamps the pipeline's error_message and any failed
   * job's error_message before returning a 'failed' response. Prefer the
   * first failed job's message (more specific) and fall back to the
   * pipeline-level message.
   */
  protected function extractFailureReason(mixed $pipeline): ?string {
    if (!$pipeline instanceof FlowDropPipelineRuntimeInterface) {
      return NULL;
    }
    foreach ($pipeline->getJobsByStatus(JobStatus::Failed->value) as $job) {
      $jobError = $job->getErrorMessage();
      if ($jobError !== '') {
        $nodeId = $job->getNodeId();
        return $nodeId !== ''
          ? sprintf('Node "%s" failed: %s', $nodeId, $jobError)
          : $jobError;
      }
    }
    $pipelineError = $pipeline->getErrorMessage();
    if ($pipelineError !== '') {
      return $pipelineError;
    }
    return NULL;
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
  private static function stringKeyed(mixed $value): array {
    if (!is_array($value)) {
      return [];
    }
    $result = [];
    foreach ($value as $key => $item) {
      $result[(string) $key] = $item;
    }
    return $result;
  }

  /**
   * The ids of the assistant rows a run wrote back, oldest first.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   * @param string $pipelineId
   *   The run's pipeline id.
   *
   * @return list<string>
   *   Message ids, at most MessageQuery::MAX_LIMIT (the newest).
   */
  protected function assistantMessageIdsFor(FlowDropSessionInterface $session, string $pipelineId): array {
    $rows = $this->roomReader->read(
      $session,
      MessageQuery::latest(MessageQuery::MAX_LIMIT)->roles(MessageRole::ASSISTANT)->execution($pipelineId),
    );
    return array_map(static fn (FlowDropSessionMessageInterface $row): string => (string) $row->id(), $rows);
  }

}
