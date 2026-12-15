<?php

declare(strict_types=1);

namespace Drupal\flowdrop_job\Hook;

use Drupal\Core\Database\Query\AlterableInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\flowdrop\Access\OwnerQueryAccess;
use Drupal\flowdrop_job\Constants\Permissions;

/**
 * Query hook implementations for the flowdrop_job module.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class QueryHooks {

  public function __construct(
    private readonly OwnerQueryAccess $ownerQueryAccess,
  ) {}

  /**
   * Implements hook_query_TAG_alter() for job queries.
   *
   * Makes access-checked job lists and counts honour "view own": the
   * viewer gets only the rows the access handler lets them view.
   */
  #[Hook('query_flowdrop_job_access_alter')]
  public function flowdropJobAccessAlter(AlterableInterface $query): void {
    $this->ownerQueryAccess->restrictToViewable(
      $query,
      'flowdrop_job',
      [Permissions::ADMINISTER_TYPES, Permissions::VIEW_ANY],
      Permissions::VIEW_OWN,
    );
  }

}
