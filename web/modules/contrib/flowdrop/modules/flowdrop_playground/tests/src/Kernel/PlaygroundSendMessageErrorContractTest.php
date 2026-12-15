<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_playground\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop_playground\Controller\PlaygroundApiController;
use Drupal\flowdrop_session\Api\SessionErrorCode;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Entity\FlowDropSession;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pins the playground send-message error contract.
 *
 * The playground door reports the same conditions the canonical turn route
 * reports, with the same status codes and the same generic bodies: a
 * session without a workflow is a 409 whose body never echoes internal
 * exception text — the detail belongs to the logger.
 *
 * Covers spec-registry: API-3 (typed workflow-less refusal, generic body).
 *
 * @group flowdrop_playground
 */
#[Group('flowdrop_playground')]
#[RunTestsInSeparateProcesses]
class PlaygroundSendMessageErrorContractTest extends WorkflowExecutionTestBase {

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
   * A session with no associated workflow.
   */
  protected FlowDropSessionInterface $session;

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

    $session = FlowDropSession::create([
      'name' => 'Workflow-less fixture',
      'status' => SessionStatus::Idle->value,
      'metadata' => '{}',
    ]);
    $session->save();
    $this->session = $session;
  }

  /**
   * A workflow-less session is a 409 with the agreed generic body.
   *
   * Same status and body as the canonical turn route — and no wide
   * `\RuntimeException` arm behind it, so the message cannot carry the
   * internal exception text (which names the session id).
   *
   * Covers spec-registry: API-3 (agreed status, generic message, no leak).
   */
  public function testWorkflowlessSessionIsRefusedWithConflict(): void {
    $request = Request::create(
      '/api/flowdrop-playground/session/' . $this->session->uuid() . '/message',
      'POST',
      server: ['CONTENT_TYPE' => 'application/json'],
      content: '{"content": "hi"}',
    );

    $response = $this->controller->sendMessage($this->session, $request);

    $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode(),
      'A message to a workflow-less session is a 409, matching the canonical turn route.');
    $payload = $this->getJsonArray($response);
    $this->assertFalse($payload['success'] ?? NULL,
      'The error envelope keeps its shape.');
    $this->assertSame('Session has no associated workflow', $payload['error'] ?? NULL,
      'The body carries the agreed generic message and nothing else — no internal exception text.');
    $this->assertSame(SessionErrorCode::NO_ASSOCIATED_WORKFLOW, $payload['error_code'] ?? NULL,
      'The refusal carries its stable code (API-8).');
    $this->assertStringNotContainsString(
      sprintf('Session %s has', $this->session->id()),
      (string) $response->getContent(),
      'The internal exception message (naming the session id) must not leak into the response.');
  }

  /**
   * A malformed body is a 400, not the 500 the blanket catch used to produce.
   *
   * The door already decoded through the shared gate, but the decoder signals
   * a bad body by throwing `BadRequestHttpException` — an `\Exception` — and
   * the method's only handler was `catch (\Exception)`. So a client error was
   * reported as a server error while the door looked compliant. Adopting the
   * shared decoder is not sufficient on its own; the 400 has to survive the
   * handler chain.
   *
   * Covers spec-registry: API-1 (the decoder's 400 is not swallowed).
   */
  public function testMalformedBodyIsRefusedWithBadRequest(): void {
    $request = Request::create(
      '/api/flowdrop-playground/session/' . $this->session->uuid() . '/message',
      'POST',
      server: ['CONTENT_TYPE' => 'application/json'],
      content: '{"content": "hi"',
    );

    $response = $this->controller->sendMessage($this->session, $request);

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(),
      'A malformed body is a client error; before the HttpExceptionInterface arm this was a 500.');
    $payload = $this->getJsonArray($response);
    $this->assertFalse($payload['success'] ?? NULL,
      'The error envelope keeps its shape.');
    $this->assertSame('Request body contains invalid JSON', $payload['error'] ?? NULL,
      'The decoder message reaches the caller rather than the generic 500 text.');
    $this->assertSame(ApiErrorCode::INVALID_REQUEST_BODY, $payload['error_code'] ?? NULL,
      'The decoder throws ApiBadRequestException, which carries its own code; the door relays it (API-8).');
  }

  /**
   * An oversized body is refused on its raw length, before any decode.
   *
   * Covers spec-registry: API-1 (the shared size bound applies to this door).
   */
  public function testOversizedBodyIsRefusedWithBadRequest(): void {
    $request = Request::create(
      '/api/flowdrop-playground/session/' . $this->session->uuid() . '/message',
      'POST',
      server: ['CONTENT_TYPE' => 'application/json'],
      content: str_repeat('a', (8 * 1024 * 1024) + 1),
    );

    $response = $this->controller->sendMessage($this->session, $request);

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(),
      'The 8 MiB ingress bound now applies to the playground message door.');
    $payload = $this->getJsonArray($response);
    $this->assertSame('Request body exceeds the maximum allowed size', $payload['error'] ?? NULL,
      'The size refusal is reported verbatim, not as a generic failure.');
    $this->assertSame(ApiErrorCode::INVALID_REQUEST_BODY, $payload['error_code'] ?? NULL,
      'The decoder throws ApiBadRequestException, which carries its own code; the door relays it (API-8).');
  }

}
