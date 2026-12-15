<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Hook;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\user\UserInterface;

/**
 * User-related hook implementations for the flowdrop_pipeline module.
 *
 * Handles cleanup of FlowDrop Pipeline entities when user accounts are
 * cancelled or deleted.
 *
 * `user_cancel_block_unpublish` is **not** handled here. It used to be, as a
 * `condition('status', 1)` query that matched no row on any site, because
 * `status` is the pipeline's lifecycle field and was never a published flag
 * (#3592456). What it should do instead — cancel the account's unfinished runs
 * — has to announce each cancellation through
 * `PipelineCancellationAnnouncer`, or a parent workflow waiting on one of
 * those runs hangs. That announcer and the event it dispatches live in
 * flowdrop_runtime, which sits *above* this module, so the behaviour lives
 * there too: {@see \Drupal\flowdrop_runtime\Hook\UserHooks}. Jobs are handled
 * by flowdrop_job's own implementation of the same hook.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class UserHooks {

  /**
   * How many pipelines to load and save per batch.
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
   * Only `user_cancel_reassign` is handled; see the class docblock for where
   * `user_cancel_block_unpublish` went and why.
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
    if ($method !== 'user_cancel_reassign') {
      return;
    }

    // Anonymize flowdrop pipelines.
    $storage = $this->entityTypeManager->getStorage('flowdrop_pipeline');
    $flowdrop_pipeline_ids = $storage->getQuery()
      ->condition('uid', $account->id())
      // Access bypassed: system hook runs without user context.
      ->accessCheck(FALSE)
      ->execute();
    foreach (array_chunk($flowdrop_pipeline_ids, self::CHUNK_SIZE) as $chunk) {
      foreach ($storage->loadMultiple($chunk) as $flowdrop_pipeline) {
        if ($flowdrop_pipeline instanceof FlowDropPipelineInterface) {
          $flowdrop_pipeline->setOwnerId(0)->save();
        }
      }
      $storage->resetCache($chunk);
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_predelete() for user entities.
   */
  #[Hook('user_predelete')]
  public function userPredelete(UserInterface $account): void {
    $storage = $this->entityTypeManager->getStorage('flowdrop_pipeline');
    $flowdrop_pipeline_ids = $storage->getQuery()
      ->condition('uid', $account->id())
      // Access bypassed: system hook runs without user context.
      ->accessCheck(FALSE)
      ->execute();
    $storage->delete(
      $storage->loadMultiple($flowdrop_pipeline_ids)
    );
  }

}
