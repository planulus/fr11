<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Room;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\flowdrop_session\Constants\Origin;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;

/**
 * Entity-backed room reader: one bounded query per read.
 *
 * @internal This class is not part of the public API and may change without
 *   notice. Depend on RoomReaderInterface.
 */
final class RoomReader implements RoomReaderInterface {

  /**
   * Constructs a RoomReader.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function read(FlowDropSessionInterface $room, MessageQuery $query): array {
    $roomId = $room->id();
    if ($roomId === NULL) {
      return [];
    }

    $entityQuery = $this->messageStorage()->getQuery()
      ->condition('session_id', $roomId)
      // See RoomReaderInterface: access is decided on the room.
      ->accessCheck(FALSE)
      ->sort('sequence_number', $query->takesNewest() ? 'DESC' : 'ASC')
      // Rows sharing a sequence number (legacy rows left at 0) keep a
      // stable order.
      ->sort('id', $query->takesNewest() ? 'DESC' : 'ASC')
      ->range(0, $query->getLimit());
    $this->applyMessageQuery($entityQuery, $query);

    $ids = $entityQuery->execute();
    if (!is_array($ids) || $ids === []) {
      return [];
    }

    $result = [];
    foreach ($this->messageStorage()->loadMultiple($ids) as $message) {
      if ($message instanceof FlowDropSessionMessageInterface) {
        $result[] = $message;
      }
    }

    // loadMultiple() keys by entity id and does not honor the query sort.
    $direction = $query->isAscending() ? 1 : -1;
    usort(
      $result,
      static fn (FlowDropSessionMessageInterface $a, FlowDropSessionMessageInterface $b): int =>
        $direction * ([$a->getSequenceNumber(), (int) $a->id()] <=> [$b->getSequenceNumber(), (int) $b->id()]),
    );

    return $result;
  }

  /**
   * {@inheritdoc}
   */
  public function count(FlowDropSessionInterface $room, MessageQuery $query): int {
    $roomId = $room->id();
    if ($roomId === NULL) {
      return 0;
    }

    $entityQuery = $this->messageStorage()->getQuery()
      ->condition('session_id', $roomId)
      ->accessCheck(FALSE)
      ->count();
    $this->applyMessageQuery($entityQuery, $query);

    $count = $entityQuery->execute();
    return is_numeric($count) ? (int) $count : 0;
  }

  /**
   * Applies a message query's sequence bounds and filters to an entity query.
   *
   * @param \Drupal\Core\Entity\Query\QueryInterface $entityQuery
   *   The entity query on session messages.
   * @param \Drupal\flowdrop_session\Room\MessageQuery $query
   *   The message query.
   */
  private function applyMessageQuery(QueryInterface $entityQuery, MessageQuery $query): void {
    $after = $query->getAfterSequence();
    if ($after !== NULL) {
      $entityQuery->condition('sequence_number', $after, '>');
    }
    $before = $query->getBeforeSequence();
    if ($before !== NULL) {
      $entityQuery->condition('sequence_number', $before, '<');
    }
    if ($query->getRoles() !== []) {
      $entityQuery->condition('role', $query->getRoles(), 'IN');
    }
    if ($query->getOrigins() !== []) {
      $entityQuery->condition(
        'origin',
        array_map(static fn (Origin $origin): string => $origin->value, $query->getOrigins()),
        'IN',
      );
    }
    $executionId = $query->getExecutionId();
    if ($executionId !== NULL) {
      $entityQuery->condition('execution_id', $executionId);
    }
  }

  /**
   * The session message storage, resolved per call.
   *
   * @return \Drupal\Core\Entity\EntityStorageInterface
   *   The storage.
   */
  private function messageStorage(): EntityStorageInterface {
    return $this->entityTypeManager->getStorage('flowdrop_session_message');
  }

}
