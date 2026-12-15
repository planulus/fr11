<?php

declare(strict_types=1);

namespace Drupal\flowdrop_trigger\Service;

use Drupal\flowdrop\Constants\ReservedName;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\flowdrop\Service\JsonPath\JsonPathServiceInterface;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorInterface;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorPluginManager;
use Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Psr\Log\LoggerInterface;

/**
 * Builds orchestration requests from trigger configurations.
 *
 * Handles context building, orchestrator selection, pipeline ID generation,
 * and orchestrator-specific options mapping.
 *
 * @internal This class is not part of the public API and may change without notice.
 *
 * @phpstan-import-type TriggerOrchestratorSettingsArray from \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface
 */
class OrchestrationRequestBuilder {

  /**
   * Constructs an OrchestrationRequestBuilder.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorPluginManager $orchestratorManager
   *   The orchestrator plugin manager.
   * @param \Drupal\flowdrop\Service\JsonPath\JsonPathServiceInterface|null $jsonPathService
   *   The JSONPath service for data mapping.
   * @param \Psr\Log\LoggerInterface|null $logger
   *   The trigger log channel, for the payload plain-data check.
   */
  public function __construct(
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly OrchestratorPluginManager $orchestratorManager,
    protected readonly ?JsonPathServiceInterface $jsonPathService = NULL,
    protected readonly ?LoggerInterface $logger = NULL,
  ) {}

  /**
   * Build initial context from trigger config and event data.
   *
   * @param \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface $config
   *   The trigger configuration.
   * @param string $eventType
   *   The event type.
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity.
   * @param array<string, mixed> $entityData
   *   Serialized entity data.
   * @param array<string, mixed>|null $originalData
   *   Serialized original entity data.
   *
   * @return array<string, mixed>
   *   Initial context for workflow execution.
   */
  public function buildInitialContext(
    FlowDropTriggerConfigInterface $config,
    string $eventType,
    EntityInterface $entity,
    array $entityData,
    ?array $originalData,
  ): array {
    // The event type plugin is the payload boundary: it turns the live event
    // into plain data. An event type without a plugin (or one the config no
    // longer names) gets the generic entity payload.
    $plugin = $config->getEventTypePlugin();
    if ($plugin !== NULL && $plugin->getEventId() === $eventType) {
      $context = $plugin->extractTriggerData($entity, NULL, [
        "entity_data" => $entityData,
        "original_data" => $originalData,
      ]);
    }
    else {
      $context = [
        "event_type" => $eventType,
        "entity_type" => $entity->getEntityTypeId(),
        "entity_id" => $entity->id(),
        "bundle" => $entity->bundle(),
        "entity" => $entityData,
        "original" => $originalData,
        "original_entity" => $originalData,
        "is_new" => $entity->isNew(),
        "timestamp" => time(),
      ];
    }
    $context["trigger_config_id"] = $config->id();
    $context["trigger_node_id"] = $config->getNodeId();

    // Apply data mapping if configured.
    // Mappings can use JSONPath expressions (starting with "$") or
    // property paths.
    // Example mappings:
    // - "user_email" => "$.entity.email" (JSONPath expression)
    // - "user_name" => "entity.name" (Property path, legacy)
    // - "active_tags" => "$.entity.tags[?(@.active)]" (JSONPath filter)
    // - "static_value" => "literal:my_value" (Literal value)
    $mapping = $config->getInitialDataMapping();
    if (!empty($mapping) && $this->jsonPathService !== NULL) {
      $mappedData = $this->jsonPathService->applyMappings($context, $mapping);
      $context = array_merge($context, $mappedData);
    }
    elseif (!empty($mapping)) {
      // Fallback: merge mapping directly (legacy behavior).
      $context = array_merge($context, $mapping);
    }

    return $context;
  }

  /**
   * Shapes a firing's initial data: the event keyed to the trigger that fired.
   *
   * The event reaches the run on the firing trigger node's `event` input
   * (SCH-47), through the node-keyed initial data every launch uses
   * (DATA-6). Every other trigger node in the workflow gets nothing there and
   * skips itself (CFG-21), so no strategy needs to know which one fired.
   *
   * The payload's scalar entries are also kept flat, beside the keyed event,
   * for what reads the run's initial data directly rather than the trigger's
   * output: the trigger ids, the event type, the entity reference the
   * Entity Context node falls back to, and the invocation `source` marker
   * poll scoping looks for. Structured values (serialized entities, form
   * values) travel only once, in the event.
   *
   * @param \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface $config
   *   The trigger configuration.
   * @param array<string, mixed> $payload
   *   The event payload.
   *
   * @return array<string, mixed>
   *   The run's initial data.
   */
  public function deliverEvent(FlowDropTriggerConfigInterface $config, array $payload): array {
    // Development check, active only while assertions are: a payload is
    // stored as JSON, so anything that changes on the round trip (an object,
    // a float key) would reach the run as something else. Name the key.
    assert($this->assertPlainPayload($payload, (string) $config->getEventType()));
    $initialData = array_filter(
      $payload,
      static fn(mixed $value): bool => $value === NULL || is_scalar($value),
    );
    $initialData["trigger_config_id"] = $config->id();
    $initialData["trigger_node_id"] = $config->getNodeId();
    $initialData[$config->getNodeId()] = [ReservedName::PORT_EVENT => $payload];
    return $initialData;
  }

  /**
   * Logs each top-level payload key that does not survive a JSON round trip.
   *
   * @param array<string, mixed> $payload
   *   The event payload.
   * @param string $eventType
   *   The event type, for the message.
   *
   * @return true
   *   Always, so it can sit inside assert() without failing the firing.
   */
  private function assertPlainPayload(array $payload, string $eventType): bool {
    foreach ($payload as $key => $value) {
      $encoded = json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
      if ($encoded === FALSE || json_decode($encoded, TRUE) !== $value) {
        $this->logger?->error("The @event payload key \"@key\" is not plain data: it changes when stored as JSON.", [
          "@event" => $eventType,
          "@key" => $key,
        ]);
      }
    }
    return TRUE;
  }

  /**
   * Get orchestrator instance from config settings.
   *
   * @param \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface $config
   *   The trigger configuration.
   * @param string $eventType
   *   The event type.
   *
   * @return \Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorInterface
   *   The orchestrator instance.
   */
  public function getOrchestrator(
    FlowDropTriggerConfigInterface $config,
    string $eventType,
  ): OrchestratorInterface {
    $settings = $config->getOrchestratorSettings();
    $orchestratorType = $settings["type"] ?? "default";

    if ($orchestratorType === "default") {
      // Use event type's default.
      $plugin = $config->getEventTypePlugin();
      if ($plugin !== NULL) {
        $orchestratorType = $plugin->getDefaultOrchestrator();
      }
      else {
        // Fallback to general settings default orchestrator.
        $generalSettings = $this->configFactory->get("flowdrop_trigger.settings");
        $defaultOrchestrator = $generalSettings->get("default_orchestrator");
        $orchestratorType = is_string($defaultOrchestrator)
          ? $defaultOrchestrator
          : OrchestratorHelperInterface::ASYNCHRONOUS;
      }
    }

    // Presave events must be synchronous (basic synchronous, not
    // pipeline-based).
    // This ensures presave events complete during the entity save process.
    if (str_contains($eventType, ".presave")) {
      $orchestratorType = OrchestratorHelperInterface::SYNCHRONOUS;
    }

    // Validate orchestrator type exists.
    if (!$this->orchestratorManager->hasDefinition($orchestratorType)) {
      $orchestratorType = OrchestratorHelperInterface::ASYNCHRONOUS;
    }

    return $this->orchestratorManager->createInstance($orchestratorType);
  }

  /**
   * Determine pipeline ID based on mode.
   *
   * @param \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface $config
   *   The trigger configuration.
   * @param TriggerOrchestratorSettingsArray $settings
   *   Orchestrator settings.
   *
   * @return string
   *   The pipeline ID to use.
   */
  public function determinePipelineId(
    FlowDropTriggerConfigInterface $config,
    array $settings,
  ): string {
    $mode = $settings["pipeline_mode"] ?? "new";
    $configId = $config->id() !== "" ? $config->id() : "unknown";

    return match ($mode) {
      "reuse" => $settings["pipeline_id"] ?? sprintf("trigger_%s", $configId),
      "singleton" => sprintf("singleton_%s", $configId),
      default => sprintf("trigger_%s_%d_%s", $configId, time(), uniqid()),
    };
  }

  /**
   * Build orchestration options from trigger orchestrator settings.
   *
   * Creates a complete options array for OrchestrationRequest that includes
   * all orchestrator-specific settings. This ensures that each orchestrator
   * type receives its specific configuration (e.g., stategraph settings,
   * pipeline settings, queue settings, etc.).
   *
   * @param TriggerOrchestratorSettingsArray $orchestratorSettings
   *   The orchestrator settings from the trigger configuration.
   * @param string $configId
   *   The trigger configuration ID.
   * @param string $eventType
   *   The event type that triggered the execution.
   * @param string|null $entityType
   *   The entity type (for entity triggers).
   * @param string|int|null $entityId
   *   The entity ID (for entity triggers).
   * @param string|null $formId
   *   The form ID (for form triggers).
   *
   * @return array<string, mixed>
   *   The complete options array for OrchestrationRequest.
   */
  public function buildOrchestrationOptions(
    array $orchestratorSettings,
    string $configId,
    string $eventType,
    ?string $entityType = NULL,
    string|int|null $entityId = NULL,
    ?string $formId = NULL,
  ): array {
    // Start with trigger metadata that all orchestrators might need.
    $options = [
      "trigger_config_id" => $configId,
      "trigger_event" => $eventType,
    ];

    // Add entity-specific metadata if present.
    if ($entityType !== NULL) {
      $options["trigger_entity_type"] = $entityType;
    }
    if ($entityId !== NULL) {
      $options["trigger_entity_id"] = $entityId;
    }

    // Add form-specific metadata if present.
    if ($formId !== NULL) {
      $options["trigger_form_id"] = $formId;
    }

    // Add common settings that most orchestrators use.
    $options["priority"] = $orchestratorSettings["priority"] ?? "normal";
    $options["timeout"] = $orchestratorSettings["timeout"] ?? 300;

    // Add retry settings (used by pipeline-based orchestrators).
    if (isset($orchestratorSettings["retry"])) {
      $options["retry"] = $orchestratorSettings["retry"];
    }

    // Add pipeline-specific settings.
    if (isset($orchestratorSettings["pipeline_mode"])) {
      $options["pipeline_mode"] = $orchestratorSettings["pipeline_mode"];
    }
    if (isset($orchestratorSettings["pipeline_id"])) {
      $options["pipeline_id"] = $orchestratorSettings["pipeline_id"];
    }
    if (isset($orchestratorSettings["max_concurrent_jobs"])) {
      $options["max_concurrent_jobs"] = $orchestratorSettings["max_concurrent_jobs"];
    }
    if (isset($orchestratorSettings["job_priority_strategy"])) {
      $options["job_priority_strategy"] = $orchestratorSettings["job_priority_strategy"];
    }
    if (isset($orchestratorSettings["retry_strategy"])) {
      $options["retry_strategy"] = $orchestratorSettings["retry_strategy"];
    }

    // Add StateGraph-specific settings.
    // The stategraph orchestrator expects these in options["stategraph"].
    if (isset($orchestratorSettings["stategraph"]) && is_array($orchestratorSettings["stategraph"])) {
      // Convert from the trigger config format to the ExecutionConfig format.
      $stategraphSettings = $orchestratorSettings["stategraph"];
      $options["stategraph"] = [
        "checkpointerType" => $stategraphSettings["checkpointer_type"] ?? "memory",
        "maxIterations" => $stategraphSettings["max_iterations"] ?? 100,
        "createCheckpoints" => $stategraphSettings["create_checkpoints"] ?? TRUE,
        "debugMode" => $stategraphSettings["debug_mode"] ?? FALSE,
        "threadId" => $stategraphSettings["thread_id"] ?? NULL,
        "resumeFromCheckpoint" => $stategraphSettings["resume_from_checkpoint"] ?? NULL,
      ];
    }

    // Add asynchronous orchestrator settings.
    if (isset($orchestratorSettings["queue_name"])) {
      $options["queue_name"] = $orchestratorSettings["queue_name"];
    }
    if (isset($orchestratorSettings["batch_size"])) {
      $options["batch_size"] = $orchestratorSettings["batch_size"];
    }

    return $options;
  }

  /**
   * Convert workflow entity to array.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow entity.
   *
   * @return array<string, mixed>
   *   Workflow data as array.
   */
  public function workflowToArray(WorkflowDefinitionInterface $workflow): array {
    return [
      "id" => $workflow->id(),
      "label" => $workflow->getLabel(),
      "description" => $workflow->getDescription(),
      "nodes" => $workflow->getNodes(),
      "edges" => $workflow->getEdges(),
      "metadata" => $workflow->getMetadata(),
    ];
  }

  /**
   * Build a complete OrchestrationRequest for an entity trigger.
   *
   * @param \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface $config
   *   The trigger configuration.
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow entity.
   * @param string $eventType
   *   The event type.
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity.
   * @param array<string, mixed> $entityData
   *   Serialized entity data.
   * @param array<string, mixed>|null $originalData
   *   Serialized original entity data.
   *
   * @return \Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest
   *   The orchestration request.
   */
  public function buildEntityRequest(
    FlowDropTriggerConfigInterface $config,
    WorkflowDefinitionInterface $workflow,
    string $eventType,
    EntityInterface $entity,
    array $entityData,
    ?array $originalData,
  ): OrchestrationRequest {
    $configId = (string) $config->id();
    $workflowId = (string) $workflow->id();
    $orchestratorSettings = $config->getOrchestratorSettings();

    $initialContext = $this->buildInitialContext($config, $eventType, $entity, $entityData, $originalData);
    $pipelineId = $this->determinePipelineId($config, $orchestratorSettings);
    $options = $this->buildOrchestrationOptions(
      $orchestratorSettings,
      $configId,
      $eventType,
      $entity->getEntityTypeId(),
      $entity->id()
    );

    return new OrchestrationRequest(
      workflowId: $workflowId,
      pipelineId: $pipelineId,
      workflow: $this->workflowToArray($workflow),
      initialData: $this->deliverEvent($config, $initialContext),
      options: $options,
    );
  }

  /**
   * Build a complete OrchestrationRequest for a form trigger.
   *
   * @param \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface $config
   *   The trigger configuration.
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow entity.
   * @param string $eventType
   *   The event type.
   * @param string $formId
   *   The form ID.
   * @param array<string, mixed> $triggerData
   *   Extracted trigger data.
   *
   * @return \Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest
   *   The orchestration request.
   */
  public function buildFormRequest(
    FlowDropTriggerConfigInterface $config,
    WorkflowDefinitionInterface $workflow,
    string $eventType,
    string $formId,
    array $triggerData,
  ): OrchestrationRequest {
    $configId = (string) $config->id();
    $workflowId = (string) $workflow->id();
    $orchestratorSettings = $config->getOrchestratorSettings();

    $initialContext = array_merge($triggerData, [
      "trigger_config_id" => $configId,
      "trigger_node_id" => $config->getNodeId(),
    ]);

    $pipelineId = $this->determinePipelineId($config, $orchestratorSettings);
    $options = $this->buildOrchestrationOptions(
      $orchestratorSettings,
      $configId,
      $eventType,
      NULL,
      NULL,
      $formId
    );

    return new OrchestrationRequest(
      workflowId: $workflowId,
      pipelineId: $pipelineId,
      workflow: $this->workflowToArray($workflow),
      initialData: $this->deliverEvent($config, $initialContext),
      options: $options,
    );
  }

  /**
   * Build a complete OrchestrationRequest for a cron trigger.
   *
   * @param \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface $config
   *   The trigger configuration.
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow entity.
   * @param string $eventType
   *   The event type.
   * @param array<string, mixed> $triggerData
   *   Extracted trigger data.
   * @param array<string, mixed> $cronState
   *   Cron execution state (run_count, last_run).
   *
   * @return \Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest
   *   The orchestration request.
   */
  public function buildCronRequest(
    FlowDropTriggerConfigInterface $config,
    WorkflowDefinitionInterface $workflow,
    string $eventType,
    array $triggerData,
    array $cronState = [],
  ): OrchestrationRequest {
    $configId = (string) $config->id();
    $workflowId = (string) $workflow->id();
    $orchestratorSettings = $config->getOrchestratorSettings();

    $initialContext = array_merge($triggerData, [
      "trigger_config_id" => $configId,
      "trigger_node_id" => $config->getNodeId(),
    ]);

    // Add execution state info if available.
    if (!empty($cronState)) {
      $runCount = $cronState["run_count"] ?? 0;
      $initialContext["cron_execution_count"] = (is_numeric($runCount) ? (int) $runCount : 0) + 1;
      $initialContext["run_count"] = $initialContext["cron_execution_count"];
      $initialContext["cron_last_run"] = $cronState["last_run"] ?? NULL;
    }

    $pipelineId = $this->determinePipelineId($config, $orchestratorSettings);
    $options = $this->buildOrchestrationOptions(
      $orchestratorSettings,
      $configId,
      $eventType,
    );

    return new OrchestrationRequest(
      workflowId: $workflowId,
      pipelineId: $pipelineId,
      workflow: $this->workflowToArray($workflow),
      initialData: $this->deliverEvent($config, $initialContext),
      options: $options,
    );
  }

  /**
   * Build a complete OrchestrationRequest for an external invocation trigger.
   *
   * Used by flowdrop_orchestration_connector when an external automation
   * platform invokes a workflow through the Orchestration module's API. The
   * initial context is flat, exactly as it is for entity, form and cron
   * triggers, so the trigger node's "data" output carries the invocation
   * fields at the top level and downstream expressions do not have to be
   * keyed by node id.
   *
   * @param \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface $config
   *   The trigger configuration.
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow entity.
   * @param string $eventType
   *   The event type.
   * @param array<string, mixed> $triggerData
   *   Extracted trigger data, including the external platform's payload and
   *   the "source" marker that identifies the run as externally invoked --
   *   this array becomes the run's initial data, hence the pipeline's
   *   input_data, which is where poll scoping looks for that marker.
   * @param array<string, mixed> $options
   *   Extra options to merge over the built ones (e.g. the invocation id).
   *   Options configure the orchestrator; they do not reach input_data, so
   *   nothing a poll selects on belongs here.
   *
   * @return \Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest
   *   The orchestration request.
   */
  public function buildInvokeRequest(
    FlowDropTriggerConfigInterface $config,
    WorkflowDefinitionInterface $workflow,
    string $eventType,
    array $triggerData,
    array $options = [],
  ): OrchestrationRequest {
    $configId = (string) $config->id();
    $workflowId = (string) $workflow->id();
    $orchestratorSettings = $config->getOrchestratorSettings();

    $initialContext = array_merge($triggerData, [
      "trigger_config_id" => $configId,
      "trigger_node_id" => $config->getNodeId(),
    ]);

    $pipelineId = $this->determinePipelineId($config, $orchestratorSettings);
    $builtOptions = $this->buildOrchestrationOptions(
      $orchestratorSettings,
      $configId,
      $eventType,
    );

    return new OrchestrationRequest(
      workflowId: $workflowId,
      pipelineId: $pipelineId,
      workflow: $this->workflowToArray($workflow),
      initialData: $this->deliverEvent($config, $initialContext),
      options: array_merge($builtOptions, $options),
    );
  }

}
