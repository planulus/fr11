<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Hook;

use Drupal\Core\Database\Query\AlterableInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\flowdrop\Access\OwnerQueryAccess;
use Drupal\flowdrop_session\Constants\Permissions;

/**
 * Query hook implementations for the flowdrop_session module.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class QueryHooks {

  public function __construct(
    private readonly OwnerQueryAccess $ownerQueryAccess,
  ) {}

  /**
   * Implements hook_query_TAG_alter() for session queries.
   *
   * Makes access-checked session lists and counts honour "view own": the
   * viewer gets only the rows the access handler lets them view.
   */
  #[Hook('query_flowdrop_session_access_alter')]
  public function flowdropSessionAccessAlter(AlterableInterface $query): void {
    $this->ownerQueryAccess->restrictToViewable(
      $query,
      'flowdrop_session',
      [Permissions::ADMINISTER, Permissions::VIEW_ANY],
      Permissions::VIEW_OWN,
    );
  }

}
