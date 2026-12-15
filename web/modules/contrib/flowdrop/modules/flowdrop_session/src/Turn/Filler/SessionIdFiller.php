<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Turn\Filler;

use Drupal\flowdrop_session\Turn\TurnPortContext;
use Drupal\flowdrop_session\Turn\TurnPortFillerInterface;
use Drupal\flowdrop_workflow\Enum\InterfaceTurn;

/**
 * Fills the `session_id` port with the session's id, as an integer.
 *
 * @internal
 */
final class SessionIdFiller implements TurnPortFillerInterface {

  /**
   * {@inheritdoc}
   */
  public function turn(): string {
    return InterfaceTurn::SessionId->value;
  }

  /**
   * {@inheritdoc}
   */
  public function fill(array $entry, TurnPortContext $context): mixed {
    $id = $context->room->id();
    return $id !== NULL ? (int) $id : NULL;
  }

}
