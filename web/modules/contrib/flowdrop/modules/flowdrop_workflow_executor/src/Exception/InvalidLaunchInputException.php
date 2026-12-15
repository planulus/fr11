<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow_executor\Exception;

use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop\Exception\RefusalCodeInterface;

/**
 * Thrown when launch inputs fail validation against the workflow schema.
 *
 * Maps to HTTP 400 at the controller boundary. The message identifies the
 * offending key or constraint so a caller can fix the payload without
 * guessing.
 *
 * Public API — part of the launcher's BC surface.
 *
 * @api
 */
final class InvalidLaunchInputException extends WorkflowLaunchException implements RefusalCodeInterface {

  /**
   * {@inheritdoc}
   */
  public function getErrorCode(): string {
    return ApiErrorCode::INVALID_INPUTS;
  }

}
