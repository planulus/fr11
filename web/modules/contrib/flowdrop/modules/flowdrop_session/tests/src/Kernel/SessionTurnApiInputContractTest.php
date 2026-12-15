<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Kernel;

use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop_session\Api\SessionErrorCode;
use Drupal\flowdrop_session\Room\RoomSpec;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\flowdrop_session\Traits\DeclaresChatTurnPortsTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Exception\MissingWorkflowException;
use Drupal\flowdrop_session\Service\SessionTurnServiceInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The session-turn door accepts the same inputs the launch door accepts.
 *
 * A workflow author decides what a workflow accepts by declaring an input
 * manifest; both front doors must honour that one decision. The launch
 * endpoint refuses undeclared keys, enforces required inputs and checks
 * values against the published schema. This pins that the turn endpoint —
 * the other way the same workflow is run — reaches the same verdict on the
 * same body, so the manifest means one thing regardless of entry path.
 *
 * Body handling is shared too: the turn door bounds size and nesting the
 * way every other JSON door does.
 *
 * Covers spec-registry: API-1 (shared JSON body decoding).
 * Covers spec-registry: API-2 (turn door validates inputs like launch).
 * Covers spec-registry: API-3 (typed workflow-less refusal, generic body).
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[RunTestsInSeparateProcesses]
class SessionTurnApiInputContractTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;
  use DeclaresChatTurnPortsTrait;

  /**
   * The session-bound fixture workflow.
   */
  protected WorkflowDefinitionInterface $workflow;

  /**
   * The session under test.
   */
  protected string $sessionId;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Burn uid 1: the superuser bypasses all access checks.
    $this->createUser();

    $this->workflow = $this->createStateGraphWorkflow('turn_inputs', [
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

    // Declare exactly one launchable (form) input, so "declared" and
    // "undeclared" are both expressible against this fixture, and bind the
    // chat through the interface `turn` annotations.
    $this->workflow->setInputPorts([
      [
        'name' => 'greeting',
        'node_id' => 'text_input.1',
        'port' => 'data',
      ],
    ]);
    $this->declareChatTurn($this->workflow, withIds: FALSE);

    // The route needs both the execute capability and WRITE access to the
    // session entity it runs against (`_entity_access:
    // flowdrop_session.update`) — an ordinary chat user gets the latter by
    // owning the session, which is why the session is created as this user
    // rather than before the switch.
    $this->setCurrentUser($this->createUser([
      'execute session workflow',
      'view own flowdrop_session',
    ]));

    $session = $this->container->get(RoomRepositoryInterface::class)->create(RoomSpec::forWorkflow($this->workflow));
    $this->sessionId = (string) $session->id();
  }

  /**
   * POSTs a turn body to the session turn route with a valid CSRF token.
   */
  protected function turnRequest(string $body): Response {
    // _format=json keeps error responses on the JSON exception path — the
    // HTML error page is rendered via a same-method subrequest, which turns
    // a POST denial into a misleading 405.
    $request = Request::create(
      sprintf('/api/flowdrop/session/%s/turn?_format=json', $this->sessionId),
      'POST',
      server: ['CONTENT_TYPE' => 'application/json'],
      content: $body,
    );
    $request->headers->set('X-CSRF-Token', $this->container->get('csrf_token')->get('rest'));
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * An input the workflow never declared is refused, naming what is known.
   *
   * The launch door refuses this body; so must the turn door. Accepting it
   * would let a caller seed workflow internals the author never published.
   *
   * Covers spec-registry: API-2 (unknown keys refused at the turn door).
   */
  public function testUndeclaredInputIsRefused(): void {
    $response = $this->turnRequest(
      '{"content": "hi", "inputs": {"not_a_declared_input": "x"}}'
    );

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(),
      'An undeclared input must be refused at the turn door.');
    $payload = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($payload);
    $error = $payload['error'] ?? '';
    $this->assertIsString($error);
    $this->assertStringContainsString('not_a_declared_input', $error,
      'The error must name the offending input.');
    $this->assertStringContainsString('greeting', $error,
      'The error must list the inputs the workflow does accept.');
  }

  /**
   * A node-keyed body cannot reach initialData through the public door.
   *
   * `{"chat_input.1": {...}}` is the internal node-keyed shape. It is not a
   * declared input name, so the public door treats it as unknown — the same
   * verdict the launch boundary reaches.
   *
   * Covers spec-registry: API-2 (node-keyed pass-through is not public).
   * Covers spec-registry: MAN-12 (pass-through stays an internal contract).
   */
  public function testNodeKeyedInputIsRefused(): void {
    $response = $this->turnRequest(
      '{"content": "hi", "inputs": {"chat_input.1": {"message": "seeded"}}}'
    );

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(),
      'A node-keyed input must not be accepted at the public turn door.');
  }

  /**
   * A declared input is accepted and the turn runs.
   */
  public function testDeclaredInputIsAccepted(): void {
    $response = $this->turnRequest(
      '{"content": "hi", "inputs": {"greeting": "hello"}}'
    );

    $this->assertSame(Response::HTTP_ACCEPTED, $response->getStatusCode(),
      'A declared input must be accepted.');
  }

  /**
   * A turn with no inputs at all stays valid.
   */
  public function testTurnWithoutInputsIsAccepted(): void {
    $response = $this->turnRequest('{"content": "hi"}');

    $this->assertSame(Response::HTTP_ACCEPTED, $response->getStatusCode(),
      'Inputs are optional: content alone is a valid turn.');
  }

  /**
   * A `mixed` port accepts a structured value at the turn door too.
   *
   * The launcher pins this at the launch boundary
   * (`WorkflowLauncherTest::testMixedPortAcceptsStructuredInputValue`). Both
   * doors share `WorkflowInputChecker`, so the same body must earn the same
   * verdict here — otherwise "identical validation" holds only for the cases
   * someone happened to test on both sides. Before the fix, `mixed` had no
   * arm in `SchemaFragmentChecker::kind()`, was checked as `string`
   * (`is_scalar()`), and an array was refused with "expected mixed, got
   * array" — a 400 on a turn the run itself would have accepted.
   *
   * Covers spec-registry: API-2 (turn door validates inputs like launch).
   * Covers spec-registry: MAN-16 (mixed/any waive the type check).
   */
  public function testMixedPortAcceptsStructuredInputValue(): void {
    // `repeat` declares its `value` parameter as `mixed` — an unconstrained
    // port is exactly where a caller sends a map.
    $workflow = $this->createStateGraphWorkflow('turn_mixed_input', [
      $this->node('chat_input.1', 'chat_input', [], [
        'name' => 'Chat Input',
        'category' => 'input',
      ]),
      $this->node('repeat.1', 'repeat', ['count' => 1]),
      $this->node('chat_output.1', 'chat_output', [], [
        'name' => 'Chat Output',
        'category' => 'output',
      ]),
    ], [
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
    ]);
    $workflow->setInputPorts([
      [
        'name' => 'payload',
        'node_id' => 'repeat.1',
        'port' => 'value',
      ],
    ]);
    $this->declareChatTurn($workflow, withIds: FALSE);

    $this->sessionId = (string) $this->container->get(RoomRepositoryInterface::class)->create(RoomSpec::forWorkflow($workflow))->id();

    $response = $this->turnRequest(
      '{"content": "hi", "inputs": {"payload": {"live_state": {"a": 1}}}}'
    );

    $this->assertSame(Response::HTTP_ACCEPTED, $response->getStatusCode(),
      sprintf(
        'A structured value on a mixed port must be accepted at the turn door; got: %s',
        (string) $response->getContent(),
      ));
  }

  /**
   * Oversized and over-nested bodies are bounded before decoding.
   *
   * Covers spec-registry: API-1 (size and depth bounds at the turn door).
   */
  public function testPathologicalBodiesAreBounded(): void {
    // The bulk sits in a key the controller ignores, so a refusal can only
    // come from the body bounds — not from input validation downstream.
    $huge = json_encode(['content' => 'hi', 'pad' => str_repeat('a', 9 * 1024 * 1024)]);
    $response = $this->turnRequest((string) $huge);
    $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(),
      'A body past the shared size ceiling is a 400.');

    // Likewise for nesting: past the shared depth ceiling of 64, in an
    // otherwise-ignored key.
    $deep = str_repeat('[', 200) . '1' . str_repeat(']', 200);
    $response = $this->turnRequest('{"content": "hi", "pad": ' . $deep . '}');
    $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(),
      'A body past the shared nesting ceiling is a 400.');
  }

  /**
   * Malformed bodies are refused the way every other JSON door refuses them.
   *
   * Covers spec-registry: API-1 (shared malformed-body handling).
   */
  public function testMalformedBodiesAreRejected(): void {
    $this->assertSame(Response::HTTP_BAD_REQUEST,
      $this->turnRequest('this is not json')->getStatusCode(),
      'A non-JSON body is a 400.');

    $this->assertSame(Response::HTTP_BAD_REQUEST,
      $this->turnRequest('"just a string"')->getStatusCode(),
      'A scalar JSON body is a 400.');

    $this->assertSame(Response::HTTP_BAD_REQUEST,
      $this->turnRequest('{"content": "hi", "inputs": "scalar"}')->getStatusCode(),
      'A scalar "inputs" is a 400.');
  }

  /**
   * Strips the workflow reference off the fixture session.
   */
  protected function detachWorkflow(): void {
    $session = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_session')
      ->load($this->sessionId);
    $this->assertInstanceOf(FlowDropSessionInterface::class, $session);
    $session->set('workflow_id', NULL);
    $session->save();
  }

  /**
   * A session without a workflow is refused with 409 and a generic body.
   *
   * The refusal is a state problem on the session, not a malformed request,
   * and the body must not echo the internal exception message (which names
   * the session id) — the detail belongs to the logger.
   *
   * Covers spec-registry: API-3 (agreed status, generic message, no leak).
   */
  public function testWorkflowlessSessionIsRefusedWithConflict(): void {
    $this->detachWorkflow();

    $response = $this->turnRequest('{"content": "hi"}');

    $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode(),
      'A turn on a workflow-less session is a 409, the same family as the concurrent-turn refusal.');
    $payload = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($payload);
    $this->assertFalse($payload['success'] ?? NULL,
      'The error envelope keeps its shape.');
    $this->assertSame('Session has no associated workflow', $payload['error'] ?? NULL,
      'The body carries the agreed generic message and nothing else — no internal exception text.');
    $this->assertStringNotContainsString(
      sprintf('Session %s has', $this->sessionId),
      (string) $response->getContent(),
      'The internal exception message (naming the session id) must not leak into the response.');
  }

  /**
   * The workflow-less refusal is a dedicated typed exception at the service.
   *
   * Controllers map it; nothing may need a wide \RuntimeException catch —
   * which would mask real 500s — to recognise the condition.
   *
   * Covers spec-registry: API-3 (typed exception at the service layer).
   */
  public function testWorkflowlessSessionThrowsTypedException(): void {
    $this->detachWorkflow();

    $this->expectException(MissingWorkflowException::class);
    $this->container->get(SessionTurnServiceInterface::class)
      ->executeTurn($this->sessionId, 'hi');
  }

  /**
   * A turn may run on its inputs alone, without content.
   *
   * Covers spec-registry: TURN-10.
   */
  public function testInputsOnlyTurnIsAccepted(): void {
    $response = $this->turnRequest('{"inputs": {"greeting": "hello"}}');

    $this->assertSame(Response::HTTP_ACCEPTED, $response->getStatusCode(), (string) $response->getContent());
  }

  /**
   * A message to a form-only workflow is refused with a 400 naming the fix.
   *
   * The workflow declares a reply but no `message` input:
   * it runs on its inputs, and a message would have nowhere to go (D4).
   *
   * Covers spec-registry: TURN-10.
   */
  public function testMessageToFormOnlyWorkflowIsRefused(): void {
    // Only the form input and a reply: no `message` input is bound.
    $this->workflow->setInputPorts([
      ['name' => 'greeting', 'node_id' => 'text_input.1', 'port' => 'data'],
    ])->save();

    $response = $this->turnRequest('{"content": "hi", "inputs": {"greeting": "hello"}}');

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    $payload = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($payload);
    $this->assertFalse($payload['success']);
    $this->assertSame(SessionErrorCode::MESSAGE_NOT_ACCEPTED, $payload['error_code']);
    $this->assertIsString($payload['error']);
    $this->assertStringContainsString('choose the input the chat message fills', $payload['error']);

    $this->assertSame(Response::HTTP_ACCEPTED, $this->turnRequest('{"inputs": {"greeting": "hello"}}')->getStatusCode(), 'The same turn on its inputs alone runs.');
  }

  /**
   * A run-only workflow (no `message`, no inputs) runs on an empty body.
   *
   * Its interface declares turn ports for the reply only, so the turn has
   * nothing to carry: `{}` and `{"inputs": {}}` both start a run, and the
   * user row is posted empty.
   *
   * Covers spec-registry: TURN-10.
   *
   * @param string $body
   *   The request body.
   */
  #[DataProvider('emptyBodyProvider')]
  public function testRunOnlyWorkflowAcceptsAnEmptyTurn(string $body): void {
    $this->workflow->setInputPorts([])->save();

    $response = $this->turnRequest($body);

    $this->assertSame(Response::HTTP_ACCEPTED, $response->getStatusCode(), (string) $response->getContent());
    $payload = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($payload);
    $this->assertIsArray($payload['data'] ?? NULL);
    $this->assertNotEmpty($payload['data']['userMessageId'] ?? NULL, 'A turn was created.');
  }

  /**
   * Provides the two empty bodies a run-only turn is sent with.
   *
   * @return array<string, array{string}>
   *   Bodies by name.
   */
  public static function emptyBodyProvider(): array {
    return [
      'empty object' => ['{}'],
      'empty inputs' => ['{"inputs": {}}'],
    ];
  }

  /**
   * A message-taking workflow still refuses a turn with nothing to run on.
   *
   * Covers spec-registry: TURN-10.
   *
   * @param string $body
   *   The request body.
   */
  #[DataProvider('emptyBodyProvider')]
  public function testMessageTakingWorkflowRefusesAnEmptyTurn(string $body): void {
    $response = $this->turnRequest($body);

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    $payload = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($payload);
    $this->assertSame(ApiErrorCode::INVALID_REQUEST_BODY, $payload['error_code']);
    $this->assertSame('"content" is required and must be a non-empty string', $payload['error']);
  }

}
