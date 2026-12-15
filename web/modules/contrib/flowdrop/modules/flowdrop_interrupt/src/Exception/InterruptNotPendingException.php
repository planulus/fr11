<?php

declare(strict_types=1);

namespace Drupal\flowdrop_interrupt\Exception;

use Drupal\flowdrop\Exception\RefusalCodeInterface;
use Drupal\flowdrop_interrupt\Api\InterruptErrorCode;

/**
 * Thrown when the interrupt has already been settled.
 *
 * An interrupt is answerable exactly once. Resolved, cancelled and expired
 * rows are all settled, and re-answering one is refused rather than
 * overwriting the answer already on record (HTTP callers map this to 409
 * Conflict).
 *
 * Extends `\InvalidArgumentException` because that is what this refusal was
 * before it carried a code, and every existing `catch` for it must keep
 * working unchanged.
 *
 * @internal
 */
final class InterruptNotPendingException extends \InvalidArgumentException implements RefusalCodeInterface {

  /**
   * {@inheritdoc}
   */
  public function getErrorCode(): string {
    return InterruptErrorCode::INTERRUPT_NOT_PENDING;
  }

}
