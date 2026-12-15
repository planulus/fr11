<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop_orchestration\DTO\Snapshot\NodeSnapshot;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_runtime\Controller\Api\SnapshotApiController;
use Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pins the wire shape of the snapshot JSON API.
 *
 * This is a cross-repo contract surface in the sense of API-1 / PIPE-1: a
 * `{success, data}` / `{success, error}` envelope over payloads whose key
 * casing is *not* uniform and must not be normalised in either direction.
 * Two spellings live side by side here and a rename in either would break a
 * consumer with no failing test:
 *
 * - the `list` rows and the `save` / `delete` acknowledgements are
 *   **snake_case** (`entity_id`, `execution_id`, `workflow_id`, `thread_id`,
 *   `node_count`), as is the shared pagination block (`has_more`);
 * - `data.snapshot` is the `WorkflowSnapshot` DTO's own `toArray()`, which is
 *   **camelCase** throughout (`workflowId`, `nodeStates`, `initialInput`,
 *   `iterationCount`, `threadId`, `createdAt`, `updatedAt`).
 *
 * The same endpoint therefore publishes `execution_id` at the envelope level
 * and `executionId` inside the snapshot body. That is deliberate, and asserting
 * both spellings verbatim is the only thing that stops a well-meaning
 * normalisation pass from shipping.
 *
 * Covers spec-registry: API-1 (the shared decoder guards the save door and its
 * 400 is not swallowed).
 * Covers spec-registry: PIPE-1 (the `{success, data}` / `{success, error}`
 * envelope and the 404/403 refusal shapes, applied to this sibling API).
 * Covers spec-registry: SNAP-1 (the two casings one endpoint publishes, and
 * the lenient-in / camelCase-out asymmetry of the save door).
 * Covers spec-registry: SNAP-2 (entity access enforced in the controller,
 * absence answered before denial).
 * Covers spec-registry: API-5 (the third envelope's pagination block).
 * Covers spec-registry: API-6 (the cap, the floor, and the filtered total).
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(SnapshotApiController::class)]
class SnapshotApiPayloadShapeTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * The controller under test, built the way the router builds it.
   */
  protected SnapshotApiController $controller;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Burn uid 1: the superuser bypasses every entity access check, which
    // would make the 403 arms pass vacuously.
    $this->createUser();
    $this->controller = SnapshotApiController::create($this->container);
  }

  /**
   * Builds a well-formed snapshot DTO.
   *
   * @param string $executionId
   *   The execution id.
   * @param string $status
   *   The snapshot status.
   *
   * @return \Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot
   *   The DTO.
   */
  private function snapshotDto(string $executionId, string $status = WorkflowSnapshot::STATUS_COMPLETED): WorkflowSnapshot {
    return new WorkflowSnapshot(
      workflowId: 'wf_snap',
      workflowVersion: '1.0',
      executionId: $executionId,
      status: $status,
      nodeStates: [
        'node.1' => new NodeSnapshot(nodeId: 'node.1', status: 'completed'),
      ],
      initialInput: ['seed' => 'value'],
      threadId: 'thread_' . $executionId,
    );
  }

  /**
   * Persists a snapshot entity owned by the given user id.
   *
   * @param string $executionId
   *   The execution id.
   * @param int $ownerId
   *   The owning user id.
   *
   * @return \Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface
   *   The saved entity.
   */
  private function createSnapshotEntity(string $executionId, int $ownerId): FlowDropWorkflowSnapshotInterface {
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_workflow_snapshot')
      ->create([
        'label' => 'Snapshot ' . $executionId,
        'workflow_id' => 'wf_snap',
        'workflow_version' => '1.0',
        'snapshot_status' => 'completed',
        'execution_id' => $executionId,
        'thread_id' => 'thread_' . $executionId,
        'uid' => $ownerId,
      ]);
    $this->assertInstanceOf(FlowDropWorkflowSnapshotInterface::class, $entity);
    $entity->save();
    return $entity;
  }

  // -------------------------------------------------------------------
  // get().
  // -------------------------------------------------------------------

  /**
   * An unknown execution id is a 404 in the shared error envelope.
   */
  public function testGetUnknownExecutionIdIs404(): void {
    $this->setCurrentUser($this->createUser(['view any flowdrop_workflow_snapshot']));

    $response = $this->controller->get('exec_nope');

    $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'error', 'error_code'], array_keys($payload),
      'The error envelope carries {success, error, error_code} (API-8) — no data key.');
    $this->assertFalse($payload['success']);
    $this->assertSame('Snapshot not found', $payload['error']);
    $this->assertSame(ApiErrorCode::NOT_FOUND, $payload['error_code']);
  }

  /**
   * A foreign snapshot is a 403 for a "view own" holder, not a 404.
   *
   * The existence answer is given before the access answer only for genuinely
   * missing ids; an existing-but-denied snapshot is refused with 403 and
   * nothing about it reaches the body.
   */
  public function testGetForeignSnapshotIsForbidden(): void {
    $owner = $this->createUser(['view own flowdrop_workflow_snapshot']);
    $other = $this->createUser(['view own flowdrop_workflow_snapshot']);
    $this->createSnapshotEntity('exec_owned', (int) $owner->id());

    $this->setCurrentUser($other);
    $response = $this->controller->get('exec_owned');

    $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'error', 'error_code'], array_keys($payload));
    $this->assertFalse($payload['success']);
    $this->assertSame('Access denied', $payload['error']);
    $this->assertSame(ApiErrorCode::ACCESS_DENIED, $payload['error_code']);
    $this->assertStringNotContainsString('wf_snap', (string) $response->getContent(),
      'A denied snapshot leaks nothing about itself — not even its workflow id.');
  }

  /**
   * The snapshot body is the DTO array, camelCase throughout.
   *
   * The key list and its order are the contract: fdnpm and the runtime's own
   * resume path read these spellings verbatim.
   */
  public function testGetPublishesTheCamelCaseSnapshotBody(): void {
    $this->setCurrentUser($this->createUser(['view any flowdrop_workflow_snapshot']));
    $storage = $this->container->get('flowdrop_runtime.entity_snapshot_storage');
    $storage->save($this->snapshotDto('exec_get'));

    $response = $this->controller->get('exec_get');

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'data'], array_keys($payload),
      'The success envelope carries exactly {success, data}.');
    $this->assertTrue($payload['success']);
    $data = $this->assertArrayPathArray($payload, 'data');
    $this->assertSame(['snapshot'], array_keys($data),
      'The payload nests the snapshot under a single `snapshot` key.');

    $snapshot = $this->assertArrayPathArray($payload, 'data.snapshot');
    $this->assertSame([
      'workflowId',
      'workflowVersion',
      'executionId',
      'status',
      'nodeStates',
      'initialInput',
      'messages',
      'iterator',
      'iterationCount',
      'threadId',
      'error',
      'metadata',
      'createdAt',
      'updatedAt',
    ], array_keys($snapshot),
      'The snapshot body is camelCase in full, in the DTO\'s own key order.');

    $this->assertSame('wf_snap', $snapshot['workflowId']);
    $this->assertSame('exec_get', $snapshot['executionId']);
    $this->assertSame('completed', $snapshot['status']);
    $this->assertIsInt($snapshot['iterationCount']);
    $this->assertIsInt($snapshot['createdAt']);
    $this->assertIsInt($snapshot['updatedAt']);
    $this->assertNull($snapshot['error']);

    // nodeStates is a MAP keyed by workflow node id, not a list — the same
    // shape rule PIPE-4 states for `node_statuses`.
    $nodeStates = $this->assertArrayPathArray($payload, 'data.snapshot.nodeStates');
    $this->assertSame(['node.1'], array_keys($nodeStates));

    // No snake_case alias is published alongside any camelCase key.
    foreach (['workflow_id', 'execution_id', 'node_states', 'initial_input', 'thread_id', 'created_at', 'updated_at'] as $absent) {
      $this->assertArrayNotHasKey($absent, $snapshot,
        sprintf('`%s` must not appear next to its camelCase spelling.', $absent));
    }
  }

  /**
   * The in-memory state manager answers before persistent storage.
   *
   * Both sources are consulted in order; the fallback is what makes a
   * snapshot survive the request that wrote it.
   */
  public function testGetFallsBackToPersistentStorage(): void {
    $this->setCurrentUser($this->createUser(['view any flowdrop_workflow_snapshot']));
    $storage = $this->container->get('flowdrop_runtime.entity_snapshot_storage');
    $storage->save($this->snapshotDto('exec_fallback'));

    // A freshly built controller holds a state manager with nothing cached,
    // so this read can only be served by the entity storage fallback.
    $stateManager = $this->container->get('flowdrop_runtime.workflow_state_manager');
    $this->assertNull($stateManager->getSnapshot('exec_fallback'),
      'The in-memory cache is cold, so the fallback branch is the one under test.');

    $response = $this->controller->get('exec_fallback');

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    $this->assertSame('exec_fallback', $this->assertArrayPath($this->getJsonArray($response), 'data.snapshot.executionId'));
  }

  // -------------------------------------------------------------------
  // save().
  // -------------------------------------------------------------------

  /**
   * A valid body creates the entity and acknowledges in snake_case.
   *
   * The acknowledgement is the one place the API answers 201, and its two
   * keys are snake_case even though the body it accepted is camelCase.
   */
  public function testSaveCreatesSnapshotAndAcknowledgesInSnakeCase(): void {
    $this->setCurrentUser($this->createUser(['administer flowdrop_workflow_snapshot']));

    $request = Request::create(
      '/api/flowdrop/snapshot',
      'POST',
      server: ['CONTENT_TYPE' => 'application/json'],
      content: (string) json_encode($this->snapshotDto('exec_saved')->toArray()),
    );

    $response = $this->controller->save($request);

    $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode());
    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'data'], array_keys($payload));
    $this->assertTrue($payload['success']);
    $data = $this->assertArrayPathArray($payload, 'data');
    $this->assertSame(['entity_id', 'execution_id'], array_keys($data),
      'The save acknowledgement is snake_case — the opposite spelling to the body it accepted.');
    $this->assertSame('exec_saved', $data['execution_id']);
    $this->assertNotNull($data['entity_id']);

    // The entity really landed.
    $storage = $this->container->get('flowdrop_runtime.entity_snapshot_storage');
    $this->assertNotNull($storage->loadByExecutionId('exec_saved'));
  }

  /**
   * The snake_case body spelling is accepted too, and normalised on read.
   *
   * `WorkflowSnapshot::fromArray()` reads both spellings, so a caller sending
   * `workflow_id` / `execution_id` is honoured — the tolerance is inbound
   * only, and the read-back is camelCase regardless.
   */
  public function testSaveAcceptsTheSnakeCaseBodySpelling(): void {
    $this->setCurrentUser($this->createUser([
      'administer flowdrop_workflow_snapshot',
      'view any flowdrop_workflow_snapshot',
    ]));

    $request = Request::create(
      '/api/flowdrop/snapshot',
      'POST',
      server: ['CONTENT_TYPE' => 'application/json'],
      content: (string) json_encode([
        'workflow_id' => 'wf_snap',
        'workflow_version' => '1.0',
        'execution_id' => 'exec_snake',
        'status' => 'completed',
        'thread_id' => 'thread_snake',
      ]),
    );

    $this->assertSame(Response::HTTP_CREATED, $this->controller->save($request)->getStatusCode());

    $payload = $this->getJsonArray($this->controller->get('exec_snake'));
    $this->assertSame('exec_snake', $this->assertArrayPath($payload, 'data.snapshot.executionId'));
    $this->assertSame('wf_snap', $this->assertArrayPath($payload, 'data.snapshot.workflowId'));
  }

  /**
   * A body the DTO refuses is a 500 with the generic message, not a leak.
   *
   * `WorkflowSnapshot`'s constructor rejects an out-of-vocabulary status; the
   * controller logs the detail and answers with a fixed string, so the
   * exception text (which quotes the caller's value back) never reaches the
   * response.
   */
  public function testSaveRejectsAnInvalidStatusWithoutEchoingTheException(): void {
    $this->setCurrentUser($this->createUser(['administer flowdrop_workflow_snapshot']));

    $request = Request::create(
      '/api/flowdrop/snapshot',
      'POST',
      server: ['CONTENT_TYPE' => 'application/json'],
      content: (string) json_encode([
        'workflowId' => 'wf_snap',
        'executionId' => 'exec_bad_status',
        'status' => 'not_a_status',
      ]),
    );

    $response = $this->controller->save($request);

    $this->assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'error', 'error_code'], array_keys($payload));
    $this->assertFalse($payload['success']);
    $this->assertSame('Failed to save snapshot', $payload['error']);
    $this->assertSame(ApiErrorCode::INTERNAL_ERROR, $payload['error_code']);
    $this->assertStringNotContainsString('not_a_status', (string) $response->getContent(),
      'The internal exception message must not be echoed to the caller.');
  }

  /**
   * A malformed body is a 400 from the shared decoder, not a 500.
   *
   * This door decodes ahead of its `try`, which is what keeps the decoder's
   * `BadRequestHttpException` from being swallowed by the `catch (\Exception)`
   * backstop — see API-1.
   */
  public function testSaveMalformedBodyIsRefusedByTheSharedDecoder(): void {
    $this->setCurrentUser($this->createUser(['administer flowdrop_workflow_snapshot']));

    $request = Request::create(
      '/api/flowdrop/snapshot',
      'POST',
      server: ['CONTENT_TYPE' => 'application/json'],
      content: '{"executionId": "x"',
    );

    $this->expectExceptionMessage('Request body contains invalid JSON');
    $this->controller->save($request);
  }

  // -------------------------------------------------------------------
  // delete().
  // -------------------------------------------------------------------

  /**
   * An unknown execution id is a 404.
   */
  public function testDeleteUnknownExecutionIdIs404(): void {
    $this->setCurrentUser($this->createUser(['administer flowdrop_workflow_snapshot']));

    $response = $this->controller->delete('exec_nope');

    $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    $payload = $this->getJsonArray($response);
    $this->assertSame('Snapshot not found', $payload['error']);
    $this->assertSame(ApiErrorCode::NOT_FOUND, $payload['error_code']);
  }

  /**
   * A "delete own" holder cannot delete another user's snapshot.
   *
   * The refusal happens before any storage mutation, so the entity survives.
   */
  public function testDeleteForeignSnapshotIsForbiddenAndLeavesItIntact(): void {
    $owner = $this->createUser(['delete own flowdrop_workflow_snapshot']);
    $other = $this->createUser(['delete own flowdrop_workflow_snapshot']);
    $this->createSnapshotEntity('exec_foreign_delete', (int) $owner->id());

    $this->setCurrentUser($other);
    $response = $this->controller->delete('exec_foreign_delete');

    $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    $payload = $this->getJsonArray($response);
    $this->assertSame('Access denied', $payload['error']);
    $this->assertSame(ApiErrorCode::ACCESS_DENIED, $payload['error_code']);

    $storage = $this->container->get('flowdrop_runtime.entity_snapshot_storage');
    $this->assertNotNull($storage->loadByExecutionId('exec_foreign_delete'),
      'A denied delete must not have removed the entity.');
  }

  /**
   * A successful delete acknowledges with a snake_case execution id.
   */
  public function testDeleteAcknowledgementShape(): void {
    $admin = $this->createUser(['administer flowdrop_workflow_snapshot']);
    $this->setCurrentUser($admin);
    $this->createSnapshotEntity('exec_delete_me', (int) $admin->id());

    $response = $this->controller->delete('exec_delete_me');

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'data'], array_keys($payload));
    $data = $this->assertArrayPathArray($payload, 'data');
    $this->assertSame(['message', 'execution_id'], array_keys($data),
      'The delete acknowledgement is {message, execution_id} — snake_case, in that order.');
    $this->assertSame('Snapshot deleted', $data['message']);
    $this->assertSame('exec_delete_me', $data['execution_id']);

    $storage = $this->container->get('flowdrop_runtime.entity_snapshot_storage');
    $this->assertNull($storage->loadByExecutionId('exec_delete_me'));
  }

  // -------------------------------------------------------------------
  // list().
  // -------------------------------------------------------------------

  /**
   * The list row key set is snake_case, as is the pagination block.
   *
   * `has_more` in particular: the shared pagination envelope is snake_case
   * while sibling payloads in this same API are camelCase.
   */
  public function testListRowAndPaginationShape(): void {
    $viewer = $this->createUser(['view any flowdrop_workflow_snapshot']);
    $this->setCurrentUser($viewer);
    $this->container->get('flowdrop_runtime.entity_snapshot_storage')->save($this->snapshotDto('exec_list_one'));

    $response = $this->controller->list(Request::create('/api/flowdrop/snapshots'));

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'data', 'pagination'], array_keys($payload),
      'The paginated envelope carries exactly {success, data, pagination}.');
    $this->assertTrue($payload['success']);

    $rows = $this->assertArrayPathList($payload, 'data');
    $this->assertCount(1, $rows);
    $this->assertSame([
      'entity_id',
      'execution_id',
      'workflow_id',
      'status',
      'thread_id',
      'created',
      'changed',
      'node_count',
    ], array_keys($rows[0]),
      'Every list row key is snake_case, in this fixed order.');
    $this->assertSame('exec_list_one', $rows[0]['execution_id']);
    $this->assertSame('wf_snap', $rows[0]['workflow_id']);
    $this->assertSame('completed', $rows[0]['status']);
    $this->assertSame('thread_exec_list_one', $rows[0]['thread_id']);
    $this->assertIsInt($rows[0]['created']);
    $this->assertIsInt($rows[0]['changed']);
    $this->assertSame(1, $rows[0]['node_count'],
      'node_count counts the snapshot\'s node states, it is not the raw blob.');

    $pagination = $this->assertArrayPathArray($payload, 'pagination');
    $this->assertSame(['total', 'limit', 'offset', 'has_more'], array_keys($pagination),
      'The pagination block is snake_case (`has_more`), unlike the camelCase snapshot body.');
    $this->assertSame(1, $pagination['total']);
    $this->assertSame(50, $pagination['limit'], 'The default page size is 50.');
    $this->assertSame(0, $pagination['offset']);
    $this->assertFalse($pagination['has_more']);
  }

  /**
   * The `limit` query parameter is capped at 100, `offset` floored at 0.
   *
   * Both bounds are published back in the pagination block, so a client that
   * asked for more than the cap can see what it actually got.
   */
  public function testListLimitIsCappedAndOffsetFloored(): void {
    $this->setCurrentUser($this->createUser(['view any flowdrop_workflow_snapshot']));

    $response = $this->controller->list(Request::create('/api/flowdrop/snapshots', 'GET', [
      'limit' => '5000',
      'offset' => '-20',
    ]));

    $pagination = $this->assertArrayPathArray($this->getJsonArray($response), 'pagination');
    $this->assertSame(100, $pagination['limit'], 'limit is capped at 100.');
    $this->assertSame(0, $pagination['offset'], 'A negative offset is floored at 0.');
  }

  /**
   * Every documented filter narrows both the rows and the total.
   *
   * The count query repeats the conditions, so a filtered page whose total
   * still reported the unfiltered count would be a silent paging bug.
   */
  public function testListFiltersNarrowRowsAndTotalTogether(): void {
    $viewer = $this->createUser(['view any flowdrop_workflow_snapshot']);
    $this->setCurrentUser($viewer);
    $storage = $this->container->get('flowdrop_runtime.entity_snapshot_storage');
    $storage->save($this->snapshotDto('exec_done'));
    $storage->save($this->snapshotDto('exec_running', WorkflowSnapshot::STATUS_RUNNING));

    $unfiltered = $this->getJsonArray($this->controller->list(Request::create('/api/flowdrop/snapshots')));
    $this->assertSame(2, $this->assertArrayPath($unfiltered, 'pagination.total'));

    $byStatus = $this->getJsonArray($this->controller->list(
      Request::create('/api/flowdrop/snapshots', 'GET', ['status' => 'running'])
    ));
    $this->assertSame(['exec_running'], array_column($this->assertArrayPathList($byStatus, 'data'), 'execution_id'));
    $this->assertSame(1, $this->assertArrayPath($byStatus, 'pagination.total'),
      'The count query repeats the status filter.');

    $byThread = $this->getJsonArray($this->controller->list(
      Request::create('/api/flowdrop/snapshots', 'GET', ['thread_id' => 'thread_exec_done'])
    ));
    $this->assertSame(['exec_done'], array_column($this->assertArrayPathList($byThread, 'data'), 'execution_id'));
    $this->assertSame(1, $this->assertArrayPath($byThread, 'pagination.total'),
      'The count query repeats the thread filter.');

    $byWorkflow = $this->getJsonArray($this->controller->list(
      Request::create('/api/flowdrop/snapshots', 'GET', ['workflow_id' => 'wf_absent'])
    ));
    $this->assertSame([], $this->assertArrayPathList($byWorkflow, 'data'));
    $this->assertSame(0, $this->assertArrayPath($byWorkflow, 'pagination.total'),
      'The count query repeats the workflow filter.');
  }

  /**
   * The `has_more` flag reports the page-vs-total relation, not fullness.
   */
  public function testListHasMoreReflectsTheRemainingTotal(): void {
    $this->setCurrentUser($this->createUser(['view any flowdrop_workflow_snapshot']));
    $storage = $this->container->get('flowdrop_runtime.entity_snapshot_storage');
    $storage->save($this->snapshotDto('exec_page_a'));
    $storage->save($this->snapshotDto('exec_page_b'));

    $first = $this->getJsonArray($this->controller->list(
      Request::create('/api/flowdrop/snapshots', 'GET', ['limit' => '1'])
    ));
    $this->assertCount(1, $this->assertArrayPathList($first, 'data'));
    $this->assertSame(2, $this->assertArrayPath($first, 'pagination.total'));
    $this->assertTrue($this->assertArrayPath($first, 'pagination.has_more'));

    $second = $this->getJsonArray($this->controller->list(
      Request::create('/api/flowdrop/snapshots', 'GET', ['limit' => '1', 'offset' => '1'])
    ));
    $this->assertCount(1, $this->assertArrayPathList($second, 'data'));
    $this->assertFalse($this->assertArrayPath($second, 'pagination.has_more'));
  }

}
