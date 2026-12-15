<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Turn\Filler;

use Drupal\flowdrop_session\Turn\TurnPortContext;
use Drupal\flowdrop_session\Turn\TurnPortFillerInterface;
use Drupal\flowdrop_workflow\Enum\InterfaceTurn;

/**
 * Fills the `message_id` port with the id of the turn's row, as an integer.
 *
 * @internal
 */
final class MessageIdFiller implements TurnPortFillerInterface {

  /**
   * {@inheritdoc}
   */
  public function turn(): string {
    return InterfaceTurn::MessageId->value;
  }

  /**
   * {@inheritdoc}
   */
  public function fill(array $entry, TurnPortContext $context): mixed {
    $id = $context->message->id();
    return $id !== NULL ? (int) $id : NULL;
  }

}
