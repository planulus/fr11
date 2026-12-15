<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Room;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Psr\Log\LoggerInterface;

/**
 * Entity-backed room repository.
 *
 * @internal This class is not part of the public API and may change without
 *   notice. Depend on RoomRepositoryInterface.
 */
final class RoomRepository implements RoomRepositoryInterface {

  /**
   * How many messages one delete pass loads.
   */
  private const int DELETE_CHUNK = 200;

  /**
   * Constructs a RoomRepository.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Psr\Log\LoggerInterface $logger
   *   The flowdrop_session logger channel.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function create(RoomSpec $spec): FlowDropSessionInterface {
    $workflow = $spec->getWorkflow();
    $values = [
      'workflow_id' => $workflow->id(),
      'name' => $spec->getName() ?? (string) $workflow->label(),
      'status' => SessionStatus::Idle->value,
      // The field is string_long: an array would be stored as "Array".
      'metadata' => Json::encode($spec->getMetadata()),
    ];
    if ($spec->getOwnerId() !== NULL) {
      $values['uid'] = $spec->getOwnerId();
    }
    if ($spec->getExecutionMode() !== NULL) {
      $values['execution_mode'] = $spec->getExecutionMode();
    }
    if ($spec->getOrchestratorSettings() !== []) {
      $values['orchestrator_settings'] = Json::encode($spec->getOrchestratorSettings());
    }

    $room = $this->sessionStorage()->create($values);
    if (!$room instanceof FlowDropSessionInterface) {
      throw new \LogicException('The flowdrop_session storage created something that is not a session.');
    }
    foreach ($spec->getThirdPartySettings() as $module => $keys) {
      foreach ($keys as $key => $value) {
        $room->setThirdPartySetting($module, $key, $value);
      }
    }
    $room->save();

    $this->logger->info('Created session @id for workflow @workflow', [
      '@id' => $room->id(),
      '@workflow' => $workflow->id(),
    ]);

    return $room;
  }

  /**
   * {@inheritdoc}
   */
  public function load(int|string $id): ?FlowDropSessionInterface {
    $room = $this->sessionStorage()->load($id);
    return $room instanceof FlowDropSessionInterface ? $room : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function loadByUuid(string $uuid): ?FlowDropSessionInterface {
    if ($uuid === '') {
      return NULL;
    }
    $rooms = $this->sessionStorage()->loadByProperties(['uuid' => $uuid]);
    $room = reset($rooms);
    return $room instanceof FlowDropSessionInterface ? $room : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function find(RoomCriteria $criteria): array {
    if ($criteria->getIds() === []) {
      return [];
    }
    $query = $this->criteriaQuery($criteria)
      ->sort('created', 'DESC')
      // Same-second rooms keep a stable, newest-first order.
      ->sort('id', 'DESC')
      ->range($criteria->getOffset(), $criteria->getLimit());
    $result = $query->execute();
    $ids = [];
    foreach (is_array($result) ? $result : [] as $id) {
      if (is_int($id) || is_string($id)) {
        $ids[] = $id;
      }
    }
    if ($ids === []) {
      return [];
    }

    $loaded = $this->sessionStorage()->loadMultiple($ids);
    $rooms = [];
    // Keep the query's order: loadMultiple() keys by id in its own order.
    foreach ($ids as $id) {
      $room = $loaded[$id] ?? NULL;
      if ($room instanceof FlowDropSessionInterface) {
        $rooms[] = $room;
      }
    }
    return $rooms;
  }

  /**
   * {@inheritdoc}
   */
  public function count(RoomCriteria $criteria): int {
    if ($criteria->getIds() === []) {
      return 0;
    }
    $count = $this->criteriaQuery($criteria)->count()->execute();
    return is_numeric($count) ? (int) $count : 0;
  }

  /**
   * {@inheritdoc}
   */
  public function delete(FlowDropSessionInterface $room): void {
    $roomId = $room->id();
    if ($roomId === NULL) {
      return;
    }

    $messageStorage = $this->entityTypeManager->getStorage('flowdrop_session_message');
    $deleted = 0;
    do {
      // Access is decided on the room; its messages go with it.
      $ids = $messageStorage->getQuery()
        ->condition('session_id', $roomId)
        ->accessCheck(FALSE)
        ->range(0, self::DELETE_CHUNK)
        ->execute();
      if (!is_array($ids) || $ids === []) {
        break;
      }
      $messageStorage->delete($messageStorage->loadMultiple($ids));
      $messageStorage->resetCache($ids);
      $deleted += count($ids);
    } while (count($ids) === self::DELETE_CHUNK);

    $room->delete();

    $this->logger->info('Deleted session @id with @count messages', [
      '@id' => $roomId,
      '@count' => $deleted,
    ]);
  }

  /**
   * Builds the access-checked list query a criteria object describes.
   *
   * @param \Drupal\flowdrop_session\Room\RoomCriteria $criteria
   *   The criteria.
   *
   * @return \Drupal\Core\Entity\Query\QueryInterface
   *   The query, without sort or range.
   */
  private function criteriaQuery(RoomCriteria $criteria): QueryInterface {
    $query = $this->sessionStorage()->getQuery()->accessCheck(TRUE);
    if ($criteria->getWorkflowId() !== NULL) {
      $query->condition('workflow_id', $criteria->getWorkflowId());
    }
    if ($criteria->getOwnerId() !== NULL) {
      $query->condition('uid', $criteria->getOwnerId());
    }
    if ($criteria->getStatus() !== NULL) {
      $query->condition('status', $criteria->getStatus());
    }
    $ids = $criteria->getIds();
    if ($ids !== NULL) {
      $query->condition('id', $ids, 'IN');
    }
    return $query;
  }

  /**
   * The session storage, resolved per call.
   *
   * @return \Drupal\Core\Entity\EntityStorageInterface
   *   The storage.
   */
  private function sessionStorage(): EntityStorageInterface {
    return $this->entityTypeManager->getStorage('flowdrop_session');
  }

}
