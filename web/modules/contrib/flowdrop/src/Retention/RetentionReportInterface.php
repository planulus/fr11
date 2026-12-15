<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Retention;

/**
 * Measures what FlowDrop's runtime stores currently hold.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
interface RetentionReportInterface {

  /**
   * The cache id the whole report is stored under.
   */
  public const CACHE_ID = 'flowdrop:retention:report';

  /**
   * The cache tags a stored report is invalidated by.
   *
   * The stored report has no expiry of its own: it is written permanent and
   * replaced by the next build, because the only reader that cannot rebuild
   * it is the status report, and a report that lapsed on a timer would leave
   * that page saying "not yet computed" for most of every day. What does
   * make a stored report wrong is a settings change, so it carries the tags
   * of every config object it renders a value from, and changing any of them
   * drops it rather than leaving a stale answer standing.
   */
  public const CACHE_TAGS = [
    'config:flowdrop.settings',
    'config:flowdrop_interrupt.settings',
    'config:flowdrop_runtime.settings',
  ];

  /**
   * Builds (or reads back) the retention report.
   *
   * Computing scans every runtime table, so only call this where a scan is
   * what the caller asked for — a drush command, a cron job, an explicit
   * refresh. Anything rendered on a page request should use cached().
   *
   * @param bool $refresh
   *   TRUE to bypass the cache and recompute.
   *
   * @return array<string, \Drupal\flowdrop\Retention\RetentionRow>
   *   One row per declared, installed entity type, keyed by entity type id.
   */
  public function report(bool $refresh = FALSE): array;

  /**
   * The stored report, without computing one.
   *
   * @return array<string, \Drupal\flowdrop\Retention\RetentionRow>|null
   *   The cached rows, or NULL when nothing has been computed yet or the
   *   stored report has expired or been invalidated.
   */
  public function cached(): ?array;

}
