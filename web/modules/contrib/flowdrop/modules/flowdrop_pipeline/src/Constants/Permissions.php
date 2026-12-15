<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Constants;

/**
 * Permission constants for the flowdrop_pipeline module.
 *
 * @internal
 */
final class Permissions {

  public const ADMINISTER_TYPES = 'administer flowdrop_pipeline types';

  public const CREATE = 'create flowdrop_pipeline';

  public const VIEW_OWN = 'view own flowdrop_pipeline';

  public const VIEW_ANY = 'view any flowdrop_pipeline';

  public const EDIT_OWN = 'edit own flowdrop_pipeline';

  public const EDIT_ANY = 'edit any flowdrop_pipeline';

  public const DELETE_OWN = 'delete own flowdrop_pipeline';

  public const DELETE_ANY = 'delete any flowdrop_pipeline';

}
