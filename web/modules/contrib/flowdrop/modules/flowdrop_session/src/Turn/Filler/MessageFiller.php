<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Turn\Filler;

use Drupal\flowdrop_session\Constants\Origin;
use Drupal\flowdrop_session\Turn\TurnPortContext;
use Drupal\flowdrop_session\Turn\TurnPortFillerInterface;
use Drupal\flowdrop_workflow\Enum\InterfaceTurn;

/**
 * Fills the `message` port with the person's message.
 *
 * Only a row a person posted is a message: a row the engine wrote to start
 * a run (a sub-workflow's trigger in a session of its own) fills nothing.
 *
 * @internal
 */
final class MessageFiller implements TurnPortFillerInterface {

  /**
   * {@inheritdoc}
   */
  public function turn(): string {
    return InterfaceTurn::Message->value;
  }

  /**
   * {@inheritdoc}
   */
  public function fill(array $entry, TurnPortContext $context): mixed {
    return $context->message->getOrigin() === Origin::User ? $context->message->getContent() : NULL;
  }

}
