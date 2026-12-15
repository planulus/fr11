<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Kernel;

use Drupal\Core\Session\AccountInterface;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\flowdrop_session\Traits\DeclaresChatTurnPortsTrait;
use Drupal\Tests\flowdrop_session\Traits\SessionHttpTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop_session\Api\SessionErrorCode;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Controller\SessionApiController;
use Drupal\flowdrop_session\Entity\FlowDropSession;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Room\MessageDraft;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\flowdrop_session\Routing\SessionUuidConverter;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Response;

/**
 * The session HTTP surface under /api/flowdrop/sessions/{uuid}.
 *
 * Every route is driven through the HTTP kernel, so the UUID converter,
 * `_entity_access`, `_permission` and the API exception subscriber all run.
 * Access is the session entity's and nobody else's: owner, a stranger
 * holding the same "own" permissions, an observer holding "view any", and
 * anonymous. The Playground is not installed — the surface stands without
 * it (§2.9 of the plan: the Playground is optional).
 *
 * Covers spec-registry: MEM-9 (driving a session is a write).
 * Covers spec-registry: PLAY-1 (UUID addressing), PLAY-2, PLAY-3.
 * Covers spec-registry: PLAY-6 (the session surface and its access).
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[RunTestsInSeparateProcesses]
#[CoversClass(SessionApiController::class)]
#[CoversClass(SessionUuidConverter::class)]
class SessionApiRouteTest extends WorkflowExecutionTestBase {

  use DeclaresChatTurnPortsTrait;
  use SessionHttpTrait;
  use UserCreationTrait;

  /**
   * The workflow sessions are bound to.
   */
  private WorkflowDefinitionInterface $workflow;

  /**
   * An ordinary chat user: sees and runs their own sessions.
   */
  private AccountInterface $owner;

  /**
   * A second chat user with the same permissions, owning nothing here.
   */
  private AccountInterface $stranger;

  /**
   * An observer: "view any", no write.
   */
  private AccountInterface $observer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Burn uid 1: the superuser bypasses every access check.
    $this->createUser();

    $this->workflow = $this->createStateGraphWorkflow('session_api_routes', [
      $this->node('chat_input.1', 'chat_input', [], ['name' => 'Chat Input', 'category' => 'input']),
      $this->node('chat_output.1', 'chat_output', [], ['name' => 'Chat Output', 'category' => 'output']),
    ], [
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
    ]);
    $this->declareChatTurn($this->workflow);

    $chatUser = [
      'view own flowdrop_session',
      'delete own flowdrop_session',
      'execute session workflow',
    ];
    $this->owner = $this->createUser($chatUser);
    $this->stranger = $this->createUser($chatUser);
    $this->observer = $this->createUser(['view any flowdrop_session', 'execute session workflow']);
  }

  /**
   * Creates a session owned by the given account.
   */
  private function sessionOf(AccountInterface $owner, string $status = 'idle'): FlowDropSessionInterface {
    $session = FlowDropSession::create([
      'workflow_id' => $this->workflow->id(),
      'name' => 'Route fixture',
      'status' => $status,
      'uid' => (int) $owner->id(),
      'metadata' => '{}',
    ]);
    $session->save();
    return $session;
  }

  /**
   * The path of one session route.
   */
  private function path(FlowDropSessionInterface $session, string $suffix = ''): string {
    return '/api/flowdrop/sessions/' . $session->uuid() . $suffix;
  }

  /**
   * Reads: the owner and "view any" see the session; nobody else does.
   */
  public function testReadAccessMatrix(): void {
    $session = $this->sessionOf($this->owner);
    foreach (['', '/messages'] as $suffix) {
      $path = $this->path($session, $suffix);
      $this->assertSame(200, $this->callSessionApi('GET', $path, $this->owner)->getStatusCode(), "owner GET $suffix");
      $this->assertSame(200, $this->callSessionApi('GET', $path, $this->observer)->getStatusCode(), "observer GET $suffix");
      $this->assertSame(403, $this->callSessionApi('GET', $path, $this->stranger)->getStatusCode(), "stranger GET $suffix");
      $this->assertSame(403, $this->callSessionApi('GET', $path, NULL)->getStatusCode(), "anonymous GET $suffix");
    }
  }

  /**
   * Driving (turn, stop, reset) is a write plus the execute capability.
   *
   * A 400 on the empty turn body, a 409 on stopping an idle session and a
   * 200 on reset each mean the request got past access.
   */
  public function testDriveAccessMatrix(): void {
    $session = $this->sessionOf($this->owner);
    $viewOnlyOwner = $this->createUser(['view own flowdrop_session']);
    $ownedByViewOnly = $this->sessionOf($viewOnlyOwner);

    $passed = ['/turn' => 400, '/stop' => 409, '/reset' => 200];
    foreach ($passed as $suffix => $status) {
      $path = $this->path($session, $suffix);
      $this->assertSame($status, $this->callSessionApi('POST', $path, $this->owner, '{}')->getStatusCode(), "owner POST $suffix");
      $this->assertSame(403, $this->callSessionApi('POST', $path, $this->observer, '{}')->getStatusCode(), "observer POST $suffix: view any is not write");
      $this->assertSame(403, $this->callSessionApi('POST', $path, $this->stranger, '{}')->getStatusCode(), "stranger POST $suffix");
      $this->assertSame(403, $this->callSessionApi('POST', $path, NULL, '{}')->getStatusCode(), "anonymous POST $suffix");
      $this->assertSame(403, $this->callSessionApi('POST', $this->path($ownedByViewOnly, $suffix), $viewOnlyOwner, '{}')->getStatusCode(), "owner without execute POST $suffix");
    }
  }

  /**
   * Delete: "delete own" for the owner; view permissions never delete.
   */
  public function testDeleteAccessMatrix(): void {
    $session = $this->sessionOf($this->owner);
    $path = $this->path($session);

    $this->assertSame(403, $this->callSessionApi('DELETE', $path, $this->observer)->getStatusCode());
    $this->assertSame(403, $this->callSessionApi('DELETE', $path, $this->stranger)->getStatusCode());
    $this->assertSame(403, $this->callSessionApi('DELETE', $path, NULL)->getStatusCode());

    $response = $this->callSessionApi('DELETE', $path, $this->owner);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(['success' => TRUE, 'data' => NULL], $this->decodeSessionApi($response));
    $this->assertNull(FlowDropSession::load((int) $session->id()));
  }

  /**
   * An unknown or malformed UUID is a coded 404 before access runs.
   */
  public function testUnknownSessionIsNotFound(): void {
    foreach (['00000000-0000-4000-8000-000000000000', 'not-a-uuid', '42'] as $id) {
      $response = $this->callSessionApi('GET', "/api/flowdrop/sessions/$id", $this->owner);
      $this->assertSame(404, $response->getStatusCode(), $id);
      $this->assertSame(ApiErrorCode::NOT_FOUND, $this->decodeSessionApi($response)['error_code'] ?? NULL, $id);
    }
  }

  /**
   * The read doors publish the session row and the bespoke message page.
   */
  public function testReadShapes(): void {
    $session = $this->sessionOf($this->owner);
    $writer = $this->container->get(RoomWriterInterface::class);
    $writer->post($session, MessageDraft::user('one'));
    $writer->post($session, MessageDraft::user('two'));

    $row = $this->decodeSessionApi($this->callSessionApi('GET', $this->path($session), $this->owner));
    $this->assertSame(['success', 'data'], array_keys($row));
    $this->assertIsArray($row['data']);
    $this->assertSame($session->uuid(), $row['data']['id']);

    $page = $this->decodeSessionApi($this->callSessionApi('GET', $this->path($session, '/messages?limit=1&latest=1'), $this->owner));
    $this->assertSame(['success', 'data', 'hasMore', 'hasOlder', 'sessionStatus'], array_keys($page));
    $this->assertIsArray($page['data']);
    $this->assertCount(1, $page['data']);
    $this->assertIsArray($page['data'][0]);
    $this->assertSame('two', $page['data'][0]['content']);
    $this->assertTrue($page['hasMore']);
    $this->assertTrue($page['hasOlder']);
    $this->assertSame(SessionStatus::Idle->value, $page['sessionStatus']);
  }

  /**
   * The turn answers 202 with the TurnResult; inputs alone are a turn.
   */
  public function testTurnAnswersTheTurnResult(): void {
    $session = $this->sessionOf($this->owner);
    $response = $this->callSessionApi('POST', $this->path($session, '/turn'), $this->owner, '{"content": "hi"}');

    $this->assertSame(Response::HTTP_ACCEPTED, $response->getStatusCode(), (string) $response->getContent());
    $body = $this->decodeSessionApi($response);
    $this->assertIsArray($body['data']);
    $this->assertSame(
      [
        'sessionId',
        'userMessageId',
        'pipelineId',
        'status',
        'assistantMessageIds',
        'finalAssistantMessageId',
        'finalAssistantMessage',
        'artifacts',
        'outputs',
      ],
      array_keys($body['data']),
    );

    // A form-only workflow: inputs, no content.
    $form = $this->createStateGraphWorkflow('session_api_form', [
      $this->node('chat_input.1', 'chat_input', [], ['name' => 'Chat Input', 'category' => 'input']),
      $this->node('chat_output.1', 'chat_output', [], ['name' => 'Chat Output', 'category' => 'output']),
    ], [
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
    ]);
    $form->setInputPorts([['name' => 'greeting', 'node_id' => 'chat_input.1', 'port' => 'message']])
      ->setOutputPorts([['name' => 'reply', 'node_id' => 'chat_output.1', 'port' => 'message', 'turn' => 'reply']])
      ->save();
    $formSession = FlowDropSession::create([
      'workflow_id' => $form->id(),
      'name' => 'Form fixture',
      'status' => SessionStatus::Idle->value,
      'uid' => (int) $this->owner->id(),
      'metadata' => '{}',
    ]);
    $formSession->save();
    $response = $this->callSessionApi('POST', $this->path($formSession, '/turn'), $this->owner, '{"inputs": {"greeting": "x"}}');
    $this->assertSame(Response::HTTP_ACCEPTED, $response->getStatusCode(), (string) $response->getContent());
  }

  /**
   * Stop and reset answer according to the session's state.
   *
   * Stop refuses an idle or completed session with its own code, stops a
   * waiting one; reset answers the row.
   */
  public function testStopAndResetShapes(): void {
    $session = $this->sessionOf($this->owner);

    $stop = $this->callSessionApi('POST', $this->path($session, '/stop'), $this->owner);
    $this->assertSame(Response::HTTP_CONFLICT, $stop->getStatusCode());
    $this->assertSame(SessionErrorCode::EXECUTION_NOT_RUNNING, $this->decodeSessionApi($stop)['error_code']);

    // A completed session has nothing to stop either.
    $done = $this->sessionOf($this->owner, SessionStatus::Completed->value);
    $this->assertSame(Response::HTTP_CONFLICT, $this->callSessionApi('POST', $this->path($done, '/stop'), $this->owner)->getStatusCode());

    // A session waiting for input is stopped: 200, idle afterwards.
    $waiting = $this->sessionOf($this->owner, SessionStatus::AwaitingInput->value);
    $stopped = $this->callSessionApi('POST', $this->path($waiting, '/stop'), $this->owner);
    $this->assertSame(Response::HTTP_OK, $stopped->getStatusCode(), (string) $stopped->getContent());
    $this->assertNull($this->decodeSessionApi($stopped)['data']);
    $reloaded = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_session')
      ->loadUnchanged((string) $waiting->id());
    $this->assertInstanceOf(FlowDropSessionInterface::class, $reloaded);
    $this->assertSame(SessionStatus::Idle->value, $reloaded->getStatus());

    $stuck = $this->sessionOf($this->owner, SessionStatus::Running->value);
    $reset = $this->decodeSessionApi($this->callSessionApi('POST', $this->path($stuck, '/reset'), $this->owner));
    $this->assertIsArray($reset['data']);
    $this->assertSame(['session', 'resetCount'], array_keys($reset['data']));
    $this->assertIsArray($reset['data']['session']);
    $this->assertSame(SessionStatus::Idle->value, $reset['data']['session']['status']);
  }

  /**
   * The new routes are not deprecated; the singular turn route is.
   */
  public function testOnlyTheOldTurnRouteIsDeprecated(): void {
    $session = $this->sessionOf($this->owner);

    $new = $this->callSessionApi('GET', $this->path($session), $this->owner);
    $this->assertFalse($new->headers->has('Deprecation'));

    $old = $this->callSessionApi('POST', '/api/flowdrop/session/' . $session->id() . '/turn', $this->owner, '{}');
    $this->assertSame(400, $old->getStatusCode(), 'The old route still answers.');
    $this->assertTrue($old->headers->has('Deprecation'));
  }

}
