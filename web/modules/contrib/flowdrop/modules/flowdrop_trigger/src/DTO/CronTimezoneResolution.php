<?php

declare(strict_types=1);

namespace Drupal\flowdrop_trigger\DTO;

/**
 * The timezone a cron schedule resolves to, and whether it is the one stored.
 *
 * A stored schedule's timezone is optional: the documented default is an empty
 * string meaning "use the site default", and an identifier PHP cannot resolve
 * falls back to UTC so the trigger still fires. Callers that merely need to
 * evaluate the schedule want $timezone and nothing else; callers that report
 * the schedule back to a user need to know a fallback happened, which is what
 * $rejectedIdentifier records.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final readonly class CronTimezoneResolution {

  /**
   * Constructs a CronTimezoneResolution.
   *
   * @param \DateTimeZone $timezone
   *   The timezone to evaluate the schedule in. Always usable.
   * @param string|null $rejectedIdentifier
   *   The stored identifier PHP could not resolve, or NULL when $timezone is
   *   the one the schedule asked for (including the site default standing in
   *   for an empty stored value, which is the documented way to say "site
   *   default" and therefore not a rejection).
   */
  public function __construct(
    public \DateTimeZone $timezone,
    public ?string $rejectedIdentifier = NULL,
  ) {}

  /**
   * Whether the stored identifier was unusable and a fallback was substituted.
   *
   * @return bool
   *   TRUE if $timezone is a fallback rather than the stored identifier.
   */
  public function usedFallback(): bool {
    return $this->rejectedIdentifier !== NULL;
  }

}
