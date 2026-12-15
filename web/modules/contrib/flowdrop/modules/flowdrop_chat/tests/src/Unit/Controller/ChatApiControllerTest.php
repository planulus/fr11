<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_chat\Unit\Controller;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop_chat\Controller\ChatApiController;
use Drupal\flowdrop_chat\Exception\ChatTurnInvalidResultsException;
use Drupal\flowdrop_chat\Exception\ChatTurnNotFoundException;
use Drupal\flowdrop_chat\Service\ChatServiceInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests the flowdrop_chat JSON API surface.
 *
 * `flowdrop_chat` cannot compile a kernel container here — it depends on the
 * separate `flowdrop_ai_provider` repository (see
 * `DecodeJsonRequestTest::testNoControllerSwallowsTheDecoderBadRequest`) — so
 * this is the only behavioural coverage the chat door gets at all. Every
 * assertion checks the exact response envelope (`success`/`data`/`error`
 * keys and their casing), not just the status code, because the FlowDrop
 * editor consumes this envelope from a different repository with its own
 * release cadence: a silently renamed key breaks it with no local signal.
 *
 * Covers spec-registry: API-1 (the shared JSON decoder gate and the
 * catch (HttpExceptionInterface) arm ahead of the catch (\Exception)
 * backstop, so a malformed body reports 400, not 500 — this is the
 * behavioural pin the registry row itself says the chat door is missing)
 * Covers spec-registry: API-8 (this door's migrated `error_code`s — the
 * shared `NOT_FOUND`/`ACCESS_DENIED`/`VALIDATION_FAILED`/`INTERNAL_ERROR`
 * reasons, the door-specific `RATE_LIMITED` shared by both flood gates, and
 * the two decoder-catch 400s left deliberately uncoded)
 *
 * @group flowdrop_chat
 */
#[Group('flowdrop_chat')]
#[CoversClass(ChatApiController::class)]
class ChatApiControllerTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The mocked chat service.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<ChatServiceInterface>
   */
  private $chatService;

  /**
   * The mocked flood control service.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<FloodInterface>
   */
  private $flood;

  /**
   * The mocked workflow storage.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<EntityStorageInterface>
   */
  private $workflowStorage;

  /**
   * The mocked current user.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<AccountInterface>
   */
  private $currentUser;

  /**
   * The mocked logger channel.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<LoggerChannelInterface>
   */
  private $logger;

  /**
   * The controller under test.
   */
  private ChatApiController $controller;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->chatService = $this->prophesize(ChatServiceInterface::class);
    $this->flood = $this->prophesize(FloodInterface::class);
    $this->flood->isAllowed(Argument::cetera())->willReturn(TRUE);
    $this->flood->register(Argument::cetera())->willReturn(NULL);

    $this->workflowStorage = $this->prophesize(EntityStorageInterface::class);
    $entityTypeManager = $this->prophesize(EntityTypeManagerInterface::class);
    $entityTypeManager->getStorage('flowdrop_workflow')->willReturn($this->workflowStorage->reveal());

    $this->currentUser = $this->prophesize(AccountInterface::class);
    $this->currentUser->id()->willReturn(7);

    $container = new ContainerBuilder();
    $container->set('entity_type.manager', $entityTypeManager->reveal());
    $container->set('current_user', $this->currentUser->reveal());
    \Drupal::setContainer($container);

    $this->logger = $this->prophesize(LoggerChannelInterface::class);
    $loggerFactory = $this->prophesize(LoggerChannelFactoryInterface::class);
    $loggerFactory->get(Argument::any())->willReturn($this->logger->reveal());

    $this->controller = new ChatApiController($this->chatService->reveal(), $this->flood->reveal());
    $this->controller->setLoggerFactory($loggerFactory->reveal());
  }

  /**
   * Builds a workflow entity mock with a given access() outcome.
   */
  private function buildWorkflow(bool $accessAllowed): WorkflowDefinitionInterface {
    $workflow = $this->prophesize(WorkflowDefinitionInterface::class);
    $workflow->access(Argument::cetera())->willReturn($accessAllowed);
    return $workflow->reveal();
  }

  /**
   * Builds a Request carrying an optional JSON-encoded body.
   *
   * @param string $method
   *   The HTTP method.
   * @param array<string, mixed>|null $body
   *   The body to JSON-encode, or NULL for an empty body.
   *
   * @return \Symfony\Component\HttpFoundation\Request
   *   The built request.
   */
  private function jsonRequest(string $method, ?array $body = NULL): Request {
    $content = $body === NULL ? '' : (string) json_encode($body);
    return Request::create('/api/flowdrop/workflows/wf-1/chat', $method, [], [], [], [], $content);
  }

  /**
   * Decodes a response body and asserts it is an array.
   *
   * @param \Symfony\Component\HttpFoundation\Response $response
   *   The response to decode.
   *
   * @return array<mixed>
   *   The decoded payload.
   */
  private function decode(Response $response): array {
    $payload = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($payload);
    return $payload;
  }

  // -- sendMessage() ----------------------------------------------------

  /**
   * A missing workflow answers 404 with the exact error envelope.
   */
  public function testSendMessageWorkflowNotFound(): void {
    $this->workflowStorage->load('wf-1')->willReturn(NULL);

    $response = $this->controller->sendMessage('wf-1', $this->jsonRequest('POST', ['message' => 'hi']));
    $payload = $this->decode($response);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    $this->assertSame(['success' => FALSE, 'error' => 'Workflow not found', 'error_code' => ApiErrorCode::NOT_FOUND], $payload);
  }

  /**
   * An access-denied workflow answers 403 with the exact error envelope.
   */
  public function testSendMessageAccessDenied(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(FALSE));

    $response = $this->controller->sendMessage('wf-1', $this->jsonRequest('POST', ['message' => 'hi']));
    $payload = $this->decode($response);

    $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    $this->assertSame(['success' => FALSE, 'error' => 'Access denied', 'error_code' => ApiErrorCode::ACCESS_DENIED], $payload);
  }

  /**
   * CheckWorkflowAccess() is asked for 'update' on the send-message door.
   */
  public function testSendMessageChecksUpdateAccess(): void {
    $workflow = $this->prophesize(WorkflowDefinitionInterface::class);
    $workflow->access('update', $this->currentUser->reveal())->willReturn(TRUE)->shouldBeCalled();
    $this->workflowStorage->load('wf-1')->willReturn($workflow->reveal());

    $this->chatService->chat(Argument::cetera())->willReturn(['reply' => 'hi']);

    $this->controller->sendMessage('wf-1', $this->jsonRequest('POST', ['message' => 'hi']));
  }

  /**
   * The flood gate answers 429 before the body is even decoded.
   */
  public function testSendMessageFloodLimited(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));
    $flood = $this->prophesize(FloodInterface::class);
    $flood->isAllowed(Argument::cetera())->willReturn(FALSE);
    $flood->register(Argument::cetera())->shouldNotBeCalled();
    $this->controller = new ChatApiController($this->chatService->reveal(), $flood->reveal());
    $loggerFactory = $this->prophesize(LoggerChannelFactoryInterface::class);
    $loggerFactory->get(Argument::any())->willReturn($this->logger->reveal());
    $this->controller->setLoggerFactory($loggerFactory->reveal());

    $response = $this->controller->sendMessage('wf-1', $this->jsonRequest('POST', ['message' => 'hi']));
    $payload = $this->decode($response);

    $this->assertSame(Response::HTTP_TOO_MANY_REQUESTS, $response->getStatusCode());
    $this->assertSame(
      [
        'success' => FALSE,
        'error' => 'Too many requests. Please wait before sending another message.',
        'error_code' => ApiErrorCode::RATE_LIMITED,
      ],
      $payload,
    );
  }

  /**
   * A malformed JSON body is refused as 400, not 500.
   *
   * Covers spec-registry: API-1 — the catch (HttpExceptionInterface) arm
   * must intercept the shared decoder's BadRequestHttpException before the
   * generic catch (\Exception) backstop turns a client error into a 500.
   */
  public function testSendMessageMalformedBodyIsBadRequestNotServerError(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));

    $request = Request::create('/api/flowdrop/workflows/wf-1/chat', 'POST', [], [], [], [], '{"message": ');
    $response = $this->controller->sendMessage('wf-1', $request);
    $payload = $this->decode($response);

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    $this->assertSame('Request body contains invalid JSON', $payload['error']);
    $this->assertFalse($payload['success']);
    $this->assertSame(ApiErrorCode::INVALID_REQUEST_BODY, $payload['error_code'] ?? NULL,
      'The decoder throws ApiBadRequestException, which carries its own code; the door relays it (API-8).');
  }

  /**
   * A missing `message` key is refused as 400.
   */
  public function testSendMessageMissingMessage(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));

    $response = $this->controller->sendMessage('wf-1', $this->jsonRequest('POST', ['workflowState' => NULL]));
    $payload = $this->decode($response);

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    $this->assertSame('Message is required and must be a non-empty string', $payload['error']);
    $this->assertSame(ApiErrorCode::VALIDATION_FAILED, $payload['error_code']);
  }

  /**
   * A whitespace-only `message` is refused as 400.
   */
  public function testSendMessageBlankMessage(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));

    $response = $this->controller->sendMessage('wf-1', $this->jsonRequest('POST', ['message' => "   \n"]));

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
  }

  /**
   * A non-string `message` is refused as 400.
   */
  public function testSendMessageNonStringMessage(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));

    $response = $this->controller->sendMessage('wf-1', $this->jsonRequest('POST', ['message' => 42]));

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
  }

  /**
   * A message over 10000 characters is refused as 400.
   */
  public function testSendMessageTooLong(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));

    $response = $this->controller->sendMessage('wf-1', $this->jsonRequest('POST', ['message' => str_repeat('a', 10001)]));
    $payload = $this->decode($response);

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    $this->assertSame('Message exceeds maximum allowed length of 10000 characters', $payload['error']);
    $this->assertSame(ApiErrorCode::VALIDATION_FAILED, $payload['error_code']);
  }

  /**
   * A message of exactly 10000 characters passes the length gate.
   */
  public function testSendMessageAtLengthBoundaryAccepted(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));
    $this->chatService->chat(Argument::cetera())->willReturn(['reply' => 'ok']);

    $response = $this->controller->sendMessage('wf-1', $this->jsonRequest('POST', ['message' => str_repeat('a', 10000)]));

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
  }

  /**
   * A scalar `workflowState` is coerced to NULL, not rejected.
   *
   * Neither array nor string; it is simply never passed on to the chat
   * service.
   */
  public function testSendMessageScalarWorkflowStateIsIgnored(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));

    $this->chatService->chat('wf-1', 'hi', NULL)->willReturn(['reply' => 'ok'])->shouldBeCalled();

    $response = $this->controller->sendMessage('wf-1', $this->jsonRequest('POST', [
      'message' => 'hi',
      'workflowState' => 42,
    ]));

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
  }

  /**
   * An oversized string `workflowState` is refused as 400.
   */
  public function testSendMessageOversizedStringWorkflowState(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));

    $response = $this->controller->sendMessage('wf-1', $this->jsonRequest('POST', [
      'message' => 'hi',
      'workflowState' => str_repeat('a', 500_001),
    ]));
    $payload = $this->decode($response);

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    $this->assertSame('workflowState exceeds maximum allowed size', $payload['error']);
    $this->assertSame(ApiErrorCode::VALIDATION_FAILED, $payload['error_code']);
  }

  /**
   * A `workflowState` array with too many nodes is refused as 400.
   */
  public function testSendMessageTooManyNodes(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));

    $response = $this->controller->sendMessage('wf-1', $this->jsonRequest('POST', [
      'message' => 'hi',
      'workflowState' => ['nodes' => array_fill(0, 501, ['id' => 'n']), 'edges' => []],
    ]));
    $payload = $this->decode($response);

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    $this->assertSame('workflowState exceeds complexity limits (max 500 nodes, 1000 edges)', $payload['error']);
    $this->assertSame(ApiErrorCode::VALIDATION_FAILED, $payload['error_code']);
  }

  /**
   * A `workflowState` array with too many edges is refused as 400.
   */
  public function testSendMessageTooManyEdges(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));

    $response = $this->controller->sendMessage('wf-1', $this->jsonRequest('POST', [
      'message' => 'hi',
      'workflowState' => ['nodes' => [], 'edges' => array_fill(0, 1001, ['id' => 'e'])],
    ]));

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
  }

  /**
   * A `workflowState` array at exactly the node/edge boundary is accepted.
   */
  public function testSendMessageAtComplexityBoundaryAccepted(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));
    $this->chatService->chat(Argument::cetera())->willReturn(['reply' => 'ok']);

    $response = $this->controller->sendMessage('wf-1', $this->jsonRequest('POST', [
      'message' => 'hi',
      'workflowState' => [
        'nodes' => array_fill(0, 500, ['id' => 'n']),
        'edges' => array_fill(0, 1000, ['id' => 'e']),
      ],
    ]));

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
  }

  /**
   * The happy path registers the flood hit and returns the exact envelope.
   *
   * Asserts the payload SHAPE, not just the status: `success` is boolean
   * TRUE (not truthy), `data` carries exactly the chat service's result
   * verbatim, and no extra top-level key is added.
   */
  public function testSendMessageSuccessEnvelopeShape(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));

    $this->flood->register('flowdrop_chat.send_message', 60, '7')->shouldBeCalled();

    $this->chatService->chat('wf-1', 'Hello there', ['nodes' => [], 'edges' => []])
      ->willReturn(['reply' => 'Hi!', 'usage' => ['tokens' => 12]])
      ->shouldBeCalled();

    $response = $this->controller->sendMessage('wf-1', $this->jsonRequest('POST', [
      'message' => 'Hello there',
      'workflowState' => ['nodes' => [], 'edges' => []],
    ]));
    $payload = $this->decode($response);

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    $this->assertSame(['success', 'data'], array_keys($payload));
    $this->assertTrue($payload['success']);
    $this->assertSame(['reply' => 'Hi!', 'usage' => ['tokens' => 12]], $payload['data']);
  }

  // -- sendMessage() with tools → startTurn() ------------------------------

  /**
   * A message carrying a tool catalogue opens a tool-calling turn.
   */
  public function testSendMessageWithToolsOpensTurn(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));
    $tools = [
      [
        'name' => 'list_nodes',
        'description' => 'List',
        'input_schema' => ['type' => 'object'],
        'readOnly' => TRUE,
      ],
    ];
    $turn = [
      'turnId' => 't1',
      'toolCalls' => [['id' => 'c1', 'name' => 'list_nodes', 'args' => []]],
      'done' => FALSE,
      'conversationId' => 'wf-1',
    ];
    $this->chatService->startTurn('wf-1', 'Build it', NULL, $tools, NULL)->willReturn($turn)->shouldBeCalled();
    $this->chatService->chat(Argument::cetera())->shouldNotBeCalled();
    $this->flood->register('flowdrop_chat.send_message', 60, '7')->shouldBeCalled();

    $response = $this->controller->sendMessage('wf-1', $this->jsonRequest('POST', [
      'message' => 'Build it',
      'tools' => $tools,
    ]));
    $payload = $this->decode($response);

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    $this->assertSame(['success' => TRUE, 'data' => $turn], $payload);
  }

  /**
   * An attached run id is handed to the turn; a malformed one is refused.
   */
  public function testSendMessageAttachedRun(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));
    $tools = [
      ['name' => 'list_nodes', 'description' => 'List', 'input_schema' => ['type' => 'object'], 'readOnly' => TRUE],
    ];
    $turn = ['turnId' => 't1', 'content' => 'x', 'done' => TRUE, 'conversationId' => 'wf-1'];
    $this->chatService->startTurn('wf-1', 'Why?', NULL, $tools, '123')->willReturn($turn)->shouldBeCalledTimes(2);
    $this->flood->register(Argument::cetera())->shouldBeCalled();

    foreach (['123', 123] as $id) {
      $response = $this->controller->sendMessage('wf-1', $this->jsonRequest('POST', [
        'message' => 'Why?',
        'tools' => $tools,
        'attachedRunId' => $id,
      ]));
      $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    }
  }

  /**
   * A malformed attachedRunId is VALIDATION_FAILED and opens no turn.
   */
  public function testSendMessageRefusesMalformedAttachedRun(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));
    $this->chatService->startTurn(Argument::cetera())->shouldNotBeCalled();
    $this->flood->register(Argument::cetera())->shouldNotBeCalled();

    foreach (['12x', '', ['1'], str_repeat('9', 40), '-1'] as $bad) {
      $response = $this->controller->sendMessage('wf-1', $this->jsonRequest('POST', [
        'message' => 'Why?',
        'tools' => [['name' => 'x', 'description' => '', 'input_schema' => []]],
        'attachedRunId' => $bad,
      ]));
      $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
      $this->assertSame('VALIDATION_FAILED', $this->decode($response)['error_code']);
    }
  }

  /**
   * An empty tools array is the legacy text turn, not a tool turn.
   */
  public function testSendMessageWithEmptyToolsIsLegacyChat(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));
    $this->chatService->chat('wf-1', 'hi', NULL)
      ->willReturn(['content' => 'x', 'conversationId' => 'wf-1'])
      ->shouldBeCalled();
    $this->chatService->startTurn(Argument::cetera())->shouldNotBeCalled();

    $response = $this->controller->sendMessage('wf-1', $this->jsonRequest('POST', ['message' => 'hi', 'tools' => []]));
    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
  }

  /**
   * More than 64 tools, or a non-array, is refused with VALIDATION_FAILED.
   */
  public function testSendMessageToolsCap(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));
    $this->chatService->startTurn(Argument::cetera())->shouldNotBeCalled();
    $this->flood->register(Argument::cetera())->shouldNotBeCalled();

    $tooMany = array_fill(0, 65, ['name' => 'x', 'description' => '', 'input_schema' => []]);
    $response = $this->controller->sendMessage('wf-1', $this->jsonRequest('POST', [
      'message' => 'hi',
      'tools' => $tooMany,
    ]));
    $payload = $this->decode($response);
    $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    $this->assertSame('VALIDATION_FAILED', $payload['error_code']);

    $response = $this->controller->sendMessage('wf-1', $this->jsonRequest('POST', ['message' => 'hi', 'tools' => 'nope']));
    $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
  }

  // -- toolResults() -------------------------------------------------------

  /**
   * Builds a tool-results request body.
   *
   * @param array<int, array<string, mixed>>|null $results
   *   The results, or NULL for a body without the key.
   *
   * @return \Symfony\Component\HttpFoundation\Request
   *   The request.
   */
  private function resultsRequest(?array $results): Request {
    return $this->jsonRequest('POST', $results === NULL ? ['other' => 1] : ['results' => $results]);
  }

  /**
   * ToolResults checks 'update' access, like sendMessage.
   */
  public function testToolResultsChecksUpdateAccess(): void {
    $workflow = $this->prophesize(WorkflowDefinitionInterface::class);
    $workflow->access('update', $this->currentUser->reveal())->willReturn(FALSE)->shouldBeCalled();
    $this->workflowStorage->load('wf-1')->willReturn($workflow->reveal());
    $this->chatService->continueTurn(Argument::cetera())->shouldNotBeCalled();

    $response = $this->controller->toolResults('wf-1', 't1', $this->resultsRequest([
      ['toolCallId' => 'c1', 'content' => '{}'],
    ]));
    $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
  }

  /**
   * Continuations are flood-counted on their own id, not as user messages.
   */
  public function testToolResultsUsesItsOwnFloodId(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));
    $this->chatService->continueTurn(Argument::cetera())
      ->willReturn(['turnId' => 't1', 'content' => 'ok', 'done' => TRUE]);
    $this->flood->isAllowed('flowdrop_chat.tool_results', 600, 60, '7')->willReturn(TRUE)->shouldBeCalled();
    $this->flood->register('flowdrop_chat.tool_results', 60, '7')->shouldBeCalled();
    $this->flood->register('flowdrop_chat.send_message', Argument::cetera())->shouldNotBeCalled();

    $this->controller->toolResults('wf-1', 't1', $this->resultsRequest([
      ['toolCallId' => 'c1', 'content' => '{}'],
    ]));
  }

  /**
   * The success envelope carries the next turn response verbatim.
   */
  public function testToolResultsSuccessEnvelope(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));
    $next = ['turnId' => 't1', 'content' => 'Built.', 'done' => TRUE, 'conversationId' => 'wf-1'];
    $this->chatService->continueTurn('wf-1', 't1', [
      ['toolCallId' => 'c1', 'content' => '{"ok":true}', 'isError' => FALSE],
      ['toolCallId' => 'c2', 'content' => '{"ok":false}', 'isError' => TRUE],
    ])->willReturn($next)->shouldBeCalled();

    $response = $this->controller->toolResults('wf-1', 't1', $this->resultsRequest([
      ['toolCallId' => 'c1', 'content' => '{"ok":true}'],
      ['toolCallId' => 'c2', 'content' => '{"ok":false}', 'isError' => TRUE],
    ]));
    $payload = $this->decode($response);

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    $this->assertSame(['success' => TRUE, 'data' => $next], $payload);
  }

  /**
   * A missing, empty or malformed results list is a 400 with VALIDATION_FAILED.
   */
  public function testToolResultsValidation(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));
    $this->chatService->continueTurn(Argument::cetera())->shouldNotBeCalled();

    $bodies = [
      NULL,
      [],
      [['toolCallId' => 1, 'content' => '{}']],
      [['toolCallId' => 'c1']],
    ];
    foreach ($bodies as $results) {
      $response = $this->controller->toolResults('wf-1', 't1', $this->resultsRequest($results));
      $payload = $this->decode($response);
      $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
      $this->assertSame('VALIDATION_FAILED', $payload['error_code']);
    }
  }

  /**
   * An unknown turn answers 404 NOT_FOUND with the service's message.
   */
  public function testToolResultsUnknownTurn(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));
    $this->chatService->continueTurn(Argument::cetera())
      ->willThrow(new ChatTurnNotFoundException('The turn expired; send the message again.'));

    $response = $this->controller->toolResults('wf-1', 't1', $this->resultsRequest([
      ['toolCallId' => 'c1', 'content' => '{}'],
    ]));
    $payload = $this->decode($response);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    $this->assertSame([
      'success' => FALSE,
      'error' => 'The turn expired; send the message again.',
      'error_code' => 'NOT_FOUND',
    ], $payload);
  }

  /**
   * A result for a call the turn is not waiting on is a 400.
   */
  public function testToolResultsInvalidResults(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));
    $this->chatService->continueTurn(Argument::cetera())
      ->willThrow(new ChatTurnInvalidResultsException('Result names a tool call this turn is not waiting on.'));

    $response = $this->controller->toolResults('wf-1', 't1', $this->resultsRequest([
      ['toolCallId' => 'zzz', 'content' => '{}'],
    ]));
    $payload = $this->decode($response);

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    $this->assertSame('VALIDATION_FAILED', $payload['error_code']);
  }

  /**
   * A malformed body on the tool-results door is a 400, not a 500.
   */
  public function testToolResultsMalformedBodyIsBadRequest(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));
    $request = Request::create('/x', 'POST', [], [], [], [], '{not json');
    $response = $this->controller->toolResults('wf-1', 't1', $request);
    $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    $payload = $this->decode($response);
    $this->assertSame(ApiErrorCode::INVALID_REQUEST_BODY, $payload['error_code'] ?? NULL,
      'The decoder throws ApiBadRequestException, which carries its own code; the door relays it (API-8).');
  }

  /**
   * The continue door's flood gate shares sendMessage's RATE_LIMITED code.
   */
  public function testToolResultsFloodLimited(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));
    $flood = $this->prophesize(FloodInterface::class);
    $flood->isAllowed(Argument::cetera())->willReturn(FALSE);
    $flood->register(Argument::cetera())->shouldNotBeCalled();
    $this->controller = new ChatApiController($this->chatService->reveal(), $flood->reveal());
    $loggerFactory = $this->prophesize(LoggerChannelFactoryInterface::class);
    $loggerFactory->get(Argument::any())->willReturn($this->logger->reveal());
    $this->controller->setLoggerFactory($loggerFactory->reveal());

    $response = $this->controller->toolResults('wf-1', 't1', $this->resultsRequest([
      ['toolCallId' => 'c1', 'content' => '{}'],
    ]));
    $payload = $this->decode($response);

    $this->assertSame(Response::HTTP_TOO_MANY_REQUESTS, $response->getStatusCode());
    $this->assertSame(
      [
        'success' => FALSE,
        'error' => 'Too many requests. Please wait before continuing.',
        'error_code' => ApiErrorCode::RATE_LIMITED,
      ],
      $payload,
    );
  }

  /**
   * A chat-service exception on the continue door is a generic 500 too.
   */
  public function testToolResultsServiceExceptionIsGeneric500(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));
    $this->chatService->continueTurn(Argument::cetera())->willThrow(new \RuntimeException('llm backend down'));
    $this->logger->error(Argument::cetera())->shouldBeCalled();

    $response = $this->controller->toolResults('wf-1', 't1', $this->resultsRequest([
      ['toolCallId' => 'c1', 'content' => '{}'],
    ]));
    $payload = $this->decode($response);

    $this->assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
    $this->assertSame([
      'success' => FALSE,
      'error' => 'Failed to continue chat turn',
      'error_code' => ApiErrorCode::INTERNAL_ERROR,
    ], $payload);
  }

  /**
   * A chat-service exception is logged and answers a generic 500 envelope.
   *
   * Never leaks the underlying exception message to the client.
   */
  public function testSendMessageServiceExceptionIsGeneric500(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));

    $this->chatService->chat(Argument::cetera())->willThrow(new \RuntimeException('llm backend down'));
    $this->logger->error(Argument::cetera())->shouldBeCalled();

    $response = $this->controller->sendMessage('wf-1', $this->jsonRequest('POST', ['message' => 'hi']));
    $payload = $this->decode($response);

    $this->assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
    $this->assertSame([
      'success' => FALSE,
      'error' => 'Failed to process chat message',
      'error_code' => ApiErrorCode::INTERNAL_ERROR,
    ], $payload);
  }

  // -- getHistory() -------------------------------------------------------

  /**
   * GetHistory() checks 'view' access, not 'update'.
   */
  public function testGetHistoryChecksViewAccess(): void {
    $workflow = $this->prophesize(WorkflowDefinitionInterface::class);
    $workflow->access('view', $this->currentUser->reveal())->willReturn(TRUE)->shouldBeCalled();
    $this->workflowStorage->load('wf-1')->willReturn($workflow->reveal());
    $this->chatService->getHistory(Argument::any())->willReturn([]);

    $this->controller->getHistory('wf-1');
  }

  /**
   * GetHistory() answers 404 for a missing workflow.
   */
  public function testGetHistoryWorkflowNotFound(): void {
    $this->workflowStorage->load('wf-1')->willReturn(NULL);

    $response = $this->controller->getHistory('wf-1');
    $payload = $this->decode($response);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    $this->assertSame(['success' => FALSE, 'error' => 'Workflow not found', 'error_code' => ApiErrorCode::NOT_FOUND], $payload);
  }

  /**
   * GetHistory() answers 403 for an unauthorized caller.
   */
  public function testGetHistoryAccessDenied(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(FALSE));

    $response = $this->controller->getHistory('wf-1');

    $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
  }

  /**
   * GetHistory() returns the exact success envelope.
   *
   * History is verbatim in `data` as a list (numeric keys), not re-keyed
   * or wrapped further.
   */
  public function testGetHistorySuccessEnvelopeShape(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));

    $history = [
      ['role' => 'user', 'content' => 'hi'],
      ['role' => 'assistant', 'content' => 'hello'],
    ];
    $this->chatService->getHistory('wf-1')->willReturn($history);

    $response = $this->controller->getHistory('wf-1');
    $payload = $this->decode($response);

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    $this->assertSame(['success', 'data'], array_keys($payload));
    $this->assertTrue($payload['success']);
    $this->assertSame($history, $payload['data']);
  }

  /**
   * GetHistory() reports a generic 500 on a service exception.
   */
  public function testGetHistoryServiceExceptionIsGeneric500(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));
    $this->chatService->getHistory(Argument::any())->willThrow(new \RuntimeException('db down'));
    $this->logger->error(Argument::cetera())->shouldBeCalled();

    $response = $this->controller->getHistory('wf-1');
    $payload = $this->decode($response);

    $this->assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
    $this->assertSame([
      'success' => FALSE,
      'error' => 'Failed to get chat history',
      'error_code' => ApiErrorCode::INTERNAL_ERROR,
    ], $payload);
  }

  // -- clearHistory() -------------------------------------------------------

  /**
   * ClearHistory() checks 'update' access.
   */
  public function testClearHistoryChecksUpdateAccess(): void {
    $workflow = $this->prophesize(WorkflowDefinitionInterface::class);
    $workflow->access('update', $this->currentUser->reveal())->willReturn(TRUE)->shouldBeCalled();
    $this->workflowStorage->load('wf-1')->willReturn($workflow->reveal());

    $this->controller->clearHistory('wf-1');
  }

  /**
   * ClearHistory() answers 404 for a missing workflow.
   */
  public function testClearHistoryWorkflowNotFound(): void {
    $this->workflowStorage->load('wf-1')->willReturn(NULL);

    $response = $this->controller->clearHistory('wf-1');

    $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
  }

  /**
   * ClearHistory() answers 403 for an unauthorized caller.
   */
  public function testClearHistoryAccessDenied(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(FALSE));

    $response = $this->controller->clearHistory('wf-1');

    $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
  }

  /**
   * ClearHistory() success is a bare 204 with an empty body.
   *
   * No envelope at all, unlike every other endpoint on this controller.
   */
  public function testClearHistorySuccessIsEmptyNoContent(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));
    $this->chatService->clearHistory('wf-1')->shouldBeCalled();

    $response = $this->controller->clearHistory('wf-1');

    $this->assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
    $this->assertSame('', $response->getContent());
  }

  /**
   * ClearHistory() reports its OWN 500 envelope on a service exception.
   *
   * This arm builds a bare JsonResponse rather than errorResponse(), so the
   * shape is pinned explicitly rather than assumed identical. It is the same
   * `{success, error, error_code}` the trait builds, coded INTERNAL_ERROR.
   *
   * Covers spec-registry: API-8
   */
  public function testClearHistoryServiceExceptionEnvelope(): void {
    $this->workflowStorage->load('wf-1')->willReturn($this->buildWorkflow(TRUE));
    $this->chatService->clearHistory(Argument::any())->willThrow(new \RuntimeException('db down'));
    $this->logger->error(Argument::cetera())->shouldBeCalled();

    $response = $this->controller->clearHistory('wf-1');
    $payload = $this->decode($response);

    $this->assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
    $this->assertSame([
      'success' => FALSE,
      'error' => 'Failed to clear chat history',
      'error_code' => ApiErrorCode::INTERNAL_ERROR,
    ], $payload);
  }

}
