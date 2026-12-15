<?php

declare(strict_types=1);

namespace Drupal\flowdrop_write_pressure_test\EventSubscriber;

use Drupal\flowdrop_runtime\Event\PipelineSignalPollEvent;
use Drupal\flowdrop_write_pressure_test\SaveLog;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Counts scheduling passes through the per-pass signal poll.
 *
 * Both pipeline engines poll for an inward Cancel/Pause signal at the top of
 * every pass of their ready-job loop, including the last one that finds
 * nothing to run, so one poll is one pass. Listens only; never answers.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class PassCounter implements EventSubscriberInterface {

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [PipelineSignalPollEvent::NAME => 'onPoll'];
  }

  /**
   * Records the pass.
   */
  public function onPoll(PipelineSignalPollEvent $event): void {
    SaveLog::recordPass($event->pipelineId);
  }

}
