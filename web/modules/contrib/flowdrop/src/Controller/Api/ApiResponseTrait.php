<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Controller\Api;

use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\flowdrop\Exception\ApiBadRequestException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Standardized API response helpers for FlowDrop controllers.
 *
 * Provides a consistent response envelope across all API endpoints:
 * - Success: { "success": true, "data": ... }
 * - Error: { "success": false, "error": "..." }
 * - Paginated: { "success": true, "data": [...], "pagination": { ... } }
 *
 * @internal This trait is not part of the public API and may change without notice.
 */
trait ApiResponseTrait {

  /**
   * Maximum accepted JSON request body size, in bytes.
   *
   * Bounds untrusted input before it is decoded and processed (workflow saves,
   * bundle imports). Generous enough for a max-size workflow (500 nodes /
   * 1000 edges with per-node config) while refusing pathological payloads.
   */
  protected const MAX_JSON_BYTES = 8 * 1024 * 1024;

  /**
   * Maximum accepted JSON nesting depth.
   *
   * Caps recursion before json_decode and any recursive normalization
   * (e.g. bundle canonicalization). A workflow graph is shallow; 64 levels
   * is well above any legitimate node config.
   */
  protected const MAX_JSON_DEPTH = 64;

  /**
   * Returns a standardized success response.
   *
   * @param mixed $data
   *   The response data.
   * @param int $status
   *   The HTTP status code.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The JSON response.
   */
  protected function successResponse(mixed $data, int $status = Response::HTTP_OK): JsonResponse {
    return new JsonResponse([
      'success' => TRUE,
      'data' => $data,
    ], $status);
  }

  /**
   * Returns a standardized error response.
   *
   * The `$errorCode` is API-8: a stable, machine-readable name for *why* the
   * request was refused, so a client never has to classify a refusal by
   * matching substrings of the human `$error` text. Every refusal a door
   * returns names its condition, so every call passes it; NULL is for a door
   * that relays a code from a caught exception which may not carry one
   * (`$e instanceof RefusalCodeInterface ? $e->getErrorCode() : NULL`), and
   * omits the `error_code` key. An uncoded 400 raised by a throw publishes no
   * code, and only on that thrown path, via the exception subscriber. Once
   * published, a code's meaning never changes (the same discipline the
   * R-code namespace follows).
   *
   * Omitting `$errorCode` is deprecated rather than refused: the trait is
   * `@internal`, but modules outside this repository (flowdrop_ai_provider,
   * flowdrop_ai_context, flowdrop_ai_search) shipped against the 2.6.0
   * signature, where both trailing arguments had defaults. Removing the
   * defaults in a minor turned each of their refusals into an
   * ArgumentCountError. The defaults stay until 3.0; every call in this
   * repository passes all three, and the deprecation makes a call that does
   * not fail the test suite here.
   *
   * @param string $error
   *   The error message. Never contract once a code is supplied.
   * @param int $status
   *   The HTTP status code.
   * @param string|null $errorCode
   *   A stable machine-readable refusal code; NULL only when relaying an
   *   exception that carries none, which omits the key. Omitting the argument
   *   is deprecated in flowdrop:2.7.0 and it is required in flowdrop:3.0.0.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The JSON response.
   */
  protected function errorResponse(
    string $error,
    int $status = Response::HTTP_INTERNAL_SERVER_ERROR,
    ?string $errorCode = NULL,
  ): JsonResponse {
    if (func_num_args() < 3) {
      @trigger_error('Calling ' . __METHOD__ . '() without the $errorCode argument is deprecated in flowdrop:2.7.0 and will be required in flowdrop:3.0.0. See https://www.drupal.org/project/flowdrop/issues/3592420', E_USER_DEPRECATED);
    }
    $body = [
      'success' => FALSE,
      'error' => $error,
    ];
    if ($errorCode !== NULL) {
      $body['error_code'] = $errorCode;
    }
    return new JsonResponse($body, $status);
  }

  /**
   * Returns a standardized paginated response.
   *
   * @param array<int, mixed> $data
   *   The paginated data.
   * @param int $total
   *   Total count of items.
   * @param int $limit
   *   Items per page.
   * @param int $offset
   *   Current offset.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The JSON response.
   */
  protected function paginatedResponse(array $data, int $total, int $limit, int $offset): JsonResponse {
    return new JsonResponse([
      'success' => TRUE,
      'data' => $data,
      'pagination' => [
        'total' => $total,
        'limit' => $limit,
        'offset' => $offset,
        'has_more' => ($offset + $limit) < $total,
      ],
    ]);
  }

  /**
   * Returns a cacheable standardized success response.
   *
   * @param mixed $data
   *   The response data.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheMetadata
   *   Cache metadata.
   *
   * @return \Drupal\Core\Cache\CacheableJsonResponse
   *   The cacheable JSON response.
   */
  protected function cacheableSuccessResponse(mixed $data, CacheableMetadata $cacheMetadata): CacheableJsonResponse {
    $response = new CacheableJsonResponse([
      'success' => TRUE,
      'data' => $data,
    ]);
    $response->addCacheableDependency($cacheMetadata);
    return $response;
  }

  /**
   * Returns a cacheable standardized error response.
   *
   * The body is `errorResponse()`'s, keys and order: `{success, error,
   * error_code}`, and `$errorCode` follows the same rule (API-8): every call
   * in this repository passes one. It is the LAST parameter, after
   * `$cacheMetadata`, so the 2.6.0 three-argument call still works; omitting
   * it is deprecated (see `errorResponse()` for why it is not refused).
   *
   * @param string $error
   *   The error message.
   * @param int $status
   *   The HTTP status code.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheMetadata
   *   Cache metadata.
   * @param string|null $errorCode
   *   A stable machine-readable refusal code; NULL omits the key. Omitting
   *   the argument is deprecated in flowdrop:2.7.0 and it is required in
   *   flowdrop:3.0.0.
   *
   * @return \Drupal\Core\Cache\CacheableJsonResponse
   *   The cacheable JSON response.
   */
  protected function cacheableErrorResponse(
    string $error,
    int $status,
    CacheableMetadata $cacheMetadata,
    ?string $errorCode = NULL,
  ): CacheableJsonResponse {
    if (func_num_args() < 4) {
      @trigger_error('Calling ' . __METHOD__ . '() without the $errorCode argument is deprecated in flowdrop:2.7.0 and will be required in flowdrop:3.0.0. See https://www.drupal.org/project/flowdrop/issues/3592420', E_USER_DEPRECATED);
    }
    $body = [
      'success' => FALSE,
      'error' => $error,
    ];
    if ($errorCode !== NULL) {
      $body['error_code'] = $errorCode;
    }
    $response = new CacheableJsonResponse($body, $status);
    $response->addCacheableDependency($cacheMetadata);
    return $response;
  }

  /**
   * Reads a query parameter that must carry a single, scalar value.
   *
   * API-7: a failure the door can classify must be answered as that
   * classification. `InputBag::get()` throws Symfony's `BadRequestException`
   * — a plain `\Exception`, not an `HttpExceptionInterface` — the moment a
   * parameter arrives as an array (`?search[]=a`). Left to reach a
   * controller's `catch (\Exception)` backstop that becomes a generic 500,
   * standing in for a refusal the door is perfectly able to name. Reading
   * through this accessor names it instead.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The HTTP request.
   * @param string $name
   *   The query parameter name.
   *
   * @return string|null
   *   The value as a string, or NULL when the parameter is absent.
   *
   * @throws \Drupal\flowdrop\Exception\ApiBadRequestException
   *   When the parameter is present but not a single scalar value. A
   *   `BadRequestHttpException` subclass, so existing catches are unaffected;
   *   it additionally carries the API-8 code (API-8).
   */
  protected function scalarQueryParameter(Request $request, string $name): ?string {
    // `all()` is the non-throwing read: it hands back whatever arrived,
    // array included, so this method decides what to do about it.
    $value = $request->query->all()[$name] ?? NULL;

    if ($value === NULL) {
      return NULL;
    }

    if (!is_scalar($value)) {
      throw new ApiBadRequestException(
        sprintf('The "%s" query parameter must be a single value.', $name),
        ApiErrorCode::INVALID_QUERY_PARAMETER,
      );
    }

    return (string) $value;
  }

  /**
   * Decodes and validates a JSON request body.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The HTTP request.
   *
   * @return array<string, mixed>
   *   The decoded JSON data.
   *
   * @throws \Drupal\flowdrop\Exception\ApiBadRequestException
   *   When the body is empty, oversized, undecodable, or not a JSON object.
   *   A `BadRequestHttpException` subclass, so existing catches are
   *   unaffected; it additionally carries the API-8 code (API-8). Catchers:
   *   relay the code via `$e instanceof RefusalCodeInterface ?
   *   $e->getErrorCode() : NULL` rather than leaving it uncoded.
   */
  protected function decodeJsonRequest(Request $request): array {
    $content = $request->getContent();

    if (empty($content)) {
      throw new ApiBadRequestException('Request body is empty', ApiErrorCode::INVALID_REQUEST_BODY);
    }

    // Bound the raw payload before decoding so a pathological body can't force
    // an expensive decode / recursive normalization pass on untrusted input.
    if (strlen($content) > self::MAX_JSON_BYTES) {
      throw new ApiBadRequestException(
        'Request body exceeds the maximum allowed size',
        ApiErrorCode::INVALID_REQUEST_BODY,
      );
    }

    // Pass an explicit, shallow depth and fail closed on JSON_ERROR_DEPTH
    // rather than relying on PHP's default depth of 512.
    $data = json_decode($content, TRUE, self::MAX_JSON_DEPTH);

    if (json_last_error() !== JSON_ERROR_NONE) {
      throw new ApiBadRequestException('Request body contains invalid JSON', ApiErrorCode::INVALID_REQUEST_BODY);
    }

    if (!is_array($data)) {
      throw new ApiBadRequestException('Request body must be a JSON object', ApiErrorCode::INVALID_REQUEST_BODY);
    }

    // Re-key to string keys for the declared return type. Runtime-identical:
    // PHP canonicalizes numeric-string keys back to integers on assignment,
    // so the returned array is byte-for-byte the decoded one.
    $assoc = [];
    foreach ($data as $key => $value) {
      $assoc[(string) $key] = $value;
    }

    return $assoc;
  }

}
