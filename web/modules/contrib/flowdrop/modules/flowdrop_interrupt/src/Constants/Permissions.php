<?php

declare(strict_types=1);

namespace Drupal\flowdrop_interrupt\Constants;

/**
 * Permission constants for the flowdrop_interrupt module.
 *
 * @internal
 */
final class Permissions {

  public const ADMINISTER = 'administer flowdrop interrupts';

  public const VIEW_OWN = 'view own flowdrop interrupts';

  public const VIEW_ANY = 'view any flowdrop interrupts';

  public const RESOLVE_OWN = 'resolve own flowdrop interrupts';

  public const RESOLVE_ANY = 'resolve any flowdrop interrupts';

  public const CANCEL_OWN = 'cancel own flowdrop interrupts';

  public const CANCEL_ANY = 'cancel any flowdrop interrupts';

}
