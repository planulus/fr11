<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Exception;

/**
 * Marks a thrown HTTP refusal as carrying its own API-8 `error_code`.
 *
 * API-8 requires every refusal an API door emits to name why. A refusal a door
 * RETURNS names itself at the call site — `errorResponse($message, $status,
 * $code)`. A refusal a door THROWS has no call site to name it at: by the time
 * anything can build a body, the door's stack frame is gone and all that
 * survives is a status and a message. This interface is how the code survives
 * with it.
 *
 * Recognised by the API exception subscriber
 * ({@see \Drupal\flowdrop\EventSubscriber\FlowDropApiExceptionSubscriber}), the
 * one place that sees every thrown refusal on the API surface — including
 * the ones no controller can catch, because the router threw them before any
 * controller ran. That is why conversion lives there and not in a catch block
 * per door: a `_permission` denial, an unmatched path and a failed parameter
 * conversion never enter a controller at all.
 *
 * Opt-in by type, like {@see RetryableExceptionInterface}: an exception that
 * implements this is asked for its code, and one that does not is mapped from
 * its status where the status alone is unambiguous (403 is ACCESS_DENIED, 404
 * is NOT_FOUND, and there is nothing else either could mean). A 400 is not
 * unambiguous — an empty body, an oversized body and a non-scalar query
 * parameter are three different refusals with one status — so a 400 that does
 * not implement this carries no `error_code` rather than a fabricated one.
 * Omission is the honest answer and the migration's remaining work; a wrong
 * code is neither.
 *
 * @see \Drupal\flowdrop\Controller\Api\ApiErrorCode
 *
 * @internal Not `@api` yet. One of ten API doors is migrated, so the shape this
 *   marker publishes is still being tested against the doors that follow.
 *   Promoted in the minor that finishes the API-8 migration; a patch release is
 *   not where this module freezes a public contract (see
 *   `docs/reference/api/bc-policy.md`).
 */
interface RefusalCodeInterface extends \Throwable {

  /**
   * The stable, machine-readable reason this request was refused.
   *
   * @return string
   *   A code from {@see \Drupal\flowdrop\Controller\Api\ApiErrorCode}, or one
   *   published by the door that threw. Once on the wire it never changes
   *   meaning and is never re-pointed.
   */
  public function getErrorCode(): string;

}
