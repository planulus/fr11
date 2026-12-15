<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Exception;

use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop\Exception\RefusalCodeInterface;

/**
 * Thrown when a turn supplies inputs the session's workflow does not accept.
 *
 * The workflow author's declared input manifest is the whole answer to "what
 * may a caller supply?", and it means the same thing at every door. A turn
 * carrying an undeclared name, missing a required one, or passing a value
 * that violates the published schema is refused here exactly as the launch
 * endpoint refuses it (HTTP callers map this to 400 Bad Request).
 *
 * @api
 */
final class InvalidTurnInputException extends \InvalidArgumentException implements RefusalCodeInterface {

  /**
   * {@inheritdoc}
   */
  public function getErrorCode(): string {
    return ApiErrorCode::INVALID_INPUTS;
  }

}
