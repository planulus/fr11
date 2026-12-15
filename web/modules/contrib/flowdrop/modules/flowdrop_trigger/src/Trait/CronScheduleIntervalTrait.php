<?php

declare(strict_types=1);

namespace Drupal\flowdrop_trigger\Trait;

use Drupal\flowdrop_trigger\Service\CronScheduleMatcher;

/**
 * Resolves the interval a stored simple-mode cron schedule throttles by.
 *
 * Like CronScheduleTimezoneTrait, this exists because the rule was written
 * twice and the copies disagreed. `CronScheduleMatcher` decides whether a
 * trigger fires and read a schedule with no interval as 0 — no throttle, so
 * the trigger fires on every cron pass. `TriggerConfigApiController` reported
 * the same schedule as `every_hour` and gave it a next run an hour after the
 * last one, while cron kept firing it every pass. The firing reading is the
 * one that stands; this is that reading, shared, so the endpoint and the
 * forms cannot describe an interval the scheduler does not apply.
 *
 * @internal This trait is not part of the public API and may change without notice.
 *
 * @phpstan-import-type TriggerCronScheduleArray from \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface
 */
trait CronScheduleIntervalTrait {

  /**
   * Resolves a stored schedule's interval to seconds.
   *
   * A return of 0 (or less) means "no interval": nothing throttles the
   * trigger, so it fires on every cron pass its day and time-window settings
   * allow. That covers an absent `interval` key, an empty string, a key that
   * is not (or is no longer) one of CronScheduleMatcher::INTERVALS, and a
   * zero or negative number of seconds. It is not an error: stored config
   * outlives the option list that produced it, and the matcher has always
   * degraded such a value to unthrottled rather than to a fatal in cron.
   *
   * @param TriggerCronScheduleArray $schedule
   *   The stored schedule configuration.
   *
   * @return int
   *   The interval in seconds; 0 or less when the schedule has none.
   */
  protected function resolveScheduleInterval(array $schedule): int {
    $interval = $schedule["interval"] ?? 0;

    // If it's a string key from the pre-defined intervals, convert it.
    if (is_string($interval)) {
      // Handle "custom" interval - use the custom_interval value.
      if ($interval === "custom") {
        return (int) ($schedule["custom_interval"] ?? 3600);
      }

      // Check pre-defined intervals.
      if (isset(CronScheduleMatcher::INTERVALS[$interval])) {
        return CronScheduleMatcher::INTERVALS[$interval];
      }
    }

    return (int) $interval;
  }

}
