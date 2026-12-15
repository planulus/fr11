<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_playground\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop_playground\Controller\PlaygroundApiController;
use Drupal\flowdrop_session\Api\SessionErrorCode;
use Drupal\flowdrop_session\Controller\SessionApiController;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Entity\FlowDropSession;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Room\MessageDraft;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Drupal\Tests\flowdrop_playground\Traits\BindsPlaygroundChatTrait;
use Drupal\flowdrop_playground\Settings\PlaygroundChatSettings;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pins the playground API's error envelope contract (API-8).
 *
 * `PlaygroundApiController` had no payload-contract test before this one —
 * `PlaygroundApiPayloadShapeTest` and its siblings pin the success shapes
 * and several refusal messages, but (before this migration) none of them
 * asserted an `error_code`. This test exists to pin the exact refusal key
 * set on every `errorResponse()` call site the controller reaches:
 * `{success, error, error_code}` where a code is now published, `{success,
 * error}` where none is.
 *
 * Since the session HTTP surface moved to flowdrop_session (#3592465) the
 * per-session routes upcast the session UUID before any controller runs, so
 * an unknown session is the router's coded 404, pinned at the wire for every
 * Playground alias and every session route alike. What stays on this
 * controller is list/create and the legacy send-message, single-message and
 * message-status doors; the stop refusal is `SessionApiController`'s. The
 * generic `catch (\Exception)` backstops and `sendMessage()`'s
 * reload-failure guard stay unpinned: none is reachable without forcing
 * storage or the turn service to fail or lie mid-call.
 *
 * Covers spec-registry: API-8 (this door's migrated `error_code`s — the
 * shared `NOT_FOUND`/`INVALID_REQUEST_BODY`/`INVALID_INPUTS` reasons (the
 * last also published by the canonical turn route's twin refusal), the two
 * codes an exception publishes rather than the door
 * (`SessionErrorCode::TURN_IN_PROGRESS`/`NO_ASSOCIATED_WORKFLOW`, also
 * published by `SessionTurnApiController` for the identical underlying
 * exceptions), and the one remaining door-specific code
 * `SessionErrorCode::EXECUTION_NOT_RUNNING` (published first by this
 * door's stop route, now an alias). Both decoder-catch 400s are
 * coded now too: `ApiBadRequestException` carries `INVALID_REQUEST_BODY`
 * itself, and the door relays it rather than leaving it uncoded).
 *
 * @group flowdrop_playground
 */
#[Group('flowdrop_playground')]
#[RunTestsInSeparateProcesses]
#[CoversClass(PlaygroundApiController::class)]
class PlaygroundApiPayloadContractTest extends WorkflowExecutionTestBase {

  use BindsPlaygroundChatTrait;

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_playground'];

  /**
   * The controller under test, built the way the router builds it.
   */
  protected PlaygroundApiController $controller;

  /**
   * The acting user, owner of every fixture session.
   */
  protected UserInterface $actor;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Burn uid 1: the superuser bypasses every entity access check.
    $this->createUser();

    $this->controller = PlaygroundApiController::create($this->container);

    $actor = $this->createUser([
      'view own flowdrop_session',
      'view own flowdrop_session_message',
      'execute session workflow',
    ]);
    $this->actor = $actor;
    $this->setCurrentUser($actor);
  }

  /**
   * Creates a chat-shaped StateGraph workflow: chat input → chat output.
   */
  protected function chatWorkflow(string $id): WorkflowDefinitionInterface {
    return $this->createStateGraphWorkflow($id, [
      $this->node('chat_input.1', 'chat_input', [], [
        'name' => 'Chat Input',
        'category' => 'input',
      ]),
      $this->node('chat_output.1', 'chat_output', [], [
        'name' => 'Chat Output',
        'category' => 'output',
      ]),
    ], [
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
    ]);
  }

  /**
   * Creates and saves a session owned by the acting user.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface|null $workflow
   *   The workflow the session belongs to, or NULL for a workflow-less one.
   * @param array<string, mixed> $values
   *   Field value overrides.
   */
  protected function createSession(?WorkflowDefinitionInterface $workflow = NULL, array $values = []): FlowDropSessionInterface {
    /** @var \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session */
    $session = FlowDropSession::create($values + [
      'workflow_id' => $workflow?->id(),
      'name' => 'Fixture session',
      'status' => SessionStatus::Idle->value,
      'uid' => $this->actor->id(),
      'metadata' => '{}',
    ]);
    $session->save();
    return $session;
  }

  /**
   * Posts a user row to a session through the room writer.
   */
  protected function postUserMessage(FlowDropSessionInterface $session, string $content): FlowDropSessionMessageInterface {
    $writer = $this->container->get(RoomWriterInterface::class);
    $this->assertInstanceOf(RoomWriterInterface::class, $writer);
    return $writer->post($session, MessageDraft::user($content));
  }

  /**
   * Builds a JSON POST request.
   */
  protected function jsonRequest(string $body): Request {
    return Request::create('/x', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);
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

  // -------------------------------------------------------------------
  // listWorkflowSessions().
  // -------------------------------------------------------------------

  /**
   * An unknown workflow is a 404 with the shared NOT_FOUND code.
   */
  public function testListWorkflowSessionsUnknownWorkflowIsNotFound(): void {
    self::assertSame(
      'Workflow not found',
      $this->assertErrorEnvelope(
        $this->controller->listWorkflowSessions('wf_nope', Request::create('/x')),
        Response::HTTP_NOT_FOUND,
        ApiErrorCode::NOT_FOUND
      )
    );
  }

  // -------------------------------------------------------------------
  // createSession().
  // -------------------------------------------------------------------

  /**
   * An unknown workflow is a 404 with the shared NOT_FOUND code.
   */
  public function testCreateSessionUnknownWorkflowIsNotFound(): void {
    self::assertSame(
      'Workflow not found',
      $this->assertErrorEnvelope(
        $this->controller->createSession('wf_nope', $this->jsonRequest('{}')),
        Response::HTTP_NOT_FOUND,
        ApiErrorCode::NOT_FOUND
      )
    );
  }

  /**
   * A malformed body is a 400 with the shared INVALID_REQUEST_BODY.
   */
  public function testCreateSessionMalformedBodyIsInvalidRequestBody(): void {
    $workflow = $this->chatWorkflow('wf_create_malformed');

    $this->assertErrorEnvelope(
      $this->controller->createSession((string) $workflow->id(), $this->jsonRequest('not json')),
      Response::HTTP_BAD_REQUEST,
      ApiErrorCode::INVALID_REQUEST_BODY
    );
  }

  // -------------------------------------------------------------------
  // sendMessage().
  // -------------------------------------------------------------------

  /**
   * A missing `content` is a 400 with the shared INVALID_REQUEST_BODY code.
   */
  public function testSendMessageMissingContentIsInvalidRequestBody(): void {
    $workflow = $this->chatWorkflow('wf_send_missing_content');
    $session = $this->createSession($workflow);

    self::assertSame(
      'Message content is required',
      $this->assertErrorEnvelope(
        $this->controller->sendMessage($session, $this->jsonRequest('{}')),
        Response::HTTP_BAD_REQUEST,
        ApiErrorCode::INVALID_REQUEST_BODY
      )
    );
  }

  /**
   * A malformed body is a 400 with the shared INVALID_REQUEST_BODY.
   */
  public function testSendMessageMalformedBodyIsInvalidRequestBody(): void {
    $workflow = $this->chatWorkflow('wf_send_malformed');
    $session = $this->createSession($workflow);

    $this->assertErrorEnvelope(
      $this->controller->sendMessage($session, $this->jsonRequest('not json')),
      Response::HTTP_BAD_REQUEST,
      ApiErrorCode::INVALID_REQUEST_BODY
    );
  }

  /**
   * A message to a form-only workflow is a 400 naming the fix (D4).
   *
   * Same status, code and body as the canonical turn route. The same turn
   * on its inputs alone, with no content, is accepted.
   */
  public function testSendMessageToFormOnlyWorkflowIsRefused(): void {
    $workflow = $this->chatWorkflow('wf_send_form_only');
    // Form-only: a form input and a reply, but no `message` input bound.
    $workflow->setInputPorts([['name' => 'greeting', 'node_id' => 'chat_input.1', 'port' => 'message']]);
    (new PlaygroundChatSettings())->set($workflow, ['replies' => [['node_id' => 'chat_output.1', 'port' => 'message']]]);
    $workflow->save();
    $session = $this->createSession($workflow);

    $error = $this->assertErrorEnvelope(
      $this->controller->sendMessage($session, $this->jsonRequest('{"content": "hi", "inputs": {"greeting": "x"}}')),
      Response::HTTP_BAD_REQUEST,
      SessionErrorCode::MESSAGE_NOT_ACCEPTED
    );
    self::assertStringContainsString('choose the input the chat message fills', $error);

    $response = $this->controller->sendMessage($session, $this->jsonRequest('{"inputs": {"greeting": "x"}}'));
    self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
  }

  /**
   * A message to a RUNNING session is a 409 with the door-specific code.
   */
  public function testSendMessageConcurrentTurnIsSessionAlreadyRunning(): void {
    $workflow = $this->chatWorkflow('wf_send_running');
    $session = $this->createSession($workflow, ['status' => SessionStatus::Running->value]);

    self::assertSame(
      'Session is already executing',
      $this->assertErrorEnvelope(
        $this->controller->sendMessage($session, $this->jsonRequest('{"content": "hi"}')),
        Response::HTTP_CONFLICT,
        SessionErrorCode::TURN_IN_PROGRESS
      )
    );
  }

  /**
   * An undeclared input is a 400 with the door-specific code.
   */
  public function testSendMessageInvalidInputsIsInvalidMessageInputs(): void {
    $workflow = $this->chatWorkflow('wf_send_inputs');
    $session = $this->createSession($workflow);

    $error = $this->assertErrorEnvelope(
      $this->controller->sendMessage(
        $session,
        $this->jsonRequest('{"content": "hi", "inputs": {"undeclared": "value"}}')
      ),
      Response::HTTP_BAD_REQUEST,
      ApiErrorCode::INVALID_INPUTS
    );
    self::assertStringContainsString('undeclared', $error);
  }

  /**
   * A message on a workflow-less session is a 409 with the door-specific code.
   */
  public function testSendMessageWorkflowlessSessionIsSessionMissingWorkflow(): void {
    $session = $this->createSession(NULL);

    self::assertSame(
      'Session has no associated workflow',
      $this->assertErrorEnvelope(
        $this->controller->sendMessage($session, $this->jsonRequest('{"content": "hi"}')),
        Response::HTTP_CONFLICT,
        SessionErrorCode::NO_ASSOCIATED_WORKFLOW
      )
    );
  }

  // -------------------------------------------------------------------
  // stop() — the Playground stop route is an alias of the session one.
  // -------------------------------------------------------------------

  /**
   * Stopping an idle session is a 409 with the door-specific code.
   */
  public function testStopExecutionIdleSessionIsExecutionNotRunning(): void {
    $workflow = $this->chatWorkflow('wf_stop_idle');
    $session = $this->createSession($workflow);

    self::assertSame(
      'No execution is running',
      $this->assertErrorEnvelope(
        $this->container->get('class_resolver')->getInstanceFromDefinition(SessionApiController::class)->stop($session),
        Response::HTTP_CONFLICT,
        SessionErrorCode::EXECUTION_NOT_RUNNING
      )
    );
  }

  // -------------------------------------------------------------------
  // getMessage().
  // -------------------------------------------------------------------

  /**
   * An unknown message is a 404 with the shared NOT_FOUND code.
   */
  public function testGetMessageUnknownMessageIsNotFound(): void {
    $workflow = $this->chatWorkflow('wf_msg_unknown');
    $session = $this->createSession($workflow);

    self::assertSame(
      'Message not found',
      $this->assertErrorEnvelope(
        $this->controller->getMessage($session, '00000000-0000-0000-0000-000000000000'),
        Response::HTTP_NOT_FOUND,
        ApiErrorCode::NOT_FOUND
      )
    );
  }

  /**
   * A message from another session is a 404 with the shared NOT_FOUND code.
   */
  public function testGetMessageCrossSessionIsNotFound(): void {
    $workflow = $this->chatWorkflow('wf_msg_cross');
    $sessionA = $this->createSession($workflow, ['name' => 'A']);
    $sessionB = $this->createSession($workflow, ['name' => 'B']);
    $inB = $this->postUserMessage($sessionB, 'in b');

    self::assertSame(
      'Message does not belong to this session',
      $this->assertErrorEnvelope(
        $this->controller->getMessage($sessionA, (string) $inB->uuid()),
        Response::HTTP_NOT_FOUND,
        ApiErrorCode::NOT_FOUND
      )
    );
  }

  // -------------------------------------------------------------------
  // getMessageStatus().
  // -------------------------------------------------------------------

  /**
   * An unknown message is a 404 with the shared NOT_FOUND code.
   */
  public function testGetMessageStatusUnknownMessageIsNotFound(): void {
    $workflow = $this->chatWorkflow('wf_status_unknown');
    $session = $this->createSession($workflow);

    self::assertSame(
      'Message not found',
      $this->assertErrorEnvelope(
        $this->controller->getMessageStatus($session, '00000000-0000-0000-0000-000000000000'),
        Response::HTTP_NOT_FOUND,
        ApiErrorCode::NOT_FOUND
      )
    );
  }

  /**
   * A message from another session is a 404 with the shared NOT_FOUND code.
   */
  public function testGetMessageStatusCrossSessionIsNotFound(): void {
    $workflow = $this->chatWorkflow('wf_status_cross');
    $sessionA = $this->createSession($workflow, ['name' => 'A']);
    $sessionB = $this->createSession($workflow, ['name' => 'B']);
    $inB = $this->postUserMessage($sessionB, 'in b');

    self::assertSame(
      'Message does not belong to this session',
      $this->assertErrorEnvelope(
        $this->controller->getMessageStatus($sessionA, (string) $inB->uuid()),
        Response::HTTP_NOT_FOUND,
        ApiErrorCode::NOT_FOUND
      )
    );
  }

  // -------------------------------------------------------------------
  // Unknown session, at the wire.
  // -------------------------------------------------------------------

  /**
   * An unknown session UUID is a coded 404 on every per-session route.
   *
   * The UUID is upcast before any controller runs, so "not found" is the
   * router's refusal, rendered by `FlowDropApiExceptionSubscriber` with the
   * shared NOT_FOUND code — on the deprecated Playground paths and on the
   * session surface alike.
   */
  public function testUnknownSessionIsNotFoundAtTheWire(): void {
    $unknown = '00000000-0000-4000-8000-000000000000';
    $csrf = $this->container->get('csrf_token')->get('rest');
    $routes = [
      ['GET', "/api/flowdrop/playground/sessions/$unknown"],
      ['DELETE', "/api/flowdrop/playground/sessions/$unknown"],
      ['GET', "/api/flowdrop/playground/sessions/$unknown/messages"],
      ['POST', "/api/flowdrop/playground/sessions/$unknown/messages"],
      ['GET', "/api/flowdrop/playground/sessions/$unknown/messages/$unknown"],
      ['GET', "/api/flowdrop/playground/sessions/$unknown/messages/$unknown/status"],
      ['POST', "/api/flowdrop/playground/sessions/$unknown/stop"],
      ['POST', "/api/flowdrop/playground/sessions/$unknown/reset"],
      ['GET', "/api/flowdrop/sessions/$unknown"],
      ['DELETE', "/api/flowdrop/sessions/$unknown"],
      ['GET', "/api/flowdrop/sessions/$unknown/messages"],
      ['POST', "/api/flowdrop/sessions/$unknown/turn"],
      ['POST', "/api/flowdrop/sessions/$unknown/stop"],
      ['POST', "/api/flowdrop/sessions/$unknown/reset"],
    ];
    foreach ($routes as [$method, $path]) {
      $request = Request::create($path, $method, server: ['CONTENT_TYPE' => 'application/json'], content: '{"content": "hi"}');
      $request->headers->set('X-CSRF-Token', $csrf);
      $response = $this->container->get('http_kernel')->handle($request);
      self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode(), "$method $path");
      $body = json_decode((string) $response->getContent(), TRUE);
      self::assertIsArray($body, "$method $path");
      self::assertSame(ApiErrorCode::NOT_FOUND, $body['error_code'] ?? NULL, "$method $path");
    }
  }

  /**
   * {@inheritdoc}
   *
   * Every chat fixture is bound through the workflow's Playground settings.
   */
  protected function createStateGraphWorkflow(string $id, array $nodes, array $edges, array $orchestratorSettings = []): WorkflowDefinitionInterface {
    return $this->bindPlaygroundChatIfChat(parent::createStateGraphWorkflow($id, $nodes, $edges, $orchestratorSettings), $nodes);
  }

}
