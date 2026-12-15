<?php

declare(strict_types=1);

namespace Drupal\flowdrop_job;

use Drupal\Component\Utility\Unicode;

/**
 * Makes a failure message safe to persist on a job or pipeline row.
 *
 * An `error_message` column echoes whatever text the failing code put in its
 * exception: model output, user input, and — for a database failure — the
 * very query arguments the database refused (Drupal's ExceptionHandler appends
 * a `print_r()` of them). If that text is not valid UTF-8 the INSERT/UPDATE of
 * the failure record is itself rejected (MySQL 1366), the status transition
 * is lost with it, and the row stays `running` forever (#3592447). The
 * message is then self-propagating: every layer wraps the previous message
 * and re-fails on the same bytes.
 *
 * Three rules, applied in this order:
 * - A database exception's argument dump is dropped: it is the failing data
 *   itself, and the full text is in the watchdog log already.
 * - Invalid UTF-8 sequences are replaced, so the column always accepts it.
 * - The message is capped in bytes, on a character boundary, so a runaway
 *   payload cannot bloat the row; a marker says the text was cut.
 *
 * Applied by the entity setters, so every producer of a failure message is
 * covered without opting in.
 *
 * @internal
 */
final class ErrorMessageSanitizer {

  /**
   * Bytes kept of a message; the rest is in the watchdog log.
   */
  public const MAX_BYTES = 8192;

  /**
   * Marker appended when the message was cut at MAX_BYTES.
   */
  public const TRUNCATION_MARKER = ' … [truncated]';

  /**
   * Where Drupal's database ExceptionHandler starts the argument dump.
   *
   * The handler builds `<driver message>: <query>; Array\n(...)`. Everything
   * from the dump on is the rejected data, dropped here.
   */
  private const ARGUMENT_DUMP_SEPARATOR = "; Array\n(";

  /**
   * Returns a message that can be stored in a utf8mb4 text column.
   *
   * @param string $message
   *   The raw failure message.
   *
   * @return string
   *   Valid UTF-8, at most MAX_BYTES plus the truncation marker, without a
   *   database argument dump.
   */
  public static function sanitize(string $message): string {
    $dumpAt = strpos($message, self::ARGUMENT_DUMP_SEPARATOR);
    if ($dumpAt !== FALSE) {
      $message = substr($message, 0, $dumpAt) . '; [query arguments omitted]';
    }

    if (!mb_check_encoding($message, 'UTF-8')) {
      $message = mb_scrub($message, 'UTF-8');
    }

    if (strlen($message) > self::MAX_BYTES) {
      $message = Unicode::truncateBytes($message, self::MAX_BYTES) . self::TRUNCATION_MARKER;
    }

    return $message;
  }

}
