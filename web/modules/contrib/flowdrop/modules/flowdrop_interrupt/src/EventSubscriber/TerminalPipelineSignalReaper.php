<?php

declare(strict_types=1);

namespace Drupal\flowdrop_interrupt\EventSubscriber;

use Drupal\flowdrop_interrupt\Service\InterruptManagerInterface;
use Drupal\flowdrop_interrupt\Service\OutwardInterruptCanceller;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_runtime\Event\InterruptRaisedOnEndedRunEvent;
use Drupal\flowdrop_runtime\Event\PipelineCompletedEvent;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Cancels interrupts left pending on a pipeline that reached terminal.
 *
 * A signal is accepted whenever the pipeline is non-terminal at that
 * instant, but acceptance is not observation: the orchestrator only notices
 * it at a poll boundary between job iterations. A run that finishes — or
 * fails outright — before reaching one leaves the signal `pending` against a
 * dead pipeline, with nothing to reconcile it.
 *
 * Left alone those rows accumulate, surface in pending-interrupt listings
 * for runs that ended long ago, and leave the controller's terminal check
 * as the only thing preventing a permanent 409 `duplicate` on that
 * pipeline — a guarantee that would rest on nothing but the order of two
 * statements.
 *
 * Both directions are reaped, for the same reason and under the same guard:
 *
 * - **inward signals**, per the paragraphs above;
 * - **outward interrupts**, which only one route used to clean up. The
 *   in-loop signal cancel path cancels them at the poll boundary, but every
 *   out-of-band route to terminal — the interaction form, trigger overlap
 *   policies, session stop, account cancellation, the expired-interrupt
 *   reaper — left them `pending` forever. Forever is literal: the cron
 *   sweep's predicate is `status <> 'pending'`, and an interrupt carries no
 *   expiry by default, so nothing could ever remove them. They also keep
 *   reporting a live `pendingInterrupt` for a run that ended, and a
 *   retention sweep that deletes the finished pipeline would leave them
 *   pointing at nothing.
 *
 * One outward type is exempt: an `InterruptType::PipelineCompletion`
 * sentinel is tagged with this pipeline's id but owned by whoever waits for
 * it, and is the very row that carries the terminal outcome to a parent
 * workflow. {@see \Drupal\flowdrop_interrupt\Service\OutwardInterruptCanceller}
 * skips it for both callers.
 *
 * Only TERMINAL outcomes are reaped. {@see PipelineCompletedEvent} also
 * fires for `paused`, and on a paused pipeline BOTH kinds are resume keys —
 * a pending inward Pause signal, and any outward interrupt the run is
 * blocked on. Cancelling either would strand the run with no way back. That
 * guard is the whole subtlety of this class.
 *
 * One outward question can appear after the reap: a job that raises it while
 * another process ends the run. That process announced the run before the
 * question was stored, so the engine dispatches
 * {@see InterruptRaisedOnEndedRunEvent} and this class reaps the outward
 * interrupts again then.
 *
 * @internal
 */
final class TerminalPipelineSignalReaper implements EventSubscriberInterface {

  public function __construct(
    private readonly InterruptManagerInterface $interruptManager,
    private readonly OutwardInterruptCanceller $outwardCanceller,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      PipelineCompletedEvent::NAME => ['onPipelineCompleted', -100],
      InterruptRaisedOnEndedRunEvent::NAME => 'onInterruptRaisedOnEndedRun',
    ];
  }

  /**
   * Reaps pending interrupts once a run has genuinely finished.
   *
   * Runs at low priority so subscribers that act on the terminal outcome
   * (session notices, sub-workflow sentinels) have already seen the signal
   * state this run ended with. The ordering against
   * `PipelineCompletionSubscriber` (default priority 0) is pinned by
   * `SubPipelineSentinelSurvivesReapTest` in flowdrop_workflow_executor;
   * the sentinel is additionally exempt from cancellation outright, so the
   * two guards are independent.
   */
  public function onPipelineCompleted(PipelineCompletedEvent $event): void {
    // Paused is announced through this event too, and a pending Pause
    // signal is the key that resumes it. Never reap on a pause.
    if (!in_array($event->getStatus(), PipelineStatus::terminalStatuses(), TRUE)) {
      return;
    }
    $pipelineId = $event->getPipelineId();
    if ($pipelineId === NULL || $pipelineId === '') {
      // A stateless run has no pipeline entity, so nothing targets it.
      return;
    }

    try {
      $reaped = $this->interruptManager->cancelInwardSignalsForPipeline($pipelineId);
      if ($reaped > 0) {
        $this->logger->info(
          'Cancelled @count inward signal(s) left pending on pipeline @pipeline, which ended @status before observing them.',
          [
            '@count' => $reaped,
            '@pipeline' => $pipelineId,
            '@status' => $event->getStatus(),
          ],
        );
      }

      $outward = $this->outwardCanceller->cancelForPipeline($pipelineId);
      if ($outward > 0) {
        $this->logger->info(
          'Cancelled @count outward interrupt(s) left pending on pipeline @pipeline, which ended @status while they were still open.',
          [
            '@count' => $outward,
            '@pipeline' => $pipelineId,
            '@status' => $event->getStatus(),
          ],
        );
      }
    }
    catch (\Throwable $e) {
      // Best-effort hygiene: the run is already over and its outcome is
      // recorded. A failure here must not corrupt that.
      $this->logger->warning(
        'Failed to reap pending interrupts for pipeline @pipeline: @msg',
        ['@pipeline' => $pipelineId, '@msg' => $e->getMessage()],
      );
    }
  }

  /**
   * Cancels the question a job raised on a run that had already ended.
   *
   * Whoever ended the run announced it before the question existed, so the
   * terminal reap above ran too early to see it. The completion sentinel is
   * exempt, as above.
   */
  public function onInterruptRaisedOnEndedRun(InterruptRaisedOnEndedRunEvent $event): void {
    try {
      $outward = $this->outwardCanceller->cancelForPipeline($event->pipelineId);
      if ($outward > 0) {
        $this->logger->info(
          'Cancelled @count outward interrupt(s) raised on pipeline @pipeline after it ended @status.',
          [
            '@count' => $outward,
            '@pipeline' => $event->pipelineId,
            '@status' => $event->status,
          ],
        );
      }
    }
    catch (\Throwable $e) {
      $this->logger->warning(
        'Failed to cancel interrupts raised on ended pipeline @pipeline: @msg',
        ['@pipeline' => $event->pipelineId, '@msg' => $e->getMessage()],
      );
    }
  }

}
