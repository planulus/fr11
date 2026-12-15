<?php

declare(strict_types=1);

namespace Drupal\flowdrop_orchestration_connector\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface;
use Drupal\flowdrop_trigger\Service\EventTypePluginManager;
use Drupal\flowdrop_trigger\Service\OrchestrationRequestBuilder;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Psr\Log\LoggerInterface;

/**
 * Service to invoke FlowDrop workflows from external automation platforms.
 *
 * This service bridges the Orchestration module's API to FlowDrop's trigger
 * system. When an external platform calls a FlowDrop service via the
 * Orchestration module, this service:
 *
 * 1. Loads the trigger configuration for the requested workflow
 * 2. Builds the invocation context with the payload from the external platform
 * 3. Executes the workflow through FlowDrop's orchestrator system
 * 4. Returns the execution result to the external platform
 *
 * This approach ensures that:
 * - All workflow executions go through FlowDrop's standard pipeline/job system
 * - Trigger configurations (orchestrator settings, data mapping) are respected
 * - Execution history and logging work consistently
 *
 * @see \Drupal\flowdrop_orchestration_connector\ServicesProvider
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class InvokeTriggerService {

  /**
   * The event type ID for orchestration invocations.
   */
  public const EVENT_TYPE = "orchestration.invoke";

  /**
   * Marks a pipeline run as externally invoked through the Orchestration API.
   *
   * This lands in the pipeline entity's input_data, and nowhere else that
   * matters: OrchestrationInvoke::extractTriggerData() writes it under
   * "source", the request builder carries that through as the request's
   * initial data, and the orchestrator stores initial data as input_data.
   * PollEventSubscriber reads it back from $pipeline->getInputData()["source"]
   * to decide whether a terminal run is visible to an external platform.
   *
   * Orchestration *options* are not that path -- they configure the
   * orchestrator and never reach input_data -- so stamping the marker there
   * would scope nothing.
   *
   * Do not key on the presence of "trigger_config_id" instead: cron, entity
   * and form triggers set that too, so it would expose unrelated internal
   * pipelines to external platforms.
   */
  public const SOURCE = "orchestration";

  /**
   * Constructs a new InvokeTriggerService.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface $orchestratorHelper
   *   The orchestrator helper service.
   * @param \Drupal\flowdrop_trigger\Service\EventTypePluginManager $eventTypeManager
   *   The event type plugin manager.
   * @param \Drupal\flowdrop_trigger\Service\OrchestrationRequestBuilder $requestBuilder
   *   The shared orchestration request builder.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger service.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected OrchestratorHelperInterface $orchestratorHelper,
    protected EventTypePluginManager $eventTypeManager,
    protected OrchestrationRequestBuilder $requestBuilder,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Invoke a workflow trigger from an external platform.
   *
   * @param \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface $triggerConfig
   *   The trigger configuration to invoke.
   * @param array<string, mixed> $payload
   *   The payload data from the external platform.
   * @param array<string, mixed> $metadata
   *   Optional metadata about the invocation.
   *
   * @return array<string, mixed>
   *   The execution result containing:
   *   - execution_id: Unique execution identifier
   *   - status: Execution status (completed, failed, pending)
   *   - results: Workflow output data
   *   - execution_time: Time taken in seconds
   *   - metadata: Additional execution metadata
   *
   * @throws \InvalidArgumentException
   *   If the workflow or trigger configuration is invalid.
   * @throws \RuntimeException
   *   If workflow execution fails.
   */
  public function invoke(
    FlowDropTriggerConfigInterface $triggerConfig,
    array $payload = [],
    array $metadata = [],
  ): array {
    $configId = $triggerConfig->id();
    if ($configId === "") {
      throw new \InvalidArgumentException("Trigger configuration has no ID");
    }

    $workflowId = $triggerConfig->getWorkflowId();
    $nodeId = $triggerConfig->getNodeId();

    $this->logger->info("Invoking workflow @workflow via orchestration trigger @trigger", [
      "@workflow" => $workflowId,
      "@trigger" => $configId,
    ]);

    // Load the workflow.
    $workflowStorage = $this->entityTypeManager->getStorage("flowdrop_workflow");
    /** @var \Drupal\flowdrop_workflow\WorkflowDefinitionInterface|null $workflow */
    $workflow = $workflowStorage->load($workflowId);

    if ($workflow === NULL) {
      throw new \InvalidArgumentException("Workflow not found: {$workflowId}");
    }

    if (!$workflow->status()) {
      throw new \InvalidArgumentException("Workflow is disabled: {$workflowId}");
    }

    // Build invocation context for the event type plugin.
    $invocationId = uniqid("orch_", TRUE);
    $context = [
      "invocation_id" => $invocationId,
      "service_id" => "flowdrop::{$configId}",
      "workflow_id" => $workflowId,
      "trigger_config_id" => $configId,
      "trigger_node_id" => $nodeId,
      "payload" => $payload,
      "metadata" => $metadata,
    ];

    // Get the event type plugin to extract trigger data.
    try {
      $eventTypePlugin = $this->eventTypeManager->createInstance(self::EVENT_TYPE);
    }
    catch (\Exception $e) {
      throw new \RuntimeException("Failed to load orchestration.invoke event type: " . $e->getMessage());
    }

    // Extract trigger data using the event type plugin.
    $triggerData = $eventTypePlugin->extractTriggerData(NULL, NULL, $context);

    // Get orchestrator settings from trigger config.
    $orchestratorSettings = $triggerConfig->getOrchestratorSettings();
    $orchestratorType = $orchestratorSettings["type"] ?? OrchestratorHelperInterface::SYNCHRONOUS_PIPELINE;

    // The in-memory engine persists no pipeline entity, so its runs can never
    // be polled -- an external caller would wait for a result that will never
    // be published. Fall back to the entity-backed default rather than lose
    // the run silently.
    if ($orchestratorType === OrchestratorHelperInterface::SYNCHRONOUS) {
      $this->logger->warning("Trigger @trigger requests the in-memory @requested orchestrator, which persists no pipeline and so cannot be polled. Falling back to @fallback.", [
        "@trigger" => $configId,
        "@requested" => OrchestratorHelperInterface::SYNCHRONOUS,
        "@fallback" => OrchestratorHelperInterface::SYNCHRONOUS_PIPELINE,
      ]);
      $orchestratorType = OrchestratorHelperInterface::SYNCHRONOUS_PIPELINE;
    }

    // Get the orchestrator instance with fallback handling.
    $orchestrator = $this->orchestratorHelper->getInstance(
      $orchestratorType,
      OrchestratorHelperInterface::SYNCHRONOUS_PIPELINE
    );

    // Build the request through flowdrop_trigger's shared builder, the same
    // one entity, form and cron triggers use. It owns the flat initial-data
    // envelope and honours pipeline_mode via determinePipelineId().
    //
    // The externally-invoked marker is NOT passed here. Options configure the
    // orchestrator; they never reach the pipeline's input_data, which is what
    // poll scoping reads. $triggerData already carries "source" (see
    // OrchestrationInvoke::extractTriggerData()), and that is the copy the
    // orchestrator persists.
    $request = $this->requestBuilder->buildInvokeRequest(
      $triggerConfig,
      $workflow,
      self::EVENT_TYPE,
      $triggerData,
      [
        "orchestrator" => $orchestratorType,
        "invocation_id" => $invocationId,
      ],
    );

    // Execute the workflow.
    try {
      $response = $orchestrator->orchestrate($request);

      $this->logger->info("Workflow @workflow executed successfully via orchestration: @status", [
        "@workflow" => $workflowId,
        "@status" => $response->getStatus(),
      ]);

      return $this->normaliseExecutionId($response->toArray());
    }
    catch (\Exception $e) {
      $this->logger->error("Workflow @workflow execution failed: @message", [
        "@workflow" => $workflowId,
        "@message" => $e->getMessage(),
      ]);

      // Return error response in same format as success.
      return [
        "execution_id" => $invocationId,
        "status" => PipelineStatus::Failed->value,
        "results" => [],
        "execution_time" => 0,
        "metadata" => [
          "error" => $e->getMessage(),
          "workflow_id" => $workflowId,
          "trigger_config_id" => $configId,
        ],
      ];
    }
  }

  /**
   * Republish the pipeline entity id as the response's execution_id.
   *
   * The engines disagree about what execution_id means. The pipeline engines
   * return the entity id, but the asynchronous engine returns the synthetic
   * request id ("pipeline_<workflow>_<uniqid>") and puts the entity id in
   * metadata.pipeline_id. An external platform that keeps execution_id as its
   * correlation handle -- the obvious reading -- therefore cannot match an
   * async run against a later poll result.
   *
   * The pipeline entity id is the identifier the poll response returns as
   * "pipeline_id", so it is the one this adapter publishes. Runs with no
   * pipeline entity are left as they are: there is nothing to correlate
   * against, since they never appear in a poll either.
   *
   * @param array<string, mixed> $response
   *   The orchestration response array.
   *
   * @return array<string, mixed>
   *   The response with a correlatable execution_id.
   */
  protected function normaliseExecutionId(array $response): array {
    $metadata = $response["metadata"] ?? [];
    if (!is_array($metadata)) {
      return $response;
    }

    $pipelineId = $metadata["pipeline_id"] ?? NULL;
    if (!is_scalar($pipelineId) || $pipelineId === "") {
      return $response;
    }

    $response["execution_id"] = (string) $pipelineId;

    return $response;
  }

  /**
   * Load all trigger configurations for orchestration invokes.
   *
   * @return array<\Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface>
   *   Array of trigger configurations with event_type = orchestration.invoke.
   */
  public function loadOrchestrationTriggers(): array {
    $configStorage = $this->entityTypeManager->getStorage("flowdrop_trigger_config");
    $workflowStorage = $this->entityTypeManager->getStorage("flowdrop_workflow");

    /** @var \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface[] $configs */
    $configs = $configStorage->loadByProperties([
      "event_type" => self::EVENT_TYPE,
      "status" => TRUE,
    ]);

    // Filter out configs with missing or disabled workflows.
    $validConfigs = [];
    foreach ($configs as $config) {
      $workflow = $workflowStorage->load($config->getWorkflowId());
      if ($workflow instanceof WorkflowDefinitionInterface && $workflow->status()) {
        $validConfigs[] = $config;
      }
    }

    return $validConfigs;
  }

  /**
   * Load a specific trigger configuration by ID.
   *
   * @param string $triggerId
   *   The trigger configuration ID.
   *
   * @return \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface|null
   *   The trigger configuration or NULL if not found.
   */
  public function loadTrigger(string $triggerId): ?FlowDropTriggerConfigInterface {
    $configStorage = $this->entityTypeManager->getStorage("flowdrop_trigger_config");

    /** @var \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface|null $config */
    $config = $configStorage->load($triggerId);

    if ($config === NULL) {
      return NULL;
    }

    // Verify it's an orchestration invoke trigger.
    if ($config->getEventType() !== self::EVENT_TYPE) {
      return NULL;
    }

    return $config;
  }

  /**
   * Get the workflow entity for a trigger.
   *
   * @param \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface $triggerConfig
   *   The trigger configuration.
   *
   * @return \Drupal\flowdrop_workflow\WorkflowDefinitionInterface|null
   *   The workflow entity or NULL if not found.
   */
  public function getWorkflow(FlowDropTriggerConfigInterface $triggerConfig): ?WorkflowDefinitionInterface {
    $workflowStorage = $this->entityTypeManager->getStorage("flowdrop_workflow");

    /** @var \Drupal\flowdrop_workflow\WorkflowDefinitionInterface|null $workflow */
    $workflow = $workflowStorage->load($triggerConfig->getWorkflowId());

    return $workflow;
  }

}
