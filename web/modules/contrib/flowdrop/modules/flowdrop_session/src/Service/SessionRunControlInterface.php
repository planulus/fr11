<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Service;

use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;

/**
 * Stops a session's run and resets a stuck session.
 *
 * State transitions only: the room's status, its current pipeline, the
 * pipeline's cancellation and pending-interrupt slots, and the status of
 * rows still waiting to be processed. Stop announces the cancellation like
 * any other pipeline outcome (PipelineCompletedEvent, CANCELLED).
 *
 * Inject it by this interface name (a service alias).
 *
 * @internal This interface is not part of the public API and may change
 *   without notice.
 */
interface SessionRunControlInterface {

  /**
   * Whether there is something to stop.
   *
   * A session is stoppable while it runs and while it waits for input
   * (`awaiting_input`: its pipeline is paused on a pending interrupt).
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $room
   *   The session.
   */
  public function isStoppable(FlowDropSessionInterface $room): bool;

  /**
   * Stops the session's running or waiting pipeline, returns it to idle.
   *
   * Every unfinished pipeline bound to the session is cancelled (a waiting
   * session has no current pipeline; its run may be a parent paused on a
   * sub-workflow). A waiting (paused) pipeline is cancelled the same way;
   * its pending outward interrupts end with it through the
   * PipelineCompletedEvent the cancellation announces, and the rows awaiting
   * input are cancelled.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $room
   *   The session.
   *
   * @throws \RuntimeException
   *   When the session is neither running nor awaiting input.
   */
  public function stop(FlowDropSessionInterface $room): void;

  /**
   * Returns a stuck session to idle.
   *
   * Cancels every row still pending, processing or awaiting input, clears
   * the pending-interrupt slot of every pipeline bound to the session, and
   * sets the session idle with no current pipeline.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $room
   *   The session.
   *
   * @return int
   *   The number of rows cancelled.
   */
  public function reset(FlowDropSessionInterface $room): int;

}
