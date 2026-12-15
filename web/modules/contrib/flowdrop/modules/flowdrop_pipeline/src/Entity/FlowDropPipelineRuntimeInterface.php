<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Entity;

use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * Runtime contract for a FlowDrop pipeline execution object.
 *
 * Implemented by both the DB-backed FlowDropPipeline entity and the
 * ephemeral InMemoryPipeline value object. Deliberately free of
 * ContentEntityInterface so in-memory implementations do not need to
 * stub field-API, URL, or translation methods.
 *
 * Cheap, partial job access (getJobIds()/getJobsById()) lives on the opt-in
 * \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineJobLookupInterface rather
 * than here — see that interface for why, and for the flowdrop:3.0.0 plan to
 * fold the two methods into this one.
 *
 * @api
 */
interface FlowDropPipelineRuntimeInterface {

  /**
   * Returns the pipeline's unique identifier.
   *
   * @return int|string|null
   *   The pipeline identifier.
   */
  public function id(): int|string|null;

  /**
   * Returns the RFC-4122 UUID for this pipeline.
   *
   * @return string|null
   *   The pipeline UUID.
   */
  public function uuid(): ?string;

  /**
   * Get the workflow ID.
   *
   * @return string
   *   The workflow ID.
   */
  public function getWorkflowId(): string;

  /**
   * Set the workflow ID.
   *
   * @param string $workflow_id
   *   The workflow ID.
   *
   * @return static
   *   The pipeline entity.
   */
  public function setWorkflowId(string $workflow_id): static;

  /**
   * Get the pipeline status.
   *
   * @return string
   *   The pipeline status.
   */
  public function getStatus(): string;

  /**
   * Set the pipeline status.
   *
   * @param string $status
   *   The pipeline status.
   *
   * @return static
   *   The pipeline entity.
   */
  public function setStatus(string $status): static;

  /**
   * Get the input data.
   *
   * @return array<string, mixed>
   *   The input data as an array.
   */
  public function getInputData(): array;

  /**
   * Set the input data.
   *
   * @param array<string, mixed> $input_data
   *   The input data as an array.
   *
   * @return static
   *   The pipeline entity.
   */
  public function setInputData(array $input_data): static;

  /**
   * Get the output data.
   *
   * @return array<string, mixed>
   *   The output data as an array.
   */
  public function getOutputData(): array;

  /**
   * Set the output data.
   *
   * @param array<string, mixed> $output_data
   *   The output data as an array.
   *
   * @return static
   *   The pipeline entity.
   */
  public function setOutputData(array $output_data): static;

  /**
   * Get the error message.
   *
   * @return string
   *   The error message.
   */
  public function getErrorMessage(): string;

  /**
   * Set the error message.
   *
   * @param string $error_message
   *   The error message.
   *
   * @return static
   *   The pipeline entity.
   */
  public function setErrorMessage(string $error_message): static;

  /**
   * Get the started timestamp.
   *
   * @return int
   *   The started timestamp.
   */
  public function getStarted(): int;

  /**
   * Set the started timestamp.
   *
   * @param int $started
   *   The started timestamp.
   *
   * @return static
   *   The pipeline entity.
   */
  public function setStarted(int $started): static;

  /**
   * Get the completed timestamp.
   *
   * @return int
   *   The completed timestamp.
   */
  public function getCompleted(): int;

  /**
   * Set the completed timestamp.
   *
   * @param int $completed
   *   The completed timestamp.
   *
   * @return static
   *   The pipeline entity.
   */
  public function setCompleted(int $completed): static;

  /**
   * Get the max concurrent jobs.
   *
   * @return int
   *   The max concurrent jobs.
   */
  public function getMaxConcurrentJobs(): int;

  /**
   * Set the max concurrent jobs.
   *
   * @param int $max_concurrent_jobs
   *   The max concurrent jobs.
   *
   * @return static
   *   The pipeline entity.
   */
  public function setMaxConcurrentJobs(int $max_concurrent_jobs): static;

  /**
   * Get the job priority strategy.
   *
   * @return string
   *   The job priority strategy.
   */
  public function getJobPriorityStrategy(): string;

  /**
   * Set the job priority strategy.
   *
   * @param string $strategy
   *   The job priority strategy.
   *
   * @return static
   *   The pipeline entity.
   */
  public function setJobPriorityStrategy(string $strategy): static;

  /**
   * Get the retry strategy.
   *
   * @return string
   *   The retry strategy.
   */
  public function getRetryStrategy(): string;

  /**
   * Set the retry strategy.
   *
   * @param string $strategy
   *   The retry strategy.
   *
   * @return static
   *   The pipeline entity.
   */
  public function setRetryStrategy(string $strategy): static;

  /**
   * Get the execution context.
   *
   * @return array<string, mixed>
   *   The execution context as an array.
   */
  public function getExecutionContext(): array;

  /**
   * Set the execution context.
   *
   * @param array<string, mixed> $context
   *   The execution context as an array.
   *
   * @return static
   *   The pipeline entity.
   */
  public function setExecutionContext(array $context): static;

  /**
   * Gets the run's tool plan, as stored.
   *
   * The array form of \Drupal\flowdrop\DTO\Tool\ToolPlan: every tool
   * consumer's resolved tool set and where each came from, decided once when
   * the pipeline was created. The pipeline stores the plan opaquely; the
   * runtime owns its shape.
   *
   * @return array<string, mixed>|null
   *   The plan, or NULL when none was ever stamped (a pipeline created before
   *   plans existed). An empty plan for a run with no tool wiring is an
   *   array, not NULL.
   *
   * @throws \UnexpectedValueException
   *   When a stamped plan is not readable as JSON.
   */
  public function getToolPlan(): ?array;

  /**
   * Sets the run's tool plan.
   *
   * @param array<string, mixed>|null $plan
   *   The plan's array form, or NULL to clear it.
   *
   * @return static
   *   The pipeline.
   */
  public function setToolPlan(?array $plan): static;

  /**
   * Calculate job counts dynamically.
   *
   * @return array<string, int>
   *   Array with job counts by status.
   */
  public function calculateJobCounts(): array;

  /**
   * Check if the pipeline is ready to start.
   *
   * @return bool
   *   TRUE if the pipeline is ready to start.
   */
  public function isReadyToStart(): bool;

  /**
   * Check if the pipeline is running.
   *
   * @return bool
   *   TRUE if the pipeline is running.
   */
  public function isRunning(): bool;

  /**
   * Check if the pipeline is completed.
   *
   * @return bool
   *   TRUE if the pipeline is completed.
   */
  public function isCompleted(): bool;

  /**
   * Check if the pipeline is failed.
   *
   * @return bool
   *   TRUE if the pipeline is failed.
   */
  public function isFailed(): bool;

  /**
   * Check if the pipeline is cancelled.
   *
   * @return bool
   *   TRUE if the pipeline is cancelled.
   */
  public function isCancelled(): bool;

  /**
   * Check if the pipeline is paused.
   *
   * @return bool
   *   TRUE if the pipeline is paused.
   */
  public function isPaused(): bool;

  /**
   * Mark the pipeline as started.
   *
   * @return static
   *   The pipeline entity.
   */
  public function markAsStarted(): static;

  /**
   * Mark the pipeline as completed.
   *
   * @param array<string, mixed> $output_data
   *   The output data.
   *
   * @return static
   *   The pipeline entity.
   */
  public function markAsCompleted(array $output_data = []): static;

  /**
   * Mark the pipeline as failed.
   *
   * @param string $error_message
   *   The error message.
   *
   * @return static
   *   The pipeline entity.
   */
  public function markAsFailed(string $error_message = ''): static;

  /**
   * Mark the pipeline as cancelled.
   *
   * @return static
   *   The pipeline entity.
   */
  public function markAsCancelled(): static;

  /**
   * Pause the pipeline.
   *
   * @return static
   *   The pipeline entity.
   */
  public function pause(): static;

  /**
   * Resume the pipeline.
   *
   * @return static
   *   The pipeline entity.
   */
  public function resume(): static;

  /**
   * Get the workflow entity.
   *
   * @return \Drupal\flowdrop_workflow\WorkflowDefinitionInterface|null
   *   The workflow entity or NULL if not found.
   */
  public function getWorkflow(): ?WorkflowDefinitionInterface;

  /**
   * Get all jobs for this pipeline.
   *
   * Loads every job and sorts the set by priority and created date. A caller
   * that needs neither should implement
   * \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineJobLookupInterface and
   * use its getJobIds()/getJobsById() instead.
   *
   * @return \Drupal\flowdrop_job\FlowDropJobInterface[]
   *   Array of job entities.
   */
  public function getJobs(): array;

  /**
   * Get jobs by status.
   *
   * @param string $status
   *   The job status to filter by.
   *
   * @return \Drupal\flowdrop_job\FlowDropJobInterface[]
   *   Array of job entities with the specified status.
   */
  public function getJobsByStatus(string $status): array;

  /**
   * Check if the pipeline has any running jobs.
   *
   * @return bool
   *   TRUE if the pipeline has running jobs.
   */
  public function hasRunningJobs(): bool;

  /**
   * Check if the pipeline has any pending jobs.
   *
   * Pending jobs are jobs that are ready to run (dependencies met)
   * but have not started execution yet.
   *
   * @return bool
   *   TRUE if the pipeline has pending jobs.
   */
  public function hasPendingJobs(): bool;

  /**
   * Check if the pipeline has any idle jobs.
   *
   * Idle jobs are jobs that have been created but are not yet ready to run
   * (dependencies not met).
   *
   * @return bool
   *   TRUE if the pipeline has idle jobs.
   */
  public function hasIdleJobs(): bool;

  /**
   * Check if the pipeline has any jobs that haven't finished yet.
   *
   * This includes idle, pending, running, and interrupted jobs.
   *
   * @return bool
   *   TRUE if the pipeline has unfinished jobs.
   */
  public function hasUnfinishedJobs(): bool;

  /**
   * Check if the pipeline has any interrupted jobs.
   *
   * Interrupted jobs are waiting for human-in-the-loop input.
   *
   * @return bool
   *   TRUE if the pipeline has interrupted jobs.
   */
  public function hasInterruptedJobs(): bool;

  /**
   * Check if all jobs are in a terminal state.
   *
   * Terminal states include: completed, failed, cancelled, and skipped.
   * Jobs in idle, pending, running, or interrupted states are not complete.
   *
   * @return bool
   *   TRUE if all jobs are in a terminal state.
   */
  public function allJobsCompleted(): bool;

  /**
   * Check if any jobs failed.
   *
   * @return bool
   *   TRUE if any jobs failed.
   */
  public function hasFailedJobs(): bool;

  /**
   * Add a job to this pipeline.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job to add.
   *
   * @return static
   *   The pipeline entity.
   */
  public function addJob(FlowDropJobInterface $job): static;

  /**
   * Remove a job from this pipeline.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job to remove.
   *
   * @return static
   *   The pipeline entity.
   */
  public function removeJob(FlowDropJobInterface $job): static;

  /**
   * Clear all jobs from this pipeline.
   *
   * @return static
   *   The pipeline entity.
   */
  public function clearJobs(): static;

  /**
   * Get the snapshot ID.
   *
   * Returns the ID of the associated WorkflowSnapshot entity which contains
   * the detailed execution state for handover and resumption purposes.
   *
   * @return string|null
   *   The snapshot ID, or NULL if no snapshot is linked.
   */
  public function getSnapshotId(): ?string;

  /**
   * Set the snapshot ID.
   *
   * Links this pipeline to a WorkflowSnapshot entity for state management.
   *
   * @param string|null $snapshot_id
   *   The snapshot ID, or NULL to unlink.
   *
   * @return static
   *   The pipeline entity.
   */
  public function setSnapshotId(?string $snapshot_id): static;

  /**
   * Get the associated WorkflowSnapshot entity.
   *
   * @return object|null
   *   The WorkflowSnapshot entity, or NULL if not found.
   */
  public function getSnapshot(): ?object;

  /**
   * Persist the current state of this pipeline.
   *
   * For DB-backed pipelines this writes to the database and returns
   * SAVED_NEW or SAVED_UPDATED. For ephemeral implementations this is a no-op
   * and returns 0.
   *
   * @return int
   *   SAVED_NEW, SAVED_UPDATED, or 0 for no-op implementations.
   */
  public function save(): int;

}
