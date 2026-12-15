<?php

declare(strict_types=1);

namespace Drupal\flowdrop_orchestration_connector\Plugin\FlowDropEventType;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_orchestration_connector\Service\InvokeTriggerService;
use Drupal\flowdrop_trigger\Attribute\FlowDropEventType;
use Drupal\flowdrop_trigger\Enum\EventCategory;
use Drupal\flowdrop_trigger\FlowDropEventTypeInterface;
use Drupal\flowdrop_trigger\Plugin\FlowDropEventTypeBase;

/**
 * Event type for external orchestration platform invocations.
 *
 * This trigger fires when an external automation platform (like Activepieces)
 * invokes a FlowDrop workflow via the Orchestration module API.
 *
 * Unlike entity or user events, this trigger doesn't rely on Drupal hooks.
 * Instead, it's explicitly invoked when the Orchestration module's
 * execute endpoint is called with a FlowDrop workflow service.
 *
 * The trigger receives arbitrary data from the external platform as input,
 * making it ideal for building workflows that respond to external events
 * (webhooks from third-party services, scheduled automation tasks, etc.).
 *
 * @see \Drupal\flowdrop_orchestration_connector\Service\InvokeTriggerService
 * @see \Drupal\flowdrop_orchestration_connector\ServicesProvider
 *
 * @internal This class is not part of the public API and may change without notice.
 */
#[FlowDropEventType(
  id: "orchestration.invoke",
  label: new TranslatableMarkup("Orchestration Invoke"),
  description: new TranslatableMarkup("Triggered when an external platform invokes this workflow via the Orchestration API"),
  category: EventCategory::Integration,
  defaultOrchestrator: OrchestratorHelperInterface::SYNCHRONOUS_PIPELINE,
  defaultExecutionMode: "sync",
  supportedEntityTypes: [],
)]
class OrchestrationInvoke extends FlowDropEventTypeBase implements FlowDropEventTypeInterface {

  /**
   * {@inheritdoc}
   *
   * For orchestration invocations, entity is not used. Instead, the context
   * array contains the invocation payload from the external platform.
   *
   * What this returns becomes the run's initial data verbatim (the request
   * builder merges only the routing keys over it), and initial data is what
   * the pipeline entity stores as input_data. The "source" key written here
   * is therefore the marker poll scoping selects on -- hence the constant
   * rather than a literal, so producer and consumer cannot drift apart.
   */
  public function extractTriggerData(
    ?EntityInterface $entity,
    ?EntityInterface $originalEntity = NULL,
    array $context = [],
  ): array {
    // Extract data from the orchestration invocation context.
    return [
      "event_type" => $this->getEventId(),
      "timestamp" => time(),
      "source" => InvokeTriggerService::SOURCE,
      "invocation_id" => $context["invocation_id"] ?? uniqid("invoke_", TRUE),
      "service_id" => $context["service_id"] ?? "",
      "workflow_id" => $context["workflow_id"] ?? "",
      "trigger_config_id" => $context["trigger_config_id"] ?? "",
      "trigger_node_id" => $context["trigger_node_id"] ?? "",
      // The payload from the external platform is passed through as-is.
      // This allows workflows to access any data sent by the automation tool.
      "payload" => $context["payload"] ?? [],
      // Include any additional context fields.
      "metadata" => $context["metadata"] ?? [],
    ];
  }

  /**
   * {@inheritdoc}
   *
   * Orchestration triggers don't need entity-based conditions since they're
   * invoked explicitly by ID. The parameter schema defines what data the
   * external platform can provide.
   */
  public function getParameterSchema(): array {
    return [
      "type" => "object",
      "title" => "Orchestration Invoke Configuration",
      "description" => "Configuration for external platform invocation triggers.",
      "properties" => [
        // Event-type-specific conditions live under the "custom" key.
        // flowdrop_trigger.conditions is a closed mapping in config schema;
        // "custom" is its declared (type: ignore) extension point, so keys
        // placed here validate while keys placed alongside entity_types /
        // form_ids / cron_schedule do not.
        "custom" => [
          "type" => "object",
          "title" => "Orchestration Conditions",
          "properties" => [
            "payload_schema" => [
              "type" => "object",
              "title" => "Payload Schema",
              "description" => "JSON Schema describing the payload an external platform is expected to send. Published to the platform as declarative metadata; it is not enforced here.",
              "additionalProperties" => TRUE,
              "default" => [
                "type" => "object",
                "additionalProperties" => TRUE,
              ],
            ],
            "required_fields" => [
              "type" => "array",
              "title" => "Required Fields",
              "description" => "Fields the external platform should provide. Surfaced in service discovery so the platform can mark them required in its own form; a payload omitting them is still passed through unmodified.",
              "items" => [
                "type" => "string",
              ],
              "default" => [],
            ],
          ],
        ],
      ],
    ];
  }

}
