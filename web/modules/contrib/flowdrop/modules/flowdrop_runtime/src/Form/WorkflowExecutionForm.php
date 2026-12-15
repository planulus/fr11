<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Form;

use Drupal\Component\Utility\Html;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\ReplaceCommand;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Url;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_pipeline\Service\JobGenerationService;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorPluginManager;
use Drupal\flowdrop_runtime\Form\Trait\WorkflowExecutionDataAccessTrait;
use Drupal\flowdrop_runtime\Form\Trait\WorkflowExecutionPipelineTrait;
use Drupal\flowdrop_runtime\Service\Orchestrator\AsynchronousOrchestrator;
use Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousPipelineOrchestrator;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Form for executing workflows with pipeline generation or selection options.
 *
 * Provides a workflow-centric interface that allows users to:
 * - Select a workflow to execute
 * - Choose to generate a new pipeline or select an existing one
 * - Configure execution options and run the pipeline.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class WorkflowExecutionForm extends FormBase {

  use WorkflowExecutionPipelineTrait;
  use WorkflowExecutionDataAccessTrait;

  /**
   * How many recent pipelines the existing-pipeline selector offers.
   *
   * A workflow gains a pipeline per run, so this list is a window onto the
   * run history rather than all of it; the form says so when it truncates.
   */
  private const RECENT_PIPELINE_LIMIT = 25;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * The orchestrator plugin manager.
   *
   * @var \Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorPluginManager
   */
  protected OrchestratorPluginManager $orchestratorManager;

  /**
   * The orchestrator helper.
   *
   * @var \Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface
   */
  protected OrchestratorHelperInterface $orchestratorHelper;

  /**
   * The logger service.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected LoggerInterface $logger;

  /**
   * The job generation service.
   *
   * @var \Drupal\flowdrop_pipeline\Service\JobGenerationService
   */
  protected JobGenerationService $jobGenerationService;

  /**
   * The date formatter service.
   *
   * @var \Drupal\Core\Datetime\DateFormatterInterface
   */
  protected DateFormatterInterface $dateFormatter;

  /**
   * The asynchronous orchestrator.
   *
   * @var \Drupal\flowdrop_runtime\Service\Orchestrator\AsynchronousOrchestrator
   */
  protected AsynchronousOrchestrator $asynchronousOrchestrator;

  /**
   * The synchronous pipeline orchestrator.
   *
   * @var \Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousPipelineOrchestrator
   */
  protected SynchronousPipelineOrchestrator $synchronousPipelineOrchestrator;

  /**
   * The messenger service.
   *
   * @var \Drupal\Core\Messenger\MessengerInterface
   */
  protected MessengerInterface $messengerService;

  /**
   * Constructs a new WorkflowExecutionForm.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorPluginManager $orchestrator_manager
   *   The orchestrator plugin manager.
   * @param \Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface $orchestrator_helper
   *   The orchestrator helper.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger service.
   * @param \Drupal\flowdrop_pipeline\Service\JobGenerationService $job_generation_service
   *   The job generation service.
   * @param \Drupal\Core\Datetime\DateFormatterInterface $date_formatter
   *   The date formatter service.
   * @param \Drupal\flowdrop_runtime\Service\Orchestrator\AsynchronousOrchestrator $asynchronous_orchestrator
   *   The asynchronous orchestrator.
   * @param \Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousPipelineOrchestrator $synchronous_pipeline_orchestrator
   *   The synchronous pipeline orchestrator.
   * @param \Drupal\Core\Messenger\MessengerInterface $messenger
   *   The messenger service.
   */
  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    OrchestratorPluginManager $orchestrator_manager,
    OrchestratorHelperInterface $orchestrator_helper,
    LoggerInterface $logger,
    JobGenerationService $job_generation_service,
    DateFormatterInterface $date_formatter,
    AsynchronousOrchestrator $asynchronous_orchestrator,
    SynchronousPipelineOrchestrator $synchronous_pipeline_orchestrator,
    MessengerInterface $messenger,
  ) {
    $this->entityTypeManager = $entity_type_manager;
    $this->orchestratorManager = $orchestrator_manager;
    $this->orchestratorHelper = $orchestrator_helper;
    $this->logger = $logger;
    $this->jobGenerationService = $job_generation_service;
    $this->dateFormatter = $date_formatter;
    $this->asynchronousOrchestrator = $asynchronous_orchestrator;
    $this->synchronousPipelineOrchestrator = $synchronous_pipeline_orchestrator;
    $this->messengerService = $messenger;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get("entity_type.manager"),
      $container->get("flowdrop_orchestration.plugin_manager"),
      $container->get("flowdrop_orchestration.helper"),
      $container->get("logger.factory")->get("flowdrop_runtime"),
      $container->get("flowdrop_pipeline.job_generation"),
      $container->get("date.formatter"),
      $container->get("flowdrop_runtime.asynchronous_orchestrator"),
      $container->get("flowdrop_runtime.synchronous_pipeline_orchestrator"),
      $container->get("messenger")
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return "flowdrop_runtime_workflow_execution_form";
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   An associative array containing the structure of the form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current state of the form.
   *
   * @return array<string, mixed>
   *   The form structure.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    // Add form description.
    $form["description"] = [
      "#type" => "markup",
      "#markup" => "<p>" . $this->t("Execute a workflow by selecting it and choosing to create a new pipeline or use an existing one.") . "</p>",
    ];

    // Step 1: Workflow Selection.
    $this->buildWorkflowSelection($form, $form_state);

    // Dynamic container for pipeline options.
    $form["pipeline_options_wrapper"] = [
      "#type" => "container",
      "#prefix" => '<div id="pipeline-options-wrapper">',
      "#suffix" => '</div>',
    ];

    // Get selected workflow.
    $selected_workflow_id = $form_state->getValue("workflow_id");
    if (is_string($selected_workflow_id) && $selected_workflow_id !== "") {
      $this->buildPipelineOptions($form, $form_state, $selected_workflow_id);
    }

    return $form;
  }

  /**
   * Builds the workflow selection section.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  protected function buildWorkflowSelection(array &$form, FormStateInterface $form_state): void {
    $form["workflow_selection"] = [
      "#type" => "fieldset",
      "#title" => $this->t("Step 1: Select Workflow"),
      "#description" => $this->t("Choose a workflow to execute."),
    ];

    // Build workflow options.
    $workflow_options = $this->buildWorkflowOptions();

    if (empty($workflow_options)) {
      $form["workflow_selection"]["no_workflows"] = [
        "#type" => "markup",
        "#markup" => "<p><em>" . $this->t("No workflows are available. Please create a workflow first.") . "</em></p>",
      ];

      $form["workflow_selection"]["create_link"] = [
        "#type" => "link",
        "#title" => $this->t("Create a new workflow"),
        "#url" => Url::fromRoute("entity.flowdrop_workflow.add_form"),
        "#attributes" => ["class" => ["button", "button--primary"]],
      ];

      return;
    }

    $form["workflow_selection"]["workflow_id"] = [
      "#type" => "select",
      "#title" => $this->t("Workflow"),
      "#description" => $this->t("Select the workflow you want to execute."),
      "#options" => $workflow_options,
      "#empty_option" => $this->t("- Select a workflow -"),
      "#required" => TRUE,
      "#ajax" => [
        "callback" => "::workflowSelectedCallback",
        "wrapper" => "pipeline-options-wrapper",
        "event" => "change",
      ],
    ];
  }

  /**
   * Builds the pipeline options section.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param string $workflow_id
   *   The selected workflow ID.
   */
  protected function buildPipelineOptions(array &$form, FormStateInterface $form_state, string $workflow_id): void {
    // Load workflow and display info.
    $workflow = $this->entityTypeManager
      ->getStorage("flowdrop_workflow")
      ->load($workflow_id);

    $wrapper = self::arrayValue($form["pipeline_options_wrapper"] ?? NULL);
    if (!$workflow instanceof WorkflowDefinitionInterface) {
      $wrapper["error"] = [
        "#type" => "markup",
        "#markup" => "<p class='messages messages--error'>" . $this->t("Selected workflow could not be loaded.") . "</p>",
      ];
      $form["pipeline_options_wrapper"] = $wrapper;
      return;
    }
    $form["pipeline_options_wrapper"] = $wrapper;

    // Display workflow information.
    $this->buildWorkflowInfo($form, $workflow);

    // Step 2: Pipeline Selection or Generation.
    $wrapper = self::arrayValue($form["pipeline_options_wrapper"]);
    $wrapper["pipeline_action"] = [
      "#type" => "fieldset",
      "#title" => $this->t("Step 2: Pipeline Options"),
      "#description" => $this->t("Choose to create a new pipeline or use an existing one."),
    ];

    // Get existing pipelines for this workflow.
    $existing_pipelines = $this->getExistingPipelinesForWorkflow($workflow_id, self::RECENT_PIPELINE_LIMIT);

    $pipeline_action_options = [
      "new" => $this->t("Generate a new pipeline"),
    ];

    if (!empty($existing_pipelines)) {
      $pipeline_action_options["existing"] = $this->t("Use an existing pipeline");
    }

    $default_action = $form_state->getValue("pipeline_action", "new");

    $wrapper["pipeline_action"]["action"] = [
      "#type" => "radios",
      "#title" => $this->t("Pipeline Action"),
      "#options" => $pipeline_action_options,
      "#default_value" => $default_action,
      "#required" => TRUE,
      "#ajax" => [
        "callback" => "::pipelineActionCallback",
        "wrapper" => "pipeline-details-wrapper",
        "event" => "change",
      ],
    ];

    // Pipeline details container.
    $wrapper["pipeline_details"] = [
      "#type" => "container",
      "#prefix" => '<div id="pipeline-details-wrapper">',
      "#suffix" => '</div>',
    ];
    $form["pipeline_options_wrapper"] = $wrapper;

    $selected_action = $form_state->getValue("action", $default_action);

    if ($selected_action === "existing" && !empty($existing_pipelines)) {
      // Show existing pipeline selection.
      $this->buildExistingPipelineSelection($form, $existing_pipelines, $workflow_id);
    }
    else {
      // Show new pipeline options.
      $this->buildNewPipelineOptions($form, $form_state, $workflow);
    }

    // Step 3: Execution Options.
    $this->buildExecutionOptions($form, $form_state);
  }

  /**
   * Builds the workflow information display.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow entity.
   */
  protected function buildWorkflowInfo(array &$form, WorkflowDefinitionInterface $workflow): void {
    $nodes = $workflow->getNodes();
    $edges = $workflow->getEdges();

    $wrapper = self::arrayValue($form["pipeline_options_wrapper"] ?? NULL);
    $wrapper["workflow_info"] = [
      "#type" => "details",
      "#title" => $this->t("Workflow Information: @label", ["@label" => $workflow->label() ?? ""]),
      "#open" => TRUE,
    ];

    $wrapper["workflow_info"]["info_table"] = [
      "#type" => "table",
      "#header" => [$this->t("Property"), $this->t("Value")],
      "#rows" => [
        [$this->t("ID"), $workflow->id()],
        [$this->t("Label"), $workflow->label()],
        [$this->t("Description"), $workflow->getDescription() ?: $this->t("No description")],
        [$this->t("Nodes"), count($nodes)],
        [$this->t("Edges"), count($edges)],
        [
          $this->t("Created"),
          $workflow->getCreated() ?
          $this->dateFormatter->format($workflow->getCreated(), "short") :
          $this->t("Unknown"),
        ],
        [
          $this->t("Last Modified"),
          $workflow->getChanged() ?
          $this->dateFormatter->format($workflow->getChanged(), "short") :
          $this->t("Unknown"),
        ],
      ],
    ];

    // Show edit workflow link.
    $workflow_id = $workflow->id();
    if (is_string($workflow_id)) {
      $wrapper["workflow_info"]["edit_link"] = [
        "#type" => "link",
        "#title" => $this->t("Edit Workflow"),
        "#url" => Url::fromRoute("entity.flowdrop_workflow.edit_form", [
          "flowdrop_workflow" => $workflow_id,
        ]),
        "#attributes" => ["class" => ["button", "button--small"]],
      ];
    }
    $form["pipeline_options_wrapper"] = $wrapper;
  }

  /**
   * Builds the existing pipeline selection UI.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param array<int|string, \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface> $pipelines
   *   The most recent pipelines for the workflow, newest first.
   * @param string $workflow_id
   *   The workflow ID, used to report how many pipelines were not listed.
   */
  protected function buildExistingPipelineSelection(array &$form, array $pipelines, string $workflow_id): void {
    $section = [
      "#type" => "fieldset",
      "#title" => $this->t("Select Existing Pipeline"),
    ];

    // Label from the pipeline's own fields only. Job counts used to go here
    // too, but each one loads that pipeline's jobs, so labelling the list
    // scaled with execution history rather than with the list length.
    $pipeline_options = [];

    foreach ($pipelines as $pipeline) {
      $pipeline_id = $pipeline->id();
      if (!is_string($pipeline_id) && !is_int($pipeline_id)) {
        continue;
      }

      $created = $pipeline->get("created")->value;
      $label = sprintf(
        "%s [%s] - %s",
        $pipeline->label(),
        ucfirst($pipeline->getStatus()),
        is_numeric($created)
          ? $this->dateFormatter->format((int) $created, "short")
          : (string) $this->t("date unknown")
      );

      $pipeline_options[(string) $pipeline_id] = $label;
    }

    $section["existing_pipeline_id"] = [
      "#type" => "radios",
      "#title" => $this->t("Available Pipelines"),
      "#description" => $this->t("Select a pipeline that was previously generated from this workflow."),
      "#options" => $pipeline_options,
      "#required" => FALSE,
    ];

    // Say so when the list is a window onto a longer history, rather than
    // silently presenting the newest few as if they were all of them.
    $total = $this->countExistingPipelinesForWorkflow($workflow_id);
    if ($total > count($pipeline_options)) {
      $section["existing_pipeline_id"]["#description"] = $this->t(
        "Select a pipeline that was previously generated from this workflow. Showing the @shown most recent of @total; generate a new pipeline if the one you want is older.",
        ["@shown" => count($pipeline_options), "@total" => $total]
      );
    }

    // Option to regenerate jobs for selected pipeline.
    $section["regenerate_jobs"] = [
      "#type" => "checkbox",
      "#title" => $this->t("Regenerate jobs before execution"),
      "#description" => $this->t("If checked, existing jobs will be cleared and new jobs will be generated from the workflow definition. This is useful if the workflow has been modified."),
      "#default_value" => FALSE,
    ];

    // Option to reset pipeline status.
    $section["reset_pipeline"] = [
      "#type" => "checkbox",
      "#title" => $this->t("Reset pipeline and job status before execution"),
      "#description" => $this->t("If checked, the pipeline and all jobs will be reset to 'pending' status before execution."),
      "#default_value" => TRUE,
    ];

    $wrapper = self::arrayValue($form["pipeline_options_wrapper"] ?? NULL);
    $details = self::arrayValue($wrapper["pipeline_details"] ?? NULL);
    $details["existing_section"] = $section;
    $wrapper["pipeline_details"] = $details;
    $form["pipeline_options_wrapper"] = $wrapper;
  }

  /**
   * Builds the new pipeline options UI.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow entity.
   */
  protected function buildNewPipelineOptions(array &$form, FormStateInterface $form_state, WorkflowDefinitionInterface $workflow): void {
    $section = [
      "#type" => "fieldset",
      "#title" => $this->t("New Pipeline Configuration"),
    ];

    // Pipeline label.
    $default_label = sprintf("%s - %s", $workflow->label(), $this->dateFormatter->format(time(), "short"));

    $section["pipeline_label"] = [
      "#type" => "textfield",
      "#title" => $this->t("Pipeline Label"),
      "#description" => $this->t("A label for the new pipeline. Leave empty to auto-generate."),
      "#default_value" => $default_label,
      "#maxlength" => 255,
    ];

    // Pipeline description.
    $section["pipeline_description"] = [
      "#type" => "textarea",
      "#title" => $this->t("Pipeline Description"),
      "#description" => $this->t("An optional description for the new pipeline."),
      "#default_value" => sprintf("Generated from workflow: %s", $workflow->label()),
      "#rows" => 2,
    ];

    // Max concurrent jobs.
    $section["max_concurrent_jobs"] = [
      "#type" => "number",
      "#title" => $this->t("Max Concurrent Jobs"),
      "#description" => $this->t("Maximum number of jobs to run simultaneously."),
      "#default_value" => 5,
      "#min" => 1,
      "#max" => 100,
    ];

    // Retry strategy.
    $section["retry_strategy"] = [
      "#type" => "select",
      "#title" => $this->t("Retry Strategy"),
      "#description" => $this->t("How to handle job failures."),
      "#options" => [
        "individual" => $this->t("Individual - Retry each failed job independently"),
        "sequential" => $this->t("Sequential - Retry jobs in order"),
        "none" => $this->t("None - Do not retry failed jobs"),
      ],
      "#default_value" => "individual",
    ];

    $wrapper = self::arrayValue($form["pipeline_options_wrapper"] ?? NULL);
    $details = self::arrayValue($wrapper["pipeline_details"] ?? NULL);
    $details["new_section"] = $section;
    $wrapper["pipeline_details"] = $details;
    $form["pipeline_options_wrapper"] = $wrapper;
  }

  /**
   * Builds the execution options section.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  protected function buildExecutionOptions(array &$form, FormStateInterface $form_state): void {
    $execution_options = [
      "#type" => "fieldset",
      "#title" => $this->t("Step 3: Execution Options"),
      "#description" => $this->t("Configure how the pipeline should be executed."),
    ];

    // Executor selection.
    $executor_options = $this->buildExecutorOptions();

    $execution_options["executor_id"] = [
      "#type" => "radios",
      "#title" => $this->t("Execution Mode"),
      "#description" => $this->t("Choose how to execute the pipeline."),
      "#options" => $executor_options,
      "#default_value" => OrchestratorHelperInterface::SYNCHRONOUS,
      "#required" => TRUE,
    ];

    // Executor descriptions.
    $execution_options["executor_descriptions"] = [
      "#type" => "details",
      "#title" => $this->t("Execution Mode Details"),
      "#open" => FALSE,
    ];

    $definitions = $this->orchestratorManager->getDefinitions();
    $descriptions = [];
    foreach ($definitions as $id => $definition) {
      $definition = self::arrayValue($definition);
      $descriptions[] = sprintf(
        "<strong>%s</strong>: %s",
        Html::escape(self::stringValue($definition["label"] ?? "")),
        Html::escape(self::stringValue($definition["description"] ?? ""))
      );
    }

    $execution_options["executor_descriptions"]["content"] = [
      "#type" => "markup",
      "#markup" => "<ul><li>" . implode("</li><li>", $descriptions) . "</li></ul>",
    ];

    // Input data section.
    $execution_options["input_data_section"] = [
      "#type" => "details",
      "#title" => $this->t("Initial Input Data (Optional)"),
      "#description" => $this->t("Provide optional JSON-formatted input data for the pipeline execution."),
      "#open" => FALSE,
    ];

    $execution_options["input_data_section"]["initial_data"] = [
      "#type" => "textarea",
      "#title" => $this->t("Input Data (JSON)"),
      "#description" => $this->t("Enter valid JSON data to pass as initial input to the pipeline. Leave empty for no initial data."),
      "#default_value" => "{}",
      "#rows" => 5,
    ];

    // Execute immediately option.
    $execution_options["execute_immediately"] = [
      "#type" => "checkbox",
      "#title" => $this->t("Execute pipeline immediately after creation"),
      "#description" => $this->t("If checked, the pipeline will be executed automatically. If unchecked, the pipeline will be created but not started."),
      "#default_value" => TRUE,
    ];

    // Submit button.
    $actions = [
      "#type" => "actions",
    ];

    $actions["submit"] = [
      "#type" => "submit",
      "#value" => $this->t("Execute Workflow"),
      "#button_type" => "primary",
    ];

    $actions["create_only"] = [
      "#type" => "submit",
      "#value" => $this->t("Create Pipeline Only"),
      "#submit" => ["::submitCreateOnly"],
    ];

    $wrapper = self::arrayValue($form["pipeline_options_wrapper"] ?? NULL);
    $wrapper["execution_options"] = $execution_options;
    $wrapper["actions"] = $actions;
    $form["pipeline_options_wrapper"] = $wrapper;
  }

  /**
   * AJAX callback for workflow selection.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<mixed>
   *   The pipeline options wrapper.
   */
  public function workflowSelectedCallback(array &$form, FormStateInterface $form_state): array {
    return self::arrayValue($form["pipeline_options_wrapper"] ?? NULL);
  }

  /**
   * AJAX callback for pipeline action selection.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return \Drupal\Core\Ajax\AjaxResponse
   *   The AJAX response.
   */
  public function pipelineActionCallback(array &$form, FormStateInterface $form_state): AjaxResponse {
    $response = new AjaxResponse();
    $wrapper = self::arrayValue($form["pipeline_options_wrapper"] ?? NULL);
    $response->addCommand(new ReplaceCommand(
      "#pipeline-details-wrapper",
      self::arrayValue($wrapper["pipeline_details"] ?? NULL)
    ));
    return $response;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   An associative array containing the structure of the form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current state of the form.
   *
   * @param-out array<mixed> $form
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);

    // Validate workflow selection.
    $workflow_id = $form_state->getValue("workflow_id");
    if (!is_string($workflow_id) || $workflow_id === "") {
      $form_state->setErrorByName("workflow_id", $this->t("Please select a workflow."));
      return;
    }

    // Validate workflow exists.
    $workflow = $this->entityTypeManager
      ->getStorage("flowdrop_workflow")
      ->load($workflow_id);

    if (!$workflow instanceof WorkflowDefinitionInterface) {
      $form_state->setErrorByName("workflow_id", $this->t("The selected workflow does not exist."));
      return;
    }

    // Validate workflow has nodes.
    $nodes = $workflow->getNodes();
    if (empty($nodes)) {
      $form_state->setErrorByName("workflow_id", $this->t("The selected workflow has no nodes. Please add nodes to the workflow first."));
      return;
    }

    // Validate pipeline action.
    $pipeline_action = $form_state->getValue("action");
    if ($pipeline_action === "existing") {
      $existing_pipeline_id = $form_state->getValue("existing_pipeline_id");
      if (!is_string($existing_pipeline_id) && !is_int($existing_pipeline_id)) {
        $existing_pipeline_id = "";
      }
      if (empty($existing_pipeline_id)) {
        $form_state->setErrorByName("existing_pipeline_id", $this->t("Please select an existing pipeline."));
        return;
      }

      // Validate pipeline exists.
      $pipeline = $this->entityTypeManager
        ->getStorage("flowdrop_pipeline")
        ->load($existing_pipeline_id);

      if (!$pipeline instanceof FlowDropPipelineInterface) {
        $form_state->setErrorByName("existing_pipeline_id", $this->t("The selected pipeline does not exist."));
      }
    }

    // Validate executor selection.
    $executor_id = $form_state->getValue("executor_id");
    if (!is_string($executor_id) || $executor_id === "") {
      $form_state->setErrorByName("executor_id", $this->t("Please select an execution mode."));
      return;
    }

    // Validate executor exists.
    if (!$this->orchestratorManager->hasDefinition($executor_id)) {
      $form_state->setErrorByName("executor_id", $this->t("The selected execution mode is not available."));
      return;
    }

    // Validate input data JSON.
    $initial_data = $form_state->getValue("initial_data");
    if (is_string($initial_data) && $initial_data !== "" && $initial_data !== "{}") {
      $decoded = json_decode($initial_data, TRUE);
      if (json_last_error() !== JSON_ERROR_NONE) {
        $form_state->setErrorByName("initial_data", $this->t("The input data must be valid JSON. Error: @error", [
          "@error" => json_last_error_msg(),
        ]));
      }
    }
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   An associative array containing the structure of the form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current state of the form.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->processForm($form_state, TRUE);
  }

  /**
   * Submit handler for creating pipeline without execution.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitCreateOnly(array &$form, FormStateInterface $form_state): void {
    $this->processForm($form_state, FALSE);
  }

  /**
   * Processes the form submission.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param bool $execute
   *   Whether to execute the pipeline after creation.
   */
  protected function processForm(FormStateInterface $form_state, bool $execute): void {
    $workflow_id = self::stringValue($form_state->getValue("workflow_id"));
    $pipeline_action = $form_state->getValue("action");
    $executor_id = self::stringValue($form_state->getValue("executor_id"));
    $initial_data_json = $form_state->getValue("initial_data");
    $execute_immediately = (bool) $form_state->getValue("execute_immediately");

    // Parse initial data.
    $initial_data = [];
    if (is_string($initial_data_json) && $initial_data_json !== "" && $initial_data_json !== "{}") {
      $decoded = json_decode($initial_data_json, TRUE);
      if (is_array($decoded)) {
        $initial_data = self::stringKeyed($decoded);
      }
    }

    try {
      // Get or create the pipeline.
      if ($pipeline_action === "existing") {
        $pipeline = $this->handleExistingPipeline($form_state);
      }
      else {
        $pipeline = $this->createNewPipeline($form_state, $workflow_id);
      }

      if (!$pipeline instanceof FlowDropPipelineInterface) {
        $this->messengerService->addError($this->t("Failed to create or load the pipeline."));
        return;
      }

      // Set input data if provided.
      if (!empty($initial_data)) {
        $pipeline->setInputData($initial_data);
        $pipeline->save();
      }

      $this->logger->info("Pipeline @pipeline_id prepared for workflow @workflow_id", [
        "@pipeline_id" => $pipeline->id(),
        "@workflow_id" => $workflow_id,
      ]);

      // Execute if requested.
      if ($execute && $execute_immediately) {
        $this->executePipeline($pipeline, $executor_id);
      }
      else {
        $this->messengerService->addStatus($this->t("Pipeline '@label' created successfully. You can execute it later from the pipeline interaction page.", [
          "@label" => $pipeline->label() ?? "",
        ]));

        // Redirect to pipeline interaction form.
        $form_state->setRedirect(
          "flowdrop.execute.interact",
          [],
          ["query" => ["pipeline_id" => $pipeline->id()]]
        );
      }

    }
    catch (\Exception $e) {
      $this->messengerService->addError($this->t("Operation failed: @message", [
        "@message" => $e->getMessage(),
      ]));

      $this->logger->error("Workflow execution failed for workflow @workflow_id: @message", [
        "@workflow_id" => $workflow_id,
        "@message" => $e->getMessage(),
        "@trace" => $e->getTraceAsString(),
      ]);
    }
  }

  /**
   * Narrows a mixed value to a string, mirroring a plain (string) cast.
   *
   * @param mixed $value
   *   The raw value.
   * @param string $default
   *   The default used when the value is not castable.
   *
   * @return string
   *   The narrowed value.
   */
  private static function stringValue(mixed $value, string $default = ''): string {
    return is_scalar($value) || $value instanceof \Stringable ? (string) $value : $default;
  }

  /**
   * Narrows a mixed value to an array.
   *
   * @param mixed $value
   *   The raw value.
   *
   * @return array<mixed>
   *   The narrowed value, or an empty array.
   */
  private static function arrayValue(mixed $value): array {
    return is_array($value) ? $value : [];
  }

  /**
   * Re-keys an array with string keys.
   *
   * A decoded JSON object is string-keyed by construction; this exists to
   * state that shape over the untyped array json_decode() returns.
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

}
