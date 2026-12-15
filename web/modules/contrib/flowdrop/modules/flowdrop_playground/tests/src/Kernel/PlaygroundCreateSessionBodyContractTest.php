<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_playground\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop_playground\Controller\PlaygroundApiController;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pins the request-body contract of the playground session-creation door.
 *
 * This door takes an *optional* body, which is why it used to hand-decode with
 * a tolerant `json_decode()`: no size bound, PHP's default nesting depth, and a
 * malformed body silently became `[]` so the session was created as if nothing
 * had been sent. It now keeps the absent-body guard but routes anything that
 * was actually sent through the shared decoder, so "optional" no longer means
 * "unvalidated".
 *
 * Covers spec-registry: API-1 (the optional body is bounded by the shared gate)
 * Covers spec-registry: STORE-1 (the ingress bounds apply to this door)
 *
 * @group flowdrop_playground
 */
#[Group('flowdrop_playground')]
#[RunTestsInSeparateProcesses]
class PlaygroundCreateSessionBodyContractTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_playground'];

  /**
   * The playground API controller under test.
   */
  protected PlaygroundApiController $controller;

  /**
   * A workflow to open sessions against.
   */
  protected WorkflowDefinitionInterface $workflow;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Burn uid 1: the superuser bypasses all access checks.
    $this->createUser();

    $this->controller = PlaygroundApiController::create($this->container);
    $this->setCurrentUser($this->createUser([
      'view own flowdrop_session',
      'execute session workflow',
    ]));

    $this->workflow = $this->createWorkflow(
      'session_body_contract',
      [$this->loggerNode('log', 'hello')],
      [],
    );
  }

  /**
   * An absent body still opens a session — "optional" is preserved.
   *
   * The shared decoder refuses an empty body outright, so the guard ahead of it
   * is what keeps this door's body optional. Without that guard, tightening the
   * decode would have broken every caller that sends nothing.
   */
  public function testAbsentBodyStillCreatesSession(): void {
    $response = $this->createSession('');

    $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode(),
      'A session with no options is still created from an empty body.');
  }

  /**
   * An empty JSON object opens a session.
   *
   * This is what the shipped editor sends when no name or metadata is set
   * (`JSON.stringify({name: undefined, metadata: undefined})` is `"{}"`), so it
   * must stay a 201 — it is the common path, not an edge case.
   */
  public function testEmptyJsonObjectCreatesSession(): void {
    $response = $this->createSession('{}');

    $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode(),
      'An empty JSON object is a valid "no options" body.');
  }

  /**
   * A malformed body is refused instead of being silently ignored.
   */
  public function testMalformedBodyIsRefusedWithBadRequest(): void {
    $response = $this->createSession('{"name": "unterminated');

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(),
      'Malformed JSON is a client error; it used to create the session as if no body had been sent.');
    $payload = $this->getJsonArray($response);
    $this->assertFalse($payload['success'] ?? NULL,
      'The refusal uses this controller error envelope.');
    $this->assertSame('Request body contains invalid JSON', $payload['error'] ?? NULL,
      'The decoder message reaches the caller.');
    $this->assertSame(ApiErrorCode::INVALID_REQUEST_BODY, $payload['error_code'] ?? NULL,
      'The decoder throws ApiBadRequestException, which carries its own code; the door relays it (API-8).');
  }

  /**
   * A syntactically valid but non-object body is refused.
   */
  public function testNonObjectBodyIsRefusedWithBadRequest(): void {
    $response = $this->createSession('5');

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(),
      'A scalar body cannot carry name/metadata, so it is refused rather than degraded to no options.');
    $payload = $this->getJsonArray($response);
    $this->assertSame('Request body must be a JSON object', $payload['error'] ?? NULL,
      'The shape refusal is reported verbatim.');
    $this->assertSame(ApiErrorCode::INVALID_REQUEST_BODY, $payload['error_code'] ?? NULL,
      'The decoder throws ApiBadRequestException, which carries its own code; the door relays it (API-8).');
  }

  /**
   * An oversized body is refused on its raw length, before any decode.
   */
  public function testOversizedBodyIsRefusedWithBadRequest(): void {
    $response = $this->createSession(str_repeat('a', (8 * 1024 * 1024) + 1));

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(),
      'The 8 MiB ingress bound now applies to this door; the old hand-decode had no size bound at all.');
    $payload = $this->getJsonArray($response);
    $this->assertSame('Request body exceeds the maximum allowed size', $payload['error'] ?? NULL,
      'The size refusal is reported verbatim.');
    $this->assertSame(ApiErrorCode::INVALID_REQUEST_BODY, $payload['error_code'] ?? NULL,
      'The decoder throws ApiBadRequestException, which carries its own code; the door relays it (API-8).');
  }

  /**
   * A well-formed body is still honoured end to end.
   *
   * `SessionService` appends an occurrence ordinal to the requested name, so
   * this asserts the prefix rather than equality — the point is that the
   * decoded value reaches the service, not how the service numbers it.
   */
  public function testWellFormedBodyStillAppliesTheSessionName(): void {
    $response = $this->createSession('{"name": "Named by the caller"}');

    $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode(),
      'A valid body is unaffected by the tightened decode.');
    $payload = $this->getJsonArray($response);
    $name = $this->assertArrayPath($payload, 'data.name');
    $this->assertIsString($name);
    $this->assertStringStartsWith('Named by the caller', $name,
      'The decoded name still reaches the created session.');
  }

  /**
   * Posts a body to the session-creation door.
   *
   * @param string $content
   *   The raw request body.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The controller response.
   */
  private function createSession(string $content): Response {
    $request = Request::create(
      '/api/flowdrop-playground/workflow/' . $this->workflow->id() . '/session',
      'POST',
      server: ['CONTENT_TYPE' => 'application/json'],
      content: $content,
    );

    return $this->controller->createSession((string) $this->workflow->id(), $request);
  }

}
