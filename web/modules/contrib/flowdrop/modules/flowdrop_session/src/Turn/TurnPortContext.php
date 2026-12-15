<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Turn;

use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * What a turn port filler is given: the turn being run.
 *
 * @see \Drupal\flowdrop_session\Turn\TurnPortFillerInterface
 *
 * @api
 */
final class TurnPortContext {

  /**
   * Constructs the context of one turn.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $room
   *   The session the turn runs in.
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface $message
   *   The row that started the turn (already posted, so it has an id).
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow the turn runs.
   */
  public function __construct(
    public readonly FlowDropSessionInterface $room,
    public readonly FlowDropSessionMessageInterface $message,
    public readonly WorkflowDefinitionInterface $workflow,
  ) {}

}
