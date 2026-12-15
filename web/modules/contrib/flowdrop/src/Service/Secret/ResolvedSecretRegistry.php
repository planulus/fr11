<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Service\Secret;

/**
 * Request-scoped record of the secret values substituted during this request.
 *
 * Substitution happens in ParameterResolver, but the values have to be scrubbed
 * back out much later and elsewhere — at the job output write and the error
 * logging paths, in different services. This carries the set between them.
 *
 * In-memory and per-request by design: the values
 * held here are plaintext secrets, so they must never reach state, cache, or
 * any other durable backing.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class ResolvedSecretRegistry {

  /**
   * Plaintext values substituted this request.
   *
   * Keyed by value to dedupe, but the value is stored too: PHP casts a
   * numeric-string array key to int, so a purely numeric secret would come
   * back out of array_keys() as an integer and never match during scrubbing.
   *
   * @var array<string, string>
   */
  private array $values = [];

  /**
   * Records a value that was substituted into node config.
   *
   * @param string $value
   *   The plaintext secret value.
   */
  public function record(string $value): void {
    // An empty secret would scrub every empty string in every output, and a
    // one-character one is more likely to corrupt unrelated text than to
    // protect anything meaningful.
    if (mb_strlen($value) < 2) {
      return;
    }
    $this->values[$value] = $value;
  }

  /**
   * Gets the values substituted this request.
   *
   * @return list<string>
   *   The plaintext values, longest first so that a value containing another
   *   is replaced whole rather than leaving a fragment behind.
   */
  public function all(): array {
    $values = array_values($this->values);
    usort($values, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
    return $values;
  }

  /**
   * Whether anything has been substituted this request.
   *
   * @return bool
   *   TRUE when there is at least one value to scrub.
   */
  public function isEmpty(): bool {
    return $this->values === [];
  }

}
