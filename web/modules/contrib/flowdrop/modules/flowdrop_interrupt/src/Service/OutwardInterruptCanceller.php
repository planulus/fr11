<?php

declare(strict_types=1);

namespace Drupal\flowdrop_interrupt\Service;

use Drupal\flowdrop_interrupt\Enum\InterruptDirection;
use Drupal\flowdrop_interrupt\Enum\InterruptStatus;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_runtime\Service\Runtime\InterruptCancellationDispatcher;

/**
 * Cancels a pipeline's pending outward interrupts, node hooks first.
 *
 * An outward interrupt is a run's resume key, so cancelling one is only ever
 * correct once that run can no longer be resumed. Both callers establish that
 * before delegating here — this class does not re-check it, and must not be
 * called on a pipeline that is still live:
 *
 * - `PipelineSignalPollSubscriber`, after an inward Cancel signal has been
 *   observed at a poll boundary;
 * - `TerminalPipelineSignalReaper`, after the run has reached a terminal
 *   status.
 *
 * The manager's bulk `cancelOutwardInterruptsForPipeline()` is deliberately
 * not used, for two reasons: each interrupt's owning node gets its `cancel()`
 * hook invoked first, so it can release whatever it was holding before the
 * entity status flips to cancelled; and `InterruptType::PipelineCompletion`
 * is skipped, because that one is not the run's own resume key — see the
 * comment on the skip.
 *
 * `getPendingInterruptsForPipeline()` has no range parameter (it is declared
 * on the `@api` `InterruptRepositoryInterface`, so its signature is fixed),
 * so this class chunks itself: fetch, cancel at most one
 * `InterruptManager::SWEEPER_DEFAULT_LIMIT` chunk. A fetch that comes back
 * with no more than one chunk's worth of candidates is the whole backlog —
 * every eligible row was in that one chunk, so the pass ends there. Only a
 * fetch strictly larger than the chunk proves more may remain, and only
 * then is the pipeline re-fetched for a further pass (real storage drops a
 * cancelled row from the next fetch via its own `status = pending` filter,
 * so no offset bookkeeping is needed). A pass that cancels nothing while
 * more may remain (every row left is an exempt sentinel, or a save failed
 * and left its row pending) ends the loop rather than spinning.
 *
 * @internal
 */
final class OutwardInterruptCanceller {

  public function __construct(
    private readonly InterruptManagerInterface $interruptManager,
    private readonly ?InterruptCancellationDispatcher $cancellationDispatcher = NULL,
  ) {}

  /**
   * Cancels every pending outward interrupt owned by a pipeline.
   *
   * @param string $pipelineId
   *   The pipeline whose outward interrupts are to be cancelled.
   *
   * @return int
   *   Number of interrupts cancelled.
   */
  public function cancelForPipeline(string $pipelineId): int {
    $count = 0;
    do {
      $outwardPending = $this->fetchOutwardPending($pipelineId);
      $cancelledThisPass = $this->cancelChunk(
        \array_slice($outwardPending, 0, InterruptManager::SWEEPER_DEFAULT_LIMIT),
      );
      $count += $cancelledThisPass;
      $mayHaveMore = \count($outwardPending) > InterruptManager::SWEEPER_DEFAULT_LIMIT;
    } while ($mayHaveMore && $cancelledThisPass > 0);
    return $count;
  }

  /**
   * Fetches the pipeline's pending interrupts, filtered to outward ones.
   *
   * @param string $pipelineId
   *   The pipeline whose outward interrupts are to be cancelled.
   *
   * @return list<\Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface>
   *   The pending outward interrupts, in the order the manager returned
   *   them.
   */
  private function fetchOutwardPending(string $pipelineId): array {
    return \array_values(\array_filter(
      $this->interruptManager->getPendingInterruptsForPipeline($pipelineId),
      static fn ($interrupt) => $interrupt->getDirection() === InterruptDirection::Outward
        && $interrupt->getStatus() === InterruptStatus::Pending,
    ));
  }

  /**
   * Cancels one chunk of already-fetched outward-pending interrupts.
   *
   * @param list<\Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface> $chunk
   *   At most one `SWEEPER_DEFAULT_LIMIT`-sized slice of pending outward
   *   interrupts.
   *
   * @return int
   *   Number of interrupts cancelled in this chunk.
   */
  private function cancelChunk(array $chunk): int {
    $count = 0;
    foreach ($chunk as $interrupt) {
      // A PipelineCompletion sentinel is the one outward interrupt that is
      // not this run's resume key. It belongs to whoever is WAITING for this
      // run — a parent workflow — and carries this pipeline's id only so
      // that PipelineCompletionSubscriber can find it when the run ends.
      // Cancelling it is never right: it is precisely the row that has to
      // survive to hand the terminal outcome to the parent, and nothing ever
      // retries a pending sentinel, so a resolver that failed transiently
      // would leave the parent unable to resume instead of leaving a row an
      // operator can still resolve from the inbox.
      if ($interrupt->getType() === InterruptType::PipelineCompletion) {
        continue;
      }
      // Invoke the node cancel() hook (best-effort) before flipping status.
      if ($this->cancellationDispatcher !== NULL) {
        $this->cancellationDispatcher->invokeCancelHook(
          $interrupt->getJobId(),
          $interrupt,
        );
      }
      $interrupt->cancel();
      $interrupt->save();
      $count++;
    }
    return $count;
  }

}
