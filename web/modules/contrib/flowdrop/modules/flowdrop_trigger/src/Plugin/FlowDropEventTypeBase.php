<?php

declare(strict_types=1);

namespace Drupal\flowdrop_trigger\Plugin;

use Drupal\Component\Plugin\PluginBase;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\RevisionableInterface;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_trigger\Enum\EventCategory;
use Drupal\flowdrop_trigger\Enum\TriggerExecutionMode;
use Drupal\flowdrop_trigger\EventPayloadSchemaInterface;
use Drupal\flowdrop_trigger\FlowDropEventTypeInterface;
use Drupal\user\UserInterface;

/**
 * Base class for FlowDrop Event Type plugins.
 *
 * Provides default implementations for common functionality.
 * Concrete event type plugins should extend this class.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
abstract class FlowDropEventTypeBase extends PluginBase implements FlowDropEventTypeInterface, EventPayloadSchemaInterface {

  /**
   * {@inheritdoc}
   */
  public function getEventId(): string {
    return $this->getPluginId();
  }

  /**
   * Reads one key from the plugin definition.
   *
   * Event type plugins are attribute-discovered, so their definitions are
   * arrays; the guard only exists because getPluginDefinition() is typed
   * array|PluginDefinitionInterface.
   *
   * @param string $key
   *   The definition key.
   *
   * @return mixed
   *   The definition value, or NULL when absent.
   */
  protected function definitionValue(string $key): mixed {
    $definition = $this->getPluginDefinition();
    return is_array($definition) ? ($definition[$key] ?? NULL) : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getLabel(): string {
    $label = $this->definitionValue("label") ?? $this->getPluginId();
    return is_scalar($label) || $label instanceof \Stringable
      ? (string) $label
      : $this->getPluginId();
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): string {
    $description = $this->definitionValue("description") ?? "";
    return is_scalar($description) || $description instanceof \Stringable
      ? (string) $description
      : "";
  }

  /**
   * {@inheritdoc}
   */
  public function getCategory(): EventCategory {
    $category = $this->definitionValue("category");
    if ($category instanceof EventCategory) {
      return $category;
    }
    return EventCategory::from(is_string($category) ? $category : "entity");
  }

  /**
   * {@inheritdoc}
   */
  public function getDefaultOrchestrator(): string {
    $orchestrator = $this->definitionValue("defaultOrchestrator");
    return is_string($orchestrator) && $orchestrator !== ""
      ? $orchestrator
      : OrchestratorHelperInterface::ASYNCHRONOUS;
  }

  /**
   * {@inheritdoc}
   */
  public function getDefaultExecutionMode(): TriggerExecutionMode {
    $mode = $this->definitionValue("defaultExecutionMode");
    if ($mode instanceof TriggerExecutionMode) {
      return $mode;
    }
    return TriggerExecutionMode::from(is_string($mode) ? $mode : "async");
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedEntityTypes(): array {
    /** @var array<string> $types */
    $types = $this->definitionValue("supportedEntityTypes") ?? [];
    return $types;
  }

  /**
   * {@inheritdoc}
   */
  public function supportsEntityType(string $entityType): bool {
    $supportedTypes = $this->getSupportedEntityTypes();

    // Empty array means all entity types are supported.
    if (empty($supportedTypes)) {
      return TRUE;
    }

    return in_array($entityType, $supportedTypes, TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      "type" => "object",
      "properties" => [
        "entity_types" => [
          "type" => "array",
          "title" => "Entity Types",
          "description" => "Entity types to trigger on (empty = all)",
          "items" => ["type" => "string"],
          "default" => [],
        ],
        "bundles" => [
          "type" => "array",
          "title" => "Bundles",
          "description" => "Bundles to trigger on (empty = all)",
          "items" => ["type" => "string"],
          "default" => [],
        ],
      ],
    ];
  }

  /**
   * Get base trigger data common to all event types.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity involved in the event.
   *
   * @return array<string, mixed>
   *   Base trigger data.
   */
  protected function getBaseTriggerData(EntityInterface $entity): array {
    return [
      "event_type" => $this->getEventId(),
      "entity_type" => $entity->getEntityTypeId(),
      "entity_id" => $entity->id(),
      "bundle" => $entity->bundle(),
      "label" => $entity->label(),
      "uuid" => $entity->uuid(),
      "langcode" => $entity->language()->getId(),
      "timestamp" => time(),
    ];
  }

  /**
   * {@inheritdoc}
   *
   * One schema per event family; an event type with a different payload
   * overrides it.
   */
  public function getPayloadSchema(): array {
    $common = [
      "event_type" => ["type" => "string", "description" => "The event type id, e.g. entity.update."],
      "operation" => ["type" => "string"],
      "timestamp" => ["type" => "integer", "description" => "When the event fired (Unix time)."],
      "actor" => self::actorSchema(),
    ];
    $properties = match ($this->getCategory()) {
      EventCategory::Entity => [
        "entity_type" => ["type" => "string"],
        "entity_id" => ["type" => ["string", "integer", "null"]],
        "bundle" => ["type" => "string"],
        "label" => ["type" => ["string", "null"]],
        "uuid" => ["type" => ["string", "null"]],
        "langcode" => ["type" => "string"],
        "ref" => self::refSchema(),
        "entity" => self::described(["object", "null"], "The entity's field values, serialized."),
        "original" => self::described(["object", "null"], "The field values before the change (update, presave)."),
        "changed_fields" => self::described("array", "Fields whose value differs from the original (update).") + [
          "items" => ["type" => "string"],
        ],
        "is_new" => ["type" => "boolean"],
      ],
      EventCategory::User => [
        "entity_type" => ["type" => "string"],
        "entity_id" => ["type" => ["string", "integer", "null"]],
        "ref" => self::refSchema(),
        "name" => ["type" => "string", "description" => "The account name."],
        "roles" => ["type" => "array", "items" => ["type" => "string"]],
        "is_active" => ["type" => "boolean"],
      ],
      EventCategory::Form => [
        "form_id" => ["type" => "string"],
        "values" => ["type" => "object", "description" => "The processed form values."],
        "triggering_element" => self::described(["string", "null"], "The name of the element that submitted the form."),
        "ref" => self::refSchema(),
        "entity" => self::described(["object", "null"], "Entity forms: the entity's field values, serialized."),
      ],
      EventCategory::Cron => [
        "fired_at" => ["type" => "integer"],
        "last_run" => ["type" => ["integer", "null"]],
        "run_count" => ["type" => ["integer", "null"]],
      ],
      EventCategory::Integration => [],
    };
    return [
      "type" => "object",
      "properties" => $common + $properties,
      "additionalProperties" => TRUE,
    ];
  }

  /**
   * A schema property with a description.
   *
   * @param string|list<string> $type
   *   The JSON Schema type(s).
   * @param string $description
   *   The description.
   *
   * @return array<string, mixed>
   *   The property schema.
   */
  protected static function described(string|array $type, string $description): array {
    return ["type" => $type, "description" => $description];
  }

  /**
   * The schema of an entity reference in a payload.
   *
   * @return array<string, mixed>
   *   The schema.
   */
  protected static function refSchema(): array {
    return [
      "type" => ["object", "null"],
      "properties" => [
        "entity_type" => ["type" => "string"],
        "id" => ["type" => ["string", "integer", "null"]],
        "revision_id" => ["type" => ["string", "integer", "null"]],
        "bundle" => ["type" => "string"],
      ],
    ];
  }

  /**
   * The schema of the actor in a payload.
   *
   * @return array<string, mixed>
   *   The schema.
   */
  protected static function actorSchema(): array {
    return [
      "type" => "object",
      "properties" => ["uid" => ["type" => "integer", "description" => "The acting user (0 for anonymous)."]],
    ];
  }

  /**
   * A plain reference to an entity.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity.
   *
   * @return array{entity_type: string, id: string|int|null, revision_id: string|int|null, bundle: string}
   *   The reference.
   */
  protected static function ref(EntityInterface $entity): array {
    $revisionId = $entity instanceof RevisionableInterface ? $entity->getRevisionId() : NULL;
    return [
      "entity_type" => $entity->getEntityTypeId(),
      "id" => $entity->id(),
      "revision_id" => is_int($revisionId) || is_string($revisionId) ? $revisionId : NULL,
      "bundle" => $entity->bundle(),
    ];
  }

  /**
   * The acting user.
   *
   * @param array<string, mixed> $context
   *   The event context; `actor_uid` when the caller knows it.
   *
   * @return array{uid: int}
   *   The actor.
   */
  protected static function actor(array $context): array {
    $uid = $context["actor_uid"] ?? NULL;
    if (!is_numeric($uid)) {
      $uid = \Drupal::hasContainer() ? \Drupal::currentUser()->id() : 0;
    }
    return ["uid" => (int) $uid];
  }

  /**
   * The payload of an entity event: plain data only.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity.
   * @param string $operation
   *   The operation (insert, update, delete, presave).
   * @param array<string, mixed> $context
   *   The event context: `entity_data` and `original_data` (the serialized
   *   entity before and after), `actor_uid`.
   *
   * @return array<string, mixed>
   *   The payload.
   */
  protected function entityPayload(EntityInterface $entity, string $operation, array $context): array {
    $data = $this->getBaseTriggerData($entity);
    $entityData = is_array($context["entity_data"] ?? NULL) ? $context["entity_data"] : NULL;
    $originalData = is_array($context["original_data"] ?? NULL) ? $context["original_data"] : NULL;

    $data["operation"] = $operation;
    $data["is_new"] = $operation === "insert";
    $data["ref"] = self::ref($entity);
    $data["entity"] = $entityData;
    $data["original"] = $originalData;
    // Deprecated in 2.x, the name the flat trigger data used; removed in 3.0.
    $data["original_entity"] = $originalData;
    $data["changed_fields"] = $entityData !== NULL && $originalData !== NULL
      ? self::changedFields($entityData, $originalData)
      : [];
    $data["actor"] = self::actor($context);
    return $data;
  }

  /**
   * The payload of a user event: a reference, never the account's data.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The user entity.
   * @param string $operation
   *   The operation (login, logout).
   * @param array<string, mixed> $context
   *   The event context: `actor_uid`.
   *
   * @return array<string, mixed>
   *   The payload.
   */
  protected function userPayload(EntityInterface $entity, string $operation, array $context): array {
    $data = [
      "event_type" => $this->getEventId(),
      "operation" => $operation,
      "timestamp" => time(),
      "entity_type" => $entity->getEntityTypeId(),
      "entity_id" => $entity->id(),
      "ref" => self::ref($entity),
      "actor" => self::actor($context),
    ];
    if ($entity instanceof UserInterface) {
      $data["name"] = $entity->getAccountName();
      $data["roles"] = array_values($entity->getRoles());
      $data["is_active"] = $entity->isActive();
    }
    return $data;
  }

  /**
   * The fields whose serialized value differs.
   *
   * @param array<mixed> $entityData
   *   The serialized entity.
   * @param array<mixed> $originalData
   *   The serialized original.
   *
   * @return list<string>
   *   The changed field names.
   */
  protected static function changedFields(array $entityData, array $originalData): array {
    // The serializer nests field values under `fields`; compare those.
    if (is_array($entityData["fields"] ?? NULL) && is_array($originalData["fields"] ?? NULL)) {
      $entityData = $entityData["fields"];
      $originalData = $originalData["fields"];
    }
    $changed = [];
    foreach (array_keys($entityData + $originalData) as $field) {
      if (($entityData[$field] ?? NULL) !== ($originalData[$field] ?? NULL)) {
        $changed[] = (string) $field;
      }
    }
    return $changed;
  }

  /**
   * The payload of a form event: plain data only.
   *
   * What the form decided (its processed values), which element submitted
   * it, who acted, and for an entity form a reference and a serialized
   * snapshot of the entity.
   *
   * @param string $operation
   *   The operation (submit, validate).
   * @param array<string, mixed> $context
   *   The event context: `form_id`, `form_values`, `triggering_element`
   *   (a name), `actor_uid`, and on entity forms `entity` (live, used for
   *   its reference only) and `entity_data` (serialized).
   *
   * @return array<string, mixed>
   *   The payload.
   */
  protected function formPayload(string $operation, array $context): array {
    $values = self::plain(is_array($context["form_values"] ?? NULL) ? $context["form_values"] : []);
    // Form API's own bookkeeping, as FormState::cleanValues() drops it.
    unset($values["form_token"], $values["form_build_id"], $values["form_id"], $values["op"]);
    $element = $context["triggering_element"] ?? NULL;
    $data = [
      "event_type" => $this->getEventId(),
      "operation" => $operation,
      "timestamp" => time(),
      "form_id" => is_string($context["form_id"] ?? NULL) ? $context["form_id"] : "",
      "values" => $values,
      // Deprecated in 2.x, the name the trigger's form_values port reads;
      // removed in 3.0.
      "form_values" => $values,
      "triggering_element" => is_string($element) ? $element : NULL,
      "actor" => self::actor($context),
    ];
    $entity = $context["entity"] ?? NULL;
    if ($entity instanceof EntityInterface) {
      $data["entity_type"] = $entity->getEntityTypeId();
      $data["entity_id"] = $entity->id();
      $data["bundle"] = $entity->bundle();
      $data["ref"] = self::ref($entity);
      $data["entity"] = is_array($context["entity_data"] ?? NULL) ? self::plain($context["entity_data"]) : NULL;
    }
    return $data;
  }

  /**
   * Keeps only plain data: scalars, NULL, and arrays of them.
   *
   * An object (a file, an entity, a TranslatableMarkup) does not survive
   * being stored as JSON, so it is dropped rather than becoming `{}`.
   *
   * @param array<mixed> $values
   *   The values.
   *
   * @return array<string|int, mixed>
   *   The plain values.
   */
  protected static function plain(array $values): array {
    $plain = [];
    foreach ($values as $key => $value) {
      if (is_array($value)) {
        $plain[$key] = self::plain($value);
      }
      elseif ($value === NULL || is_scalar($value)) {
        $plain[$key] = $value;
      }
    }
    return $plain;
  }

}
