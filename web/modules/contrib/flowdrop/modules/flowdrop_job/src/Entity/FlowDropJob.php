<?php

declare(strict_types=1);

namespace Drupal\flowdrop_job\Entity;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\flowdrop\Entity\RetriesTransientSaveFailureTrait;
use Drupal\Core\Entity\ContentEntityDeleteForm;
use Drupal\Core\Entity\EntityChangedTrait;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Form\DeleteMultipleForm;
use Drupal\Core\Entity\Routing\AdminHtmlRouteProvider;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_job\ErrorMessageSanitizer;
use Drupal\flowdrop_job\FlowDropJobAccessControlHandler;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_job\FlowDropJobListBuilder;
use Drupal\flowdrop_job\Form\FlowDropJobForm;
use Drupal\user\EntityOwnerTrait;
use Drupal\views\EntityViewsData;

/**
 * Defines the flowdrop job entity class.
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
#[ContentEntityType(
  id: 'flowdrop_job',
  persistent_cache: FALSE,
  label: new TranslatableMarkup('FlowDrop Job'),
  label_collection: new TranslatableMarkup('Jobs'),
  label_singular: new TranslatableMarkup('flowdrop job'),
  label_plural: new TranslatableMarkup('flowdrop jobs'),
  entity_keys: [
    'id' => 'id',
    'bundle' => 'bundle',
    'label' => 'label',
    'owner' => 'uid',
    'uuid' => 'uuid',
  ],
  handlers: [
    'storage_schema' => FlowDropJobStorageSchema::class,
    'list_builder' => FlowDropJobListBuilder::class,
    'views_data' => EntityViewsData::class,
    'access' => FlowDropJobAccessControlHandler::class,
    'form' => [
      'add' => FlowDropJobForm::class,
      'edit' => FlowDropJobForm::class,
      'delete' => ContentEntityDeleteForm::class,
      'delete-multiple-confirm' => DeleteMultipleForm::class,
    ],
    'route_provider' => [
      'html' => AdminHtmlRouteProvider::class,
    ],
  ],
  links: [
    'collection' => '/admin/flowdrop/jobs',
    'add-form' => '/admin/flowdrop/jobs/add/{flowdrop_job_type}',
    'add-page' => '/admin/flowdrop/jobs/add',
    'canonical' => '/admin/flowdrop/jobs/{flowdrop_job}',
    'edit-form' => '/admin/flowdrop/jobs/{flowdrop_job}/edit',
    'delete-form' => '/admin/flowdrop/jobs/{flowdrop_job}/delete',
    'delete-multiple-form' => '/admin/flowdrop/jobs/delete-multiple',
  ],
  admin_permission: 'administer flowdrop_job types',
  // Lists honour "view own", so a list differs per user.
  list_cache_contexts: ['user'],
  collection_permission: 'view own flowdrop_job+view any flowdrop_job+administer flowdrop',
  bundle_entity_type: 'flowdrop_job_type',
  bundle_label: new TranslatableMarkup('FlowDrop Job type'),
  base_table: 'flowdrop_job',
  label_count: [
    'singular' => '@count flowdrop jobs',
    'plural' => '@count flowdrop jobs',
  ],
  field_ui_base_route: 'entity.flowdrop_job_type.edit_form',
)]
class FlowDropJob extends ContentEntityBase implements FlowDropJobInterface {

  use RetriesTransientSaveFailureTrait;
  use EntityChangedTrait;
  use EntityOwnerTrait;

  /**
   * The decoded `metadata` field, and the raw JSON it was decoded from.
   *
   * `metadata` is a `string_long` holding JSON, so every read used to pay a
   * `Json::decode()`. Readers are repetitive by nature — one scan of a
   * pipeline's jobs asks each job for one key — and the cost grows with the
   * job set, so the decode is memoised here (#3592398).
   *
   * The raw string is kept beside the array and re-checked on every read
   * rather than the cache being invalidated only in `setMetadata()`. Reading
   * the field value is cheap; a stale array is not. This way a write through
   * the generic field API, a `createDuplicate()`, a `postLoad()` re-read or an
   * unserialize cannot hand back a value the field no longer holds — the
   * strings differ and the entry is simply rebuilt.
   *
   * Protected, not private: entities carry DependencySerializationTrait, which
   * cannot see private properties (drupal.org/node/3110266). Surviving a
   * serialize round trip is harmless either way — the raw string travels with
   * it and is re-checked on the next read.
   *
   * @var array{string, array<string, mixed>}|null
   */
  protected ?array $metadataCache = NULL;

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type) {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['label'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Label'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 255)
      ->setDisplayOptions('form', [
        'type' => 'string_textfield',
        'weight' => -5,
      ])
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayOptions('view', [
        'label' => 'hidden',
        'type' => 'string',
        'weight' => -5,
      ])
      ->setDisplayConfigurable('view', TRUE);

    $fields['description'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Description'));

    $fields['uid'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(t('Author'))
      ->setSetting('target_type', 'user')
      ->setDefaultValueCallback(self::class . '::getDefaultEntityOwner')
      ->setDisplayOptions('form', [
        'type' => 'entity_reference_autocomplete',
        'settings' => [
          'match_operator' => 'CONTAINS',
          'size' => 60,
          'placeholder' => '',
        ],
        'weight' => 15,
      ])
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayOptions('view', [
        'label' => 'above',
        'type' => 'author',
        'weight' => 15,
      ])
      ->setDisplayConfigurable('view', TRUE);

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(t('Authored on'))
      ->setDescription(t('The time that the flowdrop job was created.'))
      ->setDisplayOptions('view', [
        'label' => 'above',
        'type' => 'timestamp',
        'weight' => 20,
      ])
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayOptions('form', [
        'type' => 'datetime_timestamp',
        'weight' => 20,
      ])
      ->setDisplayConfigurable('view', TRUE);

    $fields['changed'] = BaseFieldDefinition::create('changed')
      ->setLabel(t('Changed'))
      ->setDescription(t('The time that the flowdrop pipeline was last edited.'))
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // Node Type ID - References the pipeline this job belongs to.
    $fields['node_type_id'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(t('Node Type'))
      ->setDescription(t('The ID of the node type this job needs to be processed by.'))
      ->setRequired(TRUE)
      ->setSetting('target_type', 'flowdrop_node_type')
      ->setDisplayOptions('form', [
        'type' => 'entity_reference_autocomplete',
        'settings' => [
          'match_operator' => 'CONTAINS',
          'size' => 60,
          'placeholder' => '',
        ],
        'weight' => 15,
      ])
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayOptions('view', [
        'label' => 'above',
        'weight' => 15,
      ])
      ->setDisplayConfigurable('view', TRUE);

    // The pipeline_id field is provided by flowdrop_pipeline via
    // hook_entity_base_field_info() to avoid a circular dependency:
    // flowdrop_pipeline depends on flowdrop_job, so referencing
    // `flowdrop_pipeline` here would make this module impossible to install
    // on its own — core resolves an entity_reference field's target type
    // while building the entity schema and throws for one that is not
    // defined. See \Drupal\flowdrop_pipeline\Hook\EntityHooks, and
    // getPipelineId() below, which is why that getter checks hasField().
    //
    // Metadata - JSON field for storing custom metadata.
    $fields['metadata'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Metadata'))
      ->setDescription(t('Custom metadata for this job (JSON format).'))
      ->setDefaultValue('{}')
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // Status - Current status of the job.
    // Job status lifecycle:
    // - idle: Initial state when job is created (not yet ready to run).
    // - pending: Job is ready to run (all dependencies met).
    // - running: Job is currently executing.
    // - completed: Job finished successfully.
    // - failed: Job execution failed.
    // - cancelled: Job was explicitly cancelled.
    // - skipped: Job was not executed because workflow completed/failed
    //   before this job became ready to run.
    // - interrupted: Job requires human input (human-in-the-loop). The job
    //   will be re-executed when the interrupt is resolved.
    $fields['status'] = BaseFieldDefinition::create('list_string')
      ->setLabel(t('Status'))
      ->setDescription(t('The current status of the job.'))
      ->setRequired(TRUE)
      ->setDefaultValue(JobStatus::Idle->value)
      ->setSettings([
        'allowed_values' => JobStatus::allowedValues(),
      ])
      ->setDisplayOptions('view', [
        'label' => 'above',
        'type' => 'list_default',
        'weight' => -2,
      ])
      ->setDisplayOptions('form', [
        'type' => 'options_select',
        'weight' => -2,
      ])
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // Priority - Job execution priority.
    $fields['priority'] = BaseFieldDefinition::create('integer')
      ->setLabel(t('Priority'))
      ->setDescription(t('The execution priority of this job (lower numbers = higher priority).'))
      ->setDefaultValue(0)
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // Input Data - JSON field for job input data.
    $fields['input_data'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Input Data'))
      ->setDescription(t('The input data for this job (JSON format).'))
      ->setDefaultValue('{}')
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // Output Data - JSON field for job output data.
    $fields['output_data'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Output Data'))
      ->setDescription(t('The output data from this job (JSON format).'))
      ->setDefaultValue('{}')
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // Error Message - Error details if job failed.
    $fields['error_message'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Error Message'))
      ->setDescription(t('Error message if the job failed.'))
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // Started Time - When the job started execution.
    // Using 'timestamp' instead of 'created' to allow NULL values.
    // This field should only be set when the job actually starts running.
    $fields['started'] = BaseFieldDefinition::create('timestamp')
      ->setLabel(t('Started'))
      ->setDescription(t('When the job started execution.'))
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // Completed Time - When the job completed execution.
    // Using 'timestamp' instead of 'created' to allow NULL values.
    // This field should only be set when the job finishes (completed/failed).
    $fields['completed'] = BaseFieldDefinition::create('timestamp')
      ->setLabel(t('Completed'))
      ->setDescription(t('When the job completed execution.'))
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // Retry Count - Number of retry attempts.
    $fields['retry_count'] = BaseFieldDefinition::create('integer')
      ->setLabel(t('Retry Count'))
      ->setDescription(t('Number of retry attempts for this job.'))
      ->setDefaultValue(0)
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // Max Retries - Maximum number of retry attempts.
    // Defaults to 0: retry is opt-in per node (config 'max_retries'). A node
    // is only retried on a failure its processor marked retryable.
    $fields['max_retries'] = BaseFieldDefinition::create('integer')
      ->setLabel(t('Max Retries'))
      ->setDescription(t('Maximum number of retry attempts for this job.'))
      ->setDefaultValue(0)
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    $fields['depends_on'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(t('Job ID'))
      ->setDescription(t('The ID of the job.'))
      ->setRequired(TRUE)
      ->setSetting('target_type', 'flowdrop_job')
      ->setCardinality(FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED)
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);
    return $fields;
  }

  /**
   * Get the job metadata.
   *
   * @return array<string, mixed>
   *   The metadata as an associative array.
   */
  public function getMetadata(): array {
    $data = $this->get('metadata')->value;
    if (!is_string($data) || $data === '') {
      return [];
    }
    if ($this->metadataCache !== NULL && $this->metadataCache[0] === $data) {
      return $this->metadataCache[1];
    }
    $decoded = self::stringKeyed(Json::decode($data));
    $this->metadataCache = [$data, $decoded];
    return $decoded;
  }

  /**
   * Set the job metadata.
   *
   * @param array<string, mixed> $metadata
   *   The metadata as an associative array.
   *
   * @return static
   *   The job entity.
   */
  public function setMetadata(array $metadata): static {
    $this->set('metadata', Json::encode($metadata));
    // Dropped rather than re-primed with $metadata: an encode/decode round
    // trip is not the identity (objects, nested integer keys), so the only
    // value safe to cache is one that actually came back out of the field.
    $this->metadataCache = NULL;
    return $this;
  }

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
  public function getMetadataValue(string $key, mixed $default = NULL): mixed {
    $metadata = $this->getMetadata();
    return $metadata[$key] ?? $default;
  }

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
  public function setMetadataValue(string $key, mixed $value): static {
    $metadata = $this->getMetadata();
    $metadata[$key] = $value;
    return $this->setMetadata($metadata);
  }

  /**
   * Get the node ID from metadata (for backward compatibility).
   *
   * @return string
   *   The node ID.
   */
  public function getNodeId(): string {
    $nodeId = $this->getMetadataValue('node_id', '');
    return is_string($nodeId) ? $nodeId : '';
  }

  /**
   * Set the node ID in metadata (for backward compatibility).
   *
   * @param string $node_id
   *   The node ID.
   *
   * @return static
   *   The job entity.
   */
  public function setNodeId(string $node_id): static {
    return $this->setMetadataValue('node_id', $node_id);
  }

  /**
   * {@inheritdoc}
   */
  public function getPipelineId(): ?string {
    // The field is attached by flowdrop_pipeline through
    // hook_entity_base_field_info(), so a site running flowdrop_job without
    // flowdrop_pipeline has no such field at all — asking for it would throw
    // rather than answer "no pipeline".
    if (!$this->hasField('pipeline_id')) {
      return NULL;
    }
    $target_id = $this->get('pipeline_id')->target_id;
    if (!is_string($target_id) && !is_int($target_id)) {
      return NULL;
    }
    $target_id = (string) $target_id;
    return $target_id === '' ? NULL : $target_id;
  }

  /**
   * {@inheritdoc}
   */
  public function setPipelineId(string|int|null $pipeline_id): static {
    if (!$this->hasField('pipeline_id')) {
      return $this;
    }
    $this->set('pipeline_id', $pipeline_id === NULL || $pipeline_id === '' ? NULL : $pipeline_id);
    return $this;
  }

  /**
   * Get the job status.
   *
   * @return string
   *   The job status.
   */
  public function getStatus(): string {
    return $this->stringFieldValue('status');
  }

  /**
   * Set the job status.
   *
   * @param string $status
   *   The job status.
   *
   * @return static
   *   The job entity.
   */
  public function setStatus(string $status): static {
    $this->set('status', $status);
    return $this;
  }

  /**
   * Get the job priority.
   *
   * @return int
   *   The job priority.
   */
  public function getPriority(): int {
    return $this->intFieldValue('priority');
  }

  /**
   * Set the job priority.
   *
   * @param int $priority
   *   The job priority.
   *
   * @return static
   *   The job entity.
   */
  public function setPriority(int $priority): static {
    $this->set('priority', $priority);
    return $this;
  }

  /**
   * Get the input data.
   *
   * @return array<string, mixed>
   *   The input data as an array.
   */
  public function getInputData(): array {
    $data = $this->get('input_data')->value;
    if (!is_string($data) || $data === '') {
      return [];
    }
    return self::stringKeyed(Json::decode($data));
  }

  /**
   * Set the input data.
   *
   * @param array<string, mixed> $input_data
   *   The input data as an array.
   *
   * @return static
   *   The job entity.
   */
  public function setInputData(array $input_data): static {
    $this->set('input_data', Json::encode($this->scrubSecrets($input_data)));
    return $this;
  }

  /**
   * Get the output data.
   *
   * @return array<string, mixed>
   *   The output data as an array.
   */
  public function getOutputData(): array {
    $data = $this->get('output_data')->value;
    if (!is_string($data) || $data === '') {
      return [];
    }
    return self::stringKeyed(Json::decode($data));
  }

  /**
   * Set the output data.
   *
   * @param array<string, mixed> $output_data
   *   The output data as an array.
   *
   * @return static
   *   The job entity.
   */
  public function setOutputData(array $output_data): static {
    $this->set('output_data', Json::encode($this->scrubSecrets($output_data)));
    return $this;
  }

  /**
   * Get the error message.
   *
   * @return string
   *   The error message.
   */
  public function getErrorMessage(): string {
    return $this->stringFieldValue('error_message');
  }

  /**
   * Set the error message.
   *
   * @param string $error_message
   *   The error message.
   *
   * @return static
   *   The job entity.
   */
  public function setErrorMessage(string $error_message): static {
    // Sanitize first so the row always accepts the text (#3592447), then
    // scrub secrets from what is left.
    $error_message = ErrorMessageSanitizer::sanitize($error_message);
    $scrubbed = $this->scrubSecrets($error_message);
    $this->set('error_message', is_string($scrubbed) ? $scrubbed : $error_message);
    return $this;
  }

  /**
   * Removes resolved secret values from data about to be persisted.
   *
   * Applied at the entity setters rather than the orchestrator call sites:
   * there are a dozen of those across three orchestrators plus the tool
   * invoker, and a single missed one is a leaked credential. Every write
   * funnels through here.
   *
   * A no-op unless a secret was actually substituted this request, which is
   * the overwhelmingly common case.
   *
   * @param mixed $data
   *   The data on its way into a field.
   *
   * @return mixed
   *   The data with any resolved secret replaced.
   */
  private function scrubSecrets(mixed $data): mixed {
    // Entities take no constructor injection, and this runs in contexts (plain
    // unit tests) that have no container at all.
    if (!\Drupal::hasContainer()) {
      return $data;
    }

    /** @var \Drupal\flowdrop\Service\Secret\SecretScrubber $scrubber */
    $scrubber = \Drupal::service('flowdrop.secret_scrubber');
    return $scrubber->scrub($data);
  }

  /**
   * Get the started timestamp.
   *
   * @return int
   *   The started timestamp.
   */
  public function getStarted(): int {
    return $this->intFieldValue('started');
  }

  /**
   * Set the started timestamp.
   *
   * @param int $started
   *   The started timestamp.
   *
   * @return static
   *   The job entity.
   */
  public function setStarted(int $started): static {
    $this->set('started', $started);
    return $this;
  }

  /**
   * Get the completed timestamp.
   *
   * @return int
   *   The completed timestamp.
   */
  public function getCompleted(): int {
    return $this->intFieldValue('completed');
  }

  /**
   * Set the completed timestamp.
   *
   * @param int $completed
   *   The completed timestamp.
   *
   * @return static
   *   The job entity.
   */
  public function setCompleted(int $completed): static {
    $this->set('completed', $completed);
    return $this;
  }

  /**
   * Get the retry count.
   *
   * @return int
   *   The retry count.
   */
  public function getRetryCount(): int {
    return $this->intFieldValue('retry_count');
  }

  /**
   * Set the retry count.
   *
   * @param int $retry_count
   *   The retry count.
   *
   * @return static
   *   The job entity.
   */
  public function setRetryCount(int $retry_count): static {
    $this->set('retry_count', $retry_count);
    return $this;
  }

  /**
   * Get the max retries.
   *
   * @return int
   *   The max retries.
   */
  public function getMaxRetries(): int {
    return $this->intFieldValue('max_retries');
  }

  /**
   * Set the max retries.
   *
   * @param int $max_retries
   *   The max retries.
   *
   * @return static
   *   The job entity.
   */
  public function setMaxRetries(int $max_retries): static {
    $this->set('max_retries', $max_retries);
    return $this;
  }

  /**
   * Get the jobs this job depends on.
   *
   * @return \Drupal\flowdrop_job\FlowDropJobInterface[]
   *   Array of job entities this job depends on.
   */
  public function getDependentJobs(): array {
    $jobs = [];
    $items = $this->get('depends_on');

    foreach ($items as $item) {
      $entity = $item->get('entity')->getValue();
      if ($entity instanceof FlowDropJobInterface) {
        $jobs[] = $entity;
      }
    }

    return $jobs;
  }

  /**
   * Add a job dependency.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job this job depends on.
   *
   * @return static
   *   The job entity.
   */
  public function addDependentJob(FlowDropJobInterface $job): static {
    // Check if dependency already exists.
    $existing_jobs = $this->getDependentJobs();
    foreach ($existing_jobs as $existing_job) {
      if ($existing_job->id() === $job->id()) {
        // Already exists, no need to add.
        return $this;
      }
    }

    $this->get('depends_on')->appendItem(['target_id' => $job->id()]);
    return $this;
  }

  /**
   * Remove a job dependency.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job dependency to remove.
   *
   * @return static
   *   The job entity.
   */
  public function removeDependentJob(FlowDropJobInterface $job): static {
    $items = $this->get('depends_on');
    $job_id = $job->id();

    foreach ($items as $index => $item) {
      $target_id = $item->get('target_id')->getValue();
      if ($target_id === $job_id) {
        $items->removeItem($index);
        break;
      }
    }

    return $this;
  }

  /**
   * Clear all job dependencies.
   *
   * @return static
   *   The job entity.
   */
  public function clearDependentJobs(): static {
    $this->set('depends_on', []);
    return $this;
  }

  /**
   * Get the executor plugin ID.
   *
   * @return string
   *   The executor plugin ID.
   */
  public function getExecutorPluginId(): string {
    return $this->stringFieldValue('executor_plugin_id');
  }

  /**
   * Set the executor plugin ID.
   *
   * @param string $executor_plugin_id
   *   The executor plugin ID.
   *
   * @return static
   *   The job entity.
   */
  public function setExecutorPluginId(string $executor_plugin_id): static {
    $this->set('executor_plugin_id', $executor_plugin_id);
    return $this;
  }

  /**
   * Check if the job is ready to run (dependencies met).
   *
   * @param array<int, string|int|\Drupal\flowdrop_job\FlowDropJobInterface> $completed_jobs
   *   Array of completed job IDs or job entities.
   *
   * @return bool
   *   TRUE if the job is ready to run.
   */
  public function isReadyToRun(array $completed_jobs): bool {
    $dependent_jobs = $this->getDependentJobs();

    // If no dependencies, job is ready to run.
    if (empty($dependent_jobs)) {
      return TRUE;
    }

    // Extract job IDs from completed jobs (support both IDs and entities).
    $completed_job_ids = [];
    foreach ($completed_jobs as $job) {
      if ($job instanceof FlowDropJobInterface) {
        $completed_job_ids[] = $job->id();
      }
      elseif (is_string($job) || is_numeric($job)) {
        $completed_job_ids[] = (string) $job;
      }
    }

    // Check if all dependent jobs are completed.
    foreach ($dependent_jobs as $dependent_job) {
      if (!in_array($dependent_job->id(), $completed_job_ids, TRUE)) {
        return FALSE;
      }
    }

    return TRUE;
  }

  /**
   * Check if the job can be retried.
   *
   * @return bool
   *   TRUE if the job can be retried.
   */
  public function canRetry(): bool {
    return $this->getRetryCount() < $this->getMaxRetries();
  }

  /**
   * Increment the retry count.
   *
   * @return static
   *   The job entity.
   */
  public function incrementRetryCount(): static {
    $this->setRetryCount($this->getRetryCount() + 1);
    return $this;
  }

  /**
   * Mark the job as started.
   *
   * @return static
   *   The job entity.
   */
  public function markAsStarted(): static {
    $this->setStatus(JobStatus::Running->value)
      ->setStarted(time());
    return $this;
  }

  /**
   * Mark the job as completed.
   *
   * @param array<string, mixed> $output_data
   *   The output data.
   *
   * @return static
   *   The job entity.
   */
  public function markAsCompleted(array $output_data = []): static {
    $this->setStatus(JobStatus::Completed->value)
      ->setCompleted(time())
      ->setOutputData($output_data);
    return $this;
  }

  /**
   * Mark the job as failed.
   *
   * @param string $error_message
   *   The error message.
   *
   * @return static
   *   The job entity.
   */
  public function markAsFailed(string $error_message = ''): static {
    $this->setStatus(JobStatus::Failed->value)
      ->setCompleted(time())
      ->setErrorMessage($error_message);
    return $this;
  }

  /**
   * Mark the job as cancelled.
   *
   * @return static
   *   The job entity.
   */
  public function markAsCancelled(): static {
    $this->setStatus(JobStatus::Cancelled->value)
      ->setCompleted(time());
    return $this;
  }

  /**
   * Mark the job as idle.
   *
   * Idle status indicates the job is created but not yet ready to run.
   *
   * @return static
   *   The job entity.
   */
  public function markAsIdle(): static {
    $this->setStatus(JobStatus::Idle->value);
    return $this;
  }

  /**
   * Mark the job as pending (ready to run).
   *
   * Pending status indicates the job's dependencies are met and it can run.
   *
   * @return static
   *   The job entity.
   */
  public function markAsPending(): static {
    $this->setStatus(JobStatus::Pending->value);
    return $this;
  }

  /**
   * Mark the job as skipped.
   *
   * Skipped status indicates the job was not executed because the workflow
   * completed or failed before this job became ready to run.
   * Skipped jobs should NOT have started or completed timestamps since
   * they were never actually executed.
   *
   * @return static
   *   The job entity.
   */
  public function markAsSkipped(): static {
    $this->setStatus(JobStatus::Skipped->value);
    // Do NOT set started or completed timestamps - job was never executed.
    return $this;
  }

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
  public function markAsInterrupted(string $interrupt_id, string $message = ""): static {
    $this->setStatus(JobStatus::Interrupted->value);
    // Store interrupt information in metadata for resume.
    $metadata = $this->getMetadata();
    $metadata['interrupt_id'] = $interrupt_id;
    $metadata['interrupt_message'] = $message;
    $this->setMetadata($metadata);
    // Do NOT set completed timestamp - job is paused, not finished.
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function preSave(EntityStorageInterface $storage): void {
    parent::preSave($storage);

    // Set default values if not set.
    if ($this->isNew()) {
      if (!$this->get('status')->value) {
        $this->setStatus(JobStatus::Idle->value);
      }
      if (!$this->get('priority')->value) {
        $this->setPriority(0);
      }
      if (!$this->get('retry_count')->value) {
        $this->setRetryCount(0);
      }
    }
  }

  /**
   * Narrows a field's main property value to a string.
   *
   * Mirrors the pre-level-9 direct `->value` reads: a stored string comes
   * back as-is, an unset/NULL value as ''.
   *
   * @param string $field
   *   The field name.
   *
   * @return string
   *   The narrowed string value.
   */
  private function stringFieldValue(string $field): string {
    $value = $this->get($field)->value;
    return is_string($value) ? $value : '';
  }

  /**
   * Narrows a field's main property value to an int.
   *
   * Mirrors the pre-level-9 `(int) $this->get(...)->value` reads for numeric
   * values; NULL and non-numeric garbage narrow to 0 as the cast did.
   *
   * @param string $field
   *   The field name.
   *
   * @return int
   *   The narrowed integer value.
   */
  private function intFieldValue(string $field): int {
    $value = $this->get($field)->value;
    if (is_bool($value)) {
      return (int) $value;
    }
    return is_numeric($value) ? (int) $value : 0;
  }

  /**
   * Narrows a decoded JSON value to a string-keyed array.
   *
   * Decoded JSON objects already carry string keys (numeric-string keys
   * become int in PHP either way); non-array input narrows to [].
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

}
