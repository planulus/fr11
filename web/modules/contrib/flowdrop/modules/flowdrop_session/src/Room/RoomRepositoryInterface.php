<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Room;

use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;

/**
 * Creates, finds and deletes rooms (sessions).
 *
 * A room is the place a conversation's messages go; its workflow is the
 * room's default turn target. Messages are written with RoomWriterInterface
 * and read with RoomReaderInterface; this is the room itself.
 *
 * load() and loadByUuid() apply no access check: the caller is the door that
 * decides access (an HTTP route, the turn verb, a queue worker). find() and
 * count() are list queries and are access-checked, so a viewer with only
 * "view own" sees only their own rooms.
 *
 * Inject it by this interface name (a service alias).
 *
 * @internal Promoted to @api once a second consumer has used it unchanged
 *   for a minor.
 */
interface RoomRepositoryInterface {

  /**
   * Creates and saves a room.
   *
   * @param \Drupal\flowdrop_session\Room\RoomSpec $spec
   *   What the room is created with.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionInterface
   *   The saved room, idle.
   *
   * @throws \Drupal\Core\Entity\EntityStorageException
   *   If the room cannot be saved.
   */
  public function create(RoomSpec $spec): FlowDropSessionInterface;

  /**
   * Loads a room by its entity id.
   *
   * @param int|string $id
   *   The entity id.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionInterface|null
   *   The room, or NULL when there is none.
   */
  public function load(int|string $id): ?FlowDropSessionInterface;

  /**
   * Loads a room by its UUID.
   *
   * @param string $uuid
   *   The UUID.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionInterface|null
   *   The room, or NULL when there is none.
   */
  public function loadByUuid(string $uuid): ?FlowDropSessionInterface;

  /**
   * Finds a page of rooms, newest first.
   *
   * @param \Drupal\flowdrop_session\Room\RoomCriteria $criteria
   *   Which rooms, and the page.
   *
   * @return list<\Drupal\flowdrop_session\Entity\FlowDropSessionInterface>
   *   The rooms the viewer may view, newest first by creation time.
   */
  public function find(RoomCriteria $criteria): array;

  /**
   * Counts the rooms the criteria match, ignoring the page.
   *
   * @param \Drupal\flowdrop_session\Room\RoomCriteria $criteria
   *   Which rooms; the page is ignored.
   *
   * @return int
   *   The number of rooms the viewer may view.
   */
  public function count(RoomCriteria $criteria): int;

  /**
   * Deletes a room and every message in it.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $room
   *   The room.
   *
   * @throws \Drupal\Core\Entity\EntityStorageException
   *   If deletion fails.
   */
  public function delete(FlowDropSessionInterface $room): void;

}
