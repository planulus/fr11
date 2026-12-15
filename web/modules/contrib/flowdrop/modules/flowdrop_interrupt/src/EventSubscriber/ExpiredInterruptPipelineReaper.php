<?php

declare(strict_types=1);

namespace Drupal\flowdrop_interrupt\EventSubscriber;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptDirection;
use Drupal\flowdrop_interrupt\Event\InterruptExpiredEvent;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_runtime\Service\Runtime\PipelineCancellationAnnouncer;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Ends the run an expired outward interrupt was holding open.
 *
 * An outward interrupt is the only thing that can resume the pipeline that
 * created it. Once the sweeper expires it, that resume key is gone: nothing
 * resolves it, so nothing calls the resumer, and the pipeline sits `paused`
 * for good — never terminal, never announced, invisible to anything that
 * reports on finished runs.
 *
 * Expiry is therefore a terminal outcome for the owning run, and is announced
 * like every other one: mark the pipeline cancelled and hand it to
 * {@see PipelineCancellationAnnouncer}.
 *
 * Two deliberate limits:
 * - **Outward only.** An inward signal acts on a pipeline it does not own;
 *   an expired Cancel or Pause request is a request that lapsed, not a run
 *   that ended.
 * - **Non-terminal only.** A pipeline that already finished keeps the
 *   outcome it recorded; a late-expiring interrupt does not overwrite it.
 *
 * Interrupts default to no expiry, so a human-in-the-loop prompt left open
 * indefinitely is never swept and never reaches this class.
 *
 * @internal
 */
final class ExpiredInterruptPipelineReaper implements EventSubscriberInterface {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly PipelineCancellationAnnouncer $cancellationAnnouncer,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [InterruptExpiredEvent::NAME => ['onInterruptExpired', 0]];
  }

  /**
   * Cancels the pipeline stranded by an expired outward interrupt.
   */
  public function onInterruptExpired(InterruptExpiredEvent $event): void {
    $interrupt = $event->interrupt;
    if ($interrupt->getDirection() !== InterruptDirection::Outward) {
      return;
    }

    $pipelineId = $interrupt->getPipelineId();
    if ($pipelineId === NULL || $pipelineId === '') {
      // A stateless run persists no pipeline, so there is nothing to end.
      return;
    }

    try {
      $pipeline = $this->entityTypeManager
        ->getStorage('flowdrop_pipeline')
        ->load($pipelineId);
      if (!$pipeline instanceof FlowDropPipelineRuntimeInterface) {
        return;
      }
      if (in_array($pipeline->getStatus(), PipelineStatus::terminalStatuses(), TRUE)) {
        return;
      }

      // The jobs waiting on this interrupt are waiting on nothing now.
      foreach ($pipeline->getJobs() as $job) {
        if (in_array($job->getStatus(), JobStatus::activeStatuses(), TRUE)) {
          $job->markAsCancelled();
          $job->save();
        }
      }

      $pipeline->markAsCancelled();
      $pipeline->save();
      $this->cancellationAnnouncer->announce($pipeline);

      $this->logger->info(
        'Cancelled pipeline @pipeline: interrupt @interrupt expired and nothing else could resume it.',
        ['@pipeline' => $pipelineId, '@interrupt' => $interrupt->id()],
      );
    }
    catch (\Throwable $e) {
      // The interrupt is already expired and saved. A failure here must not
      // abort the sweeper mid-backlog and leave the rest unexpired.
      $this->logger->warning(
        'Failed to cancel pipeline @pipeline after interrupt @interrupt expired: @msg',
        [
          '@pipeline' => $pipelineId,
          '@interrupt' => $interrupt->id(),
          '@msg' => $e->getMessage(),
        ],
      );
    }
  }

}
