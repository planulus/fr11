<?php

declare(strict_types=1);

namespace Drupal\flowdrop_playground\Api;

use Drupal\flowdrop_session\Api\SessionErrorCode;

/**
 * The `error_code` vocabulary specific to the playground door (API-8).
 *
 * A code lives here when the reason it names has meaning only at this
 * door — {@see \Drupal\flowdrop\Controller\Api\ApiErrorCode} is for the
 * codes shared across doors.
 *
 * @internal
 */
final class PlaygroundErrorCode {

  /**
   * Refused because there is no running execution to stop.
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. The
   *   stop route moved to flowdrop_session; use
   *   \Drupal\flowdrop_session\Api\SessionErrorCode::EXECUTION_NOT_RUNNING,
   *   which publishes the same wire value.
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public const EXECUTION_NOT_RUNNING = SessionErrorCode::EXECUTION_NOT_RUNNING;

  /**
   * Not instantiable: a constant holder, not a service.
   */
  private function __construct() {}

}
