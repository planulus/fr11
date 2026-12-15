<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Service\Secret;

/**
 * Removes resolved secret values from data on its way into storage.
 *
 * Substituting references keeps secrets out of stored config, but the resolved
 * value is live in memory while a node runs, and a node can echo it back — an
 * HTTP client that quotes the failing request in its exception message, a
 * processor that returns its own inputs. This is the backstop for that.
 *
 * Generic redaction is guesswork because nothing knows which values are
 * sensitive. Here it is not guesswork: the registry holds the exact strings
 * substituted this request, so scrubbing is an exact match rather than a
 * heuristic.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class SecretScrubber {

  /**
   * Stand-in written in place of a secret value.
   */
  public const REDACTED = '***';

  public function __construct(
    private readonly ResolvedSecretRegistry $registry,
  ) {}

  /**
   * Replaces every resolved secret value found in the given data.
   *
   * @param mixed $data
   *   Arbitrary data on its way into storage. Arrays are walked recursively;
   *   keys are scrubbed as well as values, since a processor can build a map
   *   keyed by something it was handed.
   *
   * @return mixed
   *   The data with any secret value replaced.
   */
  public function scrub(mixed $data): mixed {
    // Overwhelmingly the common case: no secret was resolved this request.
    if ($this->registry->isEmpty()) {
      return $data;
    }

    if (is_array($data)) {
      $scrubbed = [];
      foreach ($data as $key => $value) {
        $scrubbedKey = is_string($key) ? $this->scrubString($key) : $key;
        $scrubbed[$scrubbedKey] = $this->scrub($value);
      }
      return $scrubbed;
    }

    return is_string($data) ? $this->scrubString($data) : $data;
  }

  /**
   * Replaces every resolved secret value in one string.
   *
   * @param string $value
   *   The string to scrub.
   *
   * @return string
   *   The scrubbed string.
   */
  private function scrubString(string $value): string {
    if ($value === '') {
      return $value;
    }

    // Registry order is longest-first, so a secret that contains another is
    // replaced whole instead of leaving a fragment of it behind.
    return str_replace($this->registry->all(), self::REDACTED, $value);
  }

}
