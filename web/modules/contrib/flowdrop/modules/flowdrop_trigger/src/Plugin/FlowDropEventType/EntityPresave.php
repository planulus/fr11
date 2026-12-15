<?php

declare(strict_types=1);

namespace Drupal\flowdrop_trigger\Plugin\FlowDropEventType;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_trigger\Attribute\FlowDropEventType;
use Drupal\flowdrop_trigger\Enum\EventCategory;
use Drupal\flowdrop_trigger\Enum\TriggerExecutionMode;
use Drupal\flowdrop_trigger\FlowDropEventTypeInterface;
use Drupal\flowdrop_trigger\Plugin\FlowDropEventTypeBase;

/**
 * Event type for entity presave events.
 *
 * Triggers before an entity is saved to the database.
 * The run observes a serialized copy of the entity. Nothing applies the run's
 * result back to the entity that is about to be saved, so a workflow cannot
 * change it.
 *
 * This event uses synchronous orchestration by default so the run finishes
 * before the entity save continues.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
#[FlowDropEventType(
  id: "entity.presave",
  label: new TranslatableMarkup("Entity Presave"),
  description: new TranslatableMarkup("Runs when an entity is about to be saved. The run sees a copy and cannot change the entity."),
  category: EventCategory::Entity,
  defaultOrchestrator: OrchestratorHelperInterface::SYNCHRONOUS,
  defaultExecutionMode: TriggerExecutionMode::Sync,
  supportedEntityTypes: [],
  observeOnly: TRUE,
)]
class EntityPresave extends FlowDropEventTypeBase implements FlowDropEventTypeInterface {

  /**
   * {@inheritdoc}
   */
  public function getDefaultOrchestrator(): string {
    // Presave runs synchronously so it finishes before the save continues.
    return OrchestratorHelperInterface::SYNCHRONOUS;
  }

  /**
   * {@inheritdoc}
   */
  public function getDefaultExecutionMode(): TriggerExecutionMode {
    // Presave MUST be sync to complete before save.
    return TriggerExecutionMode::Sync;
  }

  /**
   * {@inheritdoc}
   */
  public function extractTriggerData(
    ?EntityInterface $entity,
    ?EntityInterface $originalEntity = NULL,
    array $context = [],
  ): array {
    if ($entity === NULL) {
      throw new \InvalidArgumentException("Entity cannot be NULL for entity presave events.");
    }

    $isNew = $entity->isNew();
    $data = $this->entityPayload($entity, $isNew ? "insert" : "update", $context);
    $data["is_new"] = $isNew;
    $data["has_original"] = $originalEntity !== NULL || is_array($context["original_data"] ?? NULL);
    $data["presave"] = TRUE;
    return $data;
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    $baseSchema = parent::getParameterSchema();
    $properties = $baseSchema["properties"] ?? [];
    $properties = is_array($properties) ? $properties : [];

    // Add presave-specific configuration options.
    $properties["trigger_on_new"] = [
      "type" => "boolean",
      "title" => "Trigger on New Entities",
      "description" => "Whether to trigger for new entity creation",
      "default" => TRUE,
    ];

    $properties["trigger_on_update"] = [
      "type" => "boolean",
      "title" => "Trigger on Updates",
      "description" => "Whether to trigger for entity updates",
      "default" => TRUE,
    ];

    $baseSchema["properties"] = $properties;
    return $baseSchema;
  }

}
