<?php

declare(strict_types=1);

namespace Drupal\flowdrop_job\Constants;

/**
 * Permission constants for the flowdrop_job module.
 *
 * @internal
 */
final class Permissions {

  public const ADMINISTER_TYPES = 'administer flowdrop_job types';

  public const CREATE = 'create flowdrop_job';

  public const VIEW_OWN = 'view own flowdrop_job';

  public const VIEW_ANY = 'view any flowdrop_job';

  public const EDIT_OWN = 'edit own flowdrop_job';

  public const EDIT_ANY = 'edit any flowdrop_job';

  public const DELETE_OWN = 'delete own flowdrop_job';

  public const DELETE_ANY = 'delete any flowdrop_job';

}
