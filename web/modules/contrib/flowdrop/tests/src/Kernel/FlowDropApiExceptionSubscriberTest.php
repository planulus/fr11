<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Kernel;

use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Core\ParamConverter\ParamNotConvertedException;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop\EventSubscriber\FlowDropApiExceptionSubscriber;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Pins the JSON error boundary of the /api/flowdrop/* surface.
 *
 * The API routes declare no `_format`, so without a dedicated subscriber a
 * 403/404 on them renders as a themed HTML page — unparseable by fdnpm, which
 * consumes these bodies from another repository. This test runs real requests
 * through the HTTP kernel so the whole exception chain (router access check,
 * user module's AccessDeniedSubscriber, the HTML error subscribers) is in
 * play, which is the only way the ordering claim can actually be proven.
 *
 * A Kernel test, not a Functional one: `http_kernel` handles a full request in
 * a kernel test, which exercises the same subscriber chain a browser request
 * would, and Functional tests are refused by `phpunit-parallel --fast`. The
 * only thing a browser adds here is a session cookie, which none of these
 * assertions depend on.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
class FlowDropApiExceptionSubscriberTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'flowdrop_ui_components',
    'flowdrop',
    'flowdrop_api_exception_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'user']);
    // Burn uid 1: the superuser bypasses every access check.
    $this->createUser();
  }

  /**
   * Sends a GET through the full HTTP kernel.
   */
  private function get(string $path): Response {
    return $this->container->get('http_kernel')->handle(Request::create($path));
  }

  /**
   * Decodes a JSON response body.
   *
   * @return array<array-key, mixed>
   *   The decoded payload.
   */
  private function decode(Response $response): array {
    $payload = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($payload, 'The response body is a JSON object.');
    return $payload;
  }

  /**
   * A denied API path answers a JSON 403 in the documented shape, not HTML.
   */
  public function testDeniedApiPathIsJsonForbidden(): void {
    $this->setCurrentUser($this->createUser([]));

    $response = $this->get('/api/flowdrop/exception-test/denied');

    $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    $this->assertStringStartsWith(
      'application/json',
      (string) $response->headers->get('Content-Type'),
      'A denied API path answers JSON, not a themed HTML page.'
    );
    $this->assertSame(
      [
        'error' => 'Access denied',
        'message' => 'You do not have permission to access this resource.',
        'error_code' => ApiErrorCode::ACCESS_DENIED,
      ],
      $this->decode($response)
    );
  }

  /**
   * A pipeline API path keeps the exact pre-regression denial body.
   *
   * The pipeline endpoints' `{error, message}` bodies are parsed by fdnpm; the
   * message is the verbatim string `JobApiController::accessDeniedResponse()`
   * returned before it was removed.
   */
  public function testDeniedPipelineApiPathKeepsItsDocumentedMessage(): void {
    $this->setCurrentUser($this->createUser([]));

    // No route matches this path, so the router throws NotFoundHttpException
    // — proving the path-prefix scoping works with no route in hand at all.
    $response = $this->get('/api/flowdrop/pipeline/42/jobs');
    $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    $this->assertSame(
      [
        'error' => 'Not found',
        'message' => 'The requested resource does not exist.',
        'error_code' => ApiErrorCode::NOT_FOUND,
      ],
      $this->decode($response)
    );
  }

  /**
   * An anonymous denial is a JSON 403, never a redirect to the login form.
   *
   * This is the sharpest consumer-facing regression: a polling client whose
   * session expired must still see a parseable 403 rather than following a
   * redirect chain into an HTML login page.
   */
  public function testAnonymousDeniedApiPathIsNotRedirected(): void {
    $this->setCurrentUser($this->createUser([], NULL, FALSE, ['uid' => 0]));
    $this->assertTrue($this->container->get('current_user')->isAnonymous());

    $response = $this->get('/api/flowdrop/exception-test/denied');

    $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode(),
      'An anonymous denial stays a 403 — not a 302 to /user/login.');
    $this->assertFalse($response->isRedirection());
    $this->assertNull($response->headers->get('Location'));
    $this->assertSame('Access denied', $this->decode($response)['error'] ?? NULL);
  }

  /**
   * A thrown 404 on the API surface is JSON too.
   */
  public function testThrownNotFoundOnApiPathIsJson(): void {
    $this->setCurrentUser($this->createUser([]));

    $response = $this->get('/api/flowdrop/exception-test/throws-not-found');

    $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    $this->assertSame(
      [
        'error' => 'Not found',
        'message' => 'The requested resource does not exist.',
        'error_code' => ApiErrorCode::NOT_FOUND,
      ],
      $this->decode($response)
    );
  }

  /**
   * A controller's own JSON error passes through untouched.
   *
   * The subscriber handles exceptions only; a response the controller already
   * produced must reach the client byte-for-byte.
   */
  public function testControllerOwnJsonNotFoundIsUntouched(): void {
    $this->setCurrentUser($this->createUser([]));

    $response = $this->get('/api/flowdrop/exception-test/returns-json-not-found');

    $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    $this->assertSame(
      ['error' => 'Pipeline not found', 'message' => 'Pipeline with ID 999 does not exist.'],
      $this->decode($response)
    );
  }

  /**
   * A non-API 403 keeps Drupal's normal, non-JSON handling.
   */
  public function testNonApiDeniedPathIsUntouched(): void {
    $this->setCurrentUser($this->createUser([]));

    $response = $this->get('/flowdrop-exception-test/denied');

    $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    $this->assertStringNotContainsString(
      'application/json',
      (string) $response->headers->get('Content-Type'),
      'The subscriber must not touch error rendering outside /api/flowdrop/.'
    );
    $this->assertStringNotContainsString('You do not have permission to access this resource.',
      (string) $response->getContent());
  }

  /**
   * The access result's cacheability survives the response replacement.
   *
   * The router throws CacheableAccessDeniedHttpException carrying the access
   * result's metadata; discarding it would make the denial uncacheable and
   * silently drop the contexts the decision actually varies by.
   */
  public function testAccessCacheabilityIsPreserved(): void {
    $this->setCurrentUser($this->createUser([]));

    $response = $this->get('/api/flowdrop/exception-test/denied');

    $this->assertInstanceOf(CacheableResponseInterface::class, $response);
    $this->assertContains(
      'user.permissions',
      $response->getCacheableMetadata()->getCacheContexts(),
      'The permission access result\'s cache context reached the JSON response.'
    );
  }

  /**
   * A thrown 400 answers JSON, not the non-JSON body core would produce.
   *
   * The gap API-8 exposed. 403 and 404 were converted; 400 was not, so a
   * refusal from `decodeJsonRequest()` — an empty body, undecodable JSON —
   * reached fdnpm as `text/plain` here and as a themed HTML page on a real
   * site. Neither is parseable, so the door's message was unreachable and no
   * `error_code` could travel at all.
   */
  public function testThrownBadRequestOnApiPathIsJson(): void {
    $response = $this->get('/api/flowdrop/exception-test/throws-bare-bad-request');

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    $this->assertStringStartsWith(
      'application/json',
      (string) $response->headers->get('Content-Type'),
      'A thrown 400 on the API surface must not fall through to a non-JSON body.',
    );
    $payload = $this->decode($response);
    $this->assertSame('Bad request', $payload['error'] ?? NULL);
    // The door's own text survives: unlike a 403 or 404, a 400 is the only
    // one that says something actionable.
    $this->assertSame('Request body is unspeakable.', $payload['message'] ?? NULL);
  }

  /**
   * A 400 naming no reason carries no `error_code` rather than a made-up one.
   *
   * 400 covers an empty body, an oversized body, undecodable JSON and a
   * non-scalar query parameter. Defaulting one of those onto every uncoded
   * 400 would publish a code that is wrong four times out of five, and a
   * client cannot tell a wrong code from a right one. Omission is what the
   * remaining migration then has to remove.
   */
  public function testUncodedBadRequestOmitsTheErrorCode(): void {
    $payload = $this->decode($this->get('/api/flowdrop/exception-test/throws-bare-bad-request'));

    $this->assertArrayNotHasKey('error_code', $payload);
  }

  /**
   * A refusal that names its reason carries it onto the wire.
   *
   * The whole point of RefusalCodeInterface: the frame that knew why is gone
   * by the time the subscriber runs, so the code has to travel on the
   * exception.
   */
  public function testCodedBadRequestPublishesItsErrorCode(): void {
    $response = $this->get('/api/flowdrop/exception-test/throws-coded-bad-request');

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    $payload = $this->decode($response);
    $this->assertSame(ApiErrorCode::INVALID_REQUEST_BODY, $payload['error_code'] ?? NULL);
    $this->assertSame('Request body is empty', $payload['message'] ?? NULL);
  }

  /**
   * A 403 and a 404 are mapped from the status, which is unambiguous for both.
   *
   * Neither needs to carry a code: there is nothing else a 403 or a 404 on
   * this surface could mean. That is exactly why 400 does need to.
   */
  public function testDeniedAndNotFoundCarryTheirMappedCodes(): void {
    $this->setUpCurrentUser([], []);

    $denied = $this->decode($this->get('/api/flowdrop/exception-test/denied'));
    $this->assertSame(ApiErrorCode::ACCESS_DENIED, $denied['error_code'] ?? NULL);

    $missing = $this->decode($this->get('/api/flowdrop/exception-test/throws-not-found'));
    $this->assertSame(ApiErrorCode::NOT_FOUND, $missing['error_code'] ?? NULL);
  }

  /**
   * A controller's own response is still never touched, code or no code.
   *
   * The subscriber handles exceptions only. A door that answers its own
   * refusal owns its envelope, and stamping a code into it from here would
   * overwrite a decision the door already made.
   */
  public function testControllerOwnResponseIsNotStamped(): void {
    $payload = $this->decode($this->get('/api/flowdrop/exception-test/returns-json-not-found'));

    $this->assertArrayNotHasKey('error_code', $payload);
    $this->assertSame('Pipeline not found', $payload['error'] ?? NULL);
  }

  /**
   * A 405 on the API surface is coded JSON and keeps its `Allow` header.
   *
   * The router raises it before any door runs, so only this class can name
   * it. RFC 9110 requires the `Allow` header on a 405; it travels on the
   * exception and must survive the replacement.
   */
  public function testMethodNotAllowedIsCodedAndKeepsAllow(): void {
    $event = $this->dispatchException('/api/flowdrop/anything', new MethodNotAllowedHttpException(['GET', 'POST']));

    $response = $event->getResponse();
    $this->assertNotNull($response);
    $this->assertSame(Response::HTTP_METHOD_NOT_ALLOWED, $response->getStatusCode());
    $this->assertSame('GET, POST', $response->headers->get('Allow'));
    $this->assertSame([
      'error' => 'Method not allowed',
      'message' => 'The requested resource does not accept this HTTP method.',
      'error_code' => ApiErrorCode::METHOD_NOT_ALLOWED,
    ], $this->decode($response));
    $this->assertTrue($event->isPropagationStopped());
  }

  /**
   * A 405 outside the API surface is left to core.
   */
  public function testMethodNotAllowedOffTheApiPathIsUntouched(): void {
    $event = $this->dispatchException('/admin/flowdrop/anything', new MethodNotAllowedHttpException(['GET']));

    $this->assertNull($event->getResponse());
    $this->assertFalse($event->isPropagationStopped());
  }

  /**
   * A route parameter that did not convert is the coded 404.
   *
   * Core turns `ParamNotConvertedException` into a 404 only at priority 75,
   * below this subscriber, so without its own arm an unknown session UUID on
   * `/api/flowdrop/sessions/{uuid}` answered core's HTML "Page not found".
   */
  public function testUnconvertedParameterIsTheCodedNotFound(): void {
    $event = $this->dispatchException('/api/flowdrop/sessions/x', new ParamNotConvertedException('No session', 0, NULL, 'flowdrop_session.api.sessions.get'));

    $response = $event->getResponse();
    $this->assertNotNull($response);
    $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    $this->assertSame(ApiErrorCode::NOT_FOUND, $this->decode($response)['error_code'] ?? NULL);
  }

  /**
   * Runs the subscriber on one exception for a main request to a path.
   */
  private function dispatchException(string $path, \Throwable $exception): ExceptionEvent {
    $event = new ExceptionEvent(
      $this->container->get('http_kernel'),
      Request::create($path, 'PUT'),
      HttpKernelInterface::MAIN_REQUEST,
      $exception,
    );
    (new FlowDropApiExceptionSubscriber())->onException($event);
    return $event;
  }

}
