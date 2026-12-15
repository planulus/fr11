<?php

declare(strict_types=1);

namespace Drupal\flowdrop_interrupt\Exception;

use Drupal\flowdrop\Exception\RefusalCodeInterface;
use Drupal\flowdrop_interrupt\Api\InterruptErrorCode;

/**
 * Thrown when the interrupt's deadline passed before the answer arrived.
 *
 * Expiry is detected at resolution time, not only by the sweeper: a row
 * found pending can still be past its `expires` stamp, and the manager
 * expires it before refusing. The distinction from "already settled" is the
 * remedy — nobody answered in time, rather than somebody already did (HTTP
 * callers map this to 409 Conflict).
 *
 * Extends `\InvalidArgumentException` because that is what this refusal was
 * before it carried a code, and every existing `catch` for it must keep
 * working unchanged.
 *
 * @internal
 */
final class InterruptExpiredException extends \InvalidArgumentException implements RefusalCodeInterface {

  /**
   * {@inheritdoc}
   */
  public function getErrorCode(): string {
    return InterruptErrorCode::INTERRUPT_EXPIRED;
  }

}
