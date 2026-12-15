<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider_metering\Uuid;

/**
 * Builds name-based (version 5) UUIDs, as defined in RFC 4122 section 4.3.
 *
 * The symfony/uid and ramsey/uuid libraries are not required by Drupal core,
 * and one SHA-1 hash does not justify a dependency.
 */
final class UuidV5 {

  /**
   * Generates the version 5 UUID of a name within a namespace.
   *
   * @param string $namespace
   *   The namespace UUID, in its 36-character hexadecimal form.
   * @param string $name
   *   The name to identify.
   *
   * @return string
   *   The lowercase UUID, always the same for the same namespace and name.
   *
   * @throws \InvalidArgumentException
   *   If the namespace is not a UUID.
   */
  public static function generate(string $namespace, string $name): string {
    if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $namespace)) {
      throw new \InvalidArgumentException(sprintf('"%s" is not a valid namespace UUID.', $namespace));
    }
    $hash = sha1(hex2bin(str_replace('-', '', $namespace)) . $name);
    // Version 5 in the high nibble of the seventh byte, and the RFC 4122
    // variant (binary 10) in the two high bits of the ninth byte.
    $time_hi = (hexdec(substr($hash, 12, 4)) & 0x0fff) | 0x5000;
    $clock_seq = (hexdec(substr($hash, 16, 4)) & 0x3fff) | 0x8000;
    return sprintf(
      '%s-%s-%04x-%04x-%s',
      substr($hash, 0, 8),
      substr($hash, 8, 4),
      $time_hi,
      $clock_seq,
      substr($hash, 20, 12),
    );
  }

}
