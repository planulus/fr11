<?php

declare(strict_types=1);

namespace Drupal\flowdrop_orchestration_connector\EventSubscriber;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop_trigger\TriggerEvent;
use Drupal\flowdrop_orchestration_connector\Service\InvokeTriggerService;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\orchestration\Event\PollEventId;
use Drupal\orchestration\Event\PollEventTimestamp;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Event subscriber for orchestration poll events.
 *
 * Allows external automation platforms to poll for FlowDrop pipeline
 * execution results. Platforms can poll by:
 * - Timestamp: Get all pipelines completed since a specific time
 * - ID: Get all pipelines completed after a specific pipeline ID.
 *
 * Poll request format (POST /orchestration/poll):
 * - By timestamp: { "name": "flowdrop_pipelines", "timestamp": 1234567890 }
 * - By ID: { "name": "flowdrop_pipelines", "id": "pipeline_123" }
 *
 * Response format:
 * - timestamp-based: [{ "timestamp": 123, "data": {...} }, ...]
 * - ID-based: [{ "id": "pipeline_124", "data": {...} }, ...]
 *
 * Both handlers walk the terminal-pipeline table in bounded pages rather than
 * materialising every match: a first poll ("timestamp": 0, or no id) would
 * otherwise load every terminal pipeline the site has ever run into memory.
 * Paging is safe because the poll contract is incremental — the caller hands
 * back the highest cursor it saw — but only as long as the caller can always
 * make progress. Two things guarantee that, and both are load-bearing:
 * - Ordering is stable and the cursor is never split. Ids are unique, so an
 *   id page needs nothing extra; completion timestamps are not, so a
 *   timestamp page is extended to cover its whole trailing "completed" group
 *   (see ::loadCompletedPage()).
 * - A page is never answered empty while unscanned rows remain. The
 *   externally-invoked marker cannot be pushed into the query (input_data is
 *   an opaque JSON string column), so a page can filter down to nothing in
 *   PHP; the handlers keep paging until something is emitted or the result
 *   set is exhausted, because an empty response reads to the caller as
 *   "nothing new" and would park its cursor forever.
 *
 * @see \Drupal\orchestration\Controller\Connect::poll()
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class PollEventSubscriber implements EventSubscriberInterface {

  /**
   * The poll event name for FlowDrop pipelines.
   */
  public const POLL_NAME = "flowdrop_pipelines";

  /**
   * How many pipelines are loaded into memory per query.
   *
   * Sized for the response, not the table: a poll answer carries each run's
   * full input_data and output_data, so a few dozen rows is already a
   * substantial payload, while the memory cost stays flat no matter how much
   * history the site has. A caller with a larger backlog drains it over
   * consecutive polls; nothing is dropped.
   */
  protected const PAGE_SIZE = 50;

  /**
   * Constructs a new PollEventSubscriber.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger service.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      "orchestration_poll.timestamp" => ["onPollTimestamp", 0],
      "orchestration_poll.id" => ["onPollId", 0],
    ];
  }

  /**
   * Handle timestamp-based poll events.
   *
   * Returns completed pipelines since the given timestamp, one bounded page
   * at a time.
   *
   * @param \Drupal\orchestration\Event\PollEventTimestamp $event
   *   The poll event.
   */
  public function onPollTimestamp(PollEventTimestamp $event): void {
    // Only respond to our poll name.
    if ($event->getWildcard() !== self::POLL_NAME) {
      return;
    }

    $timestamp = $event->getTimestamp();

    $this->logger->debug("Poll by timestamp @timestamp for FlowDrop pipelines", [
      "@timestamp" => $timestamp,
    ]);

    try {
      $pipelineStorage = $this->entityTypeManager->getStorage("flowdrop_pipeline");

      // Walk forward from the caller's cursor a page at a time. The cursor
      // only ever moves forward (each page is strictly newer than it), so the
      // loop terminates; it keeps going while a page yielded nothing so that
      // a run of internal pipelines cannot answer the caller with an empty
      // result it would read as "nothing new".
      $cursor = $timestamp;
      $emitted = 0;

      while ($emitted === 0) {
        $page = $this->loadCompletedPage($pipelineStorage, $cursor);
        if ($page === []) {
          break;
        }

        $cursor = $page[count($page) - 1]->getCompleted();

        foreach ($page as $pipeline) {
          if (!$this->isExternallyInvoked($pipeline)) {
            continue;
          }

          $event->addItem($pipeline->getCompleted(), $this->buildPipelineData($pipeline));
          $emitted++;
        }
      }
    }
    catch (\Exception $e) {
      $this->logger->error("Poll by timestamp failed: @message", [
        "@message" => $e->getMessage(),
      ]);
    }
  }

  /**
   * Handle ID-based poll events.
   *
   * Returns completed pipelines after the given pipeline ID, one bounded page
   * at a time.
   *
   * @param \Drupal\orchestration\Event\PollEventId $event
   *   The poll event.
   */
  public function onPollId(PollEventId $event): void {
    // Only respond to our poll name.
    if ($event->getWildcard() !== self::POLL_NAME) {
      return;
    }

    $lastId = $event->getId();

    $this->logger->debug("Poll by ID @id for FlowDrop pipelines", [
      "@id" => $lastId,
    ]);

    try {
      $pipelineStorage = $this->entityTypeManager->getStorage("flowdrop_pipeline");

      // A missing or non-numeric id means "from the beginning" -- but that is
      // a page from the beginning, not the whole table.
      // Note: this assumes numeric IDs and may need adjustment for UUID-based
      // systems.
      $cursor = ($lastId !== "" && is_numeric($lastId)) ? (int) $lastId : NULL;
      $emitted = 0;

      while ($emitted === 0) {
        $query = $pipelineStorage->getQuery()
          ->condition("status", PipelineStatus::terminalStatuses(), "IN")
          ->sort("id", "ASC")
          ->range(0, self::PAGE_SIZE)
          // Access bypassed: background polling runs without user context.
          ->accessCheck(FALSE);

        if ($cursor !== NULL) {
          $query->condition("id", $cursor, ">");
        }

        $page = $this->loadOrdered($pipelineStorage, $query->execute());
        if ($page === []) {
          break;
        }

        // Ids are unique, so the page boundary needs no tiebreaker: the next
        // page starts strictly after the last id of this one.
        $cursor = (int) $page[count($page) - 1]->id();

        foreach ($page as $pipeline) {
          if (!$this->isExternallyInvoked($pipeline)) {
            continue;
          }

          $pipelineId = $pipeline->id();
          if ($pipelineId === NULL) {
            continue;
          }

          $event->addItem((string) $pipelineId, $this->buildPipelineData($pipeline));
          $emitted++;
        }
      }
    }
    catch (\Exception $e) {
      $this->logger->error("Poll by ID failed: @message", [
        "@message" => $e->getMessage(),
      ]);
    }
  }

  /**
   * Loads one page of terminal pipelines completed after a timestamp.
   *
   * The page is extended past PAGE_SIZE when its last row shares its
   * "completed" value with rows that fall outside it. Without that, a caller
   * whose next cursor is that timestamp would ask for `completed > t` and
   * never see the remainder of the group -- the classic non-unique keyset
   * skip. The extension is bounded by the number of terminal pipelines that
   * finished in the very same second, not by the size of the table.
   *
   * @param \Drupal\Core\Entity\EntityStorageInterface $storage
   *   The pipeline storage.
   * @param int $after
   *   Return pipelines completed strictly after this timestamp.
   *
   * @return \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface[]
   *   Pipelines ordered by completion time, then id.
   */
  protected function loadCompletedPage(EntityStorageInterface $storage, int $after): array {
    // We use the "completed" field which stores the completion timestamp. The
    // id sort is the tiebreaker that makes the ordering total, so the group
    // held back below is always a prefix of its group.
    $ids = $storage->getQuery()
      ->condition("completed", $after, ">")
      ->condition("status", PipelineStatus::terminalStatuses(), "IN")
      ->sort("completed", "ASC")
      ->sort("id", "ASC")
      ->range(0, self::PAGE_SIZE)
      // Access bypassed: background polling runs without user context.
      ->accessCheck(FALSE)
      ->execute();

    $page = $this->loadOrdered($storage, $ids);
    if (count($ids) < self::PAGE_SIZE || $page === []) {
      // The result set was exhausted, so no group can straddle the boundary.
      return $page;
    }

    $last = $page[count($page) - 1];
    $tail = $storage->getQuery()
      ->condition("completed", $last->getCompleted())
      ->condition("status", PipelineStatus::terminalStatuses(), "IN")
      ->condition("id", (int) $last->id(), ">")
      ->sort("id", "ASC")
      // Access bypassed: background polling runs without user context.
      ->accessCheck(FALSE)
      ->execute();

    return array_merge($page, $this->loadOrdered($storage, $tail));
  }

  /**
   * Loads pipelines preserving the order of the given ids.
   *
   * Storage makes no promise that loadMultiple() answers in the order it was
   * asked, and the poll response has to stay ascending for the caller's
   * cursor to be meaningful.
   *
   * @param \Drupal\Core\Entity\EntityStorageInterface $storage
   *   The pipeline storage.
   * @param array<int|string, int|string> $ids
   *   Entity ids in the order the query returned them.
   *
   * @return \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface[]
   *   The loaded pipelines, in the same order.
   */
  protected function loadOrdered(EntityStorageInterface $storage, array $ids): array {
    if ($ids === []) {
      return [];
    }

    $entities = $storage->loadMultiple($ids);

    $ordered = [];
    foreach ($ids as $id) {
      $entity = $entities[$id] ?? NULL;
      if ($entity instanceof FlowDropPipelineInterface) {
        $ordered[] = $entity;
      }
    }

    return $ordered;
  }

  /**
   * Whether a pipeline was invoked by an external platform.
   *
   * Scope on the positive marker, never on the presence of
   * "trigger_config_id" -- cron, entity and form triggers set that too, so
   * keying on it would serve the output of unrelated internal workflows to
   * external platforms.
   *
   * This cannot move into the entity query: "input_data" is a string_long
   * base field holding a JSON document (see
   * FlowDropPipeline::setInputData()), so "input_data.source" is not a
   * queryable property. The handlers compensate by paging until a page
   * survives the filter.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline
   *   The pipeline entity.
   *
   * @return bool
   *   TRUE if the pipeline belongs in a poll response.
   */
  protected function isExternallyInvoked(FlowDropPipelineInterface $pipeline): bool {
    $inputData = $pipeline->getInputData();

    return ($inputData["source"] ?? NULL) === InvokeTriggerService::SOURCE;
  }

  /**
   * Build pipeline data for poll response.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline
   *   The pipeline entity.
   *
   * @return array<string, mixed>
   *   The pipeline data array.
   */
  protected function buildPipelineData(FlowDropPipelineInterface $pipeline): array {
    $inputData = $pipeline->getInputData();

    return [
      "pipeline_id" => $pipeline->id(),
      "workflow_id" => $pipeline->getWorkflowId(),
      "trigger_config_id" => $inputData["trigger_config_id"] ?? NULL,
      "status" => $pipeline->getStatus(),
      "started" => $pipeline->getStarted(),
      "completed" => $pipeline->getCompleted(),
      "input_data" => TriggerEvent::fromInitialData($inputData)["payload"] ?? [],
      "output_data" => $pipeline->getOutputData(),
      "error_message" => $pipeline->getErrorMessage() ?: NULL,
    ];
  }

}
