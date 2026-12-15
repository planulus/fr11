<?php

declare(strict_types=1);

namespace Drupal\flowdrop_trigger\Trait;

use Drupal\flowdrop_trigger\DTO\CronTimezoneResolution;

/**
 * Resolves the timezone a stored cron schedule is evaluated in.
 *
 * This exists because the rule was implemented twice and the two copies
 * disagreed. `CronScheduleMatcher` decides whether a trigger actually fires;
 * `TriggerConfigApiController` reports when it will next fire. When the
 * reporting copy treated an empty stored timezone as an error, every trigger
 * saved with the documented default ("leave empty to use site default", see
 * the cron.run event type's parameter schema) was reported as broken while
 * cron kept firing it perfectly. One resolver, used by both, is the fix: the
 * endpoint cannot describe a schedule in terms the scheduler does not share.
 *
 * @internal This trait is not part of the public API and may change without notice.
 *
 * @phpstan-import-type TriggerCronScheduleArray from \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface
 */
trait CronScheduleTimezoneTrait {

  /**
   * Resolves a stored schedule's timezone, substituting a usable fallback.
   *
   * Empty means the site default and is not an error. An identifier PHP
   * cannot resolve falls back to UTC and the schedule still fires — so a
   * caller reporting on the schedule must say "computed in UTC instead", not
   * "this will never run".
   *
   * @param TriggerCronScheduleArray $schedule
   *   The stored schedule configuration.
   *
   * @return \Drupal\flowdrop_trigger\DTO\CronTimezoneResolution
   *   The resolved timezone, flagged if it is a fallback.
   */
  protected function resolveScheduleTimezone(array $schedule): CronTimezoneResolution {
    $stored = $schedule["timezone"] ?? "";

    // Note this is empty() rather than a NULL check: the stored value is an
    // empty string, not an absent key, whenever the author left the timezone
    // select alone. Treating "" as an unresolvable identifier is the exact
    // bug this trait was extracted to stop.
    if (empty($stored)) {
      return new CronTimezoneResolution(new \DateTimeZone(date_default_timezone_get()));
    }

    try {
      return new CronTimezoneResolution(new \DateTimeZone($stored));
    }
    catch (\Exception) {
      // The scheduler's long-standing behaviour: an unusable identifier does
      // not stop the trigger, it just evaluates in UTC. Reporting callers
      // learn about the substitution from $rejectedIdentifier.
      return new CronTimezoneResolution(new \DateTimeZone("UTC"), $stored);
    }
  }

}
