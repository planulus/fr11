<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Room;

use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;

/**
 * Bounded reads of a room's (a session's) messages.
 *
 * Every read goes through a MessageQuery, which has a window and a hard
 * cap; filtering by role, origin and execution happens in the query, not in
 * PHP after loading.
 *
 * No entity access check is applied: the caller already holds the room,
 * which is where access is decided (the HTTP door, the turn verb, a queue
 * worker acting for the room's owner). Do not hand rows read here to a
 * viewer who was not checked against the room.
 *
 * Inject it by this interface name (a service alias).
 *
 * @internal Promoted to @api once a second consumer has used it unchanged
 *   for a minor.
 */
interface RoomReaderInterface {

  /**
   * Reads the rows a query selects.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $room
   *   The session.
   * @param \Drupal\flowdrop_session\Room\MessageQuery $query
   *   The query.
   *
   * @return list<\Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface>
   *   At most $query->getLimit() rows, ascending by sequence number unless
   *   the query asked for newest first.
   */
  public function read(FlowDropSessionInterface $room, MessageQuery $query): array;

  /**
   * Counts the rows a query's filters and window bound match, ignoring the cap.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $room
   *   The session.
   * @param \Drupal\flowdrop_session\Room\MessageQuery $query
   *   The query; its limit is ignored, its sequence bound and filters apply.
   *
   * @return int
   *   The number of matching rows.
   */
  public function count(FlowDropSessionInterface $room, MessageQuery $query): int;

}
