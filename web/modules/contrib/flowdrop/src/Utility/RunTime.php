<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Utility;

use Drupal\Core\Datetime\DateFormatterInterface;

/**
 * Utility methods for formatting the time a run started, ended or changed.
 *
 * @internal
 */
final class RunTime {

  /**
   * The format: day, month, year and a time that shows seconds and the zone.
   */
  public const FORMAT = 'j M Y, H:i:s T';

  private function __construct() {}

  /**
   * Formats a timestamp in the site time zone, with seconds.
   *
   * The core `medium` format stops at minutes, which cannot tell apart two
   * jobs of one run that started within the same minute.
   *
   * @param \Drupal\Core\Datetime\DateFormatterInterface $formatter
   *   The date formatter.
   * @param int $timestamp
   *   The Unix timestamp.
   *
   * @return string
   *   The formatted time (e.g. "5 Oct 2026, 14:03:07 CEST").
   */
  public static function format(DateFormatterInterface $formatter, int $timestamp): string {
    return $formatter->format($timestamp, 'custom', self::FORMAT);
  }

}
