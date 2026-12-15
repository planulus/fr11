<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Event;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched when a job raised a question on a run that had already ended.
 *
 * Another process ended the run (a cancel written on the entity, an expiry)
 * while the job was raising its question, so the engine keeps the stored
 * outcome and does not pause. Whoever ended the run announced it before the
 * question existed, so nothing has cancelled it: the interrupt module does
 * that on this event. The engine has already marked the job cancelled.
 *
 * @internal
 */
class InterruptRaisedOnEndedRunEvent extends Event {

  /**
   * The event name.
   */
  const NAME = 'flowdrop_runtime.interrupt_raised_on_ended_run';

  /**
   * Constructs a new InterruptRaisedOnEndedRunEvent.
   *
   * @param string $pipelineId
   *   The pipeline that had already ended.
   * @param string $status
   *   Its stored terminal status.
   */
  public function __construct(
    public readonly string $pipelineId,
    public readonly string $status,
  ) {}

}
