<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Service\Orchestrator;

use Drupal\Core\Entity\EntityStorageException;
use Drupal\flowdrop\DTO\ExecutionEdge;
use Drupal\flowdrop\DTO\OutputInterface;
use Drupal\flowdrop\Exception\NodeProcessingException;
use Drupal\flowdrop\Exception\WorkflowStopException;
use Drupal\flowdrop\Utility\EdgePortClassifier;
use Drupal\flowdrop_orchestration\DTO\PersistedInterruptInterface;
use Drupal\flowdrop_orchestration\Exception\InterruptEntityCarrierInterface;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_pipeline\Service\FailureRecorderInterface;
use Drupal\flowdrop_pipeline\Service\JobGenerationService;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionResult;
use Drupal\flowdrop_orchestration\DTO\Snapshot\NodeSnapshot;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_orchestration\Exception\InterruptExceptionInterface;
use Drupal\flowdrop_runtime\Service\RealTime\RealTimeManagerInterface;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeServiceInterface;
use Drupal\flowdrop_runtime\Service\Storage\JobStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface;
use Drupal\flowdrop_runtime\Service\WorkflowState\WorkflowStateManagerInterface;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationResponse;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_runtime\Event\InterruptRaisedOnEndedRunEvent;
use Drupal\flowdrop_runtime\Event\ExecutionCancelledEvent;
use Drupal\flowdrop_runtime\Exception\BookkeepingException;
use Drupal\flowdrop_runtime\Event\ExecutionPausedEvent;
use Drupal\flowdrop_runtime\Event\JobCompletedEvent;
use Drupal\flowdrop_runtime\Event\PipelineCompletedEvent;
use Drupal\flowdrop_runtime\Event\SessionContext;
use Drupal\flowdrop_runtime\Event\PipelineSignalPollEvent;
use Drupal\flowdrop_runtime\Service\Observer\JobObserverRegistryInterface;
use Drupal\flowdrop_runtime\Service\Orchestrator\Trait\JobSkippingTrait;
use Drupal\flowdrop_runtime\Service\Orchestrator\Trait\PortNameExtractionTrait;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\GenericEvent;

/**
 * Abstract base class for the job/pipeline orchestrator strategies.
 *
 * Extends the job-free {@see AbstractOrchestratorCore} foundation with the
 * job execution spine shared by the sync-pipeline, async and stategraph
 * strategies:
 * - Job storage abstraction and job generation
 * - Common execution methods (executeJob, buildRuntimeInputData)
 * - Retry, error-edge routing and signal polling
 * - Snapshot generation
 * - JobCompletedEvent dispatching.
 *
 * Job/pipeline orchestrators should extend this class and implement:
 * - getType(): Returns the orchestrator type identifier
 * - orchestrate(): Main orchestration logic
 *
 * The direct-sync strategy ({@see SynchronousOrchestrator}) executes the
 * compiled graph without job entities and extends the core directly.
 *
 * This class implements PipelineAwareOrchestratorInterface (via the core),
 * meaning all subclasses formally declare a preferred pipeline bundle. The
 * default implementation returns
 * PipelineStorageRegistryInterface::BUNDLE_DEFAULT. Override
 * getPreferredPipelineBundle() to select a different backend.
 *
 * @api
 */
abstract class AbstractOrchestratorBase extends AbstractOrchestratorCore {

  /**
   * Response metadata key: the run was ended elsewhere, nothing was done.
   *
   * @internal
   *   Read by the engines in this package; not part of the extension API.
   *
   * @see self::endedElsewhereResponse()
   */
  public const ENDED_ELSEWHERE = 'ended_elsewhere';

  use JobSkippingTrait;
  use PortNameExtractionTrait;

  /**
   * Constructs a new AbstractOrchestratorBase.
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
   * @param \Drupal\flowdrop_runtime\Service\WorkflowState\WorkflowStateManagerInterface|null $workflowStateManager
   *   The workflow state manager (optional).
   * @param \Drupal\flowdrop_runtime\Service\RealTime\RealTimeManagerInterface|null $realTimeManager
   *   The real-time manager (optional).
   * @param \Drupal\flowdrop_runtime\Service\Observer\JobObserverRegistryInterface|null $observerRegistry
   *   The request-scoped job-completion observer registry (optional).
   * @param \Drupal\flowdrop_pipeline\Service\FailureRecorderInterface|null $failureRecorder
   *   The failure recorder (optional; defaults to the built-in one).
   *   Consulted alongside every JobCompletedEvent dispatch so a waited
   *   session turn can watch its own run without a global subscriber.
   */
  public function __construct(
    PipelineStorageRegistryInterface $pipelineStorageRegistry,
    protected readonly JobStorageInterface $jobStorage,
    NodeRuntimeServiceInterface $nodeRuntime,
    protected readonly JobGenerationService $jobGenerationService,
    EventDispatcherInterface $eventDispatcher,
    LoggerInterface $logger,
    ?WorkflowStateManagerInterface $workflowStateManager = NULL,
    ?RealTimeManagerInterface $realTimeManager = NULL,
    protected readonly ?JobObserverRegistryInterface $observerRegistry = NULL,
    ?FailureRecorderInterface $failureRecorder = NULL,
  ) {
    parent::__construct(
      $pipelineStorageRegistry,
      $nodeRuntime,
      $eventDispatcher,
      $logger,
      $workflowStateManager,
      $realTimeManager,
      $failureRecorder,
    );
  }

  /**
   * Generates a unique execution ID.
   *
   * @return string
   *   The execution ID.
   */
  protected function generateExecutionId(): string {
    return "exec_" . time() . "_" . uniqid();
  }

  /**
   * Reloads a pipeline to get fresh data from storage.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline to reload.
   *
   * @return \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface
   *   The reloaded pipeline.
   *
   * @throws \Drupal\flowdrop_runtime\Exception\OrchestrationException
   *   If the pipeline cannot be reloaded.
   */
  protected function reloadPipeline(FlowDropPipelineRuntimeInterface $pipeline): FlowDropPipelineRuntimeInterface {
    $pipelineId = $pipeline->id();
    if ($pipelineId === NULL) {
      return $pipeline;
    }

    // Reset caches to ensure fresh data.
    $this->getPipelineStorage()->resetCache([(string) $pipelineId]);
    $this->jobStorage->resetCache();

    $reloaded = $this->getPipelineStorage()->load($pipelineId);
    if ($reloaded === NULL) {
      throw new \RuntimeException("Failed to reload pipeline: {$pipelineId}");
    }

    return $reloaded;
  }

  /**
   * Answers whether the run was ended elsewhere while this loop held it.
   *
   * Session Stop, the admin Cancel, an overlap Terminate and the expiry
   * reaper write a terminal status straight onto the pipeline entity; the
   * loop's in-memory copy never sees it. This re-reads the persisted row and
   * returns the response for a stop the loop must honour, or NULL to carry
   * on. Nothing is saved or announced: whoever ended the run announced it.
   * The response carries {@see self::ENDED_ELSEWHERE} in its metadata so a
   * caller does not act on its status either.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The loop's copy of the pipeline.
   * @param string $executionId
   *   The execution identifier.
   * @param float $startTime
   *   The execution start time.
   */
  protected function endedElsewhereResponse(
    FlowDropPipelineRuntimeInterface $pipeline,
    string $executionId,
    float $startTime,
  ): ?OrchestrationResponse {
    $id = $pipeline->id();
    if ($id === NULL) {
      return NULL;
    }
    $this->getPipelineStorage()->resetCache([(string) $id]);
    $status = $this->getPipelineStorage()->load($id)?->getStatus();
    if ($status === NULL || !in_array($status, PipelineStatus::terminalStatuses(), TRUE)) {
      return NULL;
    }
    $this->logger->info('Pipeline @pipeline was ended elsewhere (@status) while running; stopping without saving.', [
      '@pipeline' => $id,
      '@status' => $status,
    ]);
    return new OrchestrationResponse(
      executionId: $executionId,
      status: $status,
      results: [],
      executionTime: microtime(TRUE) - $startTime,
      metadata: [
        'orchestrator_type' => $this->getType(),
        'pipeline_id' => $id,
        self::ENDED_ELSEWHERE => TRUE,
      ],
    );
  }

  /**
   * Settles a question raised on a run that was ended elsewhere.
   *
   * The interrupt catch keeps the stored outcome rather than pausing, but
   * the job is left interrupted and its question pending, answerable on a
   * run that will never resume. Marks the run's interrupted jobs cancelled
   * and dispatches {@see InterruptRaisedOnEndedRunEvent} so the interrupt
   * module cancels the question.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The loop's copy of the pipeline.
   * @param \Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationResponse $endedElsewhere
   *   The response from {@see self::endedElsewhereResponse()}.
   */
  protected function settleInterruptOnEndedRun(
    FlowDropPipelineRuntimeInterface $pipeline,
    OrchestrationResponse $endedElsewhere,
  ): void {
    $pipelineId = (string) ($pipeline->id() ?? '');
    if ($pipelineId === '') {
      return;
    }
    try {
      foreach ($this->reloadPipeline($pipeline)->getJobsByStatus(JobStatus::Interrupted->value) as $job) {
        $job->markAsCancelled();
        $this->jobStorage->save($job);
      }
      $this->eventDispatcher->dispatch(
        new InterruptRaisedOnEndedRunEvent($pipelineId, $endedElsewhere->getStatus()),
        InterruptRaisedOnEndedRunEvent::NAME,
      );
    }
    catch (\Exception $e) {
      // Hygiene on a run whose outcome is already stored: never let it
      // replace that outcome with an error.
      $this->logger->warning('Failed to settle the question raised on ended pipeline @pipeline: @message', [
        '@pipeline' => $pipelineId,
        '@message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Executes a single job.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job to execute.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline this job belongs to.
   * @param string $executionId
   *   The execution ID.
   *
   * @return array<string, mixed>
   *   The job output data.
   *
   * @throws \Drupal\flowdrop_orchestration\Exception\InterruptExceptionInterface
   *   If the job is interrupted for human input.
   * @throws \Exception
   *   If job execution fails.
   */
  protected function executeJob(
    FlowDropJobInterface $job,
    FlowDropPipelineRuntimeInterface $pipeline,
    string $executionId,
  ): array {
    $this->logger->info("Executing job @job_id (node: @node_id)", [
      "@job_id" => $job->id(),
      "@node_id" => $job->getNodeId(),
      "@execution_id" => $executionId,
    ]);

    try {
      // Mark the job started in memory first, so the stamp still precedes
      // input resolution; it is stored together with the inputs below.
      $job->markAsStarted();

      // Get config from metadata.
      $metadata = $job->getMetadata();
      $configData = is_array($metadata["config"] ?? NULL) ? self::stringKeyed($metadata["config"]) : [];

      // Build runtime input data from upstream jobs. This reads completed and
      // routed-failure jobs only, so it does not depend on this job's stored
      // status, and it has no throw site of its own.
      $runtimeInputData = $this->buildRuntimeInputData($job, $pipeline);

      // Inject interrupt ID for resume support.
      $interruptId = $job->getMetadataValue("interrupt_id", NULL);
      if ($interruptId !== NULL) {
        $runtimeInputData["__interrupt_id__"] = $interruptId;
      }

      // Started and input data are one record: a single save, so a job is
      // written twice per execution (this and completion), not three times
      // (#3592449). If input resolution ever did throw, the job would never
      // be stored as running: the catch below would record it failed
      // straight from pending.
      if (!empty($runtimeInputData)) {
        $job->setInputData($runtimeInputData);
      }
      $this->recordJob($job, BookkeepingException::STEP_START);

      // Build execution context.
      $context = $this->buildNodeExecutionContext($job, $pipeline);
      $nodeTypeId = $job->getMetadataValue("node_type_id", "default");
      if (!is_string($nodeTypeId)) {
        $nodeTypeId = "default";
      }

      // Execute the node, retrying transient failures in place per the job's
      // retry budget.
      $result = $this->executeNodeWithRetry(
        $job,
        fn(): NodeExecutionResult => $this->nodeRuntime->executeNode(
          $executionId,
          $job->getNodeId(),
          $nodeTypeId,
          $runtimeInputData,
          $configData,
          $context
        )
      );

      // A required `when_missing: skip` parameter had nothing to resolve
      // (CFG-21): the job is skipped, not completed or failed. Its dependents
      // never become ready and the end-of-run sweep skips them.
      if ($result->isSkipped()) {
        $this->recordInputMissingSkip($job, $executionId, $nodeTypeId, $result);
        return [];
      }

      // First-class node failure: a node that reported error status must fail
      // the job, not silently complete. Node processor failures are swallowed
      // into an error-status Output by NodeRuntimeService, so there is no
      // exception to catch here. Two outcomes once retries are exhausted:
      // - The node has an outgoing error edge → route the failure down it
      //   (mark FAILED + error_routed, emit the error payload) and return so
      //   the run continues and the error handler can pick it up.
      // - No error edge → re-raise to fail the run via the catch path below.
      $output = $result->getOutput();
      if ($output->isError()) {
        if ($this->nodeHasErrorEdge($job)) {
          return $this->routeNodeError($job, $pipeline, $output, $result->getExecutionTime(), $executionId);
        }
        throw new NodeProcessingException(
          $output->getErrorMessage() ?? "Node {$job->getNodeId()} reported an error"
        );
      }

      // Mark job as completed.
      $outputData = $output->toArray();
      $job->markAsCompleted($outputData);

      // Update execution metadata.
      $this->updateJobExecutionMetadata($job, $pipeline, $result->getExecutionTime());
      $this->recordJob($job, BookkeepingException::STEP_COMPLETION);

      $this->dispatchJobCompleted($job, $pipeline, $executionId);

      $this->logger->info("Job @job_id completed successfully", [
        "@job_id" => $job->id(),
        "@execution_id" => $executionId,
      ]);

      return $outputData;
    }
    catch (InterruptExceptionInterface $e) {
      // The flowdrop_interrupt subscriber may have already marked this job
      // as part of descriptor-shape persistence (it owns both entity
      // creation and job marking for that path). For legacy-shape
      // exceptions the entity is on the exception and we mark here.
      $jobId = $job->id();
      $reloadedJob = $jobId !== NULL ? $this->jobStorage->load($jobId) : NULL;
      if ($reloadedJob instanceof FlowDropJobInterface) {
        $job = $reloadedJob;
      }

      $interruptId = '';
      if ($job->getStatus() === JobStatus::Interrupted->value) {
        $rawInterruptId = $job->getMetadata()['interrupt_id'] ?? '';
        $interruptId = is_scalar($rawInterruptId) ? (string) $rawInterruptId : '';
      }
      else {
        $interruptId = $this->getInterruptIdFromException($e);
        $job->markAsInterrupted($interruptId, $e->getMessage());
        $this->jobStorage->save($job);
      }

      $this->logger->info("Job @job_id interrupted. Interrupt ID: @interrupt_id", [
        "@job_id" => $job->id(),
        "@interrupt_id" => $interruptId,
        "@execution_id" => $executionId,
      ]);

      throw $e;
    }
    catch (WorkflowStopException $e) {
      // A terminal node signals a clean stop, not a job failure. Mark this job
      // completed with the terminal payload (its intent was to stop), then
      // re-throw — before the generic \Exception catch below — so the
      // orchestration loop halts scheduling and completes the run.
      $job->markAsCompleted($e->getResult());
      $this->jobStorage->save($job);

      $this->dispatchJobCompleted($job, $pipeline, $executionId);

      $this->logger->info("Job @job_id stopped the workflow", [
        "@job_id" => $job->id(),
        "@execution_id" => $executionId,
      ]);

      throw $e;
    }
    catch (\Exception $e) {
      // Fail-safe: the status transition must land even if the message
      // cannot be stored, and the ORIGINAL exception is what propagates —
      // not the bookkeeping one (#3592447).
      $this->failureRecorder->markFailed($job, fn () => $this->jobStorage->save($job), $e->getMessage(), $e);

      $this->dispatchJobCompleted($job, $pipeline, $executionId);

      $this->logger->error("Job @job_id failed: @message", [
        "@job_id" => $job->id(),
        "@message" => $e->getMessage(),
        "@execution_id" => $executionId,
      ]);

      throw $e;
    }
  }

  /**
   * Records a job whose node was skipped for want of an input (CFG-21).
   *
   * The job is marked skipped, not completed or failed, with the finer cause
   * in its metadata (`skip_reason: input_missing`, `skip_parameter`), the
   * same key StateGraph uses for a superseded round. Nothing downstream reads
   * a skipped job's output, so its dependents never become ready (DATA-4)
   * and the end-of-run sweep records them as skipped (BR-7). The skip is
   * announced once, as BR-7 announces one. No JobCompletedEvent: like the
   * sweep's skips, the job never ran.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job, as executeNode() left it (started, not stored as finished).
   * @param string $executionId
   *   The execution ID.
   * @param string $nodeTypeId
   *   The node-type entity ID.
   * @param \Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionResult $result
   *   The skipped result.
   */
  protected function recordInputMissingSkip(
    FlowDropJobInterface $job,
    string $executionId,
    string $nodeTypeId,
    NodeExecutionResult $result,
  ): void {
    $job->setMetadataValue(NodeExecutionResult::SKIP_REASON_KEY, $result->getMetadataValue(NodeExecutionResult::SKIP_REASON_KEY, NodeExecutionResult::SKIP_REASON_INPUT_MISSING));
    $job->setMetadataValue(NodeExecutionResult::SKIP_PARAMETER_KEY, $result->getMetadataValue(NodeExecutionResult::SKIP_PARAMETER_KEY, ''));
    $job->markAsSkipped();
    $this->recordJob($job, BookkeepingException::STEP_COMPLETION);

    $this->announceInputMissingSkip(
      $executionId,
      $result->getContext()?->getWorkflowId() ?? '',
      $nodeTypeId,
      [
        'id' => $job->getNodeId(),
        'node_type_id' => $nodeTypeId,
      ],
      $result,
    );
  }

  /**
   * Saves a job bookkeeping record, naming the save if storage refuses it.
   *
   * The entity save already retries transient lock conflicts (deadlock,
   * lock-wait timeout). If the failure still escapes, it is rethrown as a
   * BookkeepingException that says which record could not be written and
   * that the node was not at fault, so the job's stored error and the run's
   * failure are not misread as a node bug (#3592445). Only storage failures
   * are translated; anything else passes through unchanged.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job to save.
   * @param string $step
   *   Which record this is: a BookkeepingException::STEP_* constant.
   *
   * @throws \Drupal\flowdrop_runtime\Exception\BookkeepingException
   *   When storage refused the save.
   */
  protected function recordJob(FlowDropJobInterface $job, string $step): void {
    try {
      $this->jobStorage->save($job);
    }
    catch (EntityStorageException $e) {
      throw BookkeepingException::forJobSave($job, $step, $e);
    }
  }

  /**
   * Executes a node, retrying retryable failures in place.
   *
   * Node processor failures surface as an error-status Output rather than a
   * thrown exception (see NodeRuntimeService); a failure the processor marked
   * retryable additionally carries the `error_retryable` output-metadata flag.
   * While that flag is set and the job has retry budget remaining
   * ({@see FlowDropJobInterface::canRetry()}), the node is re-run from the top
   * immediately. The retry counter is persisted each attempt for visibility.
   *
   * Retry re-runs process() wholesale, so it is only safe on idempotent
   * nodes — the node author's contract, not an engine guarantee. Retry is
   * opt-in: a node's max_retries defaults to 0, so this loops exactly once
   * unless the workflow author configured retries.
   *
   * Attempts are immediate: there is NO delay or backoff between them. This
   * fits failures that clear on a same-instant re-run (optimistic-concurrency
   * conflicts, transient locks/races); for failures that only clear after a
   * wait (network timeouts, upstream 5xx, rate limiting) route the node's
   * error port to a Timer/Delay node instead — see RetryableExceptionInterface.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job being executed; carries the retry budget (max_retries) and
   *   counter (retry_count).
   * @param callable():\Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionResult $runNode
   *   Thunk that invokes the node runtime and returns its result. Supplied by
   *   the caller so each orchestrator keeps its own executeNode argument shape
   *   (e.g. StateGraph passes a tool collection and a state injector).
   *
   * @return \Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionResult
   *   The successful result, or the final error result once retries are
   *   exhausted (the caller turns an error result into a failed job).
   */
  protected function executeNodeWithRetry(FlowDropJobInterface $job, callable $runNode): NodeExecutionResult {
    while (TRUE) {
      $result = $runNode();
      $output = $result->getOutput();

      // Stop on success, on a non-retryable failure, or when out of budget.
      if (
        !$output->isError()
        || $output->getMetadata('error_retryable') !== TRUE
        || !$job->canRetry()
      ) {
        return $result;
      }

      $job->incrementRetryCount();
      $this->jobStorage->save($job);
      $this->logger->info(
        "Retrying node @node (retry @n of @max) after error: @error",
        [
          "@node" => $job->getNodeId(),
          "@n" => $job->getRetryCount(),
          "@max" => $job->getMaxRetries(),
          "@error" => $output->getErrorMessage() ?? '',
        ]
      );
    }
  }

  /**
   * Polls for inward Cancel/Pause signals on the pipeline.
   *
   * Subclasses call this between job iterations. Dispatches a
   * {@see PipelineSignalPollEvent} which the flowdrop_interrupt subscriber
   * answers with any pending inward signal. Returns an OrchestrationResponse
   * if the pipeline should stop (signal attached); NULL to continue.
   *
   * For Cancel: marks pipeline cancelled, dispatches ExecutionCancelledEvent
   * plus a PipelineCompletedEvent carrying CANCELLED (cancellation is a
   * terminal outcome and is announced like every other one), and returns a
   * cancelled response. Pending outward interrupts on the pipeline were
   * already cancelled by the subscriber before it attached.
   *
   * For Pause: marks pipeline paused, dispatches ExecutionPausedEvent,
   * returns a paused response. The signal itself stays pending — resolving
   * it later resumes the pipeline through the standard InterruptResolved path.
   */
  protected function pollPipelineSignal(
    FlowDropPipelineRuntimeInterface $pipeline,
    string $executionId,
    float $startTime,
  ): ?OrchestrationResponse {
    $pipelineId = (string) ($pipeline->id() ?? '');
    if ($pipelineId === '') {
      return NULL;
    }
    $workflow = $pipeline->getWorkflow();
    $workflowId = $workflow !== NULL ? (string) ($workflow->id() ?? '') : '';

    $event = new PipelineSignalPollEvent(
      pipelineId: $pipelineId,
      executionId: $executionId,
      workflowId: $workflowId,
    );
    $this->eventDispatcher->dispatch($event, PipelineSignalPollEvent::NAME);

    $signal = $event->getSignal();
    if ($signal === NULL) {
      return NULL;
    }

    return match ($signal['action']) {
      PipelineSignalPollEvent::ACTION_CANCEL => $this->applyCancelSignal(
        $pipeline, $executionId, $workflowId, $startTime, $signal,
      ),
      PipelineSignalPollEvent::ACTION_PAUSE => $this->applyPauseSignal(
        $pipeline, $executionId, $workflowId, $startTime, $signal,
      ),
      default => NULL,
    };
  }

  /**
   * Marks the pipeline cancelled and builds the OrchestrationResponse.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline runtime entity to cancel.
   * @param string $executionId
   *   The execution identifier.
   * @param string $workflowId
   *   The owning workflow identifier.
   * @param float $startTime
   *   The execution start time, used to compute total duration.
   * @param array{action: string, signal_id: string, reason: ?string, initiator_uid: ?int} $signal
   *   The incoming cancel signal payload.
   */
  private function applyCancelSignal(
    FlowDropPipelineRuntimeInterface $pipeline,
    string $executionId,
    string $workflowId,
    float $startTime,
    array $signal,
  ): OrchestrationResponse {
    $executionTimeUs = (int) round((microtime(TRUE) - $startTime) * 1000000);

    $pipeline->markAsCancelled();
    $context = $pipeline->getExecutionContext();
    $context['execution_time_us'] = $executionTimeUs;
    $pipeline->setExecutionContext($context);
    $this->getPipelineStorage()->save($pipeline);

    $this->logger->info('Pipeline @pipeline cancelled by signal @signal (reason: @reason)', [
      '@pipeline' => $pipeline->id(),
      '@signal' => $signal['signal_id'],
      '@reason' => $signal['reason'] ?? '(none)',
    ]);

    $this->eventDispatcher->dispatch(
      new ExecutionCancelledEvent(
        executionId: $executionId,
        workflowId: $workflowId,
        pipelineId: (string) ($pipeline->id() ?? ''),
        signalId: $signal['signal_id'],
        reason: $signal['reason'],
        initiatorUid: $signal['initiator_uid'],
      ),
      ExecutionCancelledEvent::NAME,
    );

    // Cancellation is a terminal outcome; announce it like completion and
    // failure so subscribers (session status notices, sub-workflow
    // completion sentinels) see the run end instead of it going silent.
    $this->eventDispatcher->dispatch(
      new PipelineCompletedEvent(
        $context,
        $executionId,
        PipelineStatus::Cancelled->value,
        $executionTimeUs,
        (string) ($pipeline->id() ?? ''),
      ),
      PipelineCompletedEvent::NAME,
    );

    return new OrchestrationResponse(
      executionId: $executionId,
      status: WorkflowSnapshot::STATUS_CANCELLED,
      results: [],
      executionTime: microtime(TRUE) - $startTime,
      metadata: [
        'orchestrator_type' => $this->getType(),
        'signal_id' => $signal['signal_id'],
        'reason' => $signal['reason'],
      ],
    );
  }

  /**
   * Marks the pipeline paused and builds the OrchestrationResponse.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline runtime entity to pause.
   * @param string $executionId
   *   The execution identifier.
   * @param string $workflowId
   *   The owning workflow identifier.
   * @param float $startTime
   *   The execution start time, used to compute total duration.
   * @param array{action: string, signal_id: string, reason: ?string, initiator_uid: ?int} $signal
   *   The incoming pause signal payload.
   */
  private function applyPauseSignal(
    FlowDropPipelineRuntimeInterface $pipeline,
    string $executionId,
    string $workflowId,
    float $startTime,
    array $signal,
  ): OrchestrationResponse {
    $pipeline->pause();
    $this->getPipelineStorage()->save($pipeline);

    $this->logger->info('Pipeline @pipeline paused by signal @signal (reason: @reason)', [
      '@pipeline' => $pipeline->id(),
      '@signal' => $signal['signal_id'],
      '@reason' => $signal['reason'] ?? '(none)',
    ]);

    $this->eventDispatcher->dispatch(
      new ExecutionPausedEvent(
        executionId: $executionId,
        workflowId: $workflowId,
        pipelineId: (string) ($pipeline->id() ?? ''),
        signalId: $signal['signal_id'],
        reason: $signal['reason'],
        initiatorUid: $signal['initiator_uid'],
      ),
      ExecutionPausedEvent::NAME,
    );

    return new OrchestrationResponse(
      executionId: $executionId,
      status: WorkflowSnapshot::STATUS_PAUSED,
      results: [],
      executionTime: microtime(TRUE) - $startTime,
      metadata: [
        'orchestrator_type' => $this->getType(),
        'signal_id' => $signal['signal_id'],
        'reason' => $signal['reason'],
      ],
    );
  }

  /**
   * Returns the interrupt UUID from a caught exception, or empty string.
   *
   * For legacy InterruptRequiredException the entity lives on the exception
   * and we read it via getInterrupt()->uuid(). For descriptor-shape, the
   * entity lives on the dispatched JobInterruptCaughtEvent — by the time
   * the orchestrator catch runs, the subscriber has already persisted the
   * entity AND called markAsInterrupted on the job, so the job's
   * metadata.interrupt_id is the authoritative source.
   *
   * This helper is only used when the job is NOT already marked — which
   * only happens for legacy-shape exceptions in pipeline-based orchestrators.
   */
  protected function getInterruptIdFromException(InterruptExceptionInterface $e): string {
    if ($e instanceof InterruptEntityCarrierInterface) {
      $entity = $e->getPersistedInterrupt();
      if ($entity !== NULL) {
        return $entity->getInterruptId();
      }
    }
    // Stateless orchestrator path or non-interrupt-module exception: fall
    // back to the interface method. May throw for descriptor-shape — caller
    // shouldn't reach here in that case.
    return $e->getInterruptId();
  }

  /**
   * Resolves the persisted interrupt entity for a caught interrupt.
   *
   * Entity-shape exceptions carry the entity directly. Message-shape
   * exceptions have been persisted by JobInterruptCaughtSubscriber before
   * reaching the orchestrate-level catch, and the resulting interrupt UUID
   * is stamped on the most-recently-interrupted job. Use that to load the
   * entity so callers can hand it to
   * {@see InterruptHandlingTrait::handleInterruptException()} — without
   * this lookup the response metadata would lack the `interrupt.id`
   * field that downstream callers like SessionExecutionService read.
   *
   * Returns NULL when no entity can be resolved (e.g. flowdrop_interrupt
   * not installed, or stateless orchestrator path).
   */
  protected function resolvePersistedInterrupt(
    InterruptExceptionInterface $e,
    ?FlowDropPipelineRuntimeInterface $pipeline,
  ): ?PersistedInterruptInterface {
    if ($e instanceof InterruptEntityCarrierInterface) {
      $entity = $e->getPersistedInterrupt();
      if ($entity !== NULL) {
        return $entity;
      }
    }
    if ($pipeline === NULL) {
      return NULL;
    }
    // Find the most recently interrupted job on this pipeline and load its
    // persisted interrupt entity.
    $latestId = NULL;
    foreach ($pipeline->getJobsByStatus(JobStatus::Interrupted->value) as $job) {
      if (!method_exists($job, 'getMetadata') || !method_exists($job, 'id')) {
        continue;
      }
      $rawInterruptId = $job->getMetadata()['interrupt_id'] ?? '';
      $interruptId = is_scalar($rawInterruptId) ? (string) $rawInterruptId : '';
      if ($interruptId === '') {
        continue;
      }
      // getJobsByStatus order isn't guaranteed across storages; pick the
      // last-touched job by id (largest id = newest).
      if ($latestId === NULL || (int) $job->id() > $latestId['job_id']) {
        $latestId = ['job_id' => (int) $job->id(), 'uuid' => $interruptId];
      }
    }
    if ($latestId === NULL) {
      return NULL;
    }
    try {
      // Static service locator is used deliberately here: this defensive
      // fallback runs only for message-shape interrupts that bubble up
      // without being attached to the exception. Injecting
      // EntityTypeManager would ripple through every orchestrator
      // subclass + service definition for what is purely a degraded path.
      // @phpstan-ignore-next-line globalDrupalDependencyInjection.useDependencyInjection
      $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_interrupt');
      $matches = $storage->loadByProperties(['uuid' => $latestId['uuid']]);
      $entity = $matches !== [] ? reset($matches) : NULL;
      return $entity instanceof PersistedInterruptInterface ? $entity : NULL;
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  /**
   * Dispatches the JobCompletedEvent for a job.
   *
   * Centralises the dispatch call so subclasses don't duplicate it.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job entity after execution.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline this job belongs to.
   * @param string $executionId
   *   The execution ID for this pipeline run.
   */
  protected function dispatchJobCompleted(FlowDropJobInterface $job, FlowDropPipelineRuntimeInterface $pipeline, string $executionId = ''): void {
    $event = new JobCompletedEvent($job, $pipeline->getExecutionContext(), $executionId);
    $this->eventDispatcher->dispatch($event, JobCompletedEvent::NAME);
    // Alongside, never instead of, the global event: a per-run observer
    // registered by a waited session turn (see JobObserverRegistryInterface).
    $this->observerRegistry?->notify($event);
  }

  /**
   * Builds runtime input data for a job from upstream completed jobs.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job to build input data for.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline.
   *
   * @return array<string, mixed>
   *   Runtime input data mapped by port names.
   */
  protected function buildRuntimeInputData(
    FlowDropJobInterface $job,
    FlowDropPipelineRuntimeInterface $pipeline,
  ): array {
    $runtimeData = [];
    $metadata = $job->getMetadata();
    $rawIncoming = $metadata["incoming_edges"] ?? [];
    /** @var list<array<string, mixed>> $incomingEdges */
    $incomingEdges = is_array($rawIncoming) ? array_values(array_filter($rawIncoming, 'is_array')) : [];

    // Build map of completed jobs.
    $completedJobs = $pipeline->getJobsByStatus(JobStatus::Completed->value);
    $completedJobsMap = [];
    $executionOrderMap = [];
    foreach ($completedJobs as $completedJob) {
      $completedJobsMap[$completedJob->getNodeId()] = $completedJob;
      $jobMetadata = $completedJob->getMetadata();
      $order = $jobMetadata["execution_order"] ?? 0;
      if ($order > 0) {
        $executionOrderMap[$completedJob->getNodeId()] = $order;
      }
    }

    // Build map of "handled failures": FAILED jobs that routed their error
    // down an error edge. An error handler reads its source's error payload
    // from here, since a routed-failure source is never in completedJobsMap.
    $errorRoutedMap = $this->buildErrorRoutedMap($pipeline);

    // Convert to typed edges once, then sort by execution order (latest first).
    $edges = array_map(
      static fn (array $rawEdge): ExecutionEdge => ExecutionEdge::fromMetadata($rawEdge),
      $incomingEdges,
    );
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

    // Track port sources for conflict detection.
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

      $sourcePortName = $this->extractPortName($edge->getSourceHandle(), "output");
      $targetPortName = $this->extractPortName($edge->getTargetHandle(), "input");

      // Presence = array_key_exists, never isset(): an explicit NULL emitted
      // on the wire is a real value and must reach the parameter resolver
      // (spec-registry CFG-7).
      if ($sourcePortName !== NULL && $targetPortName !== NULL && array_key_exists($sourcePortName, $sourceOutput)) {
        // Last-executor-wins: edges are sorted latest-execution-order first, so
        // the first value written to a port comes from the most recently
        // executed source. Keep it and ignore earlier-executed sources
        // targeting the same port — one value per port, never an array.
        if (isset($portSources[$targetPortName])) {
          $this->logger->warning(
            "Multiple sources target port '@port' on job '@job'; keeping value " .
            "from latest executor '@kept', ignoring '@ignored'.",
            [
              "@port" => $targetPortName,
              "@job" => $job->id(),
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
   * Builds a map of nodes whose failure was routed down an error edge.
   *
   * A "handled failure" is a job marked FAILED carrying the `error_routed`
   * metadata flag; its `error` output is the payload an error handler reads.
   * Keyed by node ID, newest job wins (loop iterations re-run a node).
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline.
   *
   * @return array<string, \Drupal\flowdrop_job\FlowDropJobInterface>
   *   Map of node ID to its newest FAILED+`error_routed` job.
   */
  protected function buildErrorRoutedMap(FlowDropPipelineRuntimeInterface $pipeline): array {
    $map = [];
    foreach ($pipeline->getJobsByStatus(JobStatus::Failed->value) as $job) {
      if (($job->getMetadata()["error_routed"] ?? FALSE) !== TRUE) {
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
   * Maps a routed error payload onto an error handler's target input port.
   *
   * The source node emits its error on the reserved `error` output port; the
   * handler receives that payload on whatever input port the error edge lands
   * on. Honours the same last-executor-wins guard as data edges.
   *
   * @param \Drupal\flowdrop\DTO\ExecutionEdge $edge
   *   The incoming error edge (job-metadata execution record).
   * @param array<string, \Drupal\flowdrop_job\FlowDropJobInterface> $errorRoutedMap
   *   Map of node IDs to their FAILED+`error_routed` job.
   * @param array<string, mixed> $runtimeData
   *   The runtime input data being assembled (by reference).
   * @param array<string, string> $portSources
   *   Map of target port to the source already written there (by reference).
   */
  protected function mapErrorEdgeInput(
    ExecutionEdge $edge,
    array $errorRoutedMap,
    array &$runtimeData,
    array &$portSources,
  ): void {
    $sourceNodeId = $edge->getSource();
    if (!isset($errorRoutedMap[$sourceNodeId])) {
      return;
    }
    $payload = $errorRoutedMap[$sourceNodeId]->getOutputData()["error"] ?? NULL;
    if ($payload === NULL) {
      return;
    }
    $targetPortName = $this->extractPortName($edge->getTargetHandle(), "input");
    if ($targetPortName === NULL) {
      return;
    }
    if (isset($portSources[$targetPortName])) {
      $this->logger->warning(
        "Multiple sources target port '@port'; keeping value from latest " .
        "executor '@kept', ignoring error source '@ignored'.",
        [
          "@port" => $targetPortName,
          "@kept" => $portSources[$targetPortName],
          "@ignored" => $sourceNodeId,
        ]
      );
      return;
    }
    $runtimeData[$targetPortName] = $payload;
    $portSources[$targetPortName] = $sourceNodeId;
  }

  /**
   * Whether a job's node has an outgoing error edge.
   *
   * An error edge ("{nodeId}-output-error" → handler) means the workflow
   * author declared an alternate path for this node's failure. Read from the
   * job's stored outgoing edges (job-metadata shape).
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job to check.
   *
   * @return bool
   *   TRUE when at least one outgoing edge emits from the error port.
   */
  protected function nodeHasErrorEdge(FlowDropJobInterface $job): bool {
    $outgoing = $job->getMetadata()["outgoing_edges"] ?? [];
    if (!is_array($outgoing)) {
      return FALSE;
    }
    foreach ($outgoing as $edge) {
      if (is_array($edge) && EdgePortClassifier::isErrorEdge(ExecutionEdge::fromMetadata(self::stringKeyed($edge)))) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Routes a node's terminal failure down its error edge.
   *
   * Marks the job FAILED + `error_routed` (the "handled failure" state) and
   * emits the failure payload on the reserved `error` output port. The job is
   * FAILED — not COMPLETED — so its success-path successors never become ready
   * and are skipped; only an error edge is satisfied by an `error_routed` job
   * (see JobGenerationService::areJobDependenciesMet). The run continues so the
   * error handler executes; the pipeline still ends COMPLETED unless an
   * *unhandled* failure occurs elsewhere ({@see hasUnhandledFailedJobs()}).
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The failing job.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline.
   * @param \Drupal\flowdrop\DTO\OutputInterface $output
   *   The error-status output the node produced.
   * @param float $executionTime
   *   The node's execution time, stamped for last-executor-wins ordering.
   * @param string $executionId
   *   The execution ID.
   *
   * @return array<string, mixed>
   *   The routed error output ({error: {...}}) the job now carries.
   */
  protected function routeNodeError(
    FlowDropJobInterface $job,
    FlowDropPipelineRuntimeInterface $pipeline,
    OutputInterface $output,
    float $executionTime,
    string $executionId,
  ): array {
    return $this->routeJobFailure(
      $job,
      $pipeline,
      $this->buildErrorEdgePayload($output, $job->getNodeId()),
      $executionTime,
      $executionId,
    );
  }

  /**
   * Marks a job FAILED + `error_routed` and emits its error payload.
   *
   * The metadata-writing core of {@see routeNodeError()}, extracted so the
   * scheduler-side verdict can reach it without a second implementation of
   * failure routing. That verdict — a data port inside a loop that can no
   * longer be filled in the round the consumer is waiting for — is reached for
   * a job that never ran, so it has an Output to build a payload from only in
   * the sense that it synthesises one; everything below the payload is
   * identical for both paths, and duplicating it is how the two would drift.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The failing job.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline.
   * @param array<string, mixed> $payload
   *   The error-edge payload, as {@see buildErrorEdgePayload()} shapes it.
   * @param float $executionTime
   *   The node's execution time, stamped for last-executor-wins ordering.
   *   `0.0` for a job that never ran.
   * @param string $executionId
   *   The execution ID.
   *
   * @return array<string, mixed>
   *   The routed error output ({error: {...}}) the job now carries.
   */
  protected function routeJobFailure(
    FlowDropJobInterface $job,
    FlowDropPipelineRuntimeInterface $pipeline,
    array $payload,
    float $executionTime,
    string $executionId,
  ): array {
    $errorOutput = ["error" => $payload];
    $message = is_scalar($payload["message"] ?? NULL)
      ? (string) $payload["message"]
      : "Node {$job->getNodeId()} reported an error";

    $job->markAsFailed($message);
    $job->setOutputData($errorOutput);
    $metadata = $job->getMetadata();
    $metadata["error_routed"] = TRUE;
    $job->setMetadata($metadata);

    // Stamp execution order so a downstream handler resolves this source
    // last-executor-wins, consistent with completed jobs.
    $this->updateJobExecutionMetadata($job, $pipeline, $executionTime);
    $this->jobStorage->save($job);

    // JobCompletedEvent is the generic "job finished" signal — fired for both
    // completed and failed jobs (see the event's docblock and the unhandled-
    // failure catch path in executeJob, which dispatches it after
    // markAsFailed). Subscribers discriminate on $job->getStatus(); this job
    // is FAILED + error_routed. Dispatching here keeps a routed failure on the
    // same per-node-result channel as every other terminal job.
    $this->dispatchJobCompleted($job, $pipeline, $executionId);

    $this->logger->info("Job @job_id failed and routed its error down the error edge: @message", [
      "@job_id" => $job->id(),
      "@message" => $message,
    ]);

    return $errorOutput;
  }

  /**
   * Reaches the verdict on jobs whose data port can never be filled.
   *
   * Clause 2 of the per-iteration staleness barrier. Clause 1 stops a
   * round-behind source satisfying a data edge; without this, a consumer whose
   * only in-loop source was routed away from by a gateway waits for a round-N
   * value that has no producer left, until the run's budget pause and a vague
   * paused_reason. {@see JobGenerationService::getUnsatisfiableJobs()} owns the
   * test — it has the readiness state and the loop-extent snapshot — and this
   * owns the verdict, because marking a job FAILED lives here and
   * flowdrop_pipeline cannot call up into flowdrop_runtime.
   *
   * The verdict is a job failure like any other, so it is handled like any
   * other: routed down an error edge when the author wired one, and left
   * unhandled (failing the run) when they did not. That symmetry is the whole
   * reason the verdict is routed rather than taken in the scheduler — an
   * unfillable port must be catchable by an error edge exactly as a node's own
   * failure is.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline.
   * @param string $executionId
   *   The execution ID. The job never ran, so it has no execution id of its
   *   own; the pipeline's is stamped in its place, alongside an execution time
   *   of 0.0.
   *
   * @return int
   *   How many jobs were failed. A non-zero count means readiness must be
   *   re-evaluated: a routed failure can satisfy a waiting error handler.
   */
  protected function failUnsatisfiableJobs(
    FlowDropPipelineRuntimeInterface $pipeline,
    string $executionId,
  ): int {
    $verdicts = $this->jobGenerationService->getUnsatisfiableJobs($pipeline);

    foreach ($verdicts as $verdict) {
      $job = $verdict["job"];
      $payload = [
        "message" => $verdict["reason"],
        "code" => "unsatisfiable_port",
        "node_id" => $job->getNodeId(),
        "retryable" => FALSE,
      ];

      if ($this->nodeHasErrorEdge($job)) {
        $this->routeJobFailure($job, $pipeline, $payload, 0.0, $executionId);
        continue;
      }

      // No error edge: an unhandled failure, exactly as an error-status Output
      // from a node with no error edge is. hasUnhandledFailedJobs() then fails
      // the run, which is the "neither wired" outcome — the author expressed
      // neither a fallback on the port nor a handler for the failure.
      $this->updateJobExecutionMetadata($job, $pipeline, 0.0);
      $this->failureRecorder->markFailed($job, fn () => $this->jobStorage->save($job), $payload["message"]);
      $this->dispatchJobCompleted($job, $pipeline, $executionId);

      $this->logger->error("Job @job_id failed: @message", [
        "@job_id" => $job->id(),
        "@message" => $payload["message"],
        "@execution_id" => $executionId,
      ]);
    }

    return count($verdicts);
  }

  /**
   * Whether the pipeline has a FAILED job whose failure was NOT routed.
   *
   * A node that failed and routed its error down an error edge is FAILED but
   * `error_routed` — a handled failure that must not fail the whole run.
   * Distinguishes "an error handler took over" from "the run blew up", which
   * {@see FlowDropPipelineRuntimeInterface::hasFailedJobs()} cannot.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline.
   *
   * @return bool
   *   TRUE when at least one FAILED job lacks the `error_routed` flag.
   */
  protected function hasUnhandledFailedJobs(FlowDropPipelineRuntimeInterface $pipeline): bool {
    foreach ($pipeline->getJobsByStatus(JobStatus::Failed->value) as $job) {
      if (($job->getMetadata()["error_routed"] ?? FALSE) !== TRUE) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Builds node execution context.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job being executed.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline.
   *
   * @return \Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext
   *   The execution context.
   */
  protected function buildNodeExecutionContext(
    FlowDropJobInterface $job,
    FlowDropPipelineRuntimeInterface $pipeline,
  ): NodeExecutionContext {
    $workflow = $pipeline->getWorkflow();
    // Entity ids are int|string|null on the interface; the context wants
    // strings, and an unsaved entity contributes an empty id.
    $workflowId = (string) $workflow?->id();
    $pipelineId = (string) $pipeline->id();

    $metadata = [
      "job_id" => $job->id(),
      "node_id" => $job->getNodeId(),
    ];

    // Include session_id for interrupt handling. The session bag is read
    // from the `session` key, or the pre-2.x `playground` key.
    $session = SessionContext::bag($pipeline->getExecutionContext());
    if (is_array($session) && isset($session["session_id"])) {
      $metadata["session_id"] = $session["session_id"];
    }
    if (is_array($session) && isset($session["user_id"])) {
      $metadata["user_id"] = $session["user_id"];
    }

    return new NodeExecutionContext(
      workflowId: $workflowId,
      pipelineId: $pipelineId,
      initialData: $pipeline->getInputData(),
      metadata: $metadata
    );
  }

  /**
   * Updates job execution metadata after successful execution.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline.
   * @param float $executionTime
   *   The execution time in seconds.
   */
  protected function updateJobExecutionMetadata(
    FlowDropJobInterface $job,
    FlowDropPipelineRuntimeInterface $pipeline,
    float $executionTime,
  ): void {
    // Calculate execution order.
    $allJobs = $pipeline->getJobs();
    $maxOrder = 0;
    foreach ($allJobs as $otherJob) {
      $otherMetadata = $otherJob->getMetadata();
      $otherOrder = $otherMetadata["execution_order"] ?? 0;
      $maxOrder = max($maxOrder, is_numeric($otherOrder) ? (int) $otherOrder : 0);
    }

    $jobMetadata = $job->getMetadata();
    $jobMetadata["execution_order"] = $maxOrder + 1;
    $jobMetadata["execution_time_us"] = (int) round($executionTime * 1000000);
    $job->setMetadata($jobMetadata);
  }

  /**
   * Generates a WorkflowSnapshot from pipeline state.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline.
   * @param string $executionId
   *   The execution ID.
   * @param string $status
   *   The snapshot status.
   *
   * @return \Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot|null
   *   The snapshot, or NULL if state manager is unavailable.
   */
  protected function generateSnapshotFromPipeline(
    FlowDropPipelineRuntimeInterface $pipeline,
    string $executionId,
    string $status,
  ): ?WorkflowSnapshot {
    if ($this->workflowStateManager === NULL) {
      return NULL;
    }

    try {
      $workflow = $pipeline->getWorkflow();
      $rawWorkflowId = $workflow?->id();
      $workflowId = $rawWorkflowId !== NULL ? (string) $rawWorkflowId : "unknown";
      $workflowVersion = "";

      if ($workflow !== NULL) {
        $workflowVersion = $this->workflowStateManager->computeWorkflowVersion([
          "nodes" => $workflow->getNodes(),
          "edges" => $workflow->getEdges(),
        ]);
      }

      $nodeStates = [];
      foreach ($pipeline->getJobs() as $job) {
        $nodeStates[$job->getNodeId()] = $this->createNodeSnapshotFromJob($job);
      }

      return new WorkflowSnapshot(
        workflowId: $workflowId,
        workflowVersion: $workflowVersion,
        executionId: $executionId,
        status: $status,
        nodeStates: $nodeStates,
        initialInput: $pipeline->getInputData(),
        metadata: [
          "orchestrator_type" => $this->getType(),
          "pipeline_id" => $pipeline->id(),
        ],
        createdAt: time(),
        updatedAt: time(),
      );
    }
    catch (\Exception $e) {
      $this->logger->error("Failed to generate snapshot: @error", [
        "@error" => $e->getMessage(),
      ]);
      return NULL;
    }
  }

  /**
   * Creates a NodeSnapshot from a job.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job.
   *
   * @return \Drupal\flowdrop_orchestration\DTO\Snapshot\NodeSnapshot
   *   The node snapshot.
   */
  protected function createNodeSnapshotFromJob(FlowDropJobInterface $job): NodeSnapshot {
    $jobStatus = $job->getStatus();
    $jobMetadata = $job->getMetadata();

    $nodeStatus = match ($jobStatus) {
      JobStatus::Idle->value => NodeSnapshot::STATUS_IDLE,
      JobStatus::Pending->value => NodeSnapshot::STATUS_PENDING,
      JobStatus::Running->value => NodeSnapshot::STATUS_RUNNING,
      JobStatus::Completed->value => NodeSnapshot::STATUS_COMPLETED,
      JobStatus::Failed->value => NodeSnapshot::STATUS_FAILED,
      JobStatus::Skipped->value, JobStatus::Cancelled->value => NodeSnapshot::STATUS_SKIPPED,
      JobStatus::Interrupted->value => NodeSnapshot::STATUS_INTERRUPTED,
      default => NodeSnapshot::STATUS_IDLE,
    };

    $nodeMetadata = ["job_id" => $job->id()];
    // A job skipped for want of an input (CFG-21) records the skip the way
    // the direct sync path does: BR-7's reason, with the finer cause and the
    // parameter beside it.
    if ($jobStatus === JobStatus::Skipped->value
        && ($jobMetadata[NodeExecutionResult::SKIP_REASON_KEY] ?? NULL) === NodeExecutionResult::SKIP_REASON_INPUT_MISSING) {
      $nodeMetadata["skip_reason"] = NodeExecutionResult::SKIP_REASON_BRANCH_NOT_ACTIVE;
      $nodeMetadata[NodeExecutionResult::SKIP_CAUSE_KEY] = NodeExecutionResult::SKIP_REASON_INPUT_MISSING;
      $parameter = $jobMetadata[NodeExecutionResult::SKIP_PARAMETER_KEY] ?? NULL;
      if (is_string($parameter) && $parameter !== '') {
        $nodeMetadata[NodeExecutionResult::SKIP_PARAMETER_KEY] = $parameter;
      }
    }

    return new NodeSnapshot(
      nodeId: $job->getNodeId(),
      status: $nodeStatus,
      output: $jobStatus === JobStatus::Completed->value ? $job->getOutputData() : NULL,
      error: $jobStatus === JobStatus::Failed->value ? $job->getErrorMessage() : NULL,
      injected: (bool) ($jobMetadata["injected"] ?? FALSE),
      executionOrder: is_numeric($jobMetadata["execution_order"] ?? 0) ? (int) ($jobMetadata["execution_order"] ?? 0) : 0,
      metadata: $nodeMetadata,
    );
  }

  /**
   * Dispatches an event.
   *
   * @param string $eventName
   *   The event name.
   * @param mixed $subject
   *   The event subject.
   * @param array<string, mixed> $context
   *   Additional context.
   */
  protected function dispatchEvent(string $eventName, mixed $subject, array $context = []): void {
    $this->eventDispatcher->dispatch(
      new GenericEvent($subject, $context),
      $eventName
    );
  }

  // =========================================================================
  // Trait accessor implementations
  // =========================================================================

  /**
   * {@inheritdoc}
   */
  protected function getJobSkippingLogger(): LoggerInterface {
    return $this->logger;
  }

  /**
   * {@inheritdoc}
   */
  protected function getJobSkippingStorage(): JobStorageInterface {
    return $this->jobStorage;
  }

}
