<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Service\Orchestrator;

use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Queue\QueueFactory;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_pipeline\Constants\ExecutionContextKeys;
use Drupal\flowdrop_pipeline\Constants\PausedReason;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_pipeline\Service\FailureRecorderInterface;
use Drupal\flowdrop_pipeline\Service\JobGenerationService;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationResponse;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_runtime\Exception\OrchestrationException;
use Drupal\flowdrop_runtime\Service\Observer\JobObserverRegistryInterface;
use Drupal\flowdrop_runtime\Service\RealTime\RealTimeManagerInterface;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeServiceInterface;
use Drupal\flowdrop_runtime\Service\Storage\JobStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface;
use Drupal\flowdrop_runtime\Service\WorkflowState\WorkflowStateManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Asynchronous workflow orchestrator with queue-based execution.
 *
 * This orchestrator provides pipeline and job management through Drupal's
 * queue system, enabling background processing and scalable execution.
 * Actual job execution is delegated to SynchronousPipelineOrchestrator.
 *
 * @internal This class is not part of the public API and may change without notice.
 *
 * @see \Drupal\flowdrop_runtime\Service\Orchestrator\AbstractOrchestratorBase
 */
class AsynchronousOrchestrator extends AbstractOrchestratorBase {

  /**
   * Lifetime of the execution claim, in seconds.
   *
   * Comfortably above `executePipeline()`'s own 30s budget so a healthy run
   * never has its claim expire under it, and short enough that a worker
   * killed mid-run frees the pipeline within a cron cycle rather than
   * wedging it until someone intervenes.
   */
  protected const EXECUTION_CLAIM_SECONDS = 120.0;

  /**
   * Lifetime of the start claim, in seconds.
   *
   * The start path is a status write and an enqueue, nothing slow.
   */
  protected const START_CLAIM_SECONDS = 30.0;

  /**
   * Seconds a refused execution item waits before it is offered again.
   */
  protected const CLAIM_RETRY_SECONDS = 30;

  /**
   * Prefix of the per-run execution claim's lock name.
   *
   * Every executor of a run (the queue worker, the inline resume of a budget
   * pause) takes the lock named by this prefix plus the pipeline id.
   */
  public const CLAIM_PREFIX = "flowdrop_pipeline_execution_";

  /**
   * Constructs a new AsynchronousOrchestrator.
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
   * @param \Drupal\Core\Queue\QueueFactory $queueFactory
   *   The queue factory.
   * @param \Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousPipelineOrchestrator $synchronousPipelineOrchestrator
   *   The synchronous pipeline orchestrator for job execution.
   * @param \Drupal\Core\Lock\LockBackendInterface $lock
   *   The lock backend the execution claim is taken against (ORC-14).
   * @param \Drupal\flowdrop_runtime\Service\WorkflowState\WorkflowStateManagerInterface|null $workflowStateManager
   *   The workflow state manager (optional).
   * @param \Drupal\flowdrop_runtime\Service\RealTime\RealTimeManagerInterface|null $realTimeManager
   *   The real-time manager (optional).
   * @param \Drupal\flowdrop_runtime\Service\Observer\JobObserverRegistryInterface|null $observerRegistry
   *   The request-scoped job-completion observer registry (optional).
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
    protected readonly QueueFactory $queueFactory,
    protected readonly SynchronousPipelineOrchestrator $synchronousPipelineOrchestrator,
    protected readonly LockBackendInterface $lock,
    ?WorkflowStateManagerInterface $workflowStateManager = NULL,
    ?RealTimeManagerInterface $realTimeManager = NULL,
    ?JobObserverRegistryInterface $observerRegistry = NULL,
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
   * {@inheritdoc}
   */
  public function getType(): string {
    return OrchestratorHelperInterface::ASYNCHRONOUS;
  }

  /**
   * {@inheritdoc}
   */
  public function orchestrate(OrchestrationRequest $request): OrchestrationResponse {
    $execution_id = $request->getPipelineId();
    $workflow_array = $request->getWorkflow();

    // A terminal snapshot describes a finished run (completed, failed or
    // cancelled): there is nothing left to resume, and seeding a new
    // pipeline from it would re-animate a dead run. Refuse it up front,
    // before the try, so the refusal is never re-wrapped.
    $attachedSnapshot = $request->getInitialSnapshot();
    if ($attachedSnapshot !== NULL && $attachedSnapshot->isTerminal()) {
      throw new OrchestrationException(sprintf(
        'Cannot resume from snapshot "%s" (workflow "%s"): its status "%s" is terminal — a finished run is never resumed. Start a fresh run instead.',
        $attachedSnapshot->executionId,
        $request->getWorkflowId(),
        $attachedSnapshot->status,
      ));
    }

    $this->logger->info("Starting asynchronous orchestration", [
      "execution_id" => $execution_id,
      "workflow_id" => $request->getWorkflowId(),
      "has_preloaded_state" => $request->hasPreloadedState(),
    ]);

    try {
      // Create pipeline from workflow using trait.
      $pipeline = $this->createPipelineFromWorkflow(
        $workflow_array,
        $request->getInitialData(),
        $request->getOptions()
      );

      if (!$pipeline) {
        throw new OrchestrationException("Failed to create pipeline from workflow");
      }

      // Generate jobs for the pipeline.
      try {
        $this->jobGenerationService->generateJobs($pipeline);
        $this->logger->info("Generated jobs for pipeline @id", [
          "@id" => $pipeline->id(),
        ]);
      }
      catch (\Exception $e) {
        $this->logger->error("Failed to generate jobs for pipeline @id: @message", [
          "@id" => $pipeline->id(),
          "@message" => $e->getMessage(),
        ]);
        throw new OrchestrationException(
          "Failed to generate jobs for pipeline: " . $e->getMessage(),
          0,
          $e
        );
      }

      // Initialize jobs from snapshot if available.
      $injectedCount = 0;
      if ($request->hasPreloadedState()) {
        $injectedCount = $this->initializeJobsFromSnapshot($pipeline, $request);
        $this->logger->info("Initialized @count jobs from snapshot for pipeline @id", [
          "@count" => $injectedCount,
          "@id" => $pipeline->id(),
        ]);
      }

      // Start pipeline execution.
      $this->startPipeline($pipeline);

      // Return response with pipeline information.
      return new OrchestrationResponse(
        $execution_id,
        "queued",
        [
          "pipeline_id" => $pipeline->id(),
          "status" => $pipeline->getStatus(),
          "job_counts" => $pipeline->calculateJobCounts(),
          "injected_jobs" => $injectedCount,
        ],
        0.0,
        [
          "message" => "Pipeline queued for asynchronous execution",
          "pipeline_id" => $pipeline->id(),
          "has_preloaded_state" => $request->hasPreloadedState(),
          "injected_node_count" => $injectedCount,
        ]
      );
    }
    catch (\Exception $e) {
      $this->logger->error("Asynchronous orchestration failed", [
        "execution_id" => $execution_id,
        "error" => $e->getMessage(),
      ]);

      throw new OrchestrationException(
        "Asynchronous orchestration failed: " . $e->getMessage(),
        0,
        $e
      );
    }
  }

  /**
   * Initializes jobs from a preloaded snapshot.
   *
   * For each completed node in the snapshot, finds the corresponding job
   * and marks it as completed with the injected output data.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline with generated jobs.
   * @param \Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest $request
   *   The orchestration request containing the snapshot.
   *
   * @return int
   *   The number of jobs initialized from the snapshot.
   */
  protected function initializeJobsFromSnapshot(
    FlowDropPipelineRuntimeInterface $pipeline,
    OrchestrationRequest $request,
  ): int {
    $snapshot = $request->getInitialSnapshot();
    if ($snapshot === NULL) {
      return 0;
    }

    $preloadedOutputs = $request->getPreloadedNodeOutputs();
    if (empty($preloadedOutputs)) {
      return 0;
    }

    // Build a map of node ID to job.
    $jobs = $pipeline->getJobs();
    $nodeToJobMap = [];
    foreach ($jobs as $job) {
      $nodeId = $job->getNodeId();
      if ($nodeId !== "") {
        $nodeToJobMap[$nodeId] = $job;
      }
    }

    $injectedCount = 0;

    foreach ($preloadedOutputs as $nodeId => $output) {
      if (!isset($nodeToJobMap[$nodeId])) {
        $this->logger->warning("Snapshot contains completed node @node but no job found", [
          "@node" => $nodeId,
        ]);
        continue;
      }

      $job = $nodeToJobMap[$nodeId];

      // Mark the job as completed with injected data.
      $job->markAsCompleted($output);

      // Add injected metadata to the job.
      $metadata = $job->getMetadata();
      $metadata["injected"] = TRUE;
      $metadata["injected_from_snapshot"] = $snapshot->executionId;
      $metadata["injected_at"] = time();

      $nodeState = $snapshot->getNodeState($nodeId);
      if ($nodeState !== NULL) {
        $metadata["source_execution_order"] = $nodeState->executionOrder;
      }

      $job->setMetadata($metadata);
      $this->jobStorage->save($job);

      // Dispatch event for injected job completion.
      $this->dispatchEvent("flowdrop.job.injected", $job, [
        "pipeline_id" => $pipeline->id(),
        "node_id" => $nodeId,
        "output_data" => $output,
        "injected" => TRUE,
        "source_snapshot" => $snapshot->executionId,
      ]);

      $this->logger->debug("Injected completed state for job @job (node @node)", [
        "@job" => $job->id(),
        "@node" => $nodeId,
      ]);

      $injectedCount++;
    }

    return $injectedCount;
  }

  /**
   * Start a pipeline execution.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline to start.
   *
   * @return bool
   *   TRUE if the pipeline was started successfully.
   */
  public function startPipeline(FlowDropPipelineRuntimeInterface $pipeline): bool {
    // ORC-14: the readiness check, the status write and the enqueue are one
    // claim. Unclaimed, two concurrent starters both read a startable status,
    // both mark it started and both enqueue — the run is delivered twice.
    if (!$this->claimPipeline($pipeline)) {
      $this->logger->info("Pipeline @id is already being started or executed elsewhere; not starting it again.", [
        "@id" => $pipeline->id(),
      ]);
      return FALSE;
    }

    try {
      if (!$pipeline->isReadyToStart()) {
        $this->logger->warning("Pipeline @id is not ready to start (status: @status)", [
          "@id" => $pipeline->id(),
          "@status" => $pipeline->getStatus(),
        ]);
        return FALSE;
      }

      $pipeline->markAsStarted();
      $this->getPipelineStorage()->save($pipeline);

      $jobs = $pipeline->getJobs();
      if (empty($jobs)) {
        throw new \RuntimeException("Pipeline has no jobs. Please generate jobs first.");
      }

      $this->dispatchEvent("flowdrop.pipeline.started", $pipeline);

      $this->logger->info("Pipeline @id started successfully with @job_count jobs", [
        "@id" => $pipeline->id(),
        "@job_count" => count($jobs),
      ]);

      $this->queuePipelineExecution($pipeline);

      return TRUE;
    }
    catch (\Exception $e) {
      $this->logger->error("Failed to start pipeline @id: @message", [
        "@id" => $pipeline->id(),
        "@message" => $e->getMessage(),
      ]);
      return FALSE;
    }
    finally {
      $this->releasePipeline($pipeline);
    }
  }

  /**
   * Claims a pipeline for this process.
   *
   * ORC-14's atomicity primitive. The lock is keyed on the pipeline id, so
   * the claim is per run: unrelated runs never contend, and every path that
   * advances one run's state takes the same name.
   *
   * A claim is deliberately NOT a queue-dedup check. `QueueInterface`
   * exposes no way to ask whether an item for a given payload is
   * outstanding, and reading the `queue` table's serialised payloads would
   * couple this to `DatabaseQueue`'s storage where the reliable and
   * non-database backends share none of it. The property ORC-14 needs is
   * that no unit of work is *executed* twice, and a claim delivers that
   * whether or not the queue delivered the item twice.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline to claim.
   * @param float $seconds
   *   How long the claim is held before it expires on its own.
   *
   * @return bool
   *   TRUE when this process holds the claim.
   */
  protected function claimPipeline(FlowDropPipelineRuntimeInterface $pipeline, float $seconds = self::START_CLAIM_SECONDS): bool {
    return $this->lock->acquire($this->claimName($pipeline), $seconds);
  }

  /**
   * Releases this process's claim on a pipeline.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline to release.
   */
  protected function releasePipeline(FlowDropPipelineRuntimeInterface $pipeline): void {
    $this->lock->release($this->claimName($pipeline));
  }

  /**
   * The lock name a pipeline's execution claim is taken under.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline.
   *
   * @return string
   *   The lock name.
   */
  protected function claimName(FlowDropPipelineRuntimeInterface $pipeline): string {
    return self::CLAIM_PREFIX . $pipeline->id();
  }

  /**
   * Queue pipeline execution.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline to queue.
   */
  protected function queuePipelineExecution(FlowDropPipelineRuntimeInterface $pipeline): void {
    $queue = $this->queueFactory->get("flowdrop_runtime_pipeline_execution");
    $queue->createItem([
      "pipeline_id" => $pipeline->id(),
      "action" => "execute",
      "timestamp" => time(),
    ]);
  }

  /**
   * Execute pipeline (called from queue worker).
   *
   * Uses SynchronousPipelineOrchestrator as the execution engine with
   * configurable limits.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline to execute.
   *
   * @throws \Drupal\Core\Queue\DelayedRequeueException
   *   When another executor holds the run's claim (ORC-14).
   */
  public function executePipeline(FlowDropPipelineRuntimeInterface $pipeline): void {
    // ORC-14: one executor works a given run at a time. A second claimant
    // finds the run taken and does not run it; the item is handed back with
    // a delay rather than consumed, because the holder may be an inline
    // resume that ends up leaving the run paused, and this item is then the
    // only thing that would pick it up.
    if (!$this->claimPipeline($pipeline, self::EXECUTION_CLAIM_SECONDS)) {
      $this->logger->info("Pipeline @id is already being executed elsewhere; delaying this item.", [
        "@id" => $pipeline->id(),
      ]);
      throw new DelayedRequeueException(self::CLAIM_RETRY_SECONDS, sprintf("Pipeline %s is being executed elsewhere.", (string) $pipeline->id()));
    }

    try {
      // The copy this item arrived with was loaded before the claim was
      // taken, so another executor may have moved the run since. Work from
      // the stored run, and leave a finished one alone: completing it again
      // would announce it twice, with empty results.
      $this->getPipelineStorage()->resetCache([(string) $pipeline->id()]);
      $pipeline = $this->getPipelineStorage()->load((string) $pipeline->id()) ?? $pipeline;
      if (in_array($pipeline->getStatus(), PipelineStatus::terminalStatuses(), TRUE)) {
        $this->logger->info("Pipeline @id is already @status; nothing to execute.", [
          "@id" => $pipeline->id(),
          "@status" => $pipeline->getStatus(),
        ]);
        return;
      }

      if ($pipeline->isPaused()) {
        // Only a budget pause (time_budget / max_iterations) auto-resumes:
        // async chunking depends on budget-pause -> re-queue -> resume. A
        // pause WITHOUT a budget reason is a human hold (HITL interrupt or
        // operator Pause signal) and stays paused until an explicit resume
        // re-enters the pipeline through the signal/interrupt machinery.
        $reason = $pipeline->getExecutionContext()[PausedReason::CONTEXT_KEY] ?? NULL;
        if (!in_array($reason, PausedReason::budgetReasons(), TRUE)) {
          $this->logger->info("Pipeline @id is paused without a budget reason (human hold); leaving it paused until an explicit resume.", [
            "@id" => $pipeline->id(),
          ]);
          return;
        }
        $pipeline->resume();
        $this->getPipelineStorage()->save($pipeline);
        $this->logger->info("Resuming budget-paused pipeline @id (reason: @reason)", [
          "@id" => $pipeline->id(),
          "@reason" => $reason,
        ]);
      }

      if (!$pipeline->isRunning()) {
        $this->logger->warning("Pipeline @id is not running (status: @status)", [
          "@id" => $pipeline->id(),
          "@status" => $pipeline->getStatus(),
        ]);
        return;
      }

      $this->runChunk($pipeline);
    }
    catch (\Exception $e) {
      $this->logger->error("Failed to execute pipeline @id: @message", [
        "@id" => $pipeline->id(),
        "@message" => $e->getMessage(),
      ]);
      $this->failPipeline($pipeline, "Pipeline execution failed: " . $e->getMessage());
    }
    finally {
      $this->releasePipeline($pipeline);
    }
  }

  /**
   * Resumes a paused run whose answer arrived while it was claimed.
   *
   * Called from the queue worker for a `resume` item, which the interrupt
   * resolver queues when it could not take the run's claim (ORC-14). The
   * answered job is reset here, under the claim, and the run is resumed
   * when no other question is open. Unlike {@see self::executePipeline()}
   * this lifts a human hold: the item stands for the answer to it. A pending
   * Pause signal is still honoured by the first poll.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline to resume.
   * @param string|null $interruptId
   *   The UUID of the answered interrupt, or NULL for an answer with no job
   *   (a resolved Pause signal).
   * @param int|null $jobId
   *   The job the interrupt was raised by, when known.
   * @param \Drupal\flowdrop_runtime\Service\Orchestrator\PipelineExecutorInterface|null $executor
   *   The executor the run declares, or NULL for the sync loop in chunks.
   *
   * @throws \Drupal\Core\Queue\DelayedRequeueException
   *   When another executor holds the run's claim (ORC-14).
   *
   * @internal
   */
  public function resumePipeline(
    FlowDropPipelineRuntimeInterface $pipeline,
    ?string $interruptId,
    ?int $jobId = NULL,
    ?PipelineExecutorInterface $executor = NULL,
  ): void {
    if (!$this->claimPipeline($pipeline, self::EXECUTION_CLAIM_SECONDS)) {
      $this->logger->info("Pipeline @id is already being executed elsewhere; delaying its resume.", [
        "@id" => $pipeline->id(),
      ]);
      throw new DelayedRequeueException(self::CLAIM_RETRY_SECONDS, sprintf("Pipeline %s is being executed elsewhere.", (string) $pipeline->id()));
    }

    try {
      $pipeline = $this->reloadPipeline($pipeline);
      if (!$pipeline->isPaused()) {
        // Ended, or resumed by someone else since the answer was given.
        $this->logger->info("Pipeline @id is @status, not paused; nothing to resume.", [
          "@id" => $pipeline->id(),
          "@status" => $pipeline->getStatus(),
        ]);
        return;
      }

      if ($interruptId !== NULL && $this->resetAnsweredJob($pipeline, $interruptId, $jobId)) {
        $pipeline = $this->reloadPipeline($pipeline);
      }
      if ($pipeline->hasInterruptedJobs()) {
        $this->logger->info("Pipeline @id still waits on an open question; leaving it paused.", [
          "@id" => $pipeline->id(),
        ]);
        return;
      }

      if ($executor !== NULL && !$executor instanceof SynchronousPipelineOrchestrator) {
        // An engine of its own (StateGraph) resumes a paused run itself.
        $executor->executePipeline($pipeline);
        return;
      }

      $pipeline->resume();
      $this->getPipelineStorage()->save($pipeline);
      $this->logger->info("Resuming pipeline @id after an answer given while it was claimed", [
        "@id" => $pipeline->id(),
      ]);
      $this->runChunk($pipeline);
    }
    catch (\Exception $e) {
      $this->logger->error("Failed to resume pipeline @id: @message", [
        "@id" => $pipeline->id(),
        "@message" => $e->getMessage(),
      ]);
      $this->failPipeline($pipeline, "Pipeline resume failed: " . $e->getMessage());
    }
    finally {
      $this->releasePipeline($pipeline);
    }
  }

  /**
   * Resets the job an answered interrupt was raised by to pending.
   *
   * Keeps `interrupt_id` in the job metadata, so the node finds its resolved
   * interrupt when it runs again instead of asking a second time.
   *
   * @return bool
   *   TRUE when a job was reset.
   */
  protected function resetAnsweredJob(FlowDropPipelineRuntimeInterface $pipeline, string $interruptId, ?int $jobId): bool {
    foreach ($pipeline->getJobs() as $job) {
      if ($job->getStatus() !== JobStatus::Interrupted->value) {
        continue;
      }
      $metadata = $job->getMetadata();
      $stored = $metadata["interrupt_id"] ?? NULL;
      $matches = $stored === $interruptId
        || ($stored === NULL && $jobId !== NULL && (int) $job->id() === $jobId);
      if (!$matches) {
        continue;
      }
      unset($metadata["interrupt_message"]);
      $job->setMetadata($metadata);
      $job->markAsPending();
      $job->save();
      return TRUE;
    }
    return FALSE;
  }

  /**
   * Runs one budgeted chunk of a running pipeline through the sync loop.
   *
   * The caller holds the run's claim.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The running pipeline.
   */
  protected function runChunk(FlowDropPipelineRuntimeInterface $pipeline): void {
    // Use SynchronousPipelineOrchestrator with limits for async execution.
    $maxIterations = 50;
    $maxExecutionTime = 30.0;

    // The previous chunk's continuation is this one; the flag is set again
    // below if this chunk pauses on its budget too.
    $context = $pipeline->getExecutionContext();
    if (isset($context[ExecutionContextKeys::CONTINUATION_QUEUED])) {
      unset($context[ExecutionContextKeys::CONTINUATION_QUEUED]);
      $pipeline->setExecutionContext($context);
    }

    $response = $this->synchronousPipelineOrchestrator->executePipeline(
      $pipeline,
      $maxIterations,
      $maxExecutionTime
    );

    $status = $response->getStatus();

    if (($response->getMetadata()[self::ENDED_ELSEWHERE] ?? FALSE) === TRUE) {
      // Another executor ended the run and announced it; the chunk stopped
      // without saving. Completing it here would announce it again.
      $this->logger->info("Pipeline @id was ended elsewhere (@status); nothing to do.", [
        "@id" => $pipeline->id(),
        "@status" => $status,
      ]);
    }
    elseif ($status === WorkflowSnapshot::STATUS_PAUSED) {
      // Re-queue only budget pauses (the async chunking loop). A pause
      // without a budget reason — an operator Pause signal answered
      // mid-run — holds until an explicit resume; re-queueing it would
      // just bounce off the human-hold gate above.
      $reason = $pipeline->getExecutionContext()[PausedReason::CONTEXT_KEY] ?? NULL;
      if (in_array($reason, PausedReason::budgetReasons(), TRUE)) {
        $this->logger->info("Pipeline @id budget-paused (@reason), queueing for continuation", [
          "@id" => $pipeline->id(),
          "@reason" => $reason,
        ]);
        $this->queuePipelineExecution($pipeline);
        // Record that the queue will pick the run up, so resolving its
        // budget signal does not resume it in the resolving request.
        $context = $pipeline->getExecutionContext();
        $context[ExecutionContextKeys::CONTINUATION_QUEUED] = TRUE;
        $pipeline->setExecutionContext($context);
        $this->getPipelineStorage()->save($pipeline);
      }
      else {
        $this->logger->info("Pipeline @id paused on a human hold; not re-queueing.", [
          "@id" => $pipeline->id(),
        ]);
      }
    }
    elseif ($status === WorkflowSnapshot::STATUS_INTERRUPTED) {
      $metadata = $response->getMetadata();
      $interrupt = is_array($metadata["interrupt"] ?? NULL) ? $metadata["interrupt"] : [];
      $this->logger->info("Pipeline @id interrupted for human-in-the-loop input. Interrupt ID: @interrupt_id", [
        "@id" => $pipeline->id(),
        "@interrupt_id" => $interrupt["interrupt_id"] ?? "unknown",
      ]);

      $this->dispatchEvent("flowdrop.pipeline.interrupted", $pipeline, [
        "response" => $response,
        "interrupt" => $metadata["interrupt"] ?? [],
      ]);
    }
    elseif ($status === WorkflowSnapshot::STATUS_COMPLETED) {
      $this->completePipeline($pipeline, $response->getResults());
    }
    elseif ($status === WorkflowSnapshot::STATUS_FAILED) {
      $this->logger->error("Pipeline @id failed during execution", [
        "@id" => $pipeline->id(),
      ]);
    }
  }

  /**
   * Complete a pipeline.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline to complete.
   * @param array<string, mixed>|null $results
   *   Optional results from execution.
   */
  protected function completePipeline(FlowDropPipelineRuntimeInterface $pipeline, ?array $results = NULL): void {
    try {
      $output_data = $results ?? $this->aggregatePipelineOutput($pipeline);

      $pipeline->markAsCompleted($output_data);
      $this->markRemainingJobsAsSkipped($pipeline);
      $this->getPipelineStorage()->save($pipeline);

      $this->dispatchEvent("flowdrop.pipeline.completed", $pipeline, [
        "output_data" => $output_data,
      ]);

      $this->logger->info("Pipeline @id completed successfully", ["@id" => $pipeline->id()]);
    }
    catch (\Exception $e) {
      $this->logger->error("Failed to complete pipeline @id: @message", [
        "@id" => $pipeline->id(),
        "@message" => $e->getMessage(),
      ]);
    }
  }

  /**
   * Fail a pipeline.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline to fail.
   * @param string $error_message
   *   The error message.
   */
  protected function failPipeline(FlowDropPipelineRuntimeInterface $pipeline, string $error_message = ""): void {
    try {
      $this->markRemainingJobsAsSkipped($pipeline);
      // Fail-safe: the status transition must land even if the message
      // cannot be stored (#3592447).
      $this->failureRecorder->markFailed($pipeline, fn () => $this->getPipelineStorage()->save($pipeline), $error_message);

      $this->dispatchEvent("flowdrop.pipeline.failed", $pipeline, [
        "error_message" => $error_message,
      ]);

      $this->logger->error("Pipeline @id failed: @message", [
        "@id" => $pipeline->id(),
        "@message" => $error_message,
      ]);
    }
    catch (\Exception $e) {
      $this->logger->error("Failed to mark pipeline @id as failed: @message", [
        "@id" => $pipeline->id(),
        "@message" => $e->getMessage(),
      ]);
    }
  }

  /**
   * Aggregate output data from completed jobs.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline to aggregate output for.
   *
   * @return array<string, mixed>
   *   The aggregated output data.
   */
  protected function aggregatePipelineOutput(FlowDropPipelineRuntimeInterface $pipeline): array {
    $output_data = [];
    $completed_jobs = $pipeline->getJobsByStatus(JobStatus::Completed->value);

    foreach ($completed_jobs as $job) {
      $job_output = $job->getOutputData();
      $node_id = $job->getNodeId();

      if (!empty($job_output)) {
        $output_data[$node_id] = $job_output;
      }
    }

    return $output_data;
  }

}
