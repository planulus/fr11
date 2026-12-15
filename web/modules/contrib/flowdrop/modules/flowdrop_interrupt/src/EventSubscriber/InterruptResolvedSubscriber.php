<?php

declare(strict_types=1);

namespace Drupal\flowdrop_interrupt\EventSubscriber;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Event\InterruptResolvedEvent;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Constants\ExecutionContextKeys;
use Drupal\flowdrop_pipeline\Constants\PausedReason;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_runtime\Service\Orchestrator\AsynchronousOrchestrator;
use Drupal\flowdrop_runtime\Service\Orchestrator\PipelineExecutorResolver;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Event subscriber for handling resolved interrupts.
 *
 * When an interrupt is resolved (user provides input), this subscriber:
 * 1. Finds the interrupted job by pipeline and node ID.
 * 2. Resets the job status from "interrupted" to "pending".
 * 3. Resumes the pipeline execution, or, for an async run paused on its
 *    budget, leaves it to the continuation the pause already queued.
 *
 * Generic subscriber for any pipeline-based orchestrator.
 * Does NOT handle playground-specific logic (session status, messages).
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class InterruptResolvedSubscriber implements EventSubscriberInterface {

  /**
   * The queue the async orchestrator's worker consumes.
   */
  private const EXECUTION_QUEUE = 'flowdrop_runtime_pipeline_execution';

  /**
   * Constructs an InterruptResolvedSubscriber.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\flowdrop_runtime\Service\Orchestrator\PipelineExecutorResolver $pipelineExecutorResolver
   *   Resolves the executor matching the pipeline's declared orchestrator.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger.
   * @param \Drupal\Core\Lock\LockBackendInterface $lock
   *   The lock backend the run's execution claim is taken against (ORC-14).
   * @param \Drupal\Core\Queue\QueueFactory $queueFactory
   *   The queue factory, for continuations that belong to the queue worker.
   */
  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly PipelineExecutorResolver $pipelineExecutorResolver,
    protected readonly LoggerInterface $logger,
    protected readonly LockBackendInterface $lock,
    protected readonly QueueFactory $queueFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // Use a lower priority so playground-specific subscribers run first.
    // If a playground subscriber handles the event and needs special handling,
    // it can stop propagation.
    return [
      "flowdrop_interrupt.resolved" => ["onInterruptResolved", -10],
    ];
  }

  /**
   * Handles the interrupt resolved event.
   *
   * When an interrupt is resolved, this method resets the job it was raised
   * by to pending and resumes the paused pipeline under its claim (ORC-14).
   * When another executor holds the claim, it queues a `resume` item instead
   * and leaves the job to that resume; an async run paused on its budget is
   * left to its queued continuation.
   *
   * @param \Drupal\flowdrop_interrupt\Event\InterruptResolvedEvent $event
   *   The event containing the resolved interrupt.
   */
  public function onInterruptResolved(InterruptResolvedEvent $event): void {
    $interrupt = $event->interrupt;

    if (!$interrupt instanceof FlowDropInterruptInterface) {
      return;
    }

    // Use effective pipeline ID so inward Pause signals (which carry the
    // pipeline in target_pipeline_id, not pipeline_id) resume correctly
    // when resolved through the inbox.
    $pipelineId = $interrupt->getEffectivePipelineId();
    // Saved entities always carry a UUID.
    $interruptId = (string) $interrupt->uuid();

    // Skip if no pipeline ID (stateless orchestrator - can't resume).
    if ($pipelineId === NULL) {
      $this->logger->debug("Interrupt @id resolved but has no pipeline ID - skipping resume", [
        "@id" => $interruptId,
      ]);
      return;
    }

    // Load the pipeline.
    $pipeline = $this->loadPipeline($pipelineId);
    if ($pipeline === NULL) {
      $this->logger->warning("Interrupt @id resolved but pipeline @pipeline not found", [
        "@id" => $interruptId,
        "@pipeline" => $pipelineId,
      ]);
      return;
    }

    // A run that is not paused is never re-entered here, but the answered
    // job still goes back to pending: the executor working the run picks it
    // up, and its end-of-run check would otherwise keep the run waiting on a
    // question that has been answered.
    if ($pipeline->getStatus() !== PipelineStatus::Paused->value) {
      $this->resetAnsweredJob($pipeline, $interrupt, $interruptId);
      $this->logger->info("Pipeline @pipeline is not paused (status: @status), skipping resume", [
        "@pipeline" => $pipelineId,
        "@status" => $pipeline->getStatus(),
      ]);
      return;
    }

    // An async run's budget pause has already queued its continuation, and
    // this request has no time budget for it: the queued item picks the run
    // up. Queueing another would start a second chain, since every chunk
    // queues the next. A question answered on such a run goes back to
    // pending for the worker, as on a run that is not paused.
    // What counts is that a worker chunk queued it, not what the run
    // declares: only some launch paths stamp an orchestrator type.
    $context = $pipeline->getExecutionContext();
    if (in_array($context[PausedReason::CONTEXT_KEY] ?? NULL, PausedReason::budgetReasons(), TRUE)
      && ($context[ExecutionContextKeys::CONTINUATION_QUEUED] ?? FALSE) === TRUE) {
      $this->resetAnsweredJob($pipeline, $interrupt, $interruptId);
      $this->logger->info("Async pipeline @pipeline stays with its queued continuation after interrupt @interrupt resolved", [
        "@pipeline" => $pipelineId,
        "@interrupt" => $interruptId,
      ]);
      return;
    }

    // ORC-14: the resume is an executor of this run like the queue worker
    // is, so it takes the same per-run claim. A budget pause re-queues a
    // continuation AND raises this Pause signal; whoever holds the claim
    // works the run, and the other leaves it alone.
    $claimName = AsynchronousOrchestrator::CLAIM_PREFIX . $pipelineId;
    if (!$this->lock->acquire($claimName, 120.0)) {
      // The holder may be about to leave the run paused, so the answer must
      // not depend on it. The job stays interrupted until the resume holds
      // the claim; the worker resets it and runs the run.
      $this->queueFactory->get(self::EXECUTION_QUEUE)->createItem([
        "pipeline_id" => $pipeline->id(),
        "action" => "resume",
        "interrupt_id" => $interruptId,
        "job_id" => $interrupt->getJobId(),
        "timestamp" => time(),
      ]);
      $this->logger->info("Pipeline @pipeline is claimed by another executor; queued its resume after interrupt @interrupt resolved", [
        "@pipeline" => $pipelineId,
        "@interrupt" => $interruptId,
      ]);
      return;
    }

    $this->resetAnsweredJob($pipeline, $interrupt, $interruptId);

    // Resume the pipeline execution.
    try {
      $this->logger->info("Resuming pipeline @pipeline after interrupt @interrupt resolved", [
        "@pipeline" => $pipelineId,
        "@interrupt" => $interruptId,
      ]);

      // Resume under the orchestrator the pipeline's workflow declared —
      // a stategraph pipeline must not resume through the plain sync loop.
      $response = $this->pipelineExecutorResolver
        ->getExecutorForPipeline($pipeline)
        ->executePipeline($pipeline);

      $this->logger->info("Pipeline @pipeline resumed with status: @status", [
        "@pipeline" => $pipelineId,
        "@status" => $response->getStatus(),
      ]);
    }
    catch (\Exception $e) {
      $this->logger->error("Failed to resume pipeline @pipeline: @message", [
        "@pipeline" => $pipelineId,
        "@message" => $e->getMessage(),
      ]);
    }
    finally {
      $this->lock->release($claimName);
    }
  }

  /**
   * Finds the job the interrupt was raised by and resets it to pending.
   *
   * Prefers the O(1) job_id lookup when the interrupt carries it, and falls
   * back to the pipeline scan for rows that predate job_id stamping.
   */
  protected function resetAnsweredJob(FlowDropPipelineInterface $pipeline, FlowDropInterruptInterface $interrupt, string $interruptId): void {
    $job = $this->findJobByDirectId($interrupt->getJobId(), $interruptId)
      ?? $this->findAndResetInterruptedJob($pipeline, $interrupt->getNodeId(), $interruptId);
    if ($job === NULL) {
      // The job might have been reset already, or this is a duplicate
      // event, or the interrupt is a signal with no job.
      $this->logger->warning("No interrupted job found for node @node in pipeline @pipeline", [
        "@node" => $interrupt->getNodeId(),
        "@pipeline" => $interrupt->getEffectivePipelineId(),
      ]);
    }
  }

  /**
   * Loads a pipeline by ID.
   *
   * @param string $pipeline_id
   *   The pipeline ID (entity ID or execution ID).
   *
   * @return \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface|null
   *   The pipeline entity, or NULL if not found.
   */
  protected function loadPipeline(string $pipeline_id): ?FlowDropPipelineInterface {
    $pipelineStorage = $this->entityTypeManager->getStorage("flowdrop_pipeline");

    // First try loading by entity ID.
    $pipeline = $pipelineStorage->load($pipeline_id);
    if ($pipeline instanceof FlowDropPipelineInterface) {
      return $pipeline;
    }

    // Try loading by UUID.
    $entities = $pipelineStorage->loadByProperties(["uuid" => $pipeline_id]);
    $pipeline = reset($entities);

    return $pipeline instanceof FlowDropPipelineInterface ? $pipeline : NULL;
  }

  /**
   * Loads and resets a job by its entity ID. O(1).
   *
   * Used when the interrupt entity has `job_id` stamped (Phase 1 onward).
   * Returns NULL if the job doesn't exist, isn't interrupted, or doesn't
   * match the expected interrupt UUID — the caller falls back to the
   * legacy pipeline-scan in those cases.
   *
   * @param int|null $jobId
   *   The job entity ID, or NULL to skip the fast path entirely.
   * @param string $interruptId
   *   The expected interrupt UUID for cross-checking.
   *
   * @return \Drupal\flowdrop_job\FlowDropJobInterface|null
   *   The job that was reset, or NULL when the fast path can't be used.
   */
  protected function findJobByDirectId(?int $jobId, string $interruptId): ?FlowDropJobInterface {
    if ($jobId === NULL) {
      return NULL;
    }
    $job = $this->entityTypeManager->getStorage('flowdrop_job')->load($jobId);
    if (!$job instanceof FlowDropJobInterface) {
      return NULL;
    }
    if ($job->getStatus() !== JobStatus::Interrupted->value) {
      return NULL;
    }
    $metadata = $job->getMetadata();
    $jobInterruptId = $metadata['interrupt_id'] ?? NULL;
    if ($jobInterruptId !== NULL && $jobInterruptId !== $interruptId) {
      $this->logger->debug('Job @job has different interrupt ID via job_id lookup (@stored vs @current)', [
        '@job' => $job->id(),
        '@stored' => $jobInterruptId,
        '@current' => $interruptId,
      ]);
      return NULL;
    }
    $this->logger->info('Resetting interrupted job @job_id via O(1) job_id lookup (interrupt_id: @interrupt_id)', [
      '@job_id' => $job->id(),
      '@interrupt_id' => $interruptId,
    ]);
    unset($metadata['interrupt_message']);
    $job->setMetadata($metadata);
    $job->markAsPending();
    $job->save();
    return $job;
  }

  /**
   * Finds the interrupted job by scanning the pipeline's jobs.
   *
   * Legacy O(jobs-in-pipeline) path retained for interrupt rows without
   * a stamped job_id (pre-Phase-1 rows that haven't been backfilled).
   */
  protected function findAndResetInterruptedJob(
    FlowDropPipelineInterface $pipeline,
    string $nodeId,
    string $interruptId,
  ): ?FlowDropJobInterface {
    $jobs = $pipeline->getJobs();

    foreach ($jobs as $job) {
      // Check if this job matches the interrupted node.
      if ($job->getNodeId() !== $nodeId) {
        continue;
      }

      if ($job->getStatus() !== JobStatus::Interrupted->value) {
        continue;
      }

      // Verify this job was waiting for this specific interrupt.
      $metadata = $job->getMetadata();
      $jobInterruptId = $metadata["interrupt_id"] ?? NULL;

      // Match if interrupt IDs match, or if no interrupt ID was stored
      // (backward compatibility with jobs interrupted before this fix).
      if ($jobInterruptId !== NULL && $jobInterruptId !== $interruptId) {
        $this->logger->debug("Job @job has different interrupt ID (@stored vs @current)", [
          "@job" => $job->id(),
          "@stored" => $jobInterruptId,
          "@current" => $interruptId,
        ]);
        continue;
      }

      // Found the job - reset it to pending.
      // IMPORTANT: Keep interrupt_id in metadata so the orchestrator can inject
      // it as __interrupt_id__ when the job re-executes. This allows the node
      // processor to find the resolved interrupt instead of creating a new one.
      $this->logger->info("Resetting interrupted job @job_id to pending for resume (interrupt_id: @interrupt_id)", [
        "@job_id" => $job->id(),
        "@interrupt_id" => $interruptId,
      ]);

      // Clear only the interrupt_message, keep interrupt_id for re-execution.
      unset($metadata["interrupt_message"]);
      $job->setMetadata($metadata);
      $job->markAsPending();
      $job->save();

      return $job;
    }

    return NULL;
  }

}
