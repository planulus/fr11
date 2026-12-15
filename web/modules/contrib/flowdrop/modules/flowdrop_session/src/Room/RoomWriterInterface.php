<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Room;

use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;

/**
 * The only way a row is posted to a room (a session).
 *
 * The draft carries everything the row is: role, origin, display, node,
 * execution, reply-to, status and metadata. The writer persists it whole, in
 * one entity save, stamps the room-wide sequence number and touches the
 * room's `changed` time. It decides nothing from metadata, and it does not
 * stamp the acting user's name: the door that knows the user puts that in
 * the draft's metadata (`userName`).
 *
 * Inject it by this interface name (a service alias).
 *
 * @internal Promoted to @api once a second consumer has used it unchanged
 *   for a minor.
 */
interface RoomWriterInterface {

  /**
   * Posts a message to a room.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $room
   *   The session the row belongs to.
   * @param \Drupal\flowdrop_session\Room\MessageDraft $draft
   *   The row.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface
   *   The saved message, with its sequence number set.
   *
   * @throws \Drupal\Core\Entity\EntityStorageException
   *   If the row cannot be saved.
   */
  public function post(FlowDropSessionInterface $room, MessageDraft $draft): FlowDropSessionMessageInterface;

}
