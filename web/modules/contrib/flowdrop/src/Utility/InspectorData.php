<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Utility;

/**
 * Prepares stored values for the data-inspector component.
 *
 * The component's `json` prop is already pretty-printed text; these methods
 * produce it, and the time zone its timestamp hints use.
 *
 * @internal
 */
final class InspectorData {

  /**
   * Flags for every encode: readable, and no escaping of slashes or Unicode.
   */
  private const FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

  private function __construct() {}

  /**
   * Pretty-prints a stored JSON string.
   *
   * Decodes to objects, not arrays, so an empty `{}` stays `{}` rather than
   * becoming `[]`. A value that is not valid JSON is passed through as a JSON
   * string, so the viewer shows it as text rather than failing.
   *
   * @param mixed $stored
   *   The stored value: normally a JSON string; empty means "nothing".
   *
   * @return string
   *   Pretty-printed JSON; `{}` for an empty or missing value.
   */
  public static function pretty(mixed $stored): string {
    if (!is_string($stored)) {
      return self::encode($stored ?? new \stdClass());
    }
    if (trim($stored) === '') {
      return '{}';
    }
    $decoded = json_decode($stored, FALSE);
    if ($decoded === NULL && json_last_error() !== JSON_ERROR_NONE) {
      return self::encode($stored);
    }
    return self::encode($decoded);
  }

  /**
   * Encodes any value as pretty-printed JSON.
   *
   * @param mixed $value
   *   The value.
   *
   * @return string
   *   The JSON, or a JSON string naming the failure when it cannot be encoded.
   */
  public static function encode(mixed $value): string {
    $json = json_encode($value, self::FLAGS);
    return $json === FALSE ? '"(value could not be encoded)"' : $json;
  }

  /**
   * The time zone the date formatter uses for the current user.
   *
   * Drupal sets PHP's default time zone per request from the user's setting,
   * or the site's when users cannot choose; DateFormatter::format() reads it.
   *
   * @return string
   *   A time zone name such as `Europe/Berlin`.
   */
  public static function timezone(): string {
    return date_default_timezone_get();
  }

}
