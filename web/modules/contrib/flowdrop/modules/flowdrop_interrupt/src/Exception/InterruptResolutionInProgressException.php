<?php

declare(strict_types=1);

namespace Drupal\flowdrop_interrupt\Exception;

use Drupal\flowdrop\Exception\RefusalCodeInterface;
use Drupal\flowdrop_interrupt\Api\InterruptErrorCode;

/**
 * Thrown when another resolution of the same interrupt holds the lock.
 *
 * Resolution is serialised per interrupt, so a second answer arriving while
 * the first is still being written is refused rather than queued. The
 * condition is transient: the caller may retry once the holder finishes,
 * which is exactly what distinguishes it from the two settled refusals in
 * this directory (HTTP callers map this to 409 Conflict).
 *
 * Extends `\InvalidArgumentException` because that is what this refusal was
 * before it carried a code, and every existing `catch` for it — controllers,
 * the cron sweeper, downstream callers — must keep working unchanged.
 *
 * @internal
 */
final class InterruptResolutionInProgressException extends \InvalidArgumentException implements RefusalCodeInterface {

  /**
   * {@inheritdoc}
   */
  public function getErrorCode(): string {
    return InterruptErrorCode::RESOLUTION_IN_PROGRESS;
  }

}
