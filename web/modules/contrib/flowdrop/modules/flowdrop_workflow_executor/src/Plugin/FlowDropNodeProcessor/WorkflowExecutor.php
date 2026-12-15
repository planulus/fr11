<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow_executor\Plugin\FlowDropNodeProcessor;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop_workflow_executor\Enum\WorkflowExecutionMode;
use Drupal\flowdrop_workflow_executor\Enum\WorkflowExecutionStatus;
use Drupal\flowdrop_workflow_executor\Service\WorkflowExecutionServiceInterface;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ConfigEdit\ConfigEdit;
use Drupal\flowdrop\DTO\ConfigEdit\ExternalEditLink;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ConfigEditProviderInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Workflow Executor node processor for FlowDrop workflows.
 *
 * This plugin enables executing another FlowDrop workflow
 * from within a workflow,
 * supporting synchronous (job), asynchronous (job_async), and fire-and-forget
 * (job_fire_forget) execution modes.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
#[FlowDropNodeProcessor(
  id: "workflow_executor",
  label: new TranslatableMarkup("Workflow Executor"),
  description: "Execute another FlowDrop workflow with configurable execution mode",
  version: "1.0.0"
)]
class WorkflowExecutor extends AbstractFlowDropNodeProcessor implements ConfigEditProviderInterface {

  /**
   * Constructs a WorkflowExecutor object.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\flowdrop_workflow_executor\Service\WorkflowExecutionServiceInterface $workflowExecutionService
   *   The workflow execution service.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected WorkflowExecutionServiceInterface $workflowExecutionService,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin_id for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   */
  public static function create(
    ContainerInterface $container,
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get("entity_type.manager"),
      $container->get("flowdrop_workflow_executor.service")
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getConfigEdit(): ConfigEdit {
    return new ConfigEdit(
      externalEditLink: new ExternalEditLink(
        url: "/admin/flowdrop/workflows/{workflow_id}/editor",
        label: "Edit Workflow",
        icon: "mdi:sitemap-outline",
        description: "Open the referenced workflow in the editor",
        parameterMapping: [
          "workflow_id" => "config.workflow_id",
        ],
        openInNewTab: TRUE,
      ),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function process(ParameterBagInterface $params): array {
    $workflowId = $params->getString("workflow_id", "");
    $inputData = [];
    foreach ($params->getArray("input_data", []) as $key => $value) {
      $inputData[(string) $key] = $value;
    }
    $modeStr = $params->getString("execution_mode", WorkflowExecutionMode::Job->value);
    // A backed enum's from() rejects an unknown case with a native \ValueError,
    // which is not a \RuntimeException and so escapes the error-edge channel
    // and fails the whole run instead of taking the edge. A mistyped
    // execution_mode is ordinary bad config, so signal it the way every other
    // processor signals bad input. Falling back to a default mode is the wrong
    // repair here: the mode decides whether the caller waits for the result,
    // so guessing it runs the workflow in a mode the author did not ask for.
    $executionMode = WorkflowExecutionMode::tryFrom($modeStr);
    if ($executionMode === NULL) {
      throw new \RuntimeException(sprintf('Unknown execution mode "%s".', $modeStr));
    }
    $timeout = $params->getInt("timeout", 300);
    $pollIntervalMs = $params->getInt("poll_interval_ms", 2000);

    // Load the workflow.
    $workflow = $this->entityTypeManager
      ->getStorage("flowdrop_workflow")
      ->load($workflowId);

    if (!$workflow instanceof WorkflowDefinitionInterface) {
      return [
        "success" => FALSE,
        "status" => WorkflowExecutionStatus::Failed->value,
        "error_message" => "Workflow not found: {$workflowId}",
        "session_id" => "",
        "job_id" => "",
        "outputs" => [],
        "execution_time_ms" => 0,
      ];
    }

    // Build parent context from current execution if available.
    $parentContext = [];
    $sessionMetadata = $params->getArray("__session_metadata", []);
    $rawParentContext = $sessionMetadata["workflow_executor_parent_context"] ?? NULL;
    if (is_array($rawParentContext)) {
      foreach ($rawParentContext as $key => $value) {
        $parentContext[(string) $key] = $value;
      }
    }

    // Execute the workflow.
    $result = $this->workflowExecutionService->execute(
      $workflow,
      $inputData,
      $executionMode,
      $timeout,
      $pollIntervalMs,
      $parentContext
    );

    return $result->toArray();
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    // Get available workflows for the dropdown.
    $workflowOptions = $this->getWorkflowOptions();

    // Build oneOf options for workflow selection.
    $workflowOneOf = [];
    foreach ($workflowOptions as $id => $label) {
      $workflowOneOf[] = ["const" => $id, "title" => $label];
    }

    return [
      "type" => "object",
      "properties" => [
        "workflow_id" => [
          "type" => "string",
          "title" => "Workflow",
          "description" => "Select the workflow to execute",
          "oneOf" => $workflowOneOf,
        ],
        "input_data" => [
          "type" => "object",
          "title" => "Input Data",
          "description" => "Data to pass to the child workflow (available in workflow metadata)",
          "additionalProperties" => TRUE,
          "default" => [],
        ],
        "execution_mode" => [
          "type" => "string",
          "title" => "Execution Mode",
          "description" => "How to execute the workflow",
          "oneOf" => [
            [
              "const" => WorkflowExecutionMode::Job->value,
              "title" => "Job (wait for completion)",
            ],
            [
              "const" => WorkflowExecutionMode::JobAsync->value,
              "title" => "Async (return session ID, get results later)",
            ],
            [
              "const" => WorkflowExecutionMode::JobFireForget->value,
              "title" => "Fire & Forget (no result tracking)",
            ],
          ],
          "default" => "job",
        ],
        "timeout" => [
          "type" => "integer",
          "title" => "Timeout (seconds)",
          "description" => "Maximum time to wait for completion (job mode only)",
          "default" => 300,
          "minimum" => 1,
          "maximum" => 3600,
        ],
        "poll_interval_ms" => [
          "type" => "integer",
          "title" => "Poll Interval (ms)",
          "description" => "How often to check for completion (job mode only)",
          "default" => 2000,
          "minimum" => 100,
          "maximum" => 30000,
        ],
      ],
      "required" => ["workflow_id"],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    return [
      "type" => "object",
      "properties" => [
        "success" => [
          "type" => "boolean",
          "description" => "Whether the workflow was executed/started successfully",
        ],
        "status" => [
          "type" => "string",
          "description" => "Execution status: completed, running, pending, failed, timeout",
          "enum" => [
            WorkflowExecutionStatus::Completed->value,
            WorkflowExecutionStatus::Running->value,
            WorkflowExecutionStatus::Pending->value,
            WorkflowExecutionStatus::Failed->value,
            WorkflowExecutionStatus::Timeout->value,
          ],
        ],
        "session_id" => [
          "type" => "string",
          "description" => "The session ID of the executed workflow (for async result retrieval)",
        ],
        "job_id" => [
          "type" => "string",
          "description" => "The job ID if available",
        ],
        "outputs" => [
          "type" => "object",
          "description" => "Outputs from the executed workflow (when completed)",
          "additionalProperties" => TRUE,
        ],
        "error_message" => [
          "type" => "string",
          "description" => "Error message if execution failed",
        ],
        "execution_time_ms" => [
          "type" => "integer",
          "description" => "Total execution time in milliseconds",
        ],
      ],
    ];
  }

  /**
   * Gets available workflows for the dropdown.
   *
   * @return array<string, string>
   *   Array of workflow IDs to labels.
   */
  protected function getWorkflowOptions(): array {
    $options = [];

    try {
      $workflows = $this->entityTypeManager
        ->getStorage("flowdrop_workflow")
        ->loadMultiple();

      foreach ($workflows as $workflow) {
        $options[(string) $workflow->id()] = (string) ($workflow->label() ?? $workflow->id());
      }
    }
    catch (\Exception $e) {
      // Return empty options on error.
    }

    return $options;
  }

}
