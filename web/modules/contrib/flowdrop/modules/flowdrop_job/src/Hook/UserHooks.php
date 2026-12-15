<?php

declare(strict_types=1);

namespace Drupal\flowdrop_job\Hook;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\user\UserInterface;

/**
 * User-related hook implementations for the flowdrop_job module.
 *
 * Handles cleanup of FlowDrop Job entities when user accounts are
 * cancelled or deleted.
 *
 * The pipelines these jobs belong to are cancelled by
 * {@see \Drupal\flowdrop_runtime\Hook\UserHooks}, which runs for the same
 * cancellation and additionally announces each one; it lives in
 * flowdrop_runtime because the announcer is that module's. This hook stays
 * inside its own module boundary and only touches jobs.
 *
 * What cancelling a blocked account's jobs deliberately does not do:
 * - **An interrupted job's outward interrupt is not cancelled.** A job in
 *   `interrupted` is waiting on a human-in-the-loop ask; the job is cancelled
 *   here, but the `flowdrop_interrupt` row stays `pending` and the pipeline's
 *   `pending_interrupt_id` is not cleared. The only subscriber to the
 *   announced completion event that touches interrupts,
 *   `TerminalPipelineSignalReaper`, cancels *inward* signals only. Those rows
 *   are removed by the interrupt cleanup sweep once past `cleanup_max_age`.
 * - **Queued items are not purged.**
 *   `PipelineExecutionWorker::processItem()` has no terminal-status guard, so
 *   an item already queued for a cancelled run is still picked up. The hole is
 *   pre-existing and shared with the trigger overlap Terminate policy.
 * - **Sessions are not updated.** flowdrop_session implements no
 *   `hook_user_cancel`, so a session can keep `status = running` and a
 *   `current_pipeline_id` pointing at a cancelled run.
 * - **The work is inline, not a Batch API job.** It is chunked so memory stays
 *   flat, but an account with very many unfinished jobs makes the cancellation
 *   request slow.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class UserHooks {

  /**
   * How many jobs to load and save per batch.
   */
  private const int CHUNK_SIZE = 50;

  /**
   * Constructs a new UserHooks object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   */
  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Implements hook_user_cancel().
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
    $storage = $this->entityTypeManager->getStorage('flowdrop_job');

    switch ($method) {
      case 'user_cancel_block_unpublish':
        // Cancel the work this user still has in flight.
        //
        // A job is a unit of a run, not publishable content: `status` is
        // its lifecycle field (idle/pending/running/completed/…), never a
        // published flag, so there is nothing here to unpublish. The
        // faithful reading of "block the account and withdraw its
        // content" is therefore to stop the work the account left
        // running. Every non-terminal job of the user is cancelled so a
        // queue worker does not run it afterwards; jobs that already
        // reached a terminal status are historical record and are left
        // untouched. See the class docblock for what this does not clean
        // up, and for where the pipelines are cancelled.
        $flowdrop_job_ids = $storage->getQuery()
          ->condition('uid', $account->id())
          ->condition('status', JobStatus::terminalStatuses(), 'NOT IN')
          // Access bypassed: user cancellation runs without user context.
          ->accessCheck(FALSE)
          ->execute();
        foreach (array_chunk($flowdrop_job_ids, self::CHUNK_SIZE) as $chunk) {
          foreach ($storage->loadMultiple($chunk) as $flowdrop_job) {
            if ($flowdrop_job instanceof FlowDropJobInterface) {
              $flowdrop_job->markAsCancelled()->save();
            }
          }
          $storage->resetCache($chunk);
        }
        break;

      case 'user_cancel_reassign':
        // Anonymize flowdrop jobs.
        $flowdrop_job_ids = $storage->getQuery()
          ->condition('uid', $account->id())
          // Access bypassed: system hook runs without user context.
          ->accessCheck(FALSE)
          ->execute();
        foreach (array_chunk($flowdrop_job_ids, self::CHUNK_SIZE) as $chunk) {
          foreach ($storage->loadMultiple($chunk) as $flowdrop_job) {
            if ($flowdrop_job instanceof FlowDropJobInterface) {
              $flowdrop_job->setOwnerId(0)->save();
            }
          }
          $storage->resetCache($chunk);
        }
        break;
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_predelete() for user entities.
   */
  #[Hook('user_predelete')]
  public function userPredelete(UserInterface $account): void {
    $storage = $this->entityTypeManager->getStorage('flowdrop_job');
    $flowdrop_job_ids = $storage->getQuery()
      ->condition('uid', $account->id())
      // Access bypassed: system hook runs without user context.
      ->accessCheck(FALSE)
      ->execute();
    $storage->delete(
      $storage->loadMultiple($flowdrop_job_ids)
    );
  }

}
