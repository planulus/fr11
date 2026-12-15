<?php

declare(strict_types=1);

namespace Drupal\flowdrop_interrupt\Message;

use Drupal\flowdrop_interrupt\Enum\InterruptType;

/**
 * Message descriptor for an outbound call the workflow is waiting on.
 *
 * The workflow called another system and cannot continue until that system
 * answers. Unlike every other outward interrupt, the answer arrives from a
 * machine over the callback route rather than from a human in the inbox.
 *
 * Carries a mandatory TTL. A human prompt may legitimately sit open forever
 * (someone will get to it), but a remote system that never calls back would
 * otherwise hold the run paused with nothing left to resume it — so this
 * shape always expires, and expiry ends the run.
 *
 * @api
 */
final class ExternalCallMessage extends AbstractInterruptMessage {

  /**
   * Constructs a new ExternalCallMessage.
   *
   * @param string $message
   *   Human-readable description (e.g. "Awaiting approval from CRM").
   * @param int $expiresIn
   *   TTL in seconds. How long to wait for the callback before the interrupt
   *   expires and the run is ended.
   * @param array<string, mixed> $context
   *   Opaque payload — never used as a lookup key by the framework.
   */
  public function __construct(
    string $message,
    public readonly int $expiresIn,
    array $context = [],
  ) {
    parent::__construct(InterruptType::ExternalCall, $message, $context);
  }

}
