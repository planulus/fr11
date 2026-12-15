<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Kernel;

use Drupal\flowdrop_session\Room\RoomSpec;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\flowdrop_session\Traits\DeclaresChatTurnPortsTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop_session\Api\SessionErrorCode;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Controller\SessionTurnApiController;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pins the session-turn API's error envelope contract (API-8).
 *
 * `SessionTurnApiController` had no payload-contract test before this one.
 * It exists to pin the exact refusal key set on every `errorResponse()`
 * call site the controller reaches: `{success, error, error_code}` where a
 * code is now published, `{success, error}` where none is. The turn body's
 * own input-validation coverage (undeclared keys, node-keyed pass-through,
 * mixed-port values) already lives in `SessionTurnApiInputContractTest` and
 * is not repeated here — this test is about the refusal contract API-8
 * governs.
 *
 * Covers spec-registry: API-8 (this door's migrated `error_code`s — the
 * shared `INVALID_REQUEST_BODY`/`INVALID_INPUTS` reasons, and
 * `SessionErrorCode::TURN_IN_PROGRESS`/`NO_ASSOCIATED_WORKFLOW`, published
 * by `ConcurrentTurnException`/`MissingWorkflowException` themselves so the
 * playground's `sendMessage()` publishes the identical values for the
 * identical underlying conditions).
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[RunTestsInSeparateProcesses]
#[CoversClass(SessionTurnApiController::class)]
class SessionTurnApiPayloadContractTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;
  use DeclaresChatTurnPortsTrait;

  /**
   * The controller under test.
   */
  protected SessionTurnApiController $controller;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Burn uid 1: the superuser bypasses all access checks.
    $this->createUser();

    $this->controller = SessionTurnApiController::create($this->container);
  }

  /**
   * Creates a chat-shaped StateGraph workflow declaring one input port.
   *
   * Mirrors `SessionTurnApiInputContractTest`'s fixture: a single declared
   * `greeting` input, so "declared" and "undeclared" bodies are both
   * expressible against it.
   */
  protected function createTurnWorkflow(string $id): WorkflowDefinitionInterface {
    $workflow = $this->createStateGraphWorkflow($id, [
      $this->node('chat_input.1', 'chat_input', [], [
        'name' => 'Chat Input',
        'category' => 'input',
      ]),
      $this->node('chat_output.1', 'chat_output', [], [
        'name' => 'Chat Output',
        'category' => 'output',
      ]),
      $this->node('text_input.1', 'text_input', [], ['name' => 'Text Input']),
    ], [
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
    ]);
    $workflow->setInputPorts([
      [
        'name' => 'greeting',
        'node_id' => 'text_input.1',
        'port' => 'data',
      ],
    ]);
    return $this->declareChatTurn($workflow, withIds: FALSE);
  }

  /**
   * Creates a session bound to the given workflow.
   */
  protected function createSession(WorkflowDefinitionInterface $workflow): FlowDropSessionInterface {
    return $this->container->get(RoomRepositoryInterface::class)->create(RoomSpec::forWorkflow($workflow));
  }

  /**
   * Builds a JSON POST request for the turn route.
   */
  protected function jsonRequest(string $sessionId, string $body): Request {
    return Request::create(
      "/api/flowdrop/session/{$sessionId}/turn",
      'POST',
      [],
      [],
      [],
      ['CONTENT_TYPE' => 'application/json'],
      $body
    );
  }

  /**
   * Decodes a JSON response body into an array.
   *
   * @return array<string, mixed>
   *   The decoded envelope.
   */
  protected function decode(JsonResponse $response): array {
    $content = $response->getContent();
    self::assertIsString($content);
    $decoded = json_decode($content, TRUE, 512, JSON_THROW_ON_ERROR);
    self::assertIsArray($decoded);
    /** @var array<string, mixed> $decoded */
    return $decoded;
  }

  /**
   * Asserts an error envelope with the given status, returning the message.
   *
   * @param \Symfony\Component\HttpFoundation\JsonResponse $response
   *   The refusal response.
   * @param int $status
   *   The expected HTTP status code.
   * @param string|null $errorCode
   *   The expected stable `error_code` (API-8), or NULL when this refusal is
   *   deliberately left uncoded — the envelope then carries exactly
   *   `{success, error}`, no `error_code` key at all.
   */
  protected function assertErrorEnvelope(JsonResponse $response, int $status, ?string $errorCode): string {
    self::assertSame($status, $response->getStatusCode());
    $decoded = $this->decode($response);
    if ($errorCode === NULL) {
      self::assertSame(['success', 'error'], array_keys($decoded));
    }
    else {
      self::assertSame(['success', 'error', 'error_code'], array_keys($decoded));
      self::assertSame($errorCode, $decoded['error_code']);
    }
    self::assertFalse($decoded['success']);
    self::assertArrayNotHasKey('data', $decoded);
    $error = $decoded['error'];
    self::assertIsString($error);
    return $error;
  }

  /**
   * A malformed JSON body is a 400 with the shared INVALID_REQUEST_BODY.
   *
   * The shared decoder throws `ApiBadRequestException`, which carries the
   * code itself (`RefusalCodeInterface`); the controller relays it rather
   * than leaving it uncoded.
   */
  public function testMalformedBodyIsInvalidRequestBody(): void {
    $workflow = $this->createTurnWorkflow('turn_malformed');
    $session = $this->createSession($workflow);

    $this->assertErrorEnvelope(
      $this->controller->executeTurn($session, $this->jsonRequest((string) $session->id(), 'not json')),
      Response::HTTP_BAD_REQUEST,
      ApiErrorCode::INVALID_REQUEST_BODY
    );
  }

  /**
   * A missing "content" field is a 400 with the shared INVALID_REQUEST_BODY.
   */
  public function testMissingContentIsInvalidRequestBody(): void {
    $workflow = $this->createTurnWorkflow('turn_missing_content');
    $session = $this->createSession($workflow);

    self::assertSame(
      '"content" is required and must be a non-empty string',
      $this->assertErrorEnvelope(
        $this->controller->executeTurn($session, $this->jsonRequest((string) $session->id(), '{}')),
        Response::HTTP_BAD_REQUEST,
        ApiErrorCode::INVALID_REQUEST_BODY
      )
    );
  }

  /**
   * A non-object "inputs" is a 400 with the shared INVALID_REQUEST_BODY.
   */
  public function testScalarInputsIsInvalidRequestBody(): void {
    $workflow = $this->createTurnWorkflow('turn_scalar_inputs');
    $session = $this->createSession($workflow);

    self::assertSame(
      '"inputs" must be an object',
      $this->assertErrorEnvelope(
        $this->controller->executeTurn(
          $session,
          $this->jsonRequest((string) $session->id(), '{"content": "hi", "inputs": "scalar"}')
        ),
        Response::HTTP_BAD_REQUEST,
        ApiErrorCode::INVALID_REQUEST_BODY
      )
    );
  }

  /**
   * A turn on a RUNNING session is a 409 with the door-specific code.
   */
  public function testConcurrentTurnIsTurnInProgress(): void {
    $workflow = $this->createTurnWorkflow('turn_concurrent');
    $session = $this->createSession($workflow);
    $session->setStatus(SessionStatus::Running->value)->save();

    $error = $this->assertErrorEnvelope(
      $this->controller->executeTurn($session, $this->jsonRequest((string) $session->id(), '{"content": "hi"}')),
      Response::HTTP_CONFLICT,
      SessionErrorCode::TURN_IN_PROGRESS
    );
    self::assertStringContainsString('already running a turn', $error);
  }

  /**
   * An undeclared input is a 400 with the door-specific code.
   */
  public function testUndeclaredInputIsInvalidTurnInputs(): void {
    $workflow = $this->createTurnWorkflow('turn_undeclared_input');
    $session = $this->createSession($workflow);

    $error = $this->assertErrorEnvelope(
      $this->controller->executeTurn(
        $session,
        $this->jsonRequest(
          (string) $session->id(),
          '{"content": "hi", "inputs": {"not_a_declared_input": "x"}}'
        )
      ),
      Response::HTTP_BAD_REQUEST,
      ApiErrorCode::INVALID_INPUTS
    );
    self::assertStringContainsString('not_a_declared_input', $error);
  }

  /**
   * A session with no associated workflow is a 409 with the door-specific code.
   *
   * The generic message never leaks the internal exception text.
   */
  public function testWorkflowlessSessionIsNoAssociatedWorkflow(): void {
    $workflow = $this->createTurnWorkflow('turn_workflowless');
    $session = $this->createSession($workflow);
    $sessionId = (string) $session->id();
    $session->set('workflow_id', NULL);
    $session->save();

    $response = $this->controller->executeTurn($session, $this->jsonRequest($sessionId, '{"content": "hi"}'));

    self::assertSame(
      'Session has no associated workflow',
      $this->assertErrorEnvelope(
        $response,
        Response::HTTP_CONFLICT,
        SessionErrorCode::NO_ASSOCIATED_WORKFLOW
      )
    );
    self::assertStringNotContainsString(
      sprintf('Session %s has', $sessionId),
      (string) $response->getContent(),
      'The internal exception message (naming the session id) must not leak into the response.'
    );
  }

}
