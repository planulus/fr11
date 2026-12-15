<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Hook;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_runtime\Service\Runtime\PipelineCancellationAnnouncer;
use Drupal\user\UserInterface;
use Psr\Log\LoggerInterface;

/**
 * Cancels a blocked account's in-flight runs, and announces each cancellation.
 *
 * Why this lives in flowdrop_runtime and not in flowdrop_pipeline.
 *
 * A pipeline is a run, not publishable content: `status` is its lifecycle
 * field, never a published flag, so `user_cancel_block_unpublish` has nothing
 * to unpublish. The faithful reading of "block the account and withdraw its
 * content" is to stop the work the account left running (#3592456).
 *
 * Marking the entity cancelled is only half of that. Every other entity-level
 * cancel path — the pipeline interaction form, the trigger overlap Cancel and
 * Terminate policies, the expired-interrupt reaper, session stop — follows the
 * save with {@see PipelineCancellationAnnouncer::announce()}, and skipping it
 * is not cosmetic: without the `PipelineCompletedEvent` that announcer
 * dispatches, `TerminalPipelineSignalReaper` never reaps inward signals left
 * pending on the dead run, and `PipelineCompletionSubscriber` never resolves
 * the sub-workflow completion sentinel — so a *different* account's parent
 * workflow waiting on this user's sub-pipeline hangs.
 *
 * The announcer cannot be injected into flowdrop_pipeline's own UserHooks:
 * modules depend downward only, and both the announcer and the
 * `PipelineCompletedEvent` it dispatches are defined in flowdrop_runtime,
 * which sits *above* flowdrop_pipeline. Dispatching the event from the
 * pipeline module was considered and rejected for the same reason — the event
 * class is not in flowdrop_pipeline or flowdrop_orchestration, and duplicating
 * the announcer's execution-id and run-time derivation would fork the
 * contract. So the behaviour moves up to the module that owns the
 * cancellation contract instead. flowdrop_pipeline's UserHooks keeps only the
 * `user_cancel_reassign` branch; jobs stay in flowdrop_job's own hook.
 *
 * A site without flowdrop_runtime has no execution engine, so it has no
 * in-flight runs for this hook to stop.
 *
 * What this deliberately does not do.
 *
 * - **Outward interrupts are not cancelled and `pending_interrupt_id` is not
 *   cleared.** A job waiting on a human-in-the-loop ask is cancelled here, but
 *   the `flowdrop_interrupt` row it was waiting on stays `pending`:
 *   `TerminalPipelineSignalReaper`, the only subscriber to the announced event
 *   that touches interrupts, cancels *inward* signals only
 *   (`InterruptManager::cancelInwardSignalsForPipeline()` filters on
 *   `direction = inward`), and nothing else clears the pipeline's
 *   `pending_interrupt_id`. Those rows are removed by the interrupt cleanup
 *   sweep once they pass `cleanup_max_age`.
 * - **Queued items are not purged.** `PipelineExecutionWorker::processItem()`
 *   has no terminal-status guard, so an item already on the queue for a
 *   cancelled run is still picked up. That hole is pre-existing and shared
 *   with the trigger overlap Terminate policy; it is not fixed here.
 * - **Sessions are not updated.** flowdrop_session implements no
 *   `hook_user_cancel`, so a session can keep `status = running` and a
 *   `current_pipeline_id` pointing at a run this hook cancelled.
 * - **The work is inline, not a Batch API job.** It is chunked so memory stays
 *   flat, but an account with a very large number of unfinished runs will make
 *   the cancellation request slow.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class UserHooks {

  /**
   * How many pipelines to load, cancel and announce per batch.
   */
  private const int CHUNK_SIZE = 50;

  /**
   * Constructs a new UserHooks object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\flowdrop_runtime\Service\Runtime\PipelineCancellationAnnouncer $cancellationAnnouncer
   *   Announces each out-of-band cancellation to event subscribers.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger channel.
   */
  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly PipelineCancellationAnnouncer $cancellationAnnouncer,
    protected readonly LoggerInterface $logger,
  ) {}

  /**
   * Implements hook_user_cancel().
   *
   * Cancels every pipeline of the account that has not reached a terminal
   * status, and announces each one. Pipelines that already finished are
   * historical record and are left untouched, as are other accounts' runs.
   *
   * @param array<string, mixed> $edit
   *   The array of form values submitted by the user.
   * @param \Drupal\user\UserInterface $account
   *   The user object on which the operation is being performed.
   * @param string $method
   *   The account cancellation method.
   */
  #[Hook('user_cancel')]
  public function userCancel($edit, UserInterface $account, $method): void {
    if ($method !== 'user_cancel_block_unpublish') {
      return;
    }

    $storage = $this->entityTypeManager->getStorage('flowdrop_pipeline');
    $pipeline_ids = $storage->getQuery()
      ->condition('uid', $account->id())
      ->condition('status', PipelineStatus::terminalStatuses(), 'NOT IN')
      // Access bypassed: user cancellation runs without user context.
      ->accessCheck(FALSE)
      ->execute();

    $cancelled = 0;
    foreach (array_chunk($pipeline_ids, self::CHUNK_SIZE) as $chunk) {
      foreach ($storage->loadMultiple($chunk) as $pipeline) {
        if (!$pipeline instanceof FlowDropPipelineRuntimeInterface) {
          continue;
        }
        $pipeline->markAsCancelled();
        $pipeline->save();
        // Exactly once per cancellation, after the save — the contract the
        // announcer documents, and what makes the terminal outcome visible to
        // the signal reaper and the sub-workflow completion sentinel.
        $this->cancellationAnnouncer->announce($pipeline);
        $cancelled++;
      }
      $storage->resetCache($chunk);
    }

    if ($cancelled > 0) {
      $this->logger->info(
        'Cancelled @count unfinished pipeline(s) belonging to blocked account @uid.',
        ['@count' => $cancelled, '@uid' => $account->id()],
      );
    }
  }

}
