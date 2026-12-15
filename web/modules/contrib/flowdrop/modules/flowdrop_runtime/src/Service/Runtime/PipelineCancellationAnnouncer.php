<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Service\Runtime;

use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_runtime\Event\PipelineCompletedEvent;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Announces an out-of-band pipeline cancellation to event subscribers.
 *
 * Cancellation is a terminal outcome like completion or failure, so it is
 * announced the same way: a {@see PipelineCompletedEvent} carrying the
 * CANCELLED status. The in-loop cancel path (a Cancel signal picked up by a
 * running orchestrator) dispatches the event itself with the live execution
 * id and wall-clock time; this service covers the entity-level cancel paths
 * (pipeline interaction form, trigger overlap Cancel/Terminate policies,
 * session stop) that mark a pipeline cancelled outside any orchestrator
 * loop.
 *
 * Callers invoke it exactly once per cancellation, after the pipeline
 * entity has been marked cancelled and saved.
 *
 * @internal
 */
final class PipelineCancellationAnnouncer {

  public function __construct(
    private readonly EventDispatcherInterface $eventDispatcher,
  ) {}

  /**
   * Dispatches PipelineCompletedEvent with CANCELLED for the pipeline.
   *
   * The execution id falls back to the pipeline entity id — the same
   * fallback the sync pipeline orchestrator uses when no execution id is
   * supplied — and the run time is derived from the entity's started and
   * completed timestamps (markAsCancelled() stamps the completion time).
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline that was just marked cancelled and saved.
   */
  public function announce(FlowDropPipelineRuntimeInterface $pipeline): void {
    $started = $pipeline->getStarted();
    $completed = $pipeline->getCompleted();
    $executionTimeUs = ($started > 0 && $completed >= $started)
      ? ($completed - $started) * 1_000_000
      : 0;

    $pipelineId = (string) ($pipeline->id() ?? '');

    $this->eventDispatcher->dispatch(
      new PipelineCompletedEvent(
        $pipeline->getExecutionContext(),
        $pipelineId,
        PipelineStatus::Cancelled->value,
        $executionTimeUs,
        $pipelineId,
      ),
      PipelineCompletedEvent::NAME,
    );
  }

}
