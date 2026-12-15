<?php

declare(strict_types=1);

namespace Drupal\flowdrop_api_exception_test\Controller;

use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop\Exception\ApiBadRequestException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Endpoints exercising the FlowDrop API JSON error boundary.
 *
 * @internal This class is for testing only.
 */
final class ApiExceptionTestController {

  /**
   * A body that must never be reached when access is denied.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   A trivial success payload.
   */
  public function ok(): JsonResponse {
    return new JsonResponse(['reached' => TRUE]);
  }

  /**
   * Throws a 404 the subscriber is expected to render as JSON.
   */
  public function throwNotFound(): JsonResponse {
    throw new NotFoundHttpException('No such thing.');
  }

  /**
   * Throws a 400 that names no reason — the unmigrated shape.
   */
  public function throwBareBadRequest(): JsonResponse {
    throw new BadRequestHttpException('Request body is unspeakable.');
  }

  /**
   * Throws a 400 carrying its API-8 code — the migrated shape.
   */
  public function throwCodedBadRequest(): JsonResponse {
    throw new ApiBadRequestException(
      'Request body is empty',
      ApiErrorCode::INVALID_REQUEST_BODY,
    );
  }

  /**
   * Returns its own JSON 404 — no exception, nothing for the subscriber to do.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The controller's own error envelope.
   */
  public function returnJsonNotFound(): JsonResponse {
    return new JsonResponse([
      'error' => 'Pipeline not found',
      'message' => 'Pipeline with ID 999 does not exist.',
    ], 404);
  }

}
