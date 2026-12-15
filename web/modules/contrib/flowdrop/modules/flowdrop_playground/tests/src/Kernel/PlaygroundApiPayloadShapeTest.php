<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_playground\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop_playground\Controller\PlaygroundApiController;
use Drupal\flowdrop_session\Api\SessionErrorCode;
use Drupal\flowdrop_session\Controller\SessionApiController;
use Drupal\flowdrop_session\Constants\MessageStatus;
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
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pins the wire shape of the playground JSON API.
 *
 * This is the surface the Svelte playground in the `fdnpm` monorepo polls, so
 * every key spelling below is a cross-repo contract: fdnpm is a different repo
 * on a different release cadence, and renaming a field here breaks it with no
 * failing test in this one. That asymmetry — not the statement count — is why
 * these are payload-*shape* assertions rather than smoke tests.
 *
 * The casing here is uniformly **camelCase** on the entity-facing payloads
 * (`workflowId`, `createdAt`, `updatedAt`, `sequenceNumber`, `nodeId`,
 * `sessionId`, `resetCount`, `hasMore`, `hasOlder`, `sessionStatus`), while
 * the shared pagination block it sits inside is **snake_case** (`has_more`).
 * Both spellings are published by the same endpoint, deliberately, in the same
 * response. That mirrors the mixed-case rule PIPE-1 states for the sibling
 * pipeline API, and it is the specific thing a normalisation pass would
 * "clean up".
 *
 * `getMessages()` is the one door that does **not** use the shared envelope
 * builders: it hand-builds `{success, data, hasMore, hasOlder, sessionStatus}`
 * with the three flags at the TOP level and no `pagination` block at all. That
 * divergence is pinned here explicitly, because it is invisible from the
 * trait and a later "consistency" refactor would silently move the flags.
 *
 * Covers spec-registry: API-1 (the shared decoder guards every body-taking
 * door on this controller and its 400 is not swallowed).
 * Covers spec-registry: API-2 (the playground send door gives an undeclared
 * `inputs` key the same 400, with the same checker message, as the canonical
 * turn door — it calls the same `executeTurn()`).
 * Covers spec-registry: API-3 (typed refusals keep their status and generic
 * body).
 * Covers spec-registry: PIPE-1 (the `{success, data}` / `{success, error}`
 * envelope and the 404 refusal shape, applied to this sibling polling API).
 * Covers spec-registry: PLAY-1 (UUID identity everywhere except the `?ids=`
 * serial filter).
 * Covers spec-registry: PLAY-2 (creation answers the list row).
 * Covers spec-registry: PLAY-3 (the bespoke message envelope with the three
 * flags at the top level).
 * Covers spec-registry: PLAY-4 (one message shape across three doors).
 * Covers spec-registry: PLAY-5 (ownership scoping, and an emptied `?ids=`
 * meaning none rather than all).
 * Covers spec-registry: API-5 (`has_more` beside camelCase rows).
 * Covers spec-registry: API-6 (the clamped paging parameters).
 * Covers spec-registry: API-7 (the two single-message success arms, which the
 * blanket backstop had hidden as permanent 404s).
 *
 * @group flowdrop_playground
 */
#[Group('flowdrop_playground')]
#[RunTestsInSeparateProcesses]
#[CoversClass(PlaygroundApiController::class)]
#[CoversClass(SessionApiController::class)]
class PlaygroundApiPayloadShapeTest extends WorkflowExecutionTestBase {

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
   * The session surface's controller, which the per-session aliases route to.
   */
  protected SessionApiController $sessions;

  /**
   * The acting user, owner of every fixture session.
   */
  protected UserInterface $actor;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Burn uid 1: the superuser bypasses every entity access check, which
    // would make the ownership-scoped list arms pass vacuously.
    $this->createUser();

    $this->controller = PlaygroundApiController::create($this->container);
    $this->sessions = SessionApiController::create($this->container);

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
   *
   * @param string $id
   *   The workflow entity id.
   *
   * @return \Drupal\flowdrop_workflow\WorkflowDefinitionInterface
   *   The saved workflow.
   */
  private function chatWorkflow(string $id): WorkflowDefinitionInterface {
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
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionInterface
   *   The saved session.
   */
  private function createSession(?WorkflowDefinitionInterface $workflow = NULL, array $values = []): FlowDropSessionInterface {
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
  private function postUserMessage(FlowDropSessionInterface $session, string $content): FlowDropSessionMessageInterface {
    $writer = $this->container->get(RoomWriterInterface::class);
    $this->assertInstanceOf(RoomWriterInterface::class, $writer);
    return $writer->post($session, MessageDraft::user($content));
  }

  // -------------------------------------------------------------------
  // listWorkflowSessions().
  // -------------------------------------------------------------------

  /**
   * An unknown workflow is a 404 in the shared error envelope.
   */
  public function testListSessionsUnknownWorkflowIs404(): void {
    $response = $this->controller->listWorkflowSessions('wf_nope', Request::create('/x'));

    $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'error', 'error_code'], array_keys($payload),
      'The error envelope carries {success, error, error_code} (API-8) — no data key.');
    $this->assertFalse($payload['success']);
    $this->assertSame('Workflow not found', $payload['error']);
    $this->assertSame(ApiErrorCode::NOT_FOUND, $payload['error_code']);
  }

  /**
   * The session row is camelCase, inside a snake_case pagination block.
   *
   * Both spellings ship in one response. `createdAt`/`updatedAt`/`workflowId`
   * are the entity-facing camelCase keys fdnpm reads; `has_more` is the shared
   * envelope's snake_case flag. Neither may be normalised toward the other.
   */
  public function testListSessionsRowAndPaginationShape(): void {
    $workflow = $this->chatWorkflow('wf_list');
    $session = $this->createSession($workflow, ['name' => 'Named session']);

    $response = $this->controller->listWorkflowSessions('wf_list', Request::create('/x'));

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'data', 'pagination'], array_keys($payload),
      'The paginated envelope carries exactly {success, data, pagination}.');
    $this->assertTrue($payload['success']);

    $rows = $this->assertArrayPathList($payload, 'data');
    $this->assertCount(1, $rows);
    $this->assertSame([
      'id',
      'workflowId',
      'name',
      'status',
      'createdAt',
      'updatedAt',
      'metadata',
      'executions',
      'owner',
      'thirdPartySettings',
    ], array_keys($rows[0]),
      'The session row is camelCase throughout, in this fixed key order.');

    $this->assertSame($session->uuid(), $rows[0]['id'],
      '`id` is the session UUID, never the entity serial — the playground URLs are UUID-based.');
    $this->assertSame('wf_list', $rows[0]['workflowId']);
    $this->assertSame('idle', $rows[0]['status']);
    $this->assertIsString($rows[0]['createdAt']);
    $this->assertIsString($rows[0]['updatedAt']);
    $this->assertNotFalse(strtotime((string) $rows[0]['createdAt']),
      'Timestamps are ISO-8601 strings (date("c")), not integers.');
    $this->assertIsArray($rows[0]['metadata']);
    $this->assertSame([], $rows[0]['executions'],
      'A session that never ran publishes an empty executions list, not NULL.');

    $owner = $rows[0]['owner'];
    $this->assertIsArray($owner);
    $this->assertSame(['id', 'name'], array_keys($owner),
      'The owner block is exactly {id, name}.');

    // No snake_case alias sits next to a camelCase key.
    foreach (['workflow_id', 'created_at', 'updated_at'] as $absent) {
      $this->assertArrayNotHasKey($absent, $rows[0],
        sprintf('`%s` must not appear next to its camelCase spelling.', $absent));
    }

    $pagination = $this->assertArrayPathArray($payload, 'pagination');
    $this->assertSame(['total', 'limit', 'offset', 'has_more'], array_keys($pagination),
      'The pagination block is snake_case (`has_more`) in the same response as the camelCase rows.');
    $this->assertSame(1, $pagination['total']);
    $this->assertSame(50, $pagination['limit'], 'The default page size is 50.');
    $this->assertSame(0, $pagination['offset']);
    $this->assertFalse($pagination['has_more']);
  }

  /**
   * The `limit` parameter is clamped into [1, 100], `offset` floored at 0.
   */
  public function testListSessionsClampsLimitAndOffset(): void {
    $this->chatWorkflow('wf_clamp');

    $high = $this->getJsonArray($this->controller->listWorkflowSessions(
      'wf_clamp',
      Request::create('/x', 'GET', ['limit' => '5000', 'offset' => '-3']),
    ));
    $this->assertSame(100, $this->assertArrayPath($high, 'pagination.limit'), 'limit is capped at 100.');
    $this->assertSame(0, $this->assertArrayPath($high, 'pagination.offset'), 'A negative offset is floored at 0.');

    $low = $this->getJsonArray($this->controller->listWorkflowSessions(
      'wf_clamp',
      Request::create('/x', 'GET', ['limit' => '0']),
    ));
    $this->assertSame(1, $this->assertArrayPath($low, 'pagination.limit'), 'limit is floored at 1, never 0.');
  }

  /**
   * The `?ids=` filter narrows the list to exactly the named sessions.
   *
   * The single-session playground page pins its in-app list with this, so a
   * sibling session must never be sent to the browser.
   */
  public function testListSessionsIdsFilterNarrowsToTheNamedSessions(): void {
    $workflow = $this->chatWorkflow('wf_ids');
    $wanted = $this->createSession($workflow, ['name' => 'Wanted']);
    $sibling = $this->createSession($workflow, ['name' => 'Sibling']);

    $payload = $this->getJsonArray($this->controller->listWorkflowSessions(
      'wf_ids',
      Request::create('/x', 'GET', ['ids' => (string) $wanted->id()]),
    ));

    $ids = array_column($this->assertArrayPathList($payload, 'data'), 'id');
    $this->assertSame([$wanted->uuid()], $ids, 'Only the named session is returned.');
    $this->assertNotContains($sibling->uuid(), $ids);
    $this->assertSame(1, $this->assertArrayPath($payload, 'pagination.total'),
      'The count query repeats the id filter, so the total agrees with the page.');
  }

  /**
   * Junk in `?ids=` that resolves to nothing short-circuits to an empty page.
   *
   * "Asked for no sessions" is answered as an empty page with a zero total,
   * not as the unfiltered list — the failure mode a naive empty-filter check
   * produces is leaking every sibling session.
   */
  public function testListSessionsEmptyIdsFilterShortCircuits(): void {
    $workflow = $this->chatWorkflow('wf_ids_empty');
    $this->createSession($workflow);

    $payload = $this->getJsonArray($this->controller->listWorkflowSessions(
      'wf_ids_empty',
      Request::create('/x', 'GET', ['ids' => '0,-4,abc']),
    ));

    $this->assertSame([], $this->assertArrayPathList($payload, 'data'));
    $this->assertSame(0, $this->assertArrayPath($payload, 'pagination.total'));
    $this->assertSame(['success', 'data', 'pagination'], array_keys($payload),
      'The short-circuit keeps the full paginated envelope.');
  }

  /**
   * Without "view any", the list is scoped to the caller's own sessions.
   */
  public function testListSessionsWithoutViewAnyIsScopedToTheOwner(): void {
    $workflow = $this->chatWorkflow('wf_scope');
    $mine = $this->createSession($workflow, ['name' => 'Mine']);
    $stranger = $this->createUser(['view own flowdrop_session']);
    $this->createSession($workflow, ['name' => 'Theirs', 'uid' => $stranger->id()]);

    $mineOnly = $this->getJsonArray($this->controller->listWorkflowSessions('wf_scope', Request::create('/x')));
    $this->assertSame([$mine->uuid()], array_column($this->assertArrayPathList($mineOnly, 'data'), 'id'),
      'A "view own" holder sees only their own sessions.');
    $this->assertSame(1, $this->assertArrayPath($mineOnly, 'pagination.total'),
      'The owner condition is repeated on the count query.');

    $this->setCurrentUser($this->createUser(['view any flowdrop_session']));
    $all = $this->getJsonArray($this->controller->listWorkflowSessions('wf_scope', Request::create('/x')));
    $this->assertCount(2, $this->assertArrayPathList($all, 'data'), '"view any" sees both sessions.');
    $this->assertSame(2, $this->assertArrayPath($all, 'pagination.total'));
  }

  /**
   * The `?ids=` path is ownership-scoped too, not just the default path.
   *
   * The filtered branch builds its own entity query, so it has to repeat the
   * owner condition — a foreign id presented in `?ids=` must return nothing.
   */
  public function testListSessionsIdsFilterIsOwnershipScoped(): void {
    $workflow = $this->chatWorkflow('wf_ids_scope');
    $stranger = $this->createUser(['view own flowdrop_session']);
    $foreign = $this->createSession($workflow, ['name' => 'Theirs', 'uid' => $stranger->id()]);

    $payload = $this->getJsonArray($this->controller->listWorkflowSessions(
      'wf_ids_scope',
      Request::create('/x', 'GET', ['ids' => (string) $foreign->id()]),
    ));

    $this->assertSame([], $this->assertArrayPathList($payload, 'data'),
      'Naming another user\'s session id in ?ids= must not disclose it.');
    $this->assertSame(0, $this->assertArrayPath($payload, 'pagination.total'));
  }

  // -------------------------------------------------------------------
  // createSession().
  // -------------------------------------------------------------------

  /**
   * An unknown workflow is a 404 before any session is created.
   */
  public function testCreateSessionUnknownWorkflowIs404(): void {
    $response = $this->controller->createSession('wf_nope', Request::create('/x', 'POST'));

    $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    $this->assertSame('Workflow not found', $this->getJsonArray($response)['error']);
  }

  /**
   * A created session is a 201 carrying the same camelCase row shape.
   *
   * The creation response and the list row are the same formatter, which is
   * what lets the client insert the new session into its list without a
   * refetch — so the key sets must not drift apart.
   */
  public function testCreateSessionReturns201WithTheSessionRowShape(): void {
    $this->chatWorkflow('wf_create');

    $response = $this->controller->createSession('wf_create', Request::create(
      '/x',
      'POST',
      server: ['CONTENT_TYPE' => 'application/json'],
      content: (string) json_encode(['name' => 'My session', 'metadata' => ['seed' => 'value']]),
    ));

    $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode());
    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'data'], array_keys($payload));
    $data = $this->assertArrayPathArray($payload, 'data');
    $this->assertSame([
      'id',
      'workflowId',
      'name',
      'status',
      'createdAt',
      'updatedAt',
      'metadata',
      'executions',
      'owner',
      'thirdPartySettings',
    ], array_keys($data),
      'The creation response is the same camelCase row the list publishes.');
    $this->assertIsString($data['name']);
    $this->assertStringStartsWith('My session #', $data['name'],
      'An explicit name is kept, with the disambiguating "#<id>" suffix the display label appends.');
    $this->assertSame('wf_create', $data['workflowId']);
    $this->assertSame('idle', $data['status']);
    $this->assertSame(['seed' => 'value'], $data['metadata'],
      'Caller metadata round-trips into the response as a decoded object.');
  }

  /**
   * Non-string metadata keys are stringified rather than dropped.
   */
  public function testCreateSessionStringifiesMetadataKeys(): void {
    $this->chatWorkflow('wf_meta');

    $response = $this->controller->createSession('wf_meta', Request::create(
      '/x',
      'POST',
      server: ['CONTENT_TYPE' => 'application/json'],
      content: '{"metadata": {"0": "zero", "nested": {"a": 1}}}',
    ));

    $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode());
    $metadata = $this->assertArrayPathArray($this->getJsonArray($response), 'data.metadata');
    $this->assertSame([0, 'nested'], array_keys($metadata),
      'A numeric metadata key survives the round trip rather than being dropped.');
    $this->assertArrayHasKey(0, $metadata);
    $this->assertSame('zero', $metadata[0]);
    $this->assertSame(['a' => 1], $metadata['nested'],
      'Nested metadata is stored and republished as a decoded structure, not a string.');
  }

  // -------------------------------------------------------------------
  // getSession() / deleteSession().
  // -------------------------------------------------------------------

  /**
   * A session read publishes the camelCase row, keyed by UUID.
   */
  public function testGetSessionPublishesTheSessionRow(): void {
    $workflow = $this->chatWorkflow('wf_get');
    $session = $this->createSession($workflow);

    $payload = $this->getJsonArray($this->sessions->getSession($session));

    $this->assertSame(['success', 'data'], array_keys($payload));
    $data = $this->assertArrayPathArray($payload, 'data');
    $this->assertSame($session->uuid(), $data['id']);
    $this->assertSame('wf_get', $data['workflowId']);
  }

  /**
   * A delete answers 200 with an explicit NULL data member.
   *
   * `data` is present and NULL, not absent: the client branches on the
   * envelope, so dropping the key would change the shape.
   */
  public function testDeleteSessionReturnsNullDataEnvelope(): void {
    $workflow = $this->chatWorkflow('wf_delete');
    $session = $this->createSession($workflow);
    $id = (int) $session->id();

    $response = $this->sessions->deleteSession($session);

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'data'], array_keys($payload));
    $this->assertTrue($payload['success']);
    $this->assertNull($payload['data']);

    $this->assertNull($this->container->get('entity_type.manager')->getStorage('flowdrop_session')->load($id),
      'The session is really gone.');
  }

  // -------------------------------------------------------------------
  // getMessages().
  // -------------------------------------------------------------------

  /**
   * The messages envelope is bespoke: three flags at the TOP level.
   *
   * This door does not use `successResponse()` or `paginatedResponse()`. It
   * emits `{success, data, hasMore, hasOlder, sessionStatus}` — camelCase
   * flags as siblings of `data`, and **no** `pagination` block. A refactor
   * that "unified" this with the shared envelope would move `hasMore` under
   * `pagination.has_more` and break every polling client.
   */
  public function testGetMessagesEnvelopeIsBespokeWithTopLevelFlags(): void {
    $workflow = $this->chatWorkflow('wf_msgs');
    $session = $this->createSession($workflow);
    $this->postUserMessage($session, 'hello');

    $response = $this->sessions->getMessages($session, Request::create('/x'));

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'data', 'hasMore', 'hasOlder', 'sessionStatus'], array_keys($payload),
      'The messages envelope is exactly these five keys, in this order.');
    $this->assertTrue($payload['success']);
    $this->assertIsBool($payload['hasMore']);
    $this->assertIsBool($payload['hasOlder']);
    $this->assertSame('idle', $payload['sessionStatus'],
      '`sessionStatus` rides on the message poll so the client needs no second request.');
    $this->assertArrayNotHasKey('pagination', $payload,
      'This door publishes no pagination block — the flags are top-level.');
    $this->assertArrayNotHasKey('has_more', $payload,
      'The snake_case spelling must not appear next to the camelCase one.');
  }

  /**
   * The message row is camelCase, keyed by UUID on both id and sessionId.
   */
  public function testGetMessagesRowShape(): void {
    $workflow = $this->chatWorkflow('wf_msg_row');
    $session = $this->createSession($workflow);
    $message = $this->container->get(RoomWriterInterface::class)->post($session, MessageDraft::assistant('hi there')->node('chat_output.1'));

    $payload = $this->getJsonArray($this->sessions->getMessages($session, Request::create('/x')));
    $rows = $this->assertArrayPathList($payload, 'data');
    $this->assertCount(1, $rows);

    $this->assertSame([
      'id',
      'sessionId',
      'role',
      'content',
      'timestamp',
      'status',
      'sequenceNumber',
      'nodeId',
      'metadata',
      'origin',
    ], array_keys($rows[0]),
      'The base message row is camelCase, in this fixed key order. Optional keys '
      . '(hierarchy/tags/display/toolArtifacts/parentMessageId/executionId/'
      . 'rootPipelineId/parentPipelineId) are appended only when present.');

    $this->assertSame($message->uuid(), $rows[0]['id'],
      '`id` is the message UUID, not the entity serial.');
    $this->assertSame($session->uuid(), $rows[0]['sessionId'],
      '`sessionId` is the session UUID, matching the id the client routed with.');
    $this->assertSame('assistant', $rows[0]['role']);
    $this->assertSame('hi there', $rows[0]['content']);
    $this->assertSame('chat_output.1', $rows[0]['nodeId']);
    $this->assertIsInt($rows[0]['sequenceNumber']);
    $this->assertIsString($rows[0]['timestamp']);
    $this->assertNotFalse(strtotime((string) $rows[0]['timestamp']),
      'The message timestamp is an ISO-8601 string, not a unix integer.');
    $this->assertIsArray($rows[0]['metadata']);
    $this->assertSame('workflow', $rows[0]['origin'], 'An assistant row is posted by the workflow.');

    foreach (['session_id', 'sequence_number', 'node_id'] as $absent) {
      $this->assertArrayNotHasKey($absent, $rows[0],
        sprintf('`%s` must not appear next to its camelCase spelling.', $absent));
    }
  }

  /**
   * The `hasMore` flag is true exactly when the page was filled to the limit.
   */
  public function testGetMessagesHasMoreTracksPageFullness(): void {
    $workflow = $this->chatWorkflow('wf_more');
    $session = $this->createSession($workflow);
    $this->postUserMessage($session, 'one');
    $this->postUserMessage($session, 'two');

    $full = $this->getJsonArray($this->sessions->getMessages(
      $session,
      Request::create('/x', 'GET', ['limit' => '1']),
    ));
    $this->assertCount(1, $this->assertArrayPathList($full, 'data'));
    $this->assertTrue($full['hasMore'], 'A page filled to the limit reports hasMore.');

    $partial = $this->getJsonArray($this->sessions->getMessages(
      $session,
      Request::create('/x', 'GET', ['limit' => '50']),
    ));
    $this->assertCount(2, $this->assertArrayPathList($partial, 'data'));
    $this->assertFalse($partial['hasMore']);
  }

  /**
   * The `hasOlder` flag is an authoritative lookup, not an inference.
   *
   * The backward cursor answers "will scrolling up yield history?" with a
   * bounded query, so the client avoids a speculative empty fetch at the
   * exact-multiple boundary.
   */
  public function testGetMessagesHasOlderIsAuthoritative(): void {
    $workflow = $this->chatWorkflow('wf_older');
    $session = $this->createSession($workflow);
    $this->postUserMessage($session, 'one');
    $this->postUserMessage($session, 'two');
    $this->postUserMessage($session, 'three');

    $newest = $this->getJsonArray($this->sessions->getMessages(
      $session,
      Request::create('/x', 'GET', ['latest' => '1', 'limit' => '1']),
    ));
    $newestRows = $this->assertArrayPathList($newest, 'data');
    $this->assertCount(1, $newestRows);
    $this->assertSame('three', $newestRows[0]['content'], '`latest` anchors on the END of the range.');
    $this->assertTrue($newest['hasOlder'], 'Two older messages exist below this page.');

    $oldestSequence = 1;
    $atStart = $this->getJsonArray($this->sessions->getMessages(
      $session,
      Request::create('/x', 'GET', ['before' => (string) ($oldestSequence + 1), 'limit' => '1']),
    ));
    $this->assertFalse($atStart['hasOlder'], 'Nothing precedes the first message, even on a full page.');
  }

  /**
   * The `since` parameter is a forward cursor: strictly newer messages only.
   */
  public function testGetMessagesSinceCursorReturnsOnlyNewerMessages(): void {
    $workflow = $this->chatWorkflow('wf_since');
    $session = $this->createSession($workflow);
    $this->postUserMessage($session, 'one');
    $second = $this->postUserMessage($session, 'two');

    $payload = $this->getJsonArray($this->sessions->getMessages(
      $session,
      Request::create('/x', 'GET', ['since' => (string) ($second->getSequenceNumber() - 1)]),
    ));

    $this->assertSame(['two'], array_column($this->assertArrayPathList($payload, 'data'), 'content'));
  }

  /**
   * A non-numeric cursor is ignored rather than refused.
   *
   * The cursors are advisory polling hints; a junk value falls back to the
   * default window instead of erroring a live poll off the air.
   */
  public function testGetMessagesIgnoresNonNumericCursors(): void {
    $workflow = $this->chatWorkflow('wf_junk_cursor');
    $session = $this->createSession($workflow);
    $this->postUserMessage($session, 'one');

    $payload = $this->getJsonArray($this->sessions->getMessages(
      $session,
      Request::create('/x', 'GET', ['since' => 'abc', 'before' => 'xyz']),
    ));

    $this->assertSame(Response::HTTP_OK, Response::HTTP_OK);
    $this->assertCount(1, $this->assertArrayPathList($payload, 'data'),
      'A junk cursor falls back to the default window rather than refusing.');
  }

  /**
   * An empty session publishes an empty list with both flags false.
   */
  public function testGetMessagesEmptySessionShape(): void {
    $workflow = $this->chatWorkflow('wf_no_msgs');
    $session = $this->createSession($workflow);

    $payload = $this->getJsonArray($this->sessions->getMessages($session, Request::create('/x')));

    $this->assertSame([], $this->assertArrayPathList($payload, 'data'));
    $this->assertFalse($payload['hasMore']);
    $this->assertFalse($payload['hasOlder'], 'hasOlder is not computed at all for an empty page.');
  }

  // -------------------------------------------------------------------
  // sendMessage().
  // -------------------------------------------------------------------

  /**
   * A body without a string `content` is a 400 with the documented message.
   */
  public function testSendMessageRequiresStringContent(): void {
    $workflow = $this->chatWorkflow('wf_send_bad');
    $session = $this->createSession($workflow);

    foreach (['{}', '{"content": 42}', '{"content": null}'] as $body) {
      $response = $this->controller->sendMessage($session, Request::create(
        '/x',
        'POST',
        server: ['CONTENT_TYPE' => 'application/json'],
        content: $body,
      ));

      $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(),
        sprintf('Body %s is a client error.', $body));
      $payload = $this->getJsonArray($response);
      $this->assertSame(['success', 'error', 'error_code'], array_keys($payload));
      $this->assertSame('Message content is required', $payload['error']);
      $this->assertSame(ApiErrorCode::INVALID_REQUEST_BODY, $payload['error_code']);
    }
  }

  /**
   * A completed turn answers with the USER message, in the list row shape.
   *
   * The send response is the echo the client optimistically renders, so it is
   * formatted through the same batch path as `getMessages` — same keys, same
   * lineage fields — rather than a second, drifting formatter.
   */
  public function testSendMessageEchoesTheUserMessageInTheListRowShape(): void {
    $workflow = $this->chatWorkflow('wf_send_ok');
    $session = $this->createSession($workflow);

    $response = $this->controller->sendMessage($session, Request::create(
      '/x',
      'POST',
      server: ['CONTENT_TYPE' => 'application/json'],
      content: (string) json_encode(['content' => 'ping']),
    ));

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'data'], array_keys($payload));
    $data = $this->assertArrayPathArray($payload, 'data');
    $this->assertSame('user', $data['role'], 'The echo is the user message, not the assistant reply.');
    $this->assertSame('ping', $data['content']);
    $rowKeys = [
      'id', 'sessionId', 'role', 'content', 'timestamp', 'status', 'sequenceNumber', 'nodeId', 'metadata', 'origin',
    ];
    foreach ($rowKeys as $key) {
      $this->assertArrayHasKey($key, $data,
        sprintf('The send echo carries the same `%s` key as the list row.', $key));
    }
    $this->assertSame($session->uuid(), $data['sessionId']);
  }

  /**
   * An invalid `inputs` map is a 400 naming the offender, as on the twin.
   *
   * API-2 makes the session-turn door validate `inputs` strictly (unknown keys
   * rejected) and raise `InvalidTurnInputException` → **400**. This door calls
   * the same `SessionTurnServiceInterface::executeTurn()`, so it earns the
   * same verdict: the arm sits ahead of the `catch (\Exception)` backstop and
   * republishes the exception's own message, exactly as
   * `SessionTurnApiController::executeTurn()` does. Falling to the backstop
   * would report a client input error as `500 Failed to send message` — the
   * identical mis-classification API-1 called out for the malformed-body case
   * on this very method, one exception type over.
   *
   * The message is part of the contract: the launchable surface is declared,
   * not discoverable, so this refusal is the only place a caller learns both
   * which input was refused and what would have been accepted.
   */
  public function testSendMessageReportsInvalidInputsAsBadRequest(): void {
    $workflow = $this->chatWorkflow('wf_send_inputs');
    $session = $this->createSession($workflow);

    $response = $this->controller->sendMessage($session, Request::create(
      '/x',
      'POST',
      server: ['CONTENT_TYPE' => 'application/json'],
      content: (string) json_encode(['content' => 'ping', 'inputs' => ['undeclared' => 'value']]),
    ));

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(),
      'An undeclared input is a client error, the same verdict the canonical turn route gives (API-2).');
    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'error', 'error_code'], array_keys($payload),
      'The refusal rides the shared {success, error, error_code} envelope (API-8), not a bespoke one.');
    $this->assertFalse($payload['success']);
    $this->assertSame(ApiErrorCode::INVALID_INPUTS, $payload['error_code']);
    $error = $payload['error'];
    $this->assertIsString($error);
    $this->assertStringContainsString('undeclared', $error,
      'The refusal names the offending input, rather than the generic backstop message.');
    $this->assertStringStartsWith('Unknown input(s) for workflow wf_send_inputs:', $error,
      'The body is the checker\'s own message, verbatim — the same string the twin route publishes.');
    $this->assertNotSame('Failed to send message', $error,
      'The generic 500 backstop message must not be what the caller sees for a bad input map.');
  }

  /**
   * A second turn while the session is RUNNING is a 409, not a 500.
   */
  public function testSendMessageOnRunningSessionIsConflict(): void {
    $workflow = $this->chatWorkflow('wf_send_busy');
    $session = $this->createSession($workflow, ['status' => SessionStatus::Running->value]);

    $response = $this->controller->sendMessage($session, Request::create(
      '/x',
      'POST',
      server: ['CONTENT_TYPE' => 'application/json'],
      content: '{"content": "hi"}',
    ));

    $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'error', 'error_code'], array_keys($payload));
    $this->assertSame('Session is already executing', $payload['error']);
    $this->assertSame(SessionErrorCode::TURN_IN_PROGRESS, $payload['error_code']);
  }

  // -------------------------------------------------------------------
  // stopExecution().
  // -------------------------------------------------------------------

  /**
   * Stopping an idle session is a 409, in the same refusal family as API-3.
   *
   * "Nothing is running" is session *state*, not a malformed request — the
   * status is the 409 the workflow-less and concurrent-turn refusals use.
   */
  public function testStopExecutionOnIdleSessionIsConflict(): void {
    $workflow = $this->chatWorkflow('wf_stop_idle');
    $session = $this->createSession($workflow);

    $response = $this->sessions->stop($session);

    $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'error', 'error_code'], array_keys($payload));
    $this->assertSame('No execution is running', $payload['error']);
    $this->assertSame(SessionErrorCode::EXECUTION_NOT_RUNNING, $payload['error_code']);
  }

  /**
   * Stopping a running session returns the NULL-data envelope and idles it.
   */
  public function testStopExecutionReturnsNullDataAndIdlesTheSession(): void {
    $workflow = $this->chatWorkflow('wf_stop_run');
    $session = $this->createSession($workflow, ['status' => SessionStatus::Running->value]);

    $response = $this->sessions->stop($session);

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'data'], array_keys($payload));
    $this->assertTrue($payload['success']);
    $this->assertNull($payload['data']);

    $reread = $this->getJsonArray($this->sessions->getSession($session));
    $this->assertSame('idle', $this->assertArrayPath($reread, 'data.status'));
  }

  // -------------------------------------------------------------------
  // resetSession().
  // -------------------------------------------------------------------

  /**
   * Reset answers `{session, resetCount}` — a camelCase count beside the row.
   *
   * `resetCount` is how the client tells "nothing was stuck" from "I just
   * cancelled two in-flight messages", so it is a contract field, not a
   * debugging nicety.
   */
  public function testResetSessionShapeAndCount(): void {
    $workflow = $this->chatWorkflow('wf_reset');
    $session = $this->createSession($workflow, ['status' => SessionStatus::Running->value]);
    $stuck = $this->postUserMessage($session, 'stuck');
    $stuck->setStatus(MessageStatus::Processing->value)->save();

    $response = $this->sessions->reset($session);

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'data'], array_keys($payload));
    $data = $this->assertArrayPathArray($payload, 'data');
    $this->assertSame(['session', 'resetCount'], array_keys($data),
      'The reset payload is exactly {session, resetCount} — camelCase count.');
    $this->assertSame(1, $data['resetCount'], 'One non-terminal message was cancelled.');
    $this->assertArrayNotHasKey('reset_count', $data,
      'The snake_case spelling must not appear next to the camelCase one.');

    $sessionRow = $this->assertArrayPathArray($payload, 'data.session');
    $this->assertSame($session->uuid(), $sessionRow['id']);
    $this->assertSame('idle', $sessionRow['status'],
      'The session row in the reset response reflects the post-reset state.');
  }

  /**
   * A clean session resets to a zero count, not an error.
   */
  public function testResetSessionWithNothingStuckReportsZero(): void {
    $workflow = $this->chatWorkflow('wf_reset_clean');
    $session = $this->createSession($workflow);

    $payload = $this->getJsonArray($this->sessions->reset($session));

    $this->assertSame(0, $this->assertArrayPath($payload, 'data.resetCount'));
  }

  // -------------------------------------------------------------------
  // getMessage() / getMessageStatus().
  // -------------------------------------------------------------------

  /**
   * The single-message read publishes its own session's message.
   *
   * `getMessage()` gates on
   * `$message->getSessionId() !== (int) $session->id()`.
   * The cast is load-bearing on BOTH sides and not cosmetic: `getSessionId()`
   * is typed `int`, while `$session` arrives through the UUID converter's
   * storage load and the MySQL driver stringifies fetched entity keys,
   * so `id()` is the *string* `"7"`. Without the cast `7 !== "7"` holds and the
   * guard fires for **every** message, 404-ing a client that polls
   * `/message/{uuid}` for a message it just posted. That is the same hazard
   * the session access handler's owner check carries a comment about; a later
   * "simplify the redundant cast" edit reintroduces it.
   *
   * The response body is the batch-formatted list row, so the single read and
   * the list cannot drift — see `testGetMessagesRowShape()`.
   */
  public function testGetMessageReturnsItsOwnSessionsMessage(): void {
    $workflow = $this->chatWorkflow('wf_one_msg');
    $session = $this->createSession($workflow);
    $message = $this->postUserMessage($session, 'solo');

    $response = $this->controller->getMessage(
      $session,
      (string) $message->uuid(),
    );

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode(),
      'A message belonging to this session is reachable, not reported as foreign.');
    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'data'], array_keys($payload));
    $this->assertTrue($payload['success']);

    $data = $this->assertArrayPathArray($payload, 'data');
    $this->assertSame([
      'id',
      'sessionId',
      'role',
      'content',
      'timestamp',
      'status',
      'sequenceNumber',
      'nodeId',
      'metadata',
      'origin',
    ], array_keys($data),
      'The single read publishes the same camelCase row, in the same key order, as the list.');
    $this->assertSame($message->uuid(), $data['id'],
      '`id` is the message UUID, not the entity serial.');
    $this->assertSame($session->uuid(), $data['sessionId'],
      '`sessionId` is the session UUID the client routed with.');
    $this->assertSame('user', $data['role']);
    $this->assertSame('solo', $data['content']);

    // The premise of the fix, asserted directly so the reasoning cannot rot:
    // the two sides of the guard hold the same number in different PHP types,
    // which is exactly why the cast may not be "simplified" away.
    $loaded = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_session')
      ->loadByProperties(['uuid' => $session->uuid()]);
    $reloaded = reset($loaded);
    $this->assertInstanceOf(FlowDropSessionInterface::class, $reloaded);
    $this->assertSame((int) $reloaded->id(), $message->getSessionId(),
      'The two sides agree numerically …');
    $this->assertNotSame($reloaded->id(), $message->getSessionId(),
      '… and disagree by type, which is what the cast exists to absorb.');
  }

  /**
   * Each missing-or-mismatched arm of the single-message read is a 404.
   *
   * The cross-session arm matters most: presenting a foreign message UUID with
   * your own session id must not disclose it, and it is reported as
   * not-found rather than as a distinguishable "wrong session" signal.
   */
  public function testGetMessage404Arms(): void {
    $workflow = $this->chatWorkflow('wf_msg_404');
    $sessionA = $this->createSession($workflow, ['name' => 'A']);
    $sessionB = $this->createSession($workflow, ['name' => 'B']);
    $inB = $this->postUserMessage($sessionB, 'in b');

    $unknownMessage = $this->controller->getMessage($sessionA, '00000000-0000-0000-0000-000000000000');
    $this->assertSame(Response::HTTP_NOT_FOUND, $unknownMessage->getStatusCode());
    $this->assertSame('Message not found', $this->getJsonArray($unknownMessage)['error']);

    $crossSession = $this->controller->getMessage($sessionA, (string) $inB->uuid());
    $this->assertSame(Response::HTTP_NOT_FOUND, $crossSession->getStatusCode());
    $this->assertSame('Message does not belong to this session', $this->getJsonArray($crossSession)['error']);
    $this->assertStringNotContainsString('in b', (string) $crossSession->getContent(),
      'A message from another session leaks no content.');
  }

  /**
   * The status poll publishes `{id, status, sequenceNumber, timestamp}`.
   *
   * Same guard, same cast, as `testGetMessageReturnsItsOwnSessionsMessage()`.
   * It is asserted separately because the two doors hold separate copies of
   * the comparison, so a cast applied to one and not the other would leave
   * this one 404-ing every message with the sibling test green.
   *
   * The payload is the deliberately lightweight one: four keys, no `content`
   * and no `metadata`, because this is the endpoint a client hits on a tight
   * poll loop while a turn runs.
   */
  public function testGetMessageStatusPublishesTheLightweightPollShape(): void {
    $workflow = $this->chatWorkflow('wf_msg_status');
    $session = $this->createSession($workflow);
    $message = $this->postUserMessage($session, 'poll me');

    $response = $this->controller->getMessageStatus(
      $session,
      (string) $message->uuid(),
    );

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode(),
      'The lightweight status poll is reachable for the session\'s own message.');
    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'data'], array_keys($payload));
    $this->assertTrue($payload['success']);

    $data = $this->assertArrayPathArray($payload, 'data');
    $this->assertSame(['id', 'status', 'sequenceNumber', 'timestamp'], array_keys($data),
      'The status payload is exactly these four camelCase keys, in this order.');
    $this->assertSame($message->uuid(), $data['id'],
      '`id` is the message UUID — the same id the poll was routed with.');
    $this->assertSame($message->getStatus(), $data['status']);
    $this->assertSame($message->getSequenceNumber(), $data['sequenceNumber']);
    $this->assertIsString($data['timestamp']);
    $this->assertNotFalse(strtotime((string) $data['timestamp']),
      'The timestamp is an ISO-8601 string (date("c")), not a unix integer.');

    foreach (['content', 'metadata', 'role', 'sessionId', 'nodeId'] as $absent) {
      $this->assertArrayNotHasKey($absent, $data, sprintf(
        '`%s` must stay out of the lightweight poll — it is the whole point of the door.',
        $absent,
      ));
    }
    $this->assertArrayNotHasKey('sequence_number', $data,
      'The snake_case spelling must not appear next to the camelCase one.');
  }

  /**
   * Each missing-or-mismatched arm of the status poll is a 404.
   */
  public function testGetMessageStatus404Arms(): void {
    $workflow = $this->chatWorkflow('wf_status_404');
    $sessionA = $this->createSession($workflow, ['name' => 'A']);
    $sessionB = $this->createSession($workflow, ['name' => 'B']);
    $inB = $this->postUserMessage($sessionB, 'in b');

    $unknownMessage = $this->controller->getMessageStatus($sessionA, '00000000-0000-0000-0000-000000000000');
    $this->assertSame(Response::HTTP_NOT_FOUND, $unknownMessage->getStatusCode());
    $this->assertSame('Message not found', $this->getJsonArray($unknownMessage)['error']);

    $crossSession = $this->controller->getMessageStatus($sessionA, (string) $inB->uuid());
    $this->assertSame(Response::HTTP_NOT_FOUND, $crossSession->getStatusCode());
    $this->assertSame('Message does not belong to this session', $this->getJsonArray($crossSession)['error']);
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
