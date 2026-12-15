<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Service;

use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;

/**
 * Parks a run's tool artifacts on a message until a reply exists to hold them.
 *
 * A run that produced tool artifacts but stopped (a HITL pause or interrupt)
 * before writing back an assistant message has nowhere to put them, and the
 * collector is in-memory while the resume runs in a later request. They are
 * parked on the turn's carrier (its trigger message) and taken by whoever
 * writes the reply.
 *
 * Inject it by this interface name (a service alias).
 *
 * @internal This interface is not part of the public API and may change
 *   without notice.
 */
interface ToolArtifactParkingInterface {

  /**
   * Loads the message that carries an execution's parked artifacts.
   *
   * The turn's trigger message: the first (lowest sequence) message stamped
   * with the execution id, which exists from the moment the pipeline does and
   * outlives every pause the run takes. A caller that already holds that
   * message must use its own instance instead — a second instance of the same
   * row would lose the metadata write as soon as the first one is saved
   * again.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $room
   *   The session.
   * @param string $executionId
   *   The pipeline (execution) id.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface|null
   *   The carrier, or NULL when the execution stamped no message.
   */
  public function carrier(FlowDropSessionInterface $room, string $executionId): ?FlowDropSessionMessageInterface;

  /**
   * Parks artifacts on a carrier, after whatever is already parked.
   *
   * The parked list is bounded (see the implementation): beyond the ceiling
   * the newest entries are dropped with a warning.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface $carrier
   *   The turn's carrier.
   * @param array<int, array{type: string, payload: array<string, mixed>, tool_call_id?: string}> $artifacts
   *   The artifacts. An empty list is a no-op.
   */
  public function stash(FlowDropSessionMessageInterface $carrier, array $artifacts): void;

  /**
   * Returns and clears the artifacts parked on a carrier.
   *
   * Destructive, like the collector's own drain: the caller owns persisting
   * them onto a real message.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface $carrier
   *   The turn's carrier.
   *
   * @return array<int, array{type: string, payload: array<string, mixed>, tool_call_id?: string}>
   *   The parked artifacts, or an empty array.
   */
  public function take(FlowDropSessionMessageInterface $carrier): array;

  /**
   * The validated tool artifacts attached to a message, if any.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface $message
   *   The message (typically an assistant reply).
   *
   * @return array<int, array{type: string, payload: array<string, mixed>, tool_call_id?: string}>
   *   The artifacts, or an empty array.
   */
  public function forMessage(FlowDropSessionMessageInterface $message): array;

}
