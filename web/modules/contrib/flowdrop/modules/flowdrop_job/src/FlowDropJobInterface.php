<?php

declare(strict_types=1);

namespace Drupal\flowdrop_job;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\user\EntityOwnerInterface;

/**
 * Provides an interface defining a flowdrop job entity type.
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
interface FlowDropJobInterface extends ContentEntityInterface, EntityChangedInterface, EntityOwnerInterface {

  /**
   * Get the job metadata.
   *
   * @return array<string, mixed>
   *   The metadata as an associative array.
   */
  public function getMetadata(): array;

  /**
   * Set the job metadata.
   *
   * @param array<string, mixed> $metadata
   *   The metadata as an associative array.
   *
   * @return static
   *   The job entity.
   */
  public function setMetadata(array $metadata): static;

  /**
   * Get a specific metadata value.
   *
   * @param string $key
   *   The metadata key.
   * @param mixed $default
   *   The default value if key doesn't exist.
   *
   * @return mixed
   *   The metadata value or default.
   */
  public function getMetadataValue(string $key, mixed $default = NULL): mixed;

  /**
   * Set a specific metadata value.
   *
   * @param string $key
   *   The metadata key.
   * @param mixed $value
   *   The metadata value.
   *
   * @return static
   *   The job entity.
   */
  public function setMetadataValue(string $key, mixed $value): static;

  /**
   * Get the node ID (for backward compatibility).
   *
   * @return string
   *   The node ID.
   */
  public function getNodeId(): string;

  /**
   * Set the node ID (for backward compatibility).
   *
   * @param string $node_id
   *   The node ID.
   *
   * @return static
   *   The job entity.
   */
  public function setNodeId(string $node_id): static;

  /**
   * Get the id of the pipeline this job belongs to.
   *
   * The durable answer to "which run is this job part of", queryable and
   * indexed, as opposed to walking the pipeline's `job_id` reference field
   * from the other side (#3592398).
   *
   * @return string|null
   *   The pipeline id, or NULL for a job that has none: one created before
   *   2.6.0 that the backfill has not reached, one belonging to an in-memory
   *   run that has no pipeline entity, or any job on a site running
   *   flowdrop_job without flowdrop_pipeline, which is the module that
   *   attaches the field.
   */
  public function getPipelineId(): ?string;

  /**
   * Set the pipeline this job belongs to.
   *
   * A no-op where flowdrop_pipeline is not installed, since the field it
   * attaches is what stores the value.
   *
   * @param string|int|null $pipeline_id
   *   The pipeline id, or NULL to clear it.
   *
   * @return static
   *   The job entity.
   */
  public function setPipelineId(string|int|null $pipeline_id): static;

  /**
   * Get the job status.
   *
   * @return string
   *   The job status.
   */
  public function getStatus(): string;

  /**
   * Set the job status.
   *
   * @param string $status
   *   The job status.
   *
   * @return static
   *   The job entity.
   */
  public function setStatus(string $status): static;

  /**
   * Get the job priority.
   *
   * @return int
   *   The job priority.
   */
  public function getPriority(): int;

  /**
   * Set the job priority.
   *
   * @param int $priority
   *   The job priority.
   *
   * @return static
   *   The job entity.
   */
  public function setPriority(int $priority): static;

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
   *   The job entity.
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
   *   The job entity.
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
   *   The job entity.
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
   *   The job entity.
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
   *   The job entity.
   */
  public function setCompleted(int $completed): static;

  /**
   * Get the retry count.
   *
   * @return int
   *   The retry count.
   */
  public function getRetryCount(): int;

  /**
   * Set the retry count.
   *
   * @param int $retry_count
   *   The retry count.
   *
   * @return static
   *   The job entity.
   */
  public function setRetryCount(int $retry_count): static;

  /**
   * Get the max retries.
   *
   * @return int
   *   The max retries.
   */
  public function getMaxRetries(): int;

  /**
   * Set the max retries.
   *
   * @param int $max_retries
   *   The max retries.
   *
   * @return static
   *   The job entity.
   */
  public function setMaxRetries(int $max_retries): static;

  /**
   * Get the jobs this job depends on.
   *
   * @return \Drupal\flowdrop_job\FlowDropJobInterface[]
   *   Array of job entities this job depends on.
   */
  public function getDependentJobs(): array;

  /**
   * Add a job dependency.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job this job depends on.
   *
   * @return static
   *   The job entity.
   */
  public function addDependentJob(FlowDropJobInterface $job): static;

  /**
   * Remove a job dependency.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job dependency to remove.
   *
   * @return static
   *   The job entity.
   */
  public function removeDependentJob(FlowDropJobInterface $job): static;

  /**
   * Clear all job dependencies.
   *
   * @return static
   *   The job entity.
   */
  public function clearDependentJobs(): static;

  /**
   * Get the executor plugin ID.
   *
   * @return string
   *   The executor plugin ID.
   */
  public function getExecutorPluginId(): string;

  /**
   * Set the executor plugin ID.
   *
   * @param string $executor_plugin_id
   *   The executor plugin ID.
   *
   * @return static
   *   The job entity.
   */
  public function setExecutorPluginId(string $executor_plugin_id): static;

  /**
   * Check if the job is ready to run (dependencies met).
   *
   * @param array<int, string|int|\Drupal\flowdrop_job\FlowDropJobInterface> $completed_jobs
   *   Array of completed job IDs or job entities.
   *
   * @return bool
   *   TRUE if the job is ready to run.
   */
  public function isReadyToRun(array $completed_jobs): bool;

  /**
   * Check if the job can be retried.
   *
   * @return bool
   *   TRUE if the job can be retried.
   */
  public function canRetry(): bool;

  /**
   * Increment the retry count.
   *
   * @return static
   *   The job entity.
   */
  public function incrementRetryCount(): static;

  /**
   * Mark the job as started.
   *
   * @return static
   *   The job entity.
   */
  public function markAsStarted(): static;

  /**
   * Mark the job as completed.
   *
   * @param array<string, mixed> $output_data
   *   The output data.
   *
   * @return static
   *   The job entity.
   */
  public function markAsCompleted(array $output_data = []): static;

  /**
   * Mark the job as failed.
   *
   * @param string $error_message
   *   The error message.
   *
   * @return static
   *   The job entity.
   */
  public function markAsFailed(string $error_message = ''): static;

  /**
   * Mark the job as cancelled.
   *
   * @return static
   *   The job entity.
   */
  public function markAsCancelled(): static;

  /**
   * Mark the job as idle.
   *
   * Idle status indicates the job is created but not yet ready to run.
   *
   * @return static
   *   The job entity.
   */
  public function markAsIdle(): static;

  /**
   * Mark the job as pending (ready to run).
   *
   * Pending status indicates the job's dependencies are met and it can run.
   *
   * @return static
   *   The job entity.
   */
  public function markAsPending(): static;

  /**
   * Mark the job as skipped.
   *
   * Skipped status indicates the job was not executed because the workflow
   * completed or failed before this job became ready to run.
   *
   * @return static
   *   The job entity.
   */
  public function markAsSkipped(): static;

  /**
   * Mark the job as interrupted.
   *
   * Interrupted status indicates the job requires human input to continue.
   * The job will be re-executed when the interrupt is resolved.
   *
   * @param string $interrupt_id
   *   The ID of the interrupt that caused this interruption.
   * @param string $message
   *   Optional message describing the interrupt reason.
   *
   * @return static
   *   The job entity.
   */
  public function markAsInterrupted(string $interrupt_id, string $message = ""): static;

}
