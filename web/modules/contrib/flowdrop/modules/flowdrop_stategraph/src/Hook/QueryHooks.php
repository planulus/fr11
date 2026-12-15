<?php

declare(strict_types=1);

namespace Drupal\flowdrop_stategraph\Hook;

use Drupal\Core\Database\Query\AlterableInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\flowdrop\Access\OwnerQueryAccess;
use Drupal\flowdrop_stategraph\Constants\Permissions;

/**
 * Query hook implementations for the flowdrop_stategraph module.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class QueryHooks {

  public function __construct(
    private readonly OwnerQueryAccess $ownerQueryAccess,
  ) {}

  /**
   * Implements hook_query_TAG_alter() for checkpoint queries.
   *
   * Makes access-checked checkpoint lists and counts honour "view own": the
   * viewer gets only the rows the access handler lets them view.
   */
  #[Hook('query_state_checkpoint_access_alter')]
  public function stateCheckpointAccessAlter(AlterableInterface $query): void {
    $this->ownerQueryAccess->restrictToViewable(
      $query,
      'state_checkpoint',
      [Permissions::ADMINISTER, Permissions::VIEW_ANY_CHECKPOINT],
      Permissions::VIEW_OWN_CHECKPOINT,
    );
  }

}
