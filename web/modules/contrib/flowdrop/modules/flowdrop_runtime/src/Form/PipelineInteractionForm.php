<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Form;

use Drupal\Component\Utility\Html;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Url;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_pipeline\Service\JobGenerationService;
use Drupal\flowdrop_pipeline\Service\PipelineRerunService;
use Drupal\flowdrop_pipeline\Service\RunTimelineBuilder;
use Drupal\flowdrop_runtime\Service\Orchestrator\AsynchronousOrchestrator;
use Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousPipelineOrchestrator;
use Drupal\flowdrop_runtime\Service\Runtime\PipelineCancellationAnnouncer;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Form for interacting with FlowDrop pipelines.
 *
 * Provides a user interface for executing, controlling, and monitoring
 * pipeline operations including start, pause, resume, cancel, and retry.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class PipelineInteractionForm extends FormBase {

  /**
   * The entity type manager.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * The queue factory.
   */
  protected QueueFactory $queueFactory;

  /**
   * The asynchronous orchestrator.
   */
  protected AsynchronousOrchestrator $asynchronousOrchestrator;

  /**
   * The synchronous pipeline orchestrator.
   */
  protected SynchronousPipelineOrchestrator $synchronousPipelineOrchestrator;

  /**
   * The messenger service.
   *
   * @var \Drupal\Core\Messenger\MessengerInterface
   */
  protected $messenger;

  /**
   * The logger service.
   */
  protected LoggerInterface $logger;

  /**
   * The job generation service.
   *
   * @var \Drupal\flowdrop_pipeline\Service\JobGenerationService
   */
  protected $jobGenerationService;

  /**
   * The date formatter service.
   *
   * @var \Drupal\Core\Datetime\DateFormatterInterface
   */
  protected $dateFormatter;

  /**
   * The pipeline rerun service.
   */
  protected PipelineRerunService $pipelineRerunService;

  /**
   * The pipeline cancellation announcer.
   */
  protected PipelineCancellationAnnouncer $cancellationAnnouncer;

  /**
   * Constructs a new PipelineInteractionForm.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\Core\Queue\QueueFactory $queue_factory
   *   The queue factory.
   * @param \Drupal\flowdrop_runtime\Service\Orchestrator\AsynchronousOrchestrator $asynchronous_orchestrator
   *   The asynchronous orchestrator.
   * @param \Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousPipelineOrchestrator $synchronous_pipeline_orchestrator
   *   The synchronous pipeline orchestrator.
   * @param \Drupal\Core\Messenger\MessengerInterface $messenger
   *   The messenger service.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger service.
   * @param \Drupal\flowdrop_pipeline\Service\JobGenerationService $job_generation_service
   *   The job generation service.
   * @param \Drupal\Core\Datetime\DateFormatterInterface $date_formatter
   *   The date formatter service.
   * @param \Drupal\flowdrop_pipeline\Service\PipelineRerunService $pipeline_rerun_service
   *   The pipeline rerun service.
   * @param \Drupal\flowdrop_runtime\Service\Runtime\PipelineCancellationAnnouncer $cancellation_announcer
   *   The pipeline cancellation announcer.
   */
  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    QueueFactory $queue_factory,
    AsynchronousOrchestrator $asynchronous_orchestrator,
    SynchronousPipelineOrchestrator $synchronous_pipeline_orchestrator,
    MessengerInterface $messenger,
    LoggerInterface $logger,
    JobGenerationService $job_generation_service,
    DateFormatterInterface $date_formatter,
    PipelineRerunService $pipeline_rerun_service,
    PipelineCancellationAnnouncer $cancellation_announcer,
  ) {
    $this->entityTypeManager = $entity_type_manager;
    $this->queueFactory = $queue_factory;
    $this->asynchronousOrchestrator = $asynchronous_orchestrator;
    $this->synchronousPipelineOrchestrator = $synchronous_pipeline_orchestrator;
    $this->messenger = $messenger;
    $this->logger = $logger;
    $this->jobGenerationService = $job_generation_service;
    $this->dateFormatter = $date_formatter;
    $this->pipelineRerunService = $pipeline_rerun_service;
    $this->cancellationAnnouncer = $cancellation_announcer;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get("entity_type.manager"),
      $container->get("queue"),
      $container->get("flowdrop_runtime.asynchronous_orchestrator"),
      $container->get("flowdrop_runtime.synchronous_pipeline_orchestrator"),
      $container->get("messenger"),
      $container->get("logger.factory")->get("flowdrop_runtime"),
      $container->get("flowdrop_pipeline.job_generation"),
      $container->get("date.formatter"),
      $container->get(PipelineRerunService::class),
      $container->get(PipelineCancellationAnnouncer::class),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return "flowdrop_runtime_pipeline_interaction_form";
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
    // Get pipeline from form state or request.
    $pipeline = $form_state->get("pipeline");
    if (!$pipeline) {
      $pipeline_id = $this->getRequest()->query->get("pipeline_id");
      if ($pipeline_id) {
        $pipeline = $this->entityTypeManager
          ->getStorage("flowdrop_pipeline")
          ->load($pipeline_id);
        $form_state->set("pipeline", $pipeline);
      }
    }

    if (!$pipeline instanceof FlowDropPipelineInterface) {
      // Pipeline selection if none provided.
      $form["pipeline_selection"] = [
        "#type" => "fieldset",
        "#title" => $this->t("Select Pipeline"),
        "#description" => $this->t("Choose a pipeline to interact with."),
      ];

      // An autocomplete rather than a select: the pipeline table is unbounded,
      // and labelling every option with its job counts loaded every job entity
      // on the site just to render this one element. Counts belong on the
      // pipeline information table, which is built once a pipeline is loaded.
      $form["pipeline_selection"]["pipeline_id"] = [
        "#type" => "entity_autocomplete",
        "#target_type" => "flowdrop_pipeline",
        "#title" => $this->t("Pipeline"),
        "#description" => $this->t("Start typing a pipeline label to find the pipeline you want to interact with."),
        "#required" => TRUE,
      ];

      $form["load_pipeline"] = [
        "#type" => "submit",
        "#value" => $this->t("Load Pipeline"),
        "#submit" => ["::loadPipelineSubmit"],
      ];

      return $form;
    }

    // Pipeline information display.
    $this->buildPipelineInfo($form, $pipeline);

    // Pipeline operations based on current status.
    $this->buildPipelineOperations($form, $form_state, $pipeline);

    // Pipeline monitoring.
    $this->buildPipelineMonitoring($form, $pipeline);

    return $form;
  }

  /**
   * Builds the pipeline information section.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline
   *   The pipeline entity.
   */
  protected function buildPipelineInfo(array &$form, FlowDropPipelineInterface $pipeline): void {
    $job_counts = $pipeline->calculateJobCounts();
    $status = $pipeline->getStatus();

    $form["pipeline_info"] = [
      "#type" => "fieldset",
      "#title" => $this->t("Pipeline Information"),
      "#collapsible" => FALSE,
    ];

    $form["pipeline_info"]["info_table"] = [
      "#type" => "table",
      "#header" => [$this->t("Property"), $this->t("Value")],
      "#rows" => [
        [$this->t("ID"), $pipeline->id()],
        [$this->t("Label"), $pipeline->label()],
        [$this->t("Status"), ucfirst($status)],
        [$this->t("Total Jobs"), $job_counts["total"]],
        [$this->t("Pending Jobs"), $job_counts[JobStatus::Pending->value]],
        [$this->t("Running Jobs"), $job_counts[JobStatus::Running->value]],
        [$this->t("Completed Jobs"), $job_counts[JobStatus::Completed->value]],
        [$this->t("Failed Jobs"), $job_counts[JobStatus::Failed->value]],
        [$this->t("Cancelled Jobs"), $job_counts[JobStatus::Cancelled->value]],
        [$this->t("Max Concurrent Jobs"), $pipeline->getMaxConcurrentJobs()],
        [$this->t("Retry Strategy"), ucfirst($pipeline->getRetryStrategy())],
        [
          $this->t("Started"),
          $pipeline->getStarted() ?
          $this->dateFormatter->format($pipeline->getStarted(), "short") :
          $this->t("Not started"),
        ],
        [
          $this->t("Completed"),
          $pipeline->getCompleted() ?
          $this->dateFormatter->format($pipeline->getCompleted(), "short") :
          $this->t("Not completed"),
        ],
      ],
    ];

    if ($pipeline->getErrorMessage()) {
      $form["pipeline_info"]["error_message"] = [
        "#type" => "details",
        "#title" => $this->t("Error Information"),
        "#open" => TRUE,
        "message" => [
          "#type" => "textarea",
          "#value" => $pipeline->getErrorMessage(),
          "#disabled" => TRUE,
          "#rows" => 3,
        ],
      ];
    }
  }

  /**
   * Builds the pipeline operations section.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline
   *   The pipeline entity.
   */
  protected function buildPipelineOperations(array &$form, FormStateInterface $form_state, FlowDropPipelineInterface $pipeline): void {
    $status = $pipeline->getStatus();

    $form["operations"] = [
      "#type" => "fieldset",
      "#title" => $this->t("Pipeline Operations"),
      "#collapsible" => FALSE,
    ];

    // Store pipeline in form state for operations.
    $form_state->set("pipeline", $pipeline);

    // Available operations based on status.
    $operations = [];

    switch ($status) {
      case PipelineStatus::Pending->value:
        $operations["start"] = [
          "label" => $this->t("Start Pipeline"),
          "description" => $this->t("Begin pipeline execution"),
          "class" => "button--primary",
        ];
        $operations["cancel"] = [
          "label" => $this->t("Cancel Pipeline"),
          "description" => $this->t("Cancel pipeline before execution"),
          "class" => "button--danger",
        ];
        break;

      case PipelineStatus::Running->value:
        $operations["pause"] = [
          "label" => $this->t("Pause Pipeline"),
          "description" => $this->t("Pause pipeline execution"),
          "class" => "button--warning",
        ];
        $operations["cancel"] = [
          "label" => $this->t("Cancel Pipeline"),
          "description" => $this->t("Cancel running pipeline"),
          "class" => "button--danger",
        ];
        $operations["reevaluate"] = [
          "label" => $this->t("Reevaluate Pipeline"),
          "description" => $this->t("Force reevaluation of job dependencies"),
          "class" => "button",
        ];
        break;

      case PipelineStatus::Paused->value:
        $operations["resume"] = [
          "label" => $this->t("Resume Pipeline"),
          "description" => $this->t("Resume paused pipeline"),
          "class" => "button--primary",
        ];
        $operations["cancel"] = [
          "label" => $this->t("Cancel Pipeline"),
          "description" => $this->t("Cancel paused pipeline"),
          "class" => "button--danger",
        ];
        break;

      case PipelineStatus::Failed->value:
        $operations["retry"] = [
          "label" => $this->t("Re-run as New Pipeline"),
          "description" => $this->t("Create and start a new run of this workflow with the original input data"),
          "class" => "button--primary",
        ];
        $operations["reset"] = [
          "label" => $this->t("Reset Pipeline"),
          "description" => $this->t("Reset pipeline to pending state"),
          "class" => "button",
        ];
        break;

      case PipelineStatus::Completed->value:
        $operations["restart"] = [
          "label" => $this->t("Re-run as New Pipeline"),
          "description" => $this->t("Create and start a new run of this workflow with the original input data"),
          "class" => "button",
        ];
        break;

      case PipelineStatus::Cancelled->value:
        $operations["restart"] = [
          "label" => $this->t("Re-run as New Pipeline"),
          "description" => $this->t("Create and start a new run of this workflow with the original input data"),
          "class" => "button",
        ];
        break;
    }

    // Generate jobs operation (always available for debugging).
    $operations["generate_jobs"] = [
      "label" => $this->t("Generate Jobs"),
      "description" => $this->t("(Re)generate jobs from workflow definition"),
      "class" => "button--secondary",
    ];

    // Clear jobs operation (always available for debugging).
    $operations["clear_jobs"] = [
      "label" => $this->t("Clear Jobs"),
      "description" => $this->t("Remove all jobs from this pipeline"),
      "class" => "button--danger",
    ];

    foreach ($operations as $operation => $config) {
      $form["operations"][$operation] = [
        "#type" => "submit",
        "#value" => $config["label"],
        "#name" => $operation,
        "#submit" => ["::operationSubmit"],
        "#attributes" => [
          "class" => [$config["class"]],
          "title" => $config["description"],
        ],
      ];

      // Add description as help text.
      $form["operations"][$operation . "_help"] = [
        "#type" => "item",
        "#markup" => '<small>' . Html::escape((string) $config["description"]) . '</small>',
      ];
    }

    // Execution mode selection for start/restart operations.
    if (in_array($status, [
      PipelineStatus::Pending->value,
      PipelineStatus::Failed->value,
      PipelineStatus::Completed->value,
      PipelineStatus::Cancelled->value,
    ], TRUE)) {
      $form["operations"]["execution_mode"] = [
        "#type" => "radios",
        "#title" => $this->t("Execution Mode"),
        "#description" => $this->t("Choose how to execute the pipeline."),
        "#options" => [
          OrchestratorHelperInterface::ASYNCHRONOUS => $this->t("Asynchronous (Queue-based, recommended)"),
          OrchestratorHelperInterface::SYNCHRONOUS => $this->t("Synchronous (Direct execution, for testing)"),
        ],
        "#default_value" => OrchestratorHelperInterface::ASYNCHRONOUS,
        "#weight" => -10,
      ];
    }
  }

  /**
   * Builds the pipeline monitoring section.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline
   *   The pipeline entity.
   */
  protected function buildPipelineMonitoring(array &$form, FlowDropPipelineInterface $pipeline): void {
    $form["monitoring"] = [
      "#type" => "fieldset",
      "#title" => $this->t("Pipeline Monitoring"),
      "#collapsible" => TRUE,
      "#collapsed" => FALSE,
    ];

    // Jobs status table.
    $jobs = $pipeline->getJobs();
    if (!empty($jobs)) {
      $form["monitoring"]["jobs_table"] = [
        "#type" => "table",
        "#header" => [
          $this->t("Job"),
          $this->t("Node ID"),
          $this->t("Status"),
          $this->t("Priority"),
          $this->t("Started"),
          $this->t("Completed"),
          $this->t("Error"),
        ],
        "#empty" => $this->t("No jobs found."),
      ];

      foreach ($jobs as $job) {
        $row = [];
        $row["label"] = ["#markup" => Html::escape((string) $job->label())];
        $row["node_id"] = ["#markup" => Html::escape($job->getNodeId())];
        $row["status"] = ["#markup" => Html::escape(ucfirst($job->getStatus()))];
        $row["priority"] = ["#markup" => Html::escape((string) $job->getPriority())];
        $row["started"] = [
          "#markup" => $job->getStarted() ?
          $this->dateFormatter->format($job->getStarted(), "short") :
          "-",
        ];
        $row["completed"] = [
          "#markup" => $job->getCompleted() ?
          $this->dateFormatter->format($job->getCompleted(), "short") :
          "-",
        ];
        $row["error"] = [
          "#markup" => $job->getErrorMessage() ?
          Html::escape(substr($job->getErrorMessage(), 0, 50)) . "..." :
          "-",
        ];

        $form["monitoring"]["jobs_table"][$job->id()] = $row;
      }
    }

    // Quick actions.
    $form["monitoring"]["actions"] = [
      "#type" => "actions",
    ];

    $form["monitoring"]["actions"]["refresh"] = [
      "#type" => "submit",
      "#value" => $this->t("Refresh"),
      "#submit" => ["::refreshSubmit"],
      "#attributes" => ["class" => ["button--small"]],
    ];

    $form["monitoring"]["actions"]["view_jobs"] = [
      "#type" => "link",
      "#title" => $this->t("View All Jobs"),
      "#url" => Url::fromRoute("flowdrop.pipeline.view", [
        "flowdrop_pipeline" => $pipeline->id(),
      ], ["fragment" => RunTimelineBuilder::TIMELINE_FRAGMENT]),
      "#attributes" => ["class" => ["button", "button--small"]],
    ];

    // Auto-refresh checkbox.
    $form["monitoring"]["auto_refresh"] = [
      "#type" => "checkbox",
      "#title" => $this->t("Auto-refresh every 30 seconds"),
      "#default_value" => FALSE,
      "#description" => $this->t("Automatically refresh this page to show updates."),
      "#attached" => [
        "library" => ["flowdrop_runtime/pipeline-monitor"],
      ],
    ];
  }

  /**
   * Submit handler for loading a pipeline.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function loadPipelineSubmit(array &$form, FormStateInterface $form_state): void {
    // The entity_autocomplete element resolves to the target entity's id,
    // which arrives as an int or a numeric string depending on the path taken
    // through validation.
    $pipeline_id = $form_state->getValue("pipeline_id");
    if ((is_string($pipeline_id) || is_int($pipeline_id)) && (string) $pipeline_id !== "") {
      $form_state->setRedirect(
        "flowdrop.execute.interact",
        [],
        ["query" => ["pipeline_id" => (string) $pipeline_id]]
      );
    }
  }

  /**
   * Submit handler for pipeline operations.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function operationSubmit(array &$form, FormStateInterface $form_state): void {
    $operation = $form_state->getTriggeringElement()["#name"] ?? "";
    $pipeline = $form_state->get("pipeline");

    if (!$pipeline instanceof FlowDropPipelineInterface) {
      $this->messenger->addError($this->t("Pipeline not found."));
      return;
    }

    $execution_mode = $form_state->getValue("execution_mode", OrchestratorHelperInterface::ASYNCHRONOUS);
    if (!is_string($execution_mode)) {
      $execution_mode = OrchestratorHelperInterface::ASYNCHRONOUS;
    }

    try {
      switch ($operation) {
        case "start":
          $this->startPipeline($pipeline, $execution_mode);
          break;

        case "pause":
          $this->pausePipeline($pipeline);
          break;

        case "resume":
          $this->resumePipeline($pipeline);
          break;

        case "cancel":
          $this->cancelPipeline($pipeline);
          break;

        case "retry":
        case "restart":
          $this->restartPipeline($pipeline, $execution_mode);
          break;

        case "reset":
          $this->resetPipeline($pipeline);
          break;

        case "reevaluate":
          $this->reevaluatePipeline($pipeline);
          break;

        case "generate_jobs":
          $this->generateJobs($pipeline);
          break;

        case "clear_jobs":
          $this->clearJobs($pipeline);
          break;

        default:
          $this->messenger->addError($this->t("Unknown operation: @op", ["@op" => is_scalar($operation) ? (string) $operation : gettype($operation)]));
          return;
      }

      $this->logger->info("Pipeline operation @op completed for pipeline @id", [
        "@op" => $operation,
        "@id" => $pipeline->id(),
      ]);

    }
    catch (\Exception $e) {
      $this->messenger->addError($this->t("Operation failed: @message", [
        "@message" => $e->getMessage(),
      ]));
      $this->logger->error("Pipeline operation @op failed for pipeline @id: @message", [
        "@op" => $operation,
        "@id" => $pipeline->id(),
        "@message" => $e->getMessage(),
      ]);
    }

    // Rebuild form to show updated status.
    $form_state->setRebuild(TRUE);
  }

  /**
   * Submit handler for refreshing the form.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function refreshSubmit(array &$form, FormStateInterface $form_state): void {
    $form_state->setRebuild(TRUE);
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
    // Main submit handler - most operations use operationSubmit instead.
  }

  /**
   * Starts a pipeline.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline
   *   The pipeline to start.
   * @param string $execution_mode
   *   The execution mode (asynchronous or synchronous).
   */
  protected function startPipeline(FlowDropPipelineInterface $pipeline, string $execution_mode): void {
    // Check if pipeline has jobs.
    $jobs = $pipeline->getJobs();
    if (empty($jobs)) {
      throw new \RuntimeException("Pipeline has no jobs. Please generate jobs first using the 'Generate Jobs' button.");
    }

    if ($execution_mode === OrchestratorHelperInterface::ASYNCHRONOUS) {
      if ($this->asynchronousOrchestrator->startPipeline($pipeline)) {
        $this->messenger->addStatus($this->t("Pipeline @label started successfully in asynchronous mode with @job_count jobs.", [
          "@label" => $pipeline->label() ?? "",
          "@job_count" => count($jobs),
        ]));
      }
      else {
        throw new \RuntimeException("Failed to start pipeline asynchronously");
      }
    }
    else {
      // Synchronous execution.
      try {
        $response = $this->synchronousPipelineOrchestrator->executePipeline($pipeline);

        $this->messenger->addStatus($this->t("Pipeline @label executed successfully in @time seconds. Status: @status", [
          "@label" => $pipeline->label() ?? "",
          "@time" => round($response->getExecutionTime(), 2),
          "@status" => $response->getStatus(),
        ]));

        if ($response->getStatus() === PipelineStatus::Failed->value) {
          $this->messenger->addWarning($this->t("Some jobs may have failed. Check the job details below."));
        }
      }
      catch (\Exception $e) {
        throw new \RuntimeException("Synchronous execution failed: " . $e->getMessage());
      }
    }
  }

  /**
   * Pauses a pipeline.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline
   *   The pipeline to pause.
   */
  protected function pausePipeline(FlowDropPipelineInterface $pipeline): void {
    $pipeline->pause();
    $pipeline->save();
    $this->messenger->addStatus($this->t("Pipeline @label paused.", [
      "@label" => $pipeline->label() ?? "",
    ]));
  }

  /**
   * Resumes a pipeline.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline
   *   The pipeline to resume.
   */
  protected function resumePipeline(FlowDropPipelineInterface $pipeline): void {
    $pipeline->resume();
    $pipeline->save();

    // Queue for execution.
    $queue = $this->queueFactory->get("flowdrop_runtime_pipeline_execution");
    $queue->createItem([
      "pipeline_id" => $pipeline->id(),
      "action" => "execute",
    ]);

    $this->messenger->addStatus($this->t("Pipeline @label resumed and queued for execution.", [
      "@label" => $pipeline->label() ?? "",
    ]));
  }

  /**
   * Cancels a pipeline.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline
   *   The pipeline to cancel.
   */
  protected function cancelPipeline(FlowDropPipelineInterface $pipeline): void {
    $pipeline->markAsCancelled();
    $pipeline->save();
    // Cancellation is a terminal outcome and is announced like every other
    // one (PipelineCompletedEvent with CANCELLED).
    $this->cancellationAnnouncer->announce($pipeline);
    $this->messenger->addStatus($this->t("Pipeline @label cancelled.", [
      "@label" => $pipeline->label() ?? "",
    ]));
  }

  /**
   * Re-runs a finished pipeline by creating and starting a NEW pipeline.
   *
   * A terminal pipeline (completed, failed, cancelled) is never resurrected
   * — restarting it in place would re-fire side-effecting nodes and make
   * cancellation non-durable. The new run copies the source run's input
   * data and carries a `rerun_of` marker; the source pipeline keeps its
   * final status.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline
   *   The finished pipeline to re-run.
   * @param string $execution_mode
   *   The execution mode.
   */
  protected function restartPipeline(FlowDropPipelineInterface $pipeline, string $execution_mode): void {
    $newPipeline = $this->pipelineRerunService->createRerun($pipeline);
    $this->startPipeline($newPipeline, $execution_mode);

    $this->messenger->addStatus($this->t("Created pipeline @new_label as a new run of @label; the original run keeps its final status.", [
      "@new_label" => $newPipeline->label() ?? "",
      "@label" => $pipeline->label() ?? "",
    ]));
  }

  /**
   * Resets a pipeline to pending state.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline
   *   The pipeline to reset.
   */
  protected function resetPipeline(FlowDropPipelineInterface $pipeline): void {
    $pipeline->setStatus(PipelineStatus::Pending->value);
    $pipeline->setStarted(0);
    $pipeline->setCompleted(0);
    $pipeline->setErrorMessage("");
    $pipeline->save();

    // Reset all jobs to pending.
    $jobs = $pipeline->getJobs();
    foreach ($jobs as $job) {
      $job->setStatus(JobStatus::Pending->value);
      $job->setStarted(0);
      $job->setCompleted(0);
      $job->setErrorMessage("");
      $job->setRetryCount(0);
      $job->save();
    }

    $this->messenger->addStatus($this->t("Pipeline @label reset to pending state.", [
      "@label" => $pipeline->label() ?? "",
    ]));
  }

  /**
   * Reevaluates a pipeline.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline
   *   The pipeline to reevaluate.
   */
  protected function reevaluatePipeline(FlowDropPipelineInterface $pipeline): void {
    $queue = $this->queueFactory->get("flowdrop_runtime_pipeline_execution");
    $queue->createItem([
      "pipeline_id" => $pipeline->id(),
      "action" => "reevaluate",
    ]);

    $this->messenger->addStatus($this->t("Pipeline @label queued for reevaluation.", [
      "@label" => $pipeline->label() ?? "",
    ]));
  }

  /**
   * Generates jobs for a pipeline.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline
   *   The pipeline to generate jobs for.
   */
  protected function generateJobs(FlowDropPipelineInterface $pipeline): void {
    $this->jobGenerationService->generateJobs($pipeline);

    $this->messenger->addStatus($this->t("Jobs generated for pipeline @label.", [
      "@label" => $pipeline->label() ?? "",
    ]));
  }

  /**
   * Clears jobs for a pipeline.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline
   *   The pipeline to clear jobs for.
   */
  protected function clearJobs(FlowDropPipelineInterface $pipeline): void {
    $this->jobGenerationService->clearJobs($pipeline);

    $this->messenger->addStatus($this->t("Jobs cleared for pipeline @label.", [
      "@label" => $pipeline->label() ?? "",
    ]));
  }

}
