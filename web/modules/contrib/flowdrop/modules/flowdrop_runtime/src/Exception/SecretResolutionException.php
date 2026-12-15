<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Exception;

/**
 * Thrown when a secret reference in node config cannot be resolved.
 *
 * Deliberately carries only the reference the author wrote, never whether the
 * named key exists, is empty, or merely sits outside the resolvable allowlist —
 * a message that distinguished those cases would let a workflow author
 * enumerate the site's key store by trial and error.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class SecretResolutionException extends RuntimeException {

  /**
   * Constructs a SecretResolutionException.
   *
   * @param string $reference
   *   The secret name as written by the author, without the wrapping syntax.
   */
  public function __construct(
    public readonly string $reference,
  ) {
    parent::__construct(sprintf(
      'Secret "%s" could not be resolved. Check that a key of that name exists and that it is allowed for FlowDrop use.',
      $reference,
    ));
  }

}
