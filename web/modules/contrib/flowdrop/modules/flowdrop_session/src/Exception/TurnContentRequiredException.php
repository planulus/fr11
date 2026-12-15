<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Exception;

use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop\Exception\RefusalCodeInterface;

/**
 * Thrown when a turn on a message-taking workflow carries nothing to run on.
 *
 * A workflow whose chat binding has a `message` input needs a message unless
 * the turn brings named `inputs`. A workflow that takes no message and
 * declares no inputs (a run-only one) is not refused: it runs on an empty
 * turn (HTTP callers map this to 400 Bad Request, INVALID_REQUEST_BODY).
 *
 * @api
 */
final class TurnContentRequiredException extends \InvalidArgumentException implements RefusalCodeInterface {

  /**
   * Constructs the exception.
   */
  public function __construct() {
    parent::__construct('"content" is required and must be a non-empty string');
  }

  /**
   * {@inheritdoc}
   */
  public function getErrorCode(): string {
    return ApiErrorCode::INVALID_REQUEST_BODY;
  }

}
