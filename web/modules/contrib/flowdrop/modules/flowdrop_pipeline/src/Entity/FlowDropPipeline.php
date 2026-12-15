<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Entity;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\flowdrop\Entity\RetriesTransientSaveFailureTrait;
use Drupal\Core\Entity\ContentEntityDeleteForm;
use Drupal\Core\Entity\EntityChangedTrait;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Form\DeleteMultipleForm;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_job\ErrorMessageSanitizer;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\FlowDropPipelineAccessControlHandler;
use Drupal\flowdrop_pipeline\FlowDropPipelineListBuilder;
use Drupal\flowdrop_pipeline\Form\FlowDropPipelineForm;
use Drupal\flowdrop_pipeline\Routing\PipelineHtmlRouteProvider;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\Core\Logger\LoggerChannelTrait;
use Drupal\user\EntityOwnerTrait;
use Drupal\views\EntityViewsData;

/**
 * FlowDrop Pipeline Entity.
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
#[ContentEntityType(
  id: 'flowdrop_pipeline',
  persistent_cache: FALSE,
  label: new TranslatableMarkup('FlowDrop Pipeline'),
  label_collection: new TranslatableMarkup('Pipelines'),
  label_singular: new TranslatableMarkup('flowdrop pipeline'),
  label_plural: new TranslatableMarkup('flowdrop pipelines'),
  entity_keys: [
    'id' => 'id',
    'bundle' => 'bundle',
    'label' => 'label',
    'owner' => 'uid',
    'uuid' => 'uuid',
  ],
  handlers: [
    'storage_schema' => FlowDropPipelineStorageSchema::class,
    'list_builder' => FlowDropPipelineListBuilder::class,
    'views_data' => EntityViewsData::class,
    'access' => FlowDropPipelineAccessControlHandler::class,
    'form' => [
      'add' => FlowDropPipelineForm::class,
      'edit' => FlowDropPipelineForm::class,
      'delete' => ContentEntityDeleteForm::class,
      'delete-multiple-confirm' => DeleteMultipleForm::class,
    ],
    'route_provider' => [
      'html' => PipelineHtmlRouteProvider::class,
    ],
  ],
  links: [
    'collection' => '/admin/flowdrop/pipelines',
    'add-form' => '/admin/flowdrop/pipelines/add/{flowdrop_pipeline_type}',
    'add-page' => '/admin/flowdrop/pipelines/add',
    'canonical' => '/admin/flowdrop/pipelines/{flowdrop_pipeline}',
    'edit-form' => '/admin/flowdrop/pipelines/{flowdrop_pipeline}/edit',
    'delete-form' => '/admin/flowdrop/pipelines/{flowdrop_pipeline}/delete',
    'delete-multiple-form' => '/admin/flowdrop/pipelines/delete-multiple',
  ],
  admin_permission: 'administer flowdrop_pipeline types',
  // Lists honour "view own", so a list differs per user.
  list_cache_contexts: ['user'],
  collection_permission: 'view own flowdrop_pipeline+view any flowdrop_pipeline+administer flowdrop',
  bundle_entity_type: 'flowdrop_pipeline_type',
  bundle_label: new TranslatableMarkup('FlowDrop Pipeline type'),
  base_table: 'flowdrop_pipeline',
  label_count: [
    'singular' => '@count flowdrop pipelines',
    'plural' => '@count flowdrop pipelines',
  ],
  field_ui_base_route: 'entity.flowdrop_pipeline_type.edit_form',
)]
class FlowDropPipeline extends ContentEntityBase implements FlowDropPipelineInterface, FlowDropPipelineJobLookupInterface {

  use RetriesTransientSaveFailureTrait;
  use EntityChangedTrait;
  use EntityOwnerTrait;
  use LoggerChannelTrait;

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
      ->setDescription(t('The time that the flowdrop pipeline was created.'))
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

    // Workflow ID - References the workflow this pipeline is based on.
    $fields['workflow_id'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(t('Workflow ID'))
      ->setDescription(t('The ID of the workflow this pipeline is based on.'))
      ->setRequired(TRUE)
      ->setSetting('target_type', 'flowdrop_workflow')
      ->setSetting('handler', 'default')
      ->setDisplayOptions('view', [
        'label' => 'hidden',
        'type' => 'author',
        'weight' => 0,
      ])
      ->setDisplayOptions('form', [
        'type' => 'entity_reference_autocomplete',
        'weight' => 5,
        'settings' => [
          'match_operator' => 'CONTAINS',
          'size' => '60',
          'autocomplete_type' => 'tags',
          'placeholder' => '',
        ],
      ])
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // Pipeline ID - References the pipeline this job belongs to.
    $fields['job_id'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(t('Job ID'))
      ->setDescription(t('The ID of the job.'))
      ->setRequired(TRUE)
      ->setSetting('target_type', 'flowdrop_job')
      ->setCardinality(FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED)
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // Status - Current status of the pipeline.
    $fields['status'] = BaseFieldDefinition::create('list_string')
      ->setLabel(t('Status'))
      ->setDescription(t('The current status of the pipeline.'))
      ->setRequired(TRUE)
      ->setDefaultValue(PipelineStatus::Pending->value)
      ->setSettings([
        'allowed_values' => PipelineStatus::allowedValues(),
      ])
      ->setDisplayOptions('view', [
        'label' => 'above',
        'type' => 'list_default',
        'weight' => -4,
      ])
      ->setDisplayOptions('form', [
        'type' => 'options_select',
        'weight' => -4,
      ])
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // Input Data - JSON field for pipeline input data.
    $fields['input_data'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Input Data'))
      ->setDescription(t('The input data for this pipeline (JSON format).'))
      ->setDefaultValue('{}')
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // Output Data - JSON field for pipeline output data.
    $fields['output_data'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Output Data'))
      ->setDescription(t('The output data from this pipeline (JSON format).'))
      ->setDefaultValue('{}')
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // Error Message - Error details if pipeline failed.
    $fields['error_message'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Error Message'))
      ->setDescription(t('Error message if the pipeline failed.'))
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // Started Time - When the pipeline started execution.
    $fields['started'] = BaseFieldDefinition::create('created')
      ->setLabel(t('Started'))
      ->setDescription(t('When the pipeline started execution.'))
      ->setDefaultValue(NULL)
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // Completed Time - When the pipeline completed execution.
    //
    // `timestamp`, NOT `created`: the `created` field TYPE stamps
    // REQUEST_TIME in `CreatedItem::applyDefaultValue()`, and a definition's
    // own ->setDefaultValue(NULL) does not displace that. Declared as
    // `created` this field was populated at entity creation for every run,
    // so `lastExecuted` on both pipeline API routes reported a pipeline's
    // creation time as the moment it finished — for runs that had not
    // finished at all. `timestamp` is the same int column with no default
    // stamp, so an unfinished run leaves the field empty and the routes
    // publish the NULL arm they document. `flowdrop_job` already declares
    // its own started/completed this way.
    $fields['completed'] = BaseFieldDefinition::create('timestamp')
      ->setLabel(t('Completed'))
      ->setDescription(t('When the pipeline completed execution.'))
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // Max Concurrent Jobs - Maximum number of jobs to run simultaneously.
    $fields['max_concurrent_jobs'] = BaseFieldDefinition::create('integer')
      ->setLabel(t('Max Concurrent Jobs'))
      ->setDescription(t('Maximum number of jobs to run simultaneously.'))
      ->setDefaultValue(5)
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // Job Priority Strategy - How to prioritize jobs.
    $fields['job_priority_strategy'] = BaseFieldDefinition::create('list_string')
      ->setLabel(t('Job Priority Strategy'))
      ->setDescription(t('How to prioritize jobs in this pipeline.'))
      ->setDefaultValue('dependency_order')
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // Retry Strategy - How to handle job failures.
    $fields['retry_strategy'] = BaseFieldDefinition::create('list_string')
      ->setLabel(t('Retry Strategy'))
      ->setDescription(t('How to handle job failures in this pipeline.'))
      ->setDefaultValue('individual')
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // Execution Context - JSON field for pipeline execution context.
    $fields['execution_context'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Execution Context'))
      ->setDescription(t('Execution context data for the pipeline (JSON format).'))
      ->setDefaultValue('{}')
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // Tool Plan - JSON record of every tool consumer's resolved tool set for
    // this run (see \Drupal\flowdrop\DTO\Tool\ToolPlan). Built once when
    // the pipeline is created and read back per node execution, so queue
    // workers and interrupt resumes hydrate the same set the run started
    // with. NULL for pipelines created before the field existed (the runtime
    // builds and stamps a plan on first use) and for runs with no tool wiring
    // is stored as an empty plan, not NULL, so "decided, nothing to hydrate"
    // and "never decided" stay distinguishable.
    $fields['tool_plan'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Tool Plan'))
      ->setDescription(t("Each tool consumer's resolved tool set for this run (JSON)."))
      ->setDisplayConfigurable('view', TRUE);

    // The session_id field is provided by flowdrop_session via
    // hook_entity_base_field_info() to avoid a circular dependency:
    // flowdrop_session depends on flowdrop_pipeline, so the pipeline
    // module cannot reference flowdrop_session here without making
    // installation order impossible.
    //
    // Pipeline lineage. parent_pipeline_id is NULL for a top-level run and
    // points at the spawning pipeline for a nested (shared-session
    // sub-workflow) run. root_pipeline_id is the top of the chain and is
    // always populated: a root pipeline stores its own id (stamped in
    // postSave() on insert), a nested one inherits its parent's root. This
    // lets every message in a run be correlated to the run's root pipeline
    // without walking the chain.
    // Who or what started the run: {kind: trigger|call|simulation, uid, and
    // for a firing trigger_config_id, trigger_node_id and event}. JSON.
    // NULL for runs created before the field existed.
    $fields['started_by'] = self::startedByFieldDefinition();

    $fields['parent_pipeline_id'] = BaseFieldDefinition::create('integer')
      ->setLabel(t('Parent Pipeline ID'))
      ->setDescription(t('The pipeline that spawned this one, or NULL for a top-level run.'))
      ->setDisplayConfigurable('view', TRUE);

    $fields['root_pipeline_id'] = BaseFieldDefinition::create('integer')
      ->setLabel(t('Root Pipeline ID'))
      ->setDescription(t('The top-level pipeline of this run. A root pipeline stores its own id.'))
      ->setDisplayConfigurable('view', TRUE);

    // Pending Interrupt ID - UUID of the interrupt this pipeline is paused
    // on. NULL when the pipeline is not paused. Lifted off session metadata
    // so concurrent sub-pipelines in the same session can each carry their
    // own pending state.
    $fields['pending_interrupt_id'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Pending Interrupt ID'))
      ->setDescription(t('UUID of the interrupt this pipeline is paused on.'))
      ->setSetting('max_length', 128)
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // Pending Interrupt Type - String form of the InterruptType enum.
    // Stored alongside the id so resume callers can dispatch without
    // loading the interrupt entity first.
    $fields['pending_interrupt_type'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Pending Interrupt Type'))
      ->setDescription(t('Type of the interrupt this pipeline is paused on.'))
      ->setSetting('max_length', 64)
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    return $fields;
  }

  /**
   * {@inheritDoc}
   */
  public function getWorkflowId(): string {
    return $this->get('workflow_id')->target_id;
  }

  /**
   * {@inheritDoc}
   */
  public function setWorkflowId(string $workflow_id): static {
    $this->set('workflow_id', ['target_id' => $workflow_id]);
    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function getStatus(): string {
    return $this->stringFieldValue('status');
  }

  /**
   * {@inheritDoc}
   */
  public function setStatus(string $status): static {
    $this->set('status', $status);
    return $this;
  }

  /**
   * {@inheritDoc}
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
   * {@inheritDoc}
   *
   * @param array<string, mixed> $input_data
   *   The input data as an array.
   */
  public function setInputData(array $input_data): static {
    $this->set('input_data', Json::encode($input_data));
    return $this;
  }

  /**
   * {@inheritDoc}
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
   * {@inheritDoc}
   *
   * @param array<string, mixed> $output_data
   *   The output data as an array.
   */
  public function setOutputData(array $output_data): static {
    $this->set('output_data', Json::encode($output_data));
    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function getErrorMessage(): string {
    return $this->stringFieldValue('error_message');
  }

  /**
   * {@inheritDoc}
   */
  public function setErrorMessage(string $error_message): static {
    // Sanitize so the row always accepts the text (#3592447).
    $this->set('error_message', ErrorMessageSanitizer::sanitize($error_message));
    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function getStarted(): int {
    return $this->intFieldValue('started');
  }

  /**
   * {@inheritDoc}
   */
  public function setStarted(int $started): static {
    $this->set('started', $started);
    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function getCompleted(): int {
    return $this->intFieldValue('completed');
  }

  /**
   * {@inheritDoc}
   */
  public function setCompleted(int $completed): static {
    $this->set('completed', $completed);
    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function getMaxConcurrentJobs(): int {
    return $this->intFieldValue('max_concurrent_jobs');
  }

  /**
   * {@inheritDoc}
   */
  public function setMaxConcurrentJobs(int $max_concurrent_jobs): static {
    $this->set('max_concurrent_jobs', $max_concurrent_jobs);
    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function getJobPriorityStrategy(): string {
    return $this->stringFieldValue('job_priority_strategy');
  }

  /**
   * {@inheritDoc}
   */
  public function setJobPriorityStrategy(string $strategy): static {
    $this->set('job_priority_strategy', $strategy);
    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function getRetryStrategy(): string {
    return $this->stringFieldValue('retry_strategy');
  }

  /**
   * {@inheritDoc}
   */
  public function setRetryStrategy(string $strategy): static {
    $this->set('retry_strategy', $strategy);
    return $this;
  }

  /**
   * {@inheritDoc}
   *
   * @return array<string, mixed>
   *   The execution context as an array.
   */
  public function getExecutionContext(): array {
    $data = $this->get('execution_context')->value;
    if (!is_string($data) || $data === '') {
      return [];
    }
    return self::stringKeyed(Json::decode($data));
  }

  /**
   * {@inheritDoc}
   *
   * @param array<string, mixed> $context
   *   The execution context as an array.
   */
  public function setExecutionContext(array $context): static {
    $this->set('execution_context', Json::encode($context));
    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function getToolPlan(): ?array {
    $data = $this->get('tool_plan')->value;
    if (!is_string($data) || $data === '') {
      return NULL;
    }
    $decoded = Json::decode($data);
    if (!is_array($decoded)) {
      // A stamped plan that does not decode is not "never stamped": treating
      // it so would silently rebuild a set the run may not have had. The
      // runtime turns this into a failed run with the reason on record.
      throw new \UnexpectedValueException(sprintf('Pipeline %s carries a tool plan that is not valid JSON.', (string) $this->id()));
    }
    return self::stringKeyed($decoded);
  }

  /**
   * {@inheritDoc}
   */
  public function setToolPlan(?array $plan): static {
    $this->set('tool_plan', $plan === NULL ? NULL : Json::encode($plan));
    return $this;
  }

  /**
   * The `started_by` base field, as installed (also used by the update hook).
   */
  public static function startedByFieldDefinition(): BaseFieldDefinition {
    return BaseFieldDefinition::create('string_long')
      ->setLabel(t('Started by'))
      ->setDescription(t('Who or what started the run: a trigger firing, a call, or a simulation (JSON).'))
      ->setDisplayConfigurable('view', TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function getStartedBy(): ?array {
    $data = $this->get('started_by')->value;
    if (!is_string($data) || $data === '') {
      return NULL;
    }
    $decoded = Json::decode($data);
    return is_array($decoded) ? self::stringKeyed($decoded) : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function setStartedBy(?array $startedBy): static {
    $this->set('started_by', $startedBy === NULL ? NULL : Json::encode($startedBy));
    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function isReadyToStart(): bool {
    return $this->getStatus() === PipelineStatus::Pending->value;
  }

  /**
   * {@inheritDoc}
   */
  public function isRunning(): bool {
    return $this->getStatus() === PipelineStatus::Running->value;
  }

  /**
   * {@inheritDoc}
   */
  public function isCompleted(): bool {
    return $this->getStatus() === PipelineStatus::Completed->value;
  }

  /**
   * {@inheritDoc}
   */
  public function isFailed(): bool {
    return $this->getStatus() === PipelineStatus::Failed->value;
  }

  /**
   * {@inheritDoc}
   */
  public function isCancelled(): bool {
    return $this->getStatus() === PipelineStatus::Cancelled->value;
  }

  /**
   * {@inheritDoc}
   */
  public function isPaused(): bool {
    return $this->getStatus() === PipelineStatus::Paused->value;
  }

  /**
   * {@inheritDoc}
   */
  public function markAsStarted(): static {
    $this->setStatus(PipelineStatus::Running->value)
      ->setStarted(time());
    return $this;
  }

  /**
   * {@inheritDoc}
   *
   * @param array<string, mixed> $output_data
   *   The output data.
   */
  public function markAsCompleted(array $output_data = []): static {
    $this->setStatus(PipelineStatus::Completed->value)
      ->setCompleted(time())
      ->setOutputData($output_data);
    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function markAsFailed(string $error_message = ''): static {
    $this->setStatus(PipelineStatus::Failed->value)
      ->setCompleted(time())
      ->setErrorMessage($error_message);
    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function markAsCancelled(): static {
    $this->setStatus(PipelineStatus::Cancelled->value)
      ->setCompleted(time());
    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function pause(): static {
    $this->setStatus(PipelineStatus::Paused->value);
    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function resume(): static {
    if ($this->getStatus() === PipelineStatus::Paused->value) {
      $this->setStatus(PipelineStatus::Running->value);
    }
    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function getWorkflow(): ?WorkflowDefinitionInterface {
    try {
      $workflow = $this->get('workflow_id')->entity;
      return $workflow instanceof WorkflowDefinitionInterface ? $workflow : NULL;
    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_pipeline')->error('Failed to load workflow for pipeline @id: @message', [
        '@id' => $this->id(),
        '@message' => $e->getMessage(),
      ]);
      return NULL;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getJobIds(): array {
    $job_ids = [];
    $job_field = $this->get('job_id');
    foreach ($job_field as $item) {
      $target_id = $item->get('target_id')->getValue();
      if ((is_int($target_id) || is_string($target_id)) && !empty($target_id)) {
        $job_ids[] = (string) $target_id;
      }
    }
    return $job_ids;
  }

  /**
   * {@inheritdoc}
   */
  public function getJobsById(array $ids): array {
    if ($ids === []) {
      return [];
    }
    // Never return a job that is not on this pipeline: the requested ids may
    // come from a caller walking another pipeline's history, or from stale
    // input, so they are intersected against this pipeline's own ids (as
    // strings) before anything is loaded.
    $own_ids = array_flip($this->getJobIds());
    $wanted_ids = [];
    foreach ($ids as $id) {
      $id = (string) $id;
      if (isset($own_ids[$id])) {
        $wanted_ids[] = $id;
      }
    }
    if ($wanted_ids === []) {
      return [];
    }
    $output = [];
    try {
      $job_storage = $this->entityTypeManager()->getStorage('flowdrop_job');
      foreach ($job_storage->loadMultiple($wanted_ids) as $id => $job) {
        if ($job instanceof FlowDropJobInterface) {
          $output[(string) $id] = $job;
        }
      }
      return $output;
    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_pipeline')->error('Failed to load jobs for pipeline @id: @message', [
        '@id' => $this->id(),
        '@message' => $e->getMessage(),
      ]);
      return [];
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getJobsNewestFirst(int $limit, ?string $before_id = NULL): array {
    if ($limit < 1 || $this->id() === NULL) {
      return [];
    }
    $output = [];
    try {
      $job_storage = $this->entityTypeManager()->getStorage('flowdrop_job');
      // The page is the database's: `pipeline_id = :id ORDER BY id DESC` over
      // the job table's `pipeline_id` index, ranged with a keyset cursor on
      // id rather than an offset. Nothing outside the page is read, and
      // nothing is sorted in PHP — which is the whole point of the field
      // (#3592398). Descending id is creation order reversed to within the
      // auto-increment allocation window — under concurrent inserts two jobs
      // can commit out of id order — which is exact enough for a
      // newest-stamp-wins restore, and is the same assumption the forward
      // replay made.
      $query = $job_storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('pipeline_id', $this->id())
        ->sort('id', 'DESC')
        ->range(0, $limit);
      if ($before_id !== NULL) {
        $query->condition('id', $before_id, '<');
      }
      $ids = $query->execute();
      if (!is_array($ids) || $ids === []) {
        return [];
      }
      // loadMultiple() keys by id and does not preserve the argument order,
      // so the query's ordering is re-imposed over the loaded set.
      $jobs = $job_storage->loadMultiple(array_values($ids));
      foreach ($ids as $id) {
        $key = (string) $id;
        $job = $jobs[$id] ?? NULL;
        if ($job instanceof FlowDropJobInterface) {
          $output[$key] = $job;
        }
      }
      return $output;
    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_pipeline')->error('Failed to load jobs for pipeline @id: @message', [
        '@id' => $this->id(),
        '@message' => $e->getMessage(),
      ]);
      return [];
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getJobs(): array {
    $output = [];
    try {
      $job_ids = $this->getJobIds();
      if (empty($job_ids)) {
        return [];
      }

      $jobs = array_values($this->getJobsById($job_ids));

      // Sort by priority and created date.
      usort($jobs, function ($a, $b) {
        if (!$a instanceof FlowDropJobInterface || !$b instanceof FlowDropJobInterface) {
          return 0;
        }
        $priority_comparison = $a->getPriority() <=> $b->getPriority();
        if ($priority_comparison !== 0) {
          return $priority_comparison;
        }
        return self::intValue($a->get('created')->value) <=> self::intValue($b->get('created')->value);
      });

      foreach ($jobs as $job) {
        if ($job instanceof FlowDropJobInterface) {
          $output[] = $job;
        }
      }
      return $output;
    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_pipeline')->error('Failed to load jobs for pipeline @id: @message', [
        '@id' => $this->id(),
        '@message' => $e->getMessage(),
      ]);
      return [];
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getJobsByStatus(string $status): array {
    $all_jobs = $this->getJobs();
    $filtered_jobs = [];

    foreach ($all_jobs as $job) {
      if ($job->getStatus() === $status) {
        $filtered_jobs[] = $job;
      }
    }

    return $filtered_jobs;
  }

  /**
   * {@inheritDoc}
   */
  public function hasRunningJobs(): bool {
    $running_jobs = $this->getJobsByStatus(JobStatus::Running->value);
    return !empty($running_jobs);
  }

  /**
   * {@inheritDoc}
   */
  public function hasPendingJobs(): bool {
    $pending_jobs = $this->getJobsByStatus(JobStatus::Pending->value);
    return !empty($pending_jobs);
  }

  /**
   * Check if the pipeline has any idle jobs.
   *
   * Idle jobs are jobs that have been created but are not yet ready to run
   * (dependencies not met).
   *
   * @return bool
   *   TRUE if the pipeline has idle jobs.
   */
  public function hasIdleJobs(): bool {
    $idle_jobs = $this->getJobsByStatus(JobStatus::Idle->value);
    return !empty($idle_jobs);
  }

  /**
   * Check if the pipeline has any jobs that haven't finished yet.
   *
   * This includes idle, pending, running, and interrupted jobs.
   *
   * @return bool
   *   TRUE if the pipeline has unfinished jobs.
   */
  public function hasUnfinishedJobs(): bool {
    $jobs = $this->getJobs();
    foreach ($jobs as $job) {
      $status = $job->getStatus();
      if (in_array($status, JobStatus::activeStatuses(), TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Check if the pipeline has any interrupted jobs.
   *
   * Interrupted jobs are waiting for human-in-the-loop input.
   *
   * @return bool
   *   TRUE if the pipeline has interrupted jobs.
   */
  public function hasInterruptedJobs(): bool {
    $interrupted_jobs = $this->getJobsByStatus(JobStatus::Interrupted->value);
    return !empty($interrupted_jobs);
  }

  /**
   * Add a job to this pipeline.
   *
   * This method appends the reference only; it does not stamp `pipeline_id`
   * onto the job, because an entity method that saves a second entity as a
   * side effect is the wrong place for a write. The three creators —
   * JobGenerationService, StateGraphOrchestrator::createLoopIterationJob()
   * and ScopedToolInvoker::createToolJob() — set `pipeline_id` at creation; a
   * job built any other way must set it itself or it stays invisible to
   * by-pipeline queries (#3592398).
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job to add.
   *
   * @return static
   *   The pipeline entity.
   */
  public function addJob(FlowDropJobInterface $job): static {
    $current_jobs = $this->get('job_id')->getValue();
    $job_ids = array_column(is_array($current_jobs) ? $current_jobs : [], 'target_id');

    // Only add if not already present.
    if (!in_array($job->id(), $job_ids)) {
      $this->get('job_id')->appendItem(['target_id' => $job->id()]);
    }

    return $this;
  }

  /**
   * Remove a job from this pipeline.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job to remove.
   *
   * @return static
   *   The pipeline entity.
   */
  public function removeJob(FlowDropJobInterface $job): static {
    $job_field = $this->get('job_id');
    $items_to_remove = [];

    foreach ($job_field as $delta => $item) {
      $item_value = $item->getValue();
      if (!is_array($item_value)) {
        continue;
      }
      $target_id = $item_value['target_id'] ?? NULL;
      if (is_scalar($target_id) && (string) $target_id === (string) $job->id()) {
        $items_to_remove[] = $delta;
      }
    }

    // Remove in reverse order to maintain indexes.
    foreach (array_reverse($items_to_remove) as $delta) {
      $job_field->removeItem($delta);
    }

    return $this;
  }

  /**
   * Clear all jobs from this pipeline.
   *
   * @return static
   *   The pipeline entity.
   */
  public function clearJobs(): static {
    $this->get('job_id')->setValue([]);
    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function allJobsCompleted(): bool {
    $jobs = $this->getJobs();
    if (empty($jobs)) {
      return FALSE;
    }

    // A job is considered "not complete" if it's in a non-terminal state:
    // - idle: Job hasn't started yet (waiting for dependencies).
    // - pending: Job is ready to run but hasn't started.
    // - running: Job is currently executing.
    // - interrupted: Job is waiting for human-in-the-loop input.
    // Terminal states (completed, failed, cancelled, skipped) are considered
    // done and don't block this check.
    foreach ($jobs as $job) {
      $status = $job->getStatus();
      if (in_array($status, JobStatus::activeStatuses(), TRUE)) {
        return FALSE;
      }
    }

    return TRUE;
  }

  /**
   * {@inheritDoc}
   */
  public function hasFailedJobs(): bool {
    $failed_jobs = $this->getJobsByStatus(JobStatus::Failed->value);
    return !empty($failed_jobs);
  }

  /**
   * Calculate job counts dynamically.
   *
   * @return array<string, int>
   *   Array with job counts by status.
   */
  public function calculateJobCounts(): array {
    $jobs = $this->getJobs();
    $counts = [
      'total' => 0,
      JobStatus::Idle->value => 0,
      JobStatus::Pending->value => 0,
      JobStatus::Running->value => 0,
      JobStatus::Completed->value => 0,
      JobStatus::Failed->value => 0,
      JobStatus::Cancelled->value => 0,
      JobStatus::Skipped->value => 0,
      JobStatus::Interrupted->value => 0,
    ];

    foreach ($jobs as $job) {
      $status = $job->getStatus();
      $counts['total']++;
      if (isset($counts[$status])) {
        $counts[$status]++;
      }
    }

    return $counts;
  }

  /**
   * {@inheritDoc}
   */
  public function getSnapshotId(): ?string {
    $value = $this->get('snapshot_id')->target_id;
    return $value !== NULL ? (string) $value : NULL;
  }

  /**
   * {@inheritDoc}
   */
  public function setSnapshotId(?string $snapshot_id): static {
    if ($snapshot_id === NULL) {
      $this->set('snapshot_id', NULL);
    }
    else {
      $this->set('snapshot_id', ['target_id' => $snapshot_id]);
    }
    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function getSnapshot(): ?object {
    try {
      $snapshot = $this->get('snapshot_id')->entity;
      return $snapshot ?? NULL;
    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_pipeline')->error('Failed to load snapshot for pipeline @id: @message', [
        '@id' => $this->id(),
        '@message' => $e->getMessage(),
      ]);
      return NULL;
    }
  }

  /**
   * {@inheritDoc}
   */
  public function getSessionId(): ?string {
    // The session_id field is provided by flowdrop_session. Tolerate it
    // being absent so callers don't blow up on pipeline-only installs or
    // after flowdrop_session is uninstalled.
    if (!$this->hasField('session_id')) {
      return NULL;
    }
    $value = $this->get('session_id')->target_id;
    return $value !== NULL ? (string) $value : NULL;
  }

  /**
   * {@inheritDoc}
   */
  public function setSessionId(?string $session_id): static {
    // No-op when flowdrop_session is not enabled — the field doesn't exist.
    if (!$this->hasField('session_id')) {
      return $this;
    }
    if ($session_id === NULL || $session_id === '') {
      $this->set('session_id', NULL);
    }
    else {
      $this->set('session_id', ['target_id' => $session_id]);
    }
    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function getParentPipelineId(): ?string {
    return $this->nullableStringFieldValue('parent_pipeline_id');
  }

  /**
   * {@inheritDoc}
   */
  public function setParentPipelineId(?string $parent_pipeline_id): static {
    $this->set('parent_pipeline_id', ($parent_pipeline_id === NULL || $parent_pipeline_id === '') ? NULL : (int) $parent_pipeline_id);
    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function getRootPipelineId(): ?string {
    return $this->nullableStringFieldValue('root_pipeline_id');
  }

  /**
   * {@inheritDoc}
   */
  public function setRootPipelineId(?string $root_pipeline_id): static {
    $this->set('root_pipeline_id', ($root_pipeline_id === NULL || $root_pipeline_id === '') ? NULL : (int) $root_pipeline_id);
    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function getPendingInterruptId(): ?string {
    return $this->nullableStringFieldValue('pending_interrupt_id');
  }

  /**
   * {@inheritDoc}
   */
  public function setPendingInterruptId(?string $interrupt_id): static {
    $this->set('pending_interrupt_id', $interrupt_id ?: NULL);
    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function getPendingInterruptType(): ?string {
    return $this->nullableStringFieldValue('pending_interrupt_type');
  }

  /**
   * {@inheritDoc}
   */
  public function setPendingInterruptType(?string $type): static {
    $this->set('pending_interrupt_type', $type ?: NULL);
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  // phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod.Found -- adds return type for static analysis
  public function id(): int|string|null {
    return parent::id();
  }

  /**
   * {@inheritdoc}
   */
  // phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod.Found -- adds return type for static analysis
  public function uuid(): ?string {
    return parent::uuid();
  }

  /**
   * {@inheritDoc}
   */
  public function preSave(EntityStorageInterface $storage): void {
    parent::preSave($storage);

    // Set default values if not set.
    if ($this->isNew()) {
      if (!$this->get('status')->value) {
        $this->setStatus(PipelineStatus::Pending->value);
      }
      if (!$this->get('max_concurrent_jobs')->value) {
        $this->setMaxConcurrentJobs(5);
      }
      if (!$this->get('job_priority_strategy')->value) {
        $this->setJobPriorityStrategy('dependency_order');
      }
      if (!$this->get('retry_strategy')->value) {
        $this->setRetryStrategy('individual');
      }
    }

    // A terminal pipeline holds no pending interrupt. The run is over, so
    // the slot can never be resolved and anything reading it is reading a
    // pointer to a row that interrupt cleanup is entitled to delete — which
    // is exactly what happened: measured on a dev site, 56 finished
    // pipelines pointed at interrupts that had resolved and been swept.
    //
    // The invariant belongs here rather than at each finish site because
    // only one finish path clears it today
    // (\Drupal\flowdrop_interrupt\EventSubscriber\SessionInterruptResolvedSubscriber),
    // and the other two clears are a session reset and a stuck-session cron
    // recovery — neither fires on a normal finish. A run that completes,
    // fails or is cancelled by any other route kept the pointer, so the
    // dangling rate grew with every sweep. Clearing on the status
    // transition makes the route irrelevant.
    if (in_array($this->getStatus(), PipelineStatus::terminalStatuses(), TRUE)
      && $this->getPendingInterruptId() !== NULL) {
      $this->setPendingInterruptId(NULL);
      $this->setPendingInterruptType(NULL);
    }
  }

  /**
   * {@inheritDoc}
   */
  public function postSave(EntityStorageInterface $storage, $update = TRUE): void {
    parent::postSave($storage, $update);

    // Self-root: a top-level pipeline's root is itself. The id only exists
    // once the insert assigns it, so a run that did not inherit a root from a
    // parent gets stamped here. A direct single-column write is used rather
    // than save() — calling save() from postSave() would recurse. The window
    // between the insert and this UPDATE is sub-millisecond and closes before
    // the caller creates any message referencing this pipeline, so a reader
    // never observes a NULL root. The in-memory entity is updated too so the
    // value is visible without a reload.
    if ($update === FALSE && $this->get('root_pipeline_id')->value === NULL) {
      $id = (int) $this->id();
      $this->set('root_pipeline_id', $id);
      // Content entities with SQL storage always define a base table.
      \Drupal::database()
        ->update((string) $this->getEntityType()->getBaseTable())
        ->fields(['root_pipeline_id' => $id])
        ->condition('id', $id)
        ->execute();
    }
  }

  /**
   * Narrows a field's main property value to a string.
   *
   * Mirrors the pre-level-9 direct `->value` reads: a stored scalar casts as
   * before, NULL (and non-scalar garbage) narrows to ''.
   *
   * @param string $field
   *   The field name.
   *
   * @return string
   *   The narrowed string value.
   */
  private function stringFieldValue(string $field): string {
    $value = $this->get($field)->value;
    if (is_string($value)) {
      return $value;
    }
    return is_scalar($value) ? (string) $value : '';
  }

  /**
   * Narrows a field's main property value to a non-empty string or NULL.
   *
   * Mirrors the pre-level-9 `$value !== NULL ? (string) $value : NULL` reads
   * on the pipeline-lineage and pending-interrupt columns; an empty string
   * (impossible on the integer-backed lineage columns) narrows to NULL.
   *
   * @param string $field
   *   The field name.
   *
   * @return string|null
   *   The narrowed string, or NULL when unset/empty.
   */
  private function nullableStringFieldValue(string $field): ?string {
    $value = $this->stringFieldValue($field);
    return $value !== '' ? $value : NULL;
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
    return self::intValue($this->get($field)->value);
  }

  /**
   * Narrows a raw field value to an int.
   *
   * @param mixed $value
   *   The raw field value.
   *
   * @return int
   *   The narrowed integer.
   */
  private static function intValue(mixed $value): int {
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
