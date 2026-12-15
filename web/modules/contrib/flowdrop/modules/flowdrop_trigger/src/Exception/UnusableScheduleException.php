<?php

declare(strict_types=1);

namespace Drupal\flowdrop_trigger\Exception;

/**
 * Thrown when a stored cron schedule cannot produce a next run time.
 *
 * Carries the stable problem code the history endpoint reports, so the reason
 * a schedule will not fire survives the throw. Collapsing every such case into
 * a bare NULL next_run is what made "advanced mode with the expression
 * cleared" indistinguishable from "a healthy schedule with nothing currently
 * due" — see spec-registry CRON-2.
 *
 * "No next run time" is not always "never fires": `no_interval` is a simple
 * schedule with no interval, which fires on every cron pass and so has no
 * fixed next run to report. The code says which; the name of this class does
 * not.
 *
 * Extends \InvalidArgumentException because the argument really is unusable,
 * and because that keeps it inside the exception type callers already handle.
 *
 * @internal
 */
final class UnusableScheduleException extends \InvalidArgumentException {

  /**
   * Constructs an UnusableScheduleException.
   *
   * @param string $problemCode
   *   The stable machine code reported as `next_run_problem.code`. Clients
   *   branch on this; the message is an English diagnostic for a developer.
   * @param string $message
   *   The diagnostic message.
   * @param \Throwable|null $previous
   *   The underlying cron-library failure, where there was one.
   */
  public function __construct(
    public readonly string $problemCode,
    string $message,
    ?\Throwable $previous = NULL,
  ) {
    parent::__construct($message, 0, $previous);
  }

}
