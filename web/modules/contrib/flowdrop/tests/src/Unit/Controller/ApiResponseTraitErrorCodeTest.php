<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\Controller;

use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop\Controller\Api\ApiResponseTrait;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests that the error helpers keep their 2.6.0 call shapes, deprecated.
 *
 * `errorResponse()` and `cacheableErrorResponse()` are `@internal`, but
 * modules outside this repository (flowdrop_ai_provider declares
 * `drupal/flowdrop: ^2`) call them with the 2.6.0 arguments: one or two for
 * `errorResponse()`, three for `cacheableErrorResponse()`. Those calls must
 * keep answering their refusal, not throw an ArgumentCountError, until 3.0;
 * omitting the code is deprecated instead. The coded calls every door in
 * this repository makes raise no deprecation.
 *
 * Covers spec-registry: API-8
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
class ApiResponseTraitErrorCodeTest extends UnitTestCase {

  /**
   * The deprecation both helpers raise when the code is omitted.
   */
  private const DEPRECATION = '() without the $errorCode argument is deprecated in flowdrop:2.7.0 and will be required in flowdrop:3.0.0. See https://www.drupal.org/project/flowdrop/issues/3592420';

  /**
   * A one-argument errorResponse() call still answers a 500, deprecated.
   */
  public function testErrorResponseWithMessageOnlyIsDeprecated(): void {
    $this->expectUserDeprecationMessage('Calling ' . $this->traitMethod('errorResponse') . self::DEPRECATION);
    $response = $this->helper()->errorMessageOnly('Failed to load guardrail set.');

    $this->assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
    $this->assertSame(
      ['success' => FALSE, 'error' => 'Failed to load guardrail set.'],
      json_decode((string) $response->getContent(), TRUE),
    );
  }

  /**
   * A two-argument errorResponse() call keeps its status, deprecated.
   */
  public function testErrorResponseWithoutCodeIsDeprecated(): void {
    $this->expectUserDeprecationMessage('Calling ' . $this->traitMethod('errorResponse') . self::DEPRECATION);
    $response = $this->helper()->errorWithoutCode('Guardrail set not found.', Response::HTTP_NOT_FOUND);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    $this->assertSame(
      ['success' => FALSE, 'error' => 'Guardrail set not found.'],
      json_decode((string) $response->getContent(), TRUE),
    );
  }

  /**
   * A coded call publishes the code; an explicit NULL relays "none".
   *
   * Neither raises a deprecation: a test that triggers an unexpected one
   * fails.
   */
  public function testCodedAndRelayedCallsAreNotDeprecated(): void {
    $coded = $this->helper()->error('Nope', Response::HTTP_NOT_FOUND, ApiErrorCode::NOT_FOUND);
    $this->assertSame(
      ['success' => FALSE, 'error' => 'Nope', 'error_code' => 'NOT_FOUND'],
      json_decode((string) $coded->getContent(), TRUE),
    );

    $relayed = $this->helper()->error('Bad', Response::HTTP_BAD_REQUEST, NULL);
    $this->assertSame(
      ['success' => FALSE, 'error' => 'Bad'],
      json_decode((string) $relayed->getContent(), TRUE),
    );
  }

  /**
   * The 2.6.0 three-argument cacheableErrorResponse() call still works.
   */
  public function testCacheableErrorResponseWithoutCodeIsDeprecated(): void {
    $this->expectUserDeprecationMessage('Calling ' . $this->traitMethod('cacheableErrorResponse') . self::DEPRECATION);
    $metadata = (new CacheableMetadata())->addCacheTags(['config:flowdrop_node_type_list']);
    $response = $this->helper()->cacheableErrorWithoutCode('Node type not found', Response::HTTP_NOT_FOUND, $metadata);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    $this->assertSame(
      ['success' => FALSE, 'error' => 'Node type not found'],
      json_decode((string) $response->getContent(), TRUE),
    );
    $this->assertSame(['config:flowdrop_node_type_list'], $response->getCacheableMetadata()->getCacheTags());
  }

  /**
   * The coded cacheableErrorResponse() call publishes the code, last key.
   */
  public function testCacheableErrorResponseWithCodeIsNotDeprecated(): void {
    $response = $this->helper()->cacheableError('Node type not found', Response::HTTP_NOT_FOUND, new CacheableMetadata(), ApiErrorCode::NOT_FOUND);

    $this->assertSame(
      ['success' => FALSE, 'error' => 'Node type not found', 'error_code' => 'NOT_FOUND'],
      json_decode((string) $response->getContent(), TRUE),
    );
  }

  /**
   * The name __METHOD__ gives a trait method in the class that uses it.
   *
   * @param string $method
   *   The trait method.
   *
   * @return string
   *   `Trait::method`, as PHP reports it inside a trait.
   */
  private function traitMethod(string $method): string {
    return ApiResponseTrait::class . '::' . $method;
  }

  /**
   * An object exposing the trait's protected helpers at each call shape.
   *
   * Each method forwards a fixed number of arguments, so the helper sees the
   * same func_num_args() a caller using the trait directly would.
   */
  private function helper(): ApiResponseTraitErrorCodeTestHelper {
    return new ApiResponseTraitErrorCodeTestHelper();
  }

}

/**
 * Exposes ApiResponseTrait's error helpers at each argument count.
 */
final class ApiResponseTraitErrorCodeTestHelper {

  use ApiResponseTrait;

  /**
   * Forwards the 2.6.0 one-argument errorResponse() call.
   */
  public function errorMessageOnly(string $error): JsonResponse {
    return $this->errorResponse($error);
  }

  /**
   * Forwards the 2.6.0 two-argument errorResponse() call.
   */
  public function errorWithoutCode(string $error, int $status): JsonResponse {
    return $this->errorResponse($error, $status);
  }

  /**
   * Forwards the coded errorResponse() call.
   */
  public function error(string $error, int $status, ?string $errorCode): JsonResponse {
    return $this->errorResponse($error, $status, $errorCode);
  }

  /**
   * Forwards the 2.6.0 three-argument cacheableErrorResponse() call.
   */
  public function cacheableErrorWithoutCode(string $error, int $status, CacheableMetadata $metadata): CacheableJsonResponse {
    return $this->cacheableErrorResponse($error, $status, $metadata);
  }

  /**
   * Forwards the coded cacheableErrorResponse() call.
   */
  public function cacheableError(string $error, int $status, CacheableMetadata $metadata, ?string $errorCode): CacheableJsonResponse {
    return $this->cacheableErrorResponse($error, $status, $metadata, $errorCode);
  }

}
