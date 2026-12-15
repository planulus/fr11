<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Service\Storage;

use Drupal\Component\Uuid\Php;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_job\ErrorMessageSanitizer;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineJobLookupInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * In-memory implementation of FlowDropPipelineRuntimeInterface.
 *
 * This value object provides a fast, ephemeral pipeline implementation
 * that doesn't persist to the database. Used by SynchronousOrchestrator
 * for lightweight workflow execution.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class InMemoryPipeline implements FlowDropPipelineRuntimeInterface, FlowDropPipelineJobLookupInterface {

  /**
   * The pipeline ID.
   */
  protected string $id;

  /**
   * The pipeline bundle.
   */
  protected string $bundle = PipelineStorageRegistryInterface::BUNDLE_IN_MEMORY;

  /**
   * The pipeline label.
   */
  protected string $label = '';

  /**
   * The workflow ID.
   */
  protected string $workflowId = '';

  /**
   * The pipeline status.
   */
  protected string $status = PipelineStatus::Pending->value;

  /**
   * The input data.
   *
   * @var array<string, mixed>
   */
  protected array $inputData = [];

  /**
   * The output data.
   *
   * @var array<string, mixed>
   */
  protected array $outputData = [];

  /**
   * The error message.
   */
  protected string $errorMessage = '';

  /**
   * The started timestamp.
   */
  protected int $started = 0;

  /**
   * The completed timestamp.
   */
  protected int $completed = 0;

  /**
   * The max concurrent jobs.
   */
  protected int $maxConcurrentJobs = 5;

  /**
   * The job priority strategy.
   */
  protected string $jobPriorityStrategy = 'dependency_order';

  /**
   * The retry strategy.
   */
  protected string $retryStrategy = 'individual';

  /**
   * The execution context.
   *
   * @var array<string, mixed>
   */
  protected array $executionContext = [];

  /**
   * The run's tool plan (array form), or NULL when never stamped.
   *
   * @var array<string, mixed>|null
   */
  protected ?array $toolPlan = NULL;

  /**
   * The snapshot ID.
   */
  protected ?string $snapshotId = NULL;

  /**
   * The jobs in this pipeline.
   *
   * @var \Drupal\flowdrop_job\FlowDropJobInterface[]
   */
  protected array $jobs = [];

  /**
   * The created timestamp.
   */
  protected int $created;

  /**
   * The changed timestamp.
   */
  protected int $changed;

  /**
   * The RFC-4122 UUID for this pipeline.
   */
  protected string $entityUuid;

  /**
   * The UUID generator service.
   */
  private readonly ?UuidInterface $uuidService;

  /**
   * Constructs a new InMemoryPipeline.
   *
   * @param array<string, mixed> $data
   *   Initial data for the pipeline.
   * @param \Drupal\Component\Uuid\UuidInterface|null $uuid
   *   Optional UUID generator service.
   */
  public function __construct(array $data = [], ?UuidInterface $uuid = NULL) {
    $this->uuidService = $uuid;
    if (empty($data['id']) || !is_scalar($data['id'])) {
      throw new \InvalidArgumentException('InMemoryPipeline requires a non-empty id in $data. Always use InMemoryPipelineStorage::create() to construct instances.');
    }
    $this->id = (string) $data['id'];
    $this->entityUuid = is_string($data['uuid'] ?? NULL)
      ? $data['uuid']
      : ($uuid !== NULL ? $uuid->generate() : (new Php())->generate());
    $this->created = time();
    $this->changed = time();

    if (is_string($data['bundle'] ?? NULL)) {
      $this->bundle = $data['bundle'];
    }
    if (is_string($data['label'] ?? NULL)) {
      $this->label = $data['label'];
    }
    if (isset($data['workflow_id'])) {
      $workflowId = is_array($data['workflow_id'])
        ? ($data['workflow_id']['target_id'] ?? '')
        : $data['workflow_id'];
      $this->workflowId = is_scalar($workflowId) ? (string) $workflowId : '';
    }
    if (is_string($data['status'] ?? NULL)) {
      $this->status = $data['status'];
    }
    if (isset($data['input_data'])) {
      $inputData = is_string($data['input_data'])
        ? json_decode($data['input_data'], TRUE) ?? []
        : $data['input_data'];
      $this->inputData = is_array($inputData) ? self::stringKeyed($inputData) : [];
    }
    if (is_numeric($data['max_concurrent_jobs'] ?? NULL)) {
      $this->maxConcurrentJobs = (int) $data['max_concurrent_jobs'];
    }
    if (is_string($data['job_priority_strategy'] ?? NULL)) {
      $this->jobPriorityStrategy = $data['job_priority_strategy'];
    }
    if (is_string($data['retry_strategy'] ?? NULL)) {
      $this->retryStrategy = $data['retry_strategy'];
    }
  }

  /**
   * Re-keys an array with string keys.
   *
   * PHP canonicalizes numeric-string keys back to integers, so this is a
   * runtime no-op; it exists to state the string-keyed shape decoded input
   * data carries.
   *
   * @param array<mixed> $values
   *   The raw array.
   *
   * @return array<string, mixed>
   *   The same array, typed with string keys.
   */
  private static function stringKeyed(array $values): array {
    $result = [];
    foreach ($values as $key => $item) {
      $result[(string) $key] = $item;
    }
    return $result;
  }

  /**
   * {@inheritdoc}
   */
  public function id(): string|int|null {
    return $this->id;
  }

  /**
   * {@inheritdoc}
   */
  public function uuid(): ?string {
    return $this->entityUuid;
  }

  /**
   * Returns the human-readable label for this pipeline.
   */
  public function label(): ?string {
    return $this->label;
  }

  /**
   * Returns the bundle (type) of this pipeline.
   */
  public function bundle(): string {
    return $this->bundle;
  }

  /**
   * Returns FALSE — in-memory pipelines are never "new" after construction.
   */
  public function isNew(): bool {
    return FALSE;
  }

  /**
   * No-op — in-memory pipelines do not track the new-entity flag.
   */
  public function enforceIsNew(bool $value = TRUE): static {
    return $this;
  }

  /**
   * Returns the last-changed timestamp.
   */
  public function changed(): int {
    return $this->changed;
  }

  /**
   * {@inheritdoc}
   */
  public function getWorkflowId(): string {
    return $this->workflowId;
  }

  /**
   * {@inheritdoc}
   */
  public function setWorkflowId(string $workflow_id): static {
    $this->workflowId = $workflow_id;
    $this->changed = time();
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getStatus(): string {
    return $this->status;
  }

  /**
   * {@inheritdoc}
   */
  public function setStatus(string $status): static {
    $this->status = $status;
    $this->changed = time();
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getInputData(): array {
    return $this->inputData;
  }

  /**
   * {@inheritdoc}
   */
  public function setInputData(array $input_data): static {
    $this->inputData = $input_data;
    $this->changed = time();
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputData(): array {
    return $this->outputData;
  }

  /**
   * {@inheritdoc}
   */
  public function setOutputData(array $output_data): static {
    $this->outputData = $output_data;
    $this->changed = time();
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getErrorMessage(): string {
    return $this->errorMessage;
  }

  /**
   * {@inheritdoc}
   */
  public function setErrorMessage(string $error_message): static {
    $this->errorMessage = ErrorMessageSanitizer::sanitize($error_message);
    $this->changed = time();
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getStarted(): int {
    return $this->started;
  }

  /**
   * {@inheritdoc}
   */
  public function setStarted(int $started): static {
    $this->started = $started;
    $this->changed = time();
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getCompleted(): int {
    return $this->completed;
  }

  /**
   * {@inheritdoc}
   */
  public function setCompleted(int $completed): static {
    $this->completed = $completed;
    $this->changed = time();
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getMaxConcurrentJobs(): int {
    return $this->maxConcurrentJobs;
  }

  /**
   * {@inheritdoc}
   */
  public function setMaxConcurrentJobs(int $max_concurrent_jobs): static {
    $this->maxConcurrentJobs = $max_concurrent_jobs;
    $this->changed = time();
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getJobPriorityStrategy(): string {
    return $this->jobPriorityStrategy;
  }

  /**
   * {@inheritdoc}
   */
  public function setJobPriorityStrategy(string $strategy): static {
    $this->jobPriorityStrategy = $strategy;
    $this->changed = time();
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getRetryStrategy(): string {
    return $this->retryStrategy;
  }

  /**
   * {@inheritdoc}
   */
  public function setRetryStrategy(string $strategy): static {
    $this->retryStrategy = $strategy;
    $this->changed = time();
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getExecutionContext(): array {
    return $this->executionContext;
  }

  /**
   * {@inheritdoc}
   */
  public function getToolPlan(): ?array {
    return $this->toolPlan;
  }

  /**
   * {@inheritdoc}
   */
  public function setToolPlan(?array $plan): static {
    $this->toolPlan = $plan;
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function setExecutionContext(array $context): static {
    $this->executionContext = $context;
    $this->changed = time();
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function calculateJobCounts(): array {
    $counts = [
      JobStatus::Idle->value => 0,
      JobStatus::Pending->value => 0,
      JobStatus::Running->value => 0,
      JobStatus::Completed->value => 0,
      JobStatus::Failed->value => 0,
      JobStatus::Cancelled->value => 0,
      JobStatus::Skipped->value => 0,
      JobStatus::Interrupted->value => 0,
    ];

    foreach ($this->jobs as $job) {
      $status = $job->getStatus();
      if (isset($counts[$status])) {
        $counts[$status]++;
      }
    }

    return $counts;
  }

  /**
   * {@inheritdoc}
   */
  public function isReadyToStart(): bool {
    return $this->status === PipelineStatus::Pending->value;
  }

  /**
   * {@inheritdoc}
   */
  public function isRunning(): bool {
    return $this->status === PipelineStatus::Running->value;
  }

  /**
   * {@inheritdoc}
   */
  public function isCompleted(): bool {
    return $this->status === PipelineStatus::Completed->value;
  }

  /**
   * {@inheritdoc}
   */
  public function isFailed(): bool {
    return $this->status === PipelineStatus::Failed->value;
  }

  /**
   * {@inheritdoc}
   */
  public function isCancelled(): bool {
    return $this->status === PipelineStatus::Cancelled->value;
  }

  /**
   * {@inheritdoc}
   */
  public function isPaused(): bool {
    return $this->status === PipelineStatus::Paused->value;
  }

  /**
   * {@inheritdoc}
   */
  public function markAsStarted(): static {
    $this->status = PipelineStatus::Running->value;
    $this->started = time();
    $this->changed = time();
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function markAsCompleted(array $output_data = []): static {
    $this->status = PipelineStatus::Completed->value;
    $this->outputData = $output_data;
    $this->completed = time();
    $this->changed = time();
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function markAsFailed(string $error_message = ''): static {
    $this->status = PipelineStatus::Failed->value;
    $this->errorMessage = ErrorMessageSanitizer::sanitize($error_message);
    $this->completed = time();
    $this->changed = time();
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function markAsCancelled(): static {
    $this->status = PipelineStatus::Cancelled->value;
    $this->completed = time();
    $this->changed = time();
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function pause(): static {
    $this->status = PipelineStatus::Paused->value;
    $this->changed = time();
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function resume(): static {
    $this->status = PipelineStatus::Running->value;
    $this->changed = time();
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getWorkflow(): ?WorkflowDefinitionInterface {
    // In-memory pipelines don't load workflow entities.
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getJobIds(): array {
    return array_map(static fn($id): string => (string) $id, array_keys($this->jobs));
  }

  /**
   * {@inheritdoc}
   */
  public function getJobsById(array $ids): array {
    $found = [];
    foreach ($ids as $id) {
      $key = (string) $id;
      if (isset($this->jobs[$key])) {
        $found[$key] = $this->jobs[$key];
      }
    }
    return $found;
  }

  /**
   * {@inheritdoc}
   */
  public function getJobsNewestFirst(int $limit, ?string $before_id = NULL): array {
    if ($limit < 1) {
      return [];
    }
    // The map is keyed by job id in the order jobs were appended, which is
    // not identity order, so the keys are sorted rather than reversed. They
    // are ints from a serial sequence, sorted numerically: string order would
    // put job 9 after job 10.
    $ids = array_keys($this->jobs);
    usort($ids, static fn($a, $b): int => (int) $b <=> (int) $a);

    if ($before_id !== NULL) {
      $ids = array_values(array_filter($ids, static fn($id): bool => (int) $id < (int) $before_id));
    }

    $found = [];
    foreach (array_slice($ids, 0, $limit) as $id) {
      $found[(string) $id] = $this->jobs[$id];
    }
    return $found;
  }

  /**
   * {@inheritdoc}
   */
  public function getJobs(): array {
    return $this->jobs;
  }

  /**
   * {@inheritdoc}
   */
  public function getJobsByStatus(string $status): array {
    return array_filter($this->jobs, fn($job) => $job->getStatus() === $status);
  }

  /**
   * {@inheritdoc}
   */
  public function hasRunningJobs(): bool {
    return !empty($this->getJobsByStatus(JobStatus::Running->value));
  }

  /**
   * {@inheritdoc}
   */
  public function hasPendingJobs(): bool {
    return !empty($this->getJobsByStatus(JobStatus::Pending->value));
  }

  /**
   * {@inheritdoc}
   */
  public function hasIdleJobs(): bool {
    return !empty($this->getJobsByStatus(JobStatus::Idle->value));
  }

  /**
   * {@inheritdoc}
   */
  public function hasUnfinishedJobs(): bool {
    foreach ($this->jobs as $job) {
      $status = $job->getStatus();
      if (in_array($status, JobStatus::activeStatuses(), TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function hasInterruptedJobs(): bool {
    return !empty($this->getJobsByStatus(JobStatus::Interrupted->value));
  }

  /**
   * {@inheritdoc}
   */
  public function allJobsCompleted(): bool {
    $terminalStatuses = [
      JobStatus::Completed->value,
      JobStatus::Failed->value,
      JobStatus::Cancelled->value,
      JobStatus::Skipped->value,
    ];
    foreach ($this->jobs as $job) {
      if (!in_array($job->getStatus(), $terminalStatuses, TRUE)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function hasFailedJobs(): bool {
    return !empty($this->getJobsByStatus(JobStatus::Failed->value));
  }

  /**
   * {@inheritdoc}
   */
  public function addJob(FlowDropJobInterface $job): static {
    $jobId = $job->id();
    if ($jobId !== NULL) {
      $this->jobs[$jobId] = $job;
    }
    $this->changed = time();
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function removeJob(FlowDropJobInterface $job): static {
    $jobId = $job->id();
    if ($jobId !== NULL) {
      unset($this->jobs[$jobId]);
    }
    $this->changed = time();
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function clearJobs(): static {
    $this->jobs = [];
    $this->changed = time();
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getSnapshotId(): ?string {
    return $this->snapshotId;
  }

  /**
   * {@inheritdoc}
   */
  public function setSnapshotId(?string $snapshot_id): static {
    $this->snapshotId = $snapshot_id;
    $this->changed = time();
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getSnapshot(): ?object {
    // In-memory pipelines don't load snapshot entities.
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function save(): int {
    return 0;
  }

  /**
   * Returns a plain-array representation of this pipeline's data.
   *
   * Useful for debugging and serialisation.
   *
   * @return array{id: string, label: string, workflow_id: string, status: string, input_data: array<string, mixed>, output_data: array<string, mixed>, error_message: string, started: int, completed: int}
   *   Array representation of the pipeline.
   */
  public function toArray(): array {
    return [
      'id' => $this->id,
      'label' => $this->label,
      'workflow_id' => $this->workflowId,
      'status' => $this->status,
      'input_data' => $this->inputData,
      'output_data' => $this->outputData,
      'error_message' => $this->errorMessage,
      'started' => $this->started,
      'completed' => $this->completed,
    ];
  }

  /**
   * Creates a duplicate of this pipeline with a new ID and UUID.
   */
  public function createDuplicate(): static {
    $duplicate = clone $this;
    $uuidValue = $this->uuidService !== NULL
      ? $this->uuidService->generate()
      : (new Php())->generate();
    $duplicate->id = 'inmem_' . $uuidValue;
    $duplicate->entityUuid = $uuidValue;
    return $duplicate;
  }

  /**
   * Not supported — use InMemoryPipelineStorage::create() instead.
   *
   * @param array<string, mixed> $values
   *   Initial data for the pipeline.
   *
   * @throws \BadMethodCallException
   *   Always. InMemoryPipeline requires a UUID service and a pre-assigned id,
   *   both of which InMemoryPipelineStorage::create() provides. Calling the
   *   static factory directly bypasses that injection.
   */
  public static function create(array $values = []): static {
    throw new \BadMethodCallException(
      'InMemoryPipeline::create() is not supported. Use InMemoryPipelineStorage::create() instead.'
    );
  }

}
