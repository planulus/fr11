<?php

declare(strict_types=1);

namespace Drupal\flowdrop_trigger\Api;

/**
 * The `error_code` vocabulary specific to the trigger config door (API-8).
 *
 * A code lives here when the reason it names has meaning only at this
 * door — {@see \Drupal\flowdrop\Controller\Api\ApiErrorCode} is for the
 * codes shared across doors.
 *
 * @internal
 */
final class TriggerErrorCode {

  /**
   * Refused because the endpoint only applies to cron-family triggers.
   *
   * Shared by both `history()` and `resetState()` — one reason, two actions
   * that both require it. No shared code says "wrong kind of resource for
   * this route"; the remedy (pick a cron trigger) is specific to this
   * door.
   */
  public const NOT_A_CRON_TRIGGER = 'NOT_A_CRON_TRIGGER';

  /**
   * Refused because the optional cron state service is not configured.
   *
   * A 503, not a 500 — the request and the trigger are both fine, but the
   * site has no state backend to answer from. Shared by `history()` and
   * `resetState()`, the only two endpoints that depend on it.
   */
  public const CRON_STATE_UNAVAILABLE = 'CRON_STATE_UNAVAILABLE';

  /**
   * Refused because the named event type is not a registered plugin.
   *
   * The body decoded and carried an `event_type`, but nothing answers to
   * it. Raised by both create and update, which mean the same thing by it.
   * Not INVALID_REQUEST_BODY, whose remedy is to fix the shape of the body:
   * here the field is well-formed and the remedy is to pick an event type
   * from the list endpoint, which only this door can say.
   */
  public const UNKNOWN_EVENT_TYPE = 'UNKNOWN_EVENT_TYPE';

  /**
   * Not instantiable: a constant holder, not a service.
   */
  private function __construct() {}

}
