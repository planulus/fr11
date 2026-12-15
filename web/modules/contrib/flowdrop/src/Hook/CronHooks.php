<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Hook;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\State\StateInterface;
use Drupal\flowdrop\Retention\RetentionReportInterface;
use Psr\Log\LoggerInterface;

/**
 * Keeps the retention report warm so the status report has numbers to show.
 *
 * Building the report runs roughly forty counting queries — one COUNT and one
 * MIN per declared entity type, plus a single information_schema lookup —
 * each of them index-served and none of them loading an entity. That is
 * cheap for a cron run and far too expensive for a page request, which is why
 * the status report only ever reads the stored copy. Without this hook that
 * copy would stay missing until somebody ran the drush command, and every
 * cache rebuild would take the numbers away again.
 *
 * It measures and caches. It deletes nothing, nulls nothing, and rewrites
 * nothing — no retention mode changes that in this release.
 *
 * Once a day, not once a cron run: the counts move slowly, and a site running
 * cron every minute would otherwise spend all day re-counting tables nobody
 * is looking at. A day is short enough that the status report is never badly
 * out of date and long enough that the cost is irrelevant. The stored report
 * is permanent, so it normally survives the whole day; when it does not — a
 * cache rebuild, or a settings save invalidating it by tag — the next cron run
 * rebuilds it at once instead of waiting out the interval, because an empty
 * cache is exactly the state this hook exists to prevent.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class CronHooks {

  /**
   * State key holding when the report was last built by cron.
   */
  public const LAST_WARMED_STATE = 'flowdrop.retention_report_warmed';

  /**
   * How long to leave between builds, in seconds.
   */
  public const WARM_INTERVAL = 86400;

  /**
   * Constructs a CronHooks object.
   *
   * @param \Drupal\flowdrop\Retention\RetentionReportInterface $report
   *   The retention report.
   * @param \Drupal\Core\State\StateInterface $state
   *   The state service, holding the last build time.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Psr\Log\LoggerInterface $logger
   *   The FlowDrop logger channel.
   */
  public function __construct(
    private readonly RetentionReportInterface $report,
    private readonly StateInterface $state,
    private readonly TimeInterface $time,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Implements hook_cron().
   *
   * Read-only. A failure here must never fail the cron run: the report is a
   * convenience, and a site whose tables cannot be counted still has a cron
   * queue to drain.
   */
  #[Hook('cron')]
  public function cron(): void {
    $now = $this->time->getRequestTime();
    $last = $this->state->get(self::LAST_WARMED_STATE);
    $last = is_numeric($last) ? (int) $last : 0;

    // Inside the interval the stored report is left alone — unless it is gone.
    // cached() is a single cache get, so checking it here costs nothing, and
    // it is what turns a cache rebuild into a one-cron-run gap rather than a
    // day-long one.
    if ($last > 0 && $now - $last < self::WARM_INTERVAL && $this->report->cached() !== NULL) {
      return;
    }

    try {
      $this->report->report(TRUE);
      $this->state->set(self::LAST_WARMED_STATE, $now);
    }
    catch (\Exception $e) {
      $this->logger->warning('Could not build the FlowDrop retention report on cron: @message', [
        '@message' => $e->getMessage(),
      ]);
    }
  }

}
