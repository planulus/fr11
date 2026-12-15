<?php

declare(strict_types=1);

namespace Drupal\flowdrop_trigger\Controller;

use Cron\CronExpression;
use Drupal\Core\Controller\ControllerBase;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop\Controller\Api\ApiResponseTrait;
use Drupal\flowdrop\Exception\ApiBadRequestException;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_trigger\Api\TriggerErrorCode;
use Drupal\flowdrop_trigger\Enum\EventCategory;
use Drupal\flowdrop_trigger\Entity\FlowDropTriggerConfig;
use Drupal\flowdrop_trigger\Exception\UnusableScheduleException;
use Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface;
use Drupal\flowdrop_trigger\Service\CronTriggerStateService;
use Drupal\flowdrop_trigger\Service\EventTypePluginManager;
use Drupal\flowdrop_trigger\Service\TriggerConfigSchemaBuilder;
use Drupal\flowdrop_trigger\Trait\CronScheduleIntervalTrait;
use Drupal\flowdrop_trigger\Trait\CronScheduleTimezoneTrait;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * API controller for trigger configuration CRUD operations.
 *
 * Provides REST endpoints for the workflow editor to create,
 * read, update, and delete trigger configurations.
 *
 * Endpoints:
 * - POST   /api/flowdrop/triggers              Create new trigger
 * - GET    /api/flowdrop/triggers/{id}         Get trigger with schema
 * - PATCH  /api/flowdrop/triggers/{id}         Update trigger
 * - DELETE /api/flowdrop/triggers/{id}         Delete trigger
 * - GET    /api/flowdrop/triggers/schema       Get schema for new trigger
 * - GET    /api/flowdrop/triggers/event-types  List available event types
 * - GET    /api/flowdrop/triggers/{id}/history Get execution history
 *
 * @internal This class is not part of the public API and may change without notice.
 *
 * @phpstan-import-type TriggerCronScheduleArray from \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface
 */
final class TriggerConfigApiController extends ControllerBase {

  use ApiResponseTrait;
  use CronScheduleIntervalTrait;
  use CronScheduleTimezoneTrait;

  /**
   * The event type plugin manager.
   *
   * @var \Drupal\flowdrop_trigger\Service\EventTypePluginManager
   */
  protected EventTypePluginManager $eventTypeManager;

  /**
   * The schema builder service.
   *
   * @var \Drupal\flowdrop_trigger\Service\TriggerConfigSchemaBuilder
   */
  protected TriggerConfigSchemaBuilder $schemaBuilder;

  /**
   * The cron trigger state service.
   *
   * @var \Drupal\flowdrop_trigger\Service\CronTriggerStateService|null
   */
  protected ?CronTriggerStateService $cronStateService;

  /**
   * Constructs a TriggerConfigApiController.
   *
   * @param \Drupal\flowdrop_trigger\Service\EventTypePluginManager $eventTypeManager
   *   The event type plugin manager.
   * @param \Drupal\flowdrop_trigger\Service\TriggerConfigSchemaBuilder $schemaBuilder
   *   The schema builder service.
   * @param \Drupal\flowdrop_trigger\Service\CronTriggerStateService|null $cronStateService
   *   The cron trigger state service.
   */
  public function __construct(
    EventTypePluginManager $eventTypeManager,
    TriggerConfigSchemaBuilder $schemaBuilder,
    ?CronTriggerStateService $cronStateService = NULL,
  ) {
    $this->eventTypeManager = $eventTypeManager;
    $this->schemaBuilder = $schemaBuilder;
    $this->cronStateService = $cronStateService;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get("plugin.manager.flowdrop_event_type"),
      $container->get("flowdrop_trigger.schema_builder"),
      $container->get("flowdrop_trigger.cron_state_service"),
    );
  }

  /**
   * Create a new trigger configuration.
   *
   * POST /api/flowdrop/triggers.
   *
   * Request body:
   * {
   *   "workflow_id": "my_workflow",
   *   "node_id": "node_123",
   *   "event_type": "entity.insert" (optional, defaults to entity.insert)
   * }
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with created entity data and schema.
   */
  public function createTriggerConfig(Request $request): JsonResponse {
    $data = $this->decodeJsonRequest($request);

    if (empty($data["workflow_id"])) {
      throw new ApiBadRequestException("workflow_id is required", ApiErrorCode::INVALID_REQUEST_BODY);
    }

    if (empty($data["node_id"])) {
      throw new ApiBadRequestException("node_id is required", ApiErrorCode::INVALID_REQUEST_BODY);
    }

    $workflowId = self::stringFrom($data["workflow_id"]);
    $nodeId = self::stringFrom($data["node_id"]);
    $eventType = self::stringFrom($data["event_type"] ?? "entity.insert");

    // Validate event type exists.
    if (!$this->eventTypeManager->hasDefinition($eventType)) {
      throw new ApiBadRequestException(
        sprintf("Unknown event type: %s", $eventType),
        TriggerErrorCode::UNKNOWN_EVENT_TYPE,
      );
    }

    // Generate deterministic entity ID.
    $entityId = FlowDropTriggerConfig::generateId($workflowId, $nodeId);

    // Check if entity already exists.
    $storage = $this->entityTypeManager()->getStorage("flowdrop_trigger_config");
    $existing = $storage->load($entityId);

    if ($existing instanceof FlowDropTriggerConfigInterface) {
      // Return existing entity instead of creating duplicate.
      return $this->successResponse([
        "id" => $existing->id(),
        "schema" => $this->schemaBuilder->buildSchema($existing),
        "uiSchema" => $this->schemaBuilder->buildUiSchema($existing),
        "values" => $this->entityToValues($existing),
        "created" => FALSE,
      ]);
    }

    // Get default values.
    $defaults = $this->schemaBuilder->getDefaultValues($eventType);

    // Create entity with defaults.
    /** @var \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface $entity */
    $entity = $storage->create([
      "id" => $entityId,
      "label" => sprintf("Trigger: %s", $eventType),
      "workflow_id" => $workflowId,
      "node_id" => $nodeId,
      "event_type" => $eventType,
      "conditions" => $defaults["conditions"],
      "orchestrator_settings" => $defaults["orchestrator_settings"],
      "initial_data_mapping" => [],
      "status" => TRUE,
      "weight" => 0,
    ]);

    $entity->save();

    return $this->successResponse([
      "id" => $entity->id(),
      "schema" => $this->schemaBuilder->buildSchema($entity),
      "uiSchema" => $this->schemaBuilder->buildUiSchema($entity),
      "values" => $this->entityToValues($entity),
      "created" => TRUE,
    ], Response::HTTP_CREATED);
  }

  /**
   * Get a trigger configuration with schema.
   *
   * GET /api/flowdrop/triggers/{id}
   *
   * @param string $id
   *   The trigger config ID.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with entity data and schema.
   */
  public function get(string $id): JsonResponse {
    $entity = $this->loadEntity($id);

    return $this->successResponse([
      "id" => $entity->id(),
      "schema" => $this->schemaBuilder->buildSchema($entity),
      "uiSchema" => $this->schemaBuilder->buildUiSchema($entity),
      "values" => $this->entityToValues($entity),
    ]);
  }

  /**
   * Update a trigger configuration.
   *
   * PATCH /api/flowdrop/triggers/{id}
   *
   * @param string $id
   *   The trigger config ID.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with updated entity data.
   */
  public function update(string $id, Request $request): JsonResponse {
    $entity = $this->loadEntity($id);
    $data = $this->decodeJsonRequest($request);

    // Update allowed fields.
    if (array_key_exists("label", $data)) {
      $entity->set("label", self::stringFrom($data["label"]));
    }

    if (array_key_exists("description", $data)) {
      $entity->setDescription(self::stringFrom($data["description"]));
    }

    if (array_key_exists("event_type", $data)) {
      $eventType = self::stringFrom($data["event_type"]);
      if (!$this->eventTypeManager->hasDefinition($eventType)) {
        throw new ApiBadRequestException(
          sprintf("Unknown event type: %s", $eventType),
          TriggerErrorCode::UNKNOWN_EVENT_TYPE,
        );
      }
      $entity->setEventType($eventType);
    }

    if (array_key_exists("conditions", $data) && is_array($data["conditions"])) {
      // Trust boundary: decoded JSON objects are string-keyed; the config
      // schema validates the stored shape on save.
      /** @var array<string, mixed> $conditions */
      $conditions = $data["conditions"];
      $entity->setConditions($conditions);
    }

    if (array_key_exists("orchestrator_settings", $data) && is_array($data["orchestrator_settings"])) {
      /** @var array<string, mixed> $orchestratorSettings */
      $orchestratorSettings = $data["orchestrator_settings"];
      $entity->setOrchestratorSettings($orchestratorSettings);
    }

    if (array_key_exists("initial_data_mapping", $data) && is_array($data["initial_data_mapping"])) {
      /** @var array<string, mixed> $initialDataMapping */
      $initialDataMapping = $data["initial_data_mapping"];
      $entity->setInitialDataMapping($initialDataMapping);
    }

    if (array_key_exists("status", $data)) {
      $entity->set("status", (bool) $data["status"]);
    }

    if (array_key_exists("weight", $data)) {
      $weight = $data["weight"];
      $entity->setWeight(is_scalar($weight) ? (int) $weight : 0);
    }

    $entity->save();

    // Rebuild schema if event_type changed.
    return $this->successResponse([
      "id" => $entity->id(),
      "schema" => $this->schemaBuilder->buildSchema($entity),
      "uiSchema" => $this->schemaBuilder->buildUiSchema($entity),
      "values" => $this->entityToValues($entity),
    ]);
  }

  /**
   * Delete a trigger configuration.
   *
   * DELETE /api/flowdrop/triggers/{id}
   *
   * @param string $id
   *   The trigger config ID.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response confirming deletion.
   */
  public function delete(string $id): JsonResponse {
    $entity = $this->loadEntity($id);
    $entity->delete();

    return $this->successResponse([
      "deleted_id" => $id,
    ]);
  }

  /**
   * Get the in-editor config schema for a trigger node.
   *
   * GET /api/flowdrop/triggers/schema?event_type=…&workflow=…&node=….
   *
   * Backs the node's dynamicSchema config edit: returns the hydrated editor
   * form (see TriggerConfigSchemaBuilder::buildEditorForm()). The config schema
   * is the response `data` so the FlowDrop schema parser reads it there; the
   * companion `uiSchema` (grouping the injected reserved props into the
   * General/Execution/Ports fieldsets) rides alongside as a sibling key. The
   * client prefers this uiSchema over the node's static metadata uiSchema,
   * which references only the static schema's properties.
   *
   * The effective event type is: a valid `event_type` query value (the author
   * just picked one in the form) → else the existing entity's event type →
   * else the default. When the workflow and node identify an existing config,
   * its current values are baked in as form defaults (populate on read).
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with the editor schema as its data payload.
   */
  public function schema(Request $request): JsonResponse {
    $workflowId = $request->query->get("workflow");
    $nodeId = $request->query->get("node");

    // Load the existing config for this node, if any, to seed defaults and
    // resolve the event type when the query does not carry a valid one.
    $entity = NULL;
    if (is_string($workflowId) && $workflowId !== "" && is_string($nodeId) && $nodeId !== "") {
      $id = FlowDropTriggerConfig::generateId($workflowId, $nodeId);
      $loaded = $this->entityTypeManager()->getStorage("flowdrop_trigger_config")->load($id);
      if ($loaded instanceof FlowDropTriggerConfigInterface) {
        $entity = $loaded;
      }
    }

    // Precedence: a valid query event type (author picked one) wins, then the
    // stored entity's, then the default.
    $queryEventType = $request->query->get("event_type");
    if (is_string($queryEventType) && $this->eventTypeManager->hasDefinition($queryEventType)) {
      $eventType = $queryEventType;
    }
    elseif ($entity !== NULL) {
      $eventType = $entity->getEventType();
    }
    else {
      $eventType = "entity.insert";
    }

    $form = $this->schemaBuilder->buildEditorForm($eventType, $entity);

    // Schema at `data` (where the FlowDrop schema parser reads it) with the
    // uiSchema as a sibling key, mirroring successResponse()'s envelope.
    return new JsonResponse([
      'success' => TRUE,
      'data' => $form['schema'],
      'uiSchema' => $form['uiSchema'],
    ]);
  }

  /**
   * List available event types.
   *
   * GET /api/flowdrop/triggers/event-types?category=user.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with event types, optionally filtered by category.
   */
  public function eventTypes(Request $request): JsonResponse {
    $definitions = $this->eventTypeManager->getDefinitions();
    $eventTypes = [];

    // Get optional category filter from query parameter.
    $categoryFilter = $request->query->get("category");
    $categoryFilter = is_string($categoryFilter) ? $categoryFilter : NULL;

    foreach ($definitions as $id => $definition) {
      $category = EventCategory::toString($definition["category"] ?? "other");

      // Filter by category if specified.
      if ($categoryFilter !== NULL && $category !== $categoryFilter) {
        continue;
      }

      $eventTypes[] = [
        "id" => $id,
        "label" => (string) ($definition["label"] ?? $id),
        "description" => (string) ($definition["description"] ?? ""),
        "category" => $category,
        "defaultOrchestrator" => $definition["defaultOrchestrator"] ?? OrchestratorHelperInterface::ASYNCHRONOUS,
      ];
    }

    // Sort by category then label.
    usort($eventTypes, function ($a, $b) {
      $categoryCompare = $a["category"] <=> $b["category"];
      if ($categoryCompare !== 0) {
        return $categoryCompare;
      }
      return $a["label"] <=> $b["label"];
    });

    return $this->successResponse(["event_types" => $eventTypes]);
  }

  /**
   * Load a trigger config entity by ID.
   *
   * @param string $id
   *   The entity ID.
   *
   * @return \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface
   *   The loaded entity.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException
   *   If entity not found.
   */
  protected function loadEntity(string $id): FlowDropTriggerConfigInterface {
    $storage = $this->entityTypeManager()->getStorage("flowdrop_trigger_config");
    $entity = $storage->load($id);

    if (!$entity instanceof FlowDropTriggerConfigInterface) {
      throw new NotFoundHttpException(
        sprintf("Trigger configuration not found: %s", $id)
      );
    }

    return $entity;
  }

  /**
   * Convert entity to values array for frontend.
   *
   * @param \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface $entity
   *   The entity.
   *
   * @return array<string, mixed>
   *   The values array.
   */
  protected function entityToValues(FlowDropTriggerConfigInterface $entity): array {
    $entityId = $entity->id();

    return [
      "id" => $entityId,
      "label" => $entity->label(),
      "description" => $entity->getDescription(),
      "workflow_id" => $entity->getWorkflowId(),
      "node_id" => $entity->getNodeId(),
      "event_type" => $entity->getEventType(),
      "conditions" => $entity->getConditions(),
      "orchestrator_settings" => $entity->getOrchestratorSettings(),
      "initial_data_mapping" => $entity->getInitialDataMapping(),
      "status" => $entity->status(),
      "weight" => $entity->getWeight(),
      // Admin links for configuration UI.
      "_links" => [
        "admin_edit" => sprintf("/admin/flowdrop/triggers/%s/edit", $entityId),
        "admin_view" => sprintf("/admin/flowdrop/triggers/%s", $entityId),
        "admin_delete" => sprintf("/admin/flowdrop/triggers/%s/delete", $entityId),
      ],
    ];
  }

  /**
   * Get execution history for a cron trigger.
   *
   * GET /api/flowdrop/triggers/{id}/history.
   *
   * Returns the execution state and history for a cron trigger,
   * including last run time, execution count, and recent history.
   *
   * @param string $id
   *   The trigger config ID.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with execution history.
   */
  public function history(string $id): JsonResponse {
    $entity = $this->loadEntity($id);

    // Check if this is a cron trigger.
    $eventType = $entity->getEventType();
    if (!str_starts_with($eventType, "cron.")) {
      return $this->errorResponse(
        "Execution history is only available for cron triggers",
        Response::HTTP_BAD_REQUEST,
        TriggerErrorCode::NOT_A_CRON_TRIGGER
      );
    }

    // Get state from state service if available.
    if ($this->cronStateService === NULL) {
      return $this->errorResponse(
        "Cron state service not available",
        Response::HTTP_SERVICE_UNAVAILABLE,
        TriggerErrorCode::CRON_STATE_UNAVAILABLE
      );
    }

    $state = $this->cronStateService->getState($id);
    $schedule = $entity->getConditions()["cron_schedule"] ?? [];
    $maxExecutions = (int) ($schedule["max_executions"] ?? 0);

    // Calculate the next run time, and separately describe anything wrong with
    // the stored schedule. A bare NULL next_run cannot carry that: it is also
    // what a perfectly good schedule with nothing due reports.
    //
    // The two problems are not the same severity and must not be flattened
    // into one. An unusable timezone does NOT stop the trigger — the resolver
    // substitutes UTC exactly as CronScheduleMatcher does, so a next run still
    // exists and is still reported; only the zone it was computed in is worth
    // flagging. An unusable expression genuinely produces no next run. Saying
    // "this will never fire" about the first case would be false.
    //
    // A broken stored schedule is not a broken request, so this stays a 200
    // carrying the diagnosis.
    $nextRun = NULL;
    $nextRunProblem = NULL;
    if (!empty($schedule)) {
      $resolution = $this->resolveScheduleTimezone($schedule);
      if ($resolution->usedFallback()) {
        $nextRunProblem = [
          "code" => "invalid_timezone",
          "message" => sprintf(
            'Unknown timezone "%s" in the stored schedule; the next run was computed in %s instead.',
            $resolution->rejectedIdentifier,
            $resolution->timezone->getName()
          ),
        ];
      }

      try {
        $nextRun = $this->calculateNextRunTime($schedule, $state["last_run"], $resolution->timezone);
      }
      catch (UnusableScheduleException $exception) {
        // Deliberately overwrites a timezone problem: a schedule that can
        // never fire is the more consequential of the two, and it is the
        // reason there is no next_run to report at all.
        $nextRunProblem = [
          "code" => $exception->problemCode,
          "message" => $exception->getMessage(),
        ];
      }
    }
    else {
      // No schedule stored at all. CronScheduleMatcher::shouldTriggerRun()
      // reads this as "no schedule restricts the trigger" and fires it on
      // every cron pass, so reporting a bare NULL next_run would call a
      // trigger that runs constantly idle. There is no fixed next run to give
      // (the cron cadence belongs to the site, not the trigger), so say so
      // with a code, per CRON-2. This is an explanation, not a defect: the
      // trigger does fire.
      $nextRunProblem = [
        "code" => "no_schedule",
        "message" => "No schedule is stored, so the trigger runs on every Drupal cron pass; there is no fixed next run.",
      ];
    }

    // Build response with execution state and history.
    return $this->successResponse([
      "trigger_id" => $id,
      "event_type" => $eventType,
      "status" => $entity->status() ? "enabled" : "disabled",
      "execution_state" => [
        "last_run" => $state["last_run"],
        "last_run_formatted" => $state["last_run"] > 0
          ? date("Y-m-d H:i:s", $state["last_run"])
          : NULL,
        "run_count" => $state["run_count"],
        "max_executions" => $maxExecutions,
        "remaining_executions" => $maxExecutions > 0
          ? max(0, $maxExecutions - $state["run_count"])
          : NULL,
        "next_run" => $nextRun,
        "next_run_formatted" => $nextRun !== NULL
          ? date("Y-m-d H:i:s", $nextRun)
          : NULL,
        // NULL, or {code, message}. Clients branch on the stable code; the
        // message is an English diagnostic for a developer, not UI copy.
        "next_run_problem" => $nextRunProblem,
      ],
      "schedule" => $schedule,
      "history" => $state["history"],
    ]);
  }

  /**
   * Reset execution state for a cron trigger.
   *
   * POST /api/flowdrop/triggers/{id}/reset-state.
   *
   * Resets the execution count and history for a cron trigger.
   * This can be used to restart a one-shot trigger or clear history.
   *
   * @param string $id
   *   The trigger config ID.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response confirming reset.
   */
  public function resetState(string $id): JsonResponse {
    $entity = $this->loadEntity($id);

    // Check if this is a cron trigger.
    $eventType = $entity->getEventType();
    if (!str_starts_with($eventType, "cron.")) {
      return $this->errorResponse(
        "State reset is only available for cron triggers",
        Response::HTTP_BAD_REQUEST,
        TriggerErrorCode::NOT_A_CRON_TRIGGER
      );
    }

    if ($this->cronStateService === NULL) {
      return $this->errorResponse(
        "Cron state service not available",
        Response::HTTP_SERVICE_UNAVAILABLE,
        TriggerErrorCode::CRON_STATE_UNAVAILABLE
      );
    }

    // Reset the state.
    $this->cronStateService->resetState($id);

    // Re-enable the trigger if it was disabled due to max executions.
    if (!$entity->status()) {
      $entity->set("status", TRUE);
      $entity->save();
    }

    return $this->successResponse([
      "trigger_id" => $id,
      "status" => "enabled",
    ]);
  }

  /**
   * Calculate the next run time based on schedule configuration.
   *
   * @param TriggerCronScheduleArray $schedule
   *   The schedule configuration.
   * @param int $lastRun
   *   The last run timestamp.
   * @param \DateTimeZone $tz
   *   The timezone to evaluate the schedule in, already resolved by
   *   resolveScheduleTimezone(). Passed in rather than derived here so that
   *   this method never has to decide what an unusable stored identifier
   *   means — the resolver substitutes a working zone and records the
   *   substitution, and the caller reports it.
   *
   * @return int
   *   The next run timestamp. Every schedule this returns for has one; a
   *   schedule that has none throws instead, so the reason is never lost.
   *
   * @throws \Drupal\flowdrop_trigger\Exception\UnusableScheduleException
   *   If the stored schedule cannot produce a next run time, carrying the
   *   stable code the caller reports.
   */
  protected function calculateNextRunTime(array $schedule, int $lastRun, \DateTimeZone $tz): int {
    $mode = $schedule["mode"] ?? "simple";

    if ($mode === "advanced") {
      // For cron expressions, use the cron library.
      $cronExpression = $schedule["cron_expression"] ?? "";
      // Compared with === "" and NOT empty(), matching
      // CronScheduleMatcher::evaluateAdvancedSchedule() exactly — the two read
      // the same stored value and must never disagree about what it means. It
      // also keeps the malformed expression "0" out of this branch, so it is
      // reported as unusable rather than as an empty field.
      //
      // A cleared expression is a misconfiguration, not an idle schedule, so
      // it gets its own code: a bare NULL next_run is also what a perfectly
      // healthy schedule with nothing due reports.
      if ($cronExpression === "") {
        throw new UnusableScheduleException(
          "no_expression",
          "Advanced mode is selected but no cron expression is stored, so the trigger will never fire."
        );
      }

      try {
        $cron = new CronExpression($cronExpression);

        if ($lastRun > 0) {
          $lastRunDate = (new \DateTimeImmutable())->setTimestamp($lastRun)->setTimezone($tz);
          $nextRun = $cron->getNextRunDate($lastRunDate, 0, FALSE, $tz->getName());
        }
        else {
          $nextRun = $cron->getNextRunDate("now", 0, FALSE, $tz->getName());
        }

        return $nextRun->getTimestamp();
      }
      // CronExpression rejects a malformed expression with
      // \InvalidArgumentException, and gives up on a well-formed but
      // unsatisfiable one with \RuntimeException. Both mean the same thing to
      // the caller — this schedule will never fire — so both are reported as
      // an unusable schedule rather than collapsed into the NULL that also
      // means "nothing due".
      catch (\InvalidArgumentException | \RuntimeException $exception) {
        throw new UnusableScheduleException(
          "invalid_expression",
          sprintf('Unusable cron expression "%s" in the stored schedule.', $cronExpression),
          $exception
        );
      }
    }

    // Simple mode: interval-based. The interval is resolved by the same rule
    // CronScheduleMatcher fires by. This used to default a missing interval to
    // "every_hour" (and an unrecognized key to 3600 seconds) while the matcher
    // read both as no interval and fired the trigger on every cron pass, so
    // the endpoint promised a next run an hour out for a trigger that runs
    // constantly.
    $intervalSeconds = $this->resolveScheduleInterval($schedule);

    // No interval: the trigger fires on every cron pass its day and window
    // settings allow. There is no fixed next run to give — the cron cadence
    // belongs to the site, not the trigger — so say so with a code, as the
    // absent-schedule case ("no_schedule") does. Like that one, this is an
    // explanation, not a defect: the trigger does fire. It overwrites an
    // invalid_timezone problem for the same reason an expression problem
    // does: it is the reason there is no next_run at all.
    if ($intervalSeconds <= 0) {
      throw new UnusableScheduleException(
        "no_interval",
        array_key_exists("interval", $schedule)
          ? sprintf('The stored interval "%s" sets no interval, so the trigger runs on every Drupal cron pass its day and time-window settings allow; there is no fixed next run.', self::describeStoredInterval($schedule["interval"]))
          : "No interval is stored, so the trigger runs on every Drupal cron pass its day and time-window settings allow; there is no fixed next run."
      );
    }

    if ($lastRun > 0) {
      return $lastRun + $intervalSeconds;
    }

    // If never run, next run is now.
    return time();
  }

  /**
   * Renders a stored interval value for a diagnostic message.
   *
   * @param mixed $interval
   *   The stored interval value; a string by schema, but stored config is not
   *   guaranteed to match it.
   *
   * @return string
   *   The value as text.
   */
  private static function describeStoredInterval(mixed $interval): string {
    return is_scalar($interval) ? (string) $interval : get_debug_type($interval);
  }

  /**
   * Narrows a mixed JSON value to a string, mirroring a plain (string) cast.
   *
   * @param mixed $value
   *   The decoded JSON value.
   * @param string $default
   *   The default used when the value is not castable.
   *
   * @return string
   *   The narrowed value.
   */
  private static function stringFrom(mixed $value, string $default = ""): string {
    if (is_scalar($value) || $value instanceof \Stringable) {
      return (string) $value;
    }
    return $default;
  }

}
