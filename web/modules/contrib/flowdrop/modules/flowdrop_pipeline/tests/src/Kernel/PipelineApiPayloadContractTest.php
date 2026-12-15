<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_pipeline\Constants\PausedReason;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Controller\PipelineApiController;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pins the wire shape of every pipeline API endpoint, key by key.
 *
 * The sibling tests in this directory pin *what a field means*
 * (`PipelineNodeStatusKeysTest` for the node-id keying, `PipelineJobStatus
 * SummaryTest` for the vocabulary guard, `PipelineExecutionContextPayloadTest`
 * for the context filter). What none of them pins is the **key set and its
 * spelling** on each endpoint, which is the part fdnpm actually breaks on:
 * `node_statuses` / `job_status_summary` / `execution_data` are snake_case
 * while `createdAt` / `lastExecuted` / `executionCount` / `pendingInterrupt` /
 * `pausedReason` are camelCase, in the same object, deliberately. A
 * well-meaning "let's normalise the casing" refactor renames one of them, no
 * test here goes red, and a consumer in another repo on another release
 * cadence stops reading the field. These tests exist to make that refactor
 * go red.
 *
 * They also cover the two endpoints nothing exercised at all — the
 * workflow-scoped list and the logs route — including their refusal shapes.
 *
 * Covers spec-registry: PIPE-1 (the two routes' envelopes, key sets, the
 * lightweight route's deliberate omissions, 404 for missing and 403 for
 * denied)
 * Covers spec-registry: PIPE-2 (job_status_summary has one shape on every
 * build path, including the no-jobs one)
 * Covers spec-registry: PIPE-9 (`createdAt` is the run's creation stamp, or
 * NULL where none is recorded, on both routes equally — no substitute
 * timestamp on either one — and `lastExecuted` is NULL for a run that never
 * finished, on both routes too)
 * Covers spec-registry: API-7 (the logs route's success arm, which the
 * blanket `catch (\Exception)` backstop had hidden as a permanent 500)
 * Covers spec-registry: API-8 (this door's migrated `error_code`s — all
 * eleven refusals are the shared NOT_FOUND/ACCESS_DENIED/INTERNAL_ERROR
 * reasons; no door-specific code is needed here)
 *
 * @group flowdrop_pipeline
 */
#[Group('flowdrop_pipeline')]
#[RunTestsInSeparateProcesses]
#[CoversClass(PipelineApiController::class)]
class PipelineApiPayloadContractTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * The camelCase keys of the polling payloads. Spelling is the contract.
   */
  private const CAMEL_KEYS = [
    'createdAt',
    'lastExecuted',
    'executionCount',
    'pendingInterrupt',
    'pausedReason',
  ];

  /**
   * The snake_case keys of the polling payloads. Spelling is the contract.
   */
  private const SNAKE_KEYS = [
    'node_statuses',
    'job_status_summary',
    'execution_data',
  ];

  /**
   * The controller under test, built the way the router builds it.
   */
  protected PipelineApiController $controller;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Burn uid 1 (it bypasses access), then run as a user allowed to read
    // pipelines so the controller's access gate passes like it does live.
    $this->createUser();
    $this->setCurrentUser($this->createUser(['view any flowdrop_pipeline']));

    $this->controller = $this->buildController();
  }

  /**
   * Builds the controller the way the router does.
   */
  protected function buildController(): PipelineApiController {
    $controller = $this->container->get('class_resolver')
      ->getInstanceFromDefinition(PipelineApiController::class);
    $this->assertInstanceOf(PipelineApiController::class, $controller);

    return $controller;
  }

  /**
   * Runs a one-node workflow and returns its pipeline id.
   */
  private function runWorkflow(string $id): string {
    $workflow = $this->createStateGraphWorkflow($id, [
      $this->loggerNode('sink', 'ran'),
    ], []);

    return $this->launchAndWait($workflow)->pipelineId;
  }

  /**
   * Asserts the standard success envelope and returns the `data` section.
   *
   * @return array<string, mixed>
   *   The decoded `data` section.
   */
  private function successData(JsonResponse $response): array {
    $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'data'], array_keys($payload));
    $this->assertTrue($payload['success']);

    return $this->assertArrayPathArray($payload, 'data');
  }

  /**
   * Asserts the standard error envelope, including its `error_code` (API-8).
   *
   * Every refusal PipelineApiController emits is coded — this door has no
   * ambiguous or door-specific refusal, only the shared NOT_FOUND /
   * ACCESS_DENIED / INTERNAL_ERROR reasons — so the key set is always the
   * 3-key `{success, error, error_code}` shape.
   */
  private function assertErrorEnvelope(JsonResponse $response, int $status, string $error, string $errorCode): void {
    $this->assertSame($status, $response->getStatusCode(), (string) $response->getContent());
    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'error', 'error_code'], array_keys($payload));
    $this->assertFalse($payload['success']);
    $this->assertSame($error, $payload['error']);
    $this->assertSame($errorCode, $payload['error_code']);
  }

  /**
   * The full payload's key set and its exact casing split.
   *
   * The assertion is on the whole ordered key list rather than on individual
   * `assertArrayHasKey` calls, so an *added* key in the "other" style next to
   * an existing one — the change PIPE-1's note singles out — also fails.
   */
  public function testFullPipelinePayloadKeySetAndCasing(): void {
    $data = $this->successData($this->controller->getPipeline($this->runWorkflow('pipe_full_shape')));

    $this->assertSame([
      'id',
      'name',
      'description',
      'status',
      'createdAt',
      'lastExecuted',
      'executionCount',
      'execution_data',
      'node_statuses',
      'jobs',
      'job_status_summary',
      'timestamp',
    ], array_keys($data));

    // Spelled out again as the two casing families, because that is the claim
    // that is easy to break and hard to notice.
    foreach (['createdAt', 'lastExecuted', 'executionCount'] as $camel) {
      $this->assertArrayHasKey($camel, $data);
      $this->assertArrayNotHasKey(self::toSnake($camel), $data);
    }
    foreach (self::SNAKE_KEYS as $snake) {
      $this->assertArrayHasKey($snake, $data);
      $this->assertArrayNotHasKey(self::toCamel($snake), $data);
    }

    // Types, not just presence.
    $this->assertIsString($data['id']);
    $this->assertIsString($data['status']);
    $this->assertIsString($data['createdAt']);
    $this->assertIsInt($data['executionCount']);
    $this->assertIsString($data['timestamp']);
    $this->assertIsArray($data['jobs']);
    $this->assertIsList($data['jobs']);

    // execution_data's own three-key shape, all snake_case.
    $executionData = $this->assertArrayPathArray($data, 'execution_data');
    $this->assertSame(['input', 'output', 'context'], array_keys($executionData));

    // `executionCount` is the job count, not a rerun counter.
    $this->assertSame(count($data['jobs']), $data['executionCount']);
  }

  /**
   * The lightweight route publishes six keys and omits the jobs payload.
   *
   * The omission is the point of the endpoint (clients poll it sub-second),
   * so it is asserted as an omission, not merely left unmentioned.
   */
  public function testStatusPayloadKeySetAndOmissions(): void {
    $data = $this->successData($this->controller->getPipelineStatus($this->runWorkflow('pipe_status_shape')));

    $this->assertSame([
      'id',
      'status',
      'createdAt',
      'lastExecuted',
      'pendingInterrupt',
      'pausedReason',
    ], array_keys($data));

    foreach (['jobs', 'node_statuses', 'job_status_summary', 'execution_data', 'executionCount', 'name', 'timestamp'] as $absent) {
      $this->assertArrayNotHasKey($absent, $data, 'The lightweight poll omits ' . $absent . '.');
    }

    // Every camelCase key of the contract that this route carries is spelled
    // camelCase here, and its snake_case twin is absent.
    foreach (self::CAMEL_KEYS as $camel) {
      if ($camel === 'executionCount') {
        // Carried by the full route only, asserted absent just above.
        continue;
      }
      $this->assertArrayHasKey($camel, $data);
      $this->assertArrayNotHasKey(self::toSnake($camel), $data);
    }

    $this->assertIsString($data['id']);
    $this->assertSame(PipelineStatus::Completed->value, $data['status']);
    $this->assertIsString($data['createdAt']);
    // A completed run has a `completed` stamp, so lastExecuted is an ISO-8601
    // string here rather than the NULL an in-flight run reports.
    $this->assertIsString($data['lastExecuted']);
    $this->assertNull($data['pendingInterrupt']);
    $this->assertNull($data['pausedReason']);
  }

  /**
   * The `pendingInterrupt` key is a two-key object, and only when stamped.
   *
   * The fixture is `paused`, which is the only state a pending interrupt can
   * be real in — and since FlowDropPipeline::preSave() clears the slot on any
   * terminal status, it is the only state it survives a save in. Stamping one
   * onto the `completed` run this helper produces would assert a payload for a
   * pipeline that can no longer exist.
   */
  public function testPendingInterruptIsAnIdTypeObjectWhenStamped(): void {
    $pipelineId = $this->runWorkflow('pipe_pending_interrupt');

    $pipeline = $this->loadPipeline($pipelineId);
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    $pipeline->setStatus(PipelineStatus::Paused->value);
    $pipeline->setPendingInterruptId('42');
    $pipeline->setPendingInterruptType('confirmation');
    $pipeline->save();

    $data = $this->successData($this->buildController()->getPipelineStatus($pipelineId));
    $pending = $this->assertArrayPathArray($data, 'pendingInterrupt');

    $this->assertSame(['id', 'type'], array_keys($pending));
    $this->assertSame('42', $pending['id']);
    $this->assertSame('confirmation', $pending['type']);

    // The empty string is treated as "none", not as a stamped interrupt —
    // otherwise a cleared field would publish {id: "", type: null}.
    $pipeline = $this->loadPipeline($pipelineId);
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    $pipeline->setPendingInterruptId('');
    $pipeline->save();
    $this->assertNull(
      $this->successData($this->buildController()->getPipelineStatus($pipelineId))['pendingInterrupt'],
    );
  }

  /**
   * The `pausedReason` key is read straight out of the execution context.
   *
   * Clients key their "continue" affordance on status='paused' + this value,
   * so the two travel together and both are asserted.
   */
  public function testPausedReasonIsPublishedFromTheExecutionContext(): void {
    $pipelineId = $this->runWorkflow('pipe_paused_reason');

    $pipeline = $this->loadPipeline($pipelineId);
    $pipeline->setStatus(PipelineStatus::Paused->value);
    $pipeline->setExecutionContext(
      $pipeline->getExecutionContext() + [PausedReason::CONTEXT_KEY => PausedReason::TIME_BUDGET],
    );
    $pipeline->save();

    $data = $this->successData($this->buildController()->getPipelineStatus($pipelineId));
    $this->assertSame(PipelineStatus::Paused->value, $data['status']);
    $this->assertSame(PausedReason::TIME_BUDGET, $data['pausedReason']);
    // A budget pause carries no HITL interrupt — the two are independent.
    $this->assertNull($data['pendingInterrupt']);
  }

  /**
   * The workflow-scoped list: envelope, key set, and one entry per pipeline.
   */
  public function testWorkflowPipelinesListShape(): void {
    $workflow = $this->createStateGraphWorkflow('pipe_list', [
      $this->loggerNode('sink', 'ran'),
    ], []);
    $first = $this->launchAndWait($workflow)->pipelineId;
    $second = $this->launchAndWait($workflow)->pipelineId;

    $workflowId = $workflow->id();
    $this->assertIsString($workflowId);

    $data = $this->successData($this->buildController()->getWorkflowPipelines($workflowId));

    $this->assertSame(['workflow_id', 'workflow_name', 'pipelines', 'count'], array_keys($data));
    $this->assertSame($workflowId, $data['workflow_id']);
    $this->assertSame($workflow->label(), $data['workflow_name']);
    $this->assertSame(2, $data['count']);

    $pipelines = $this->assertArrayPathList($data, 'pipelines');
    $this->assertCount(2, $pipelines);

    $ids = array_map(
      static fn (array $entry): string => is_scalar($entry['id'] ?? NULL) ? (string) $entry['id'] : '',
      $pipelines,
    );
    sort($ids);
    $expected = [$first, $second];
    sort($expected);
    $this->assertSame($expected, $ids);

    // Each entry is the same formatPipelineData() shape the single-pipeline
    // route serves — one builder, so the list cannot drift from the detail.
    foreach ($pipelines as $entry) {
      $this->assertSame([
        'id',
        'name',
        'description',
        'status',
        'createdAt',
        'lastExecuted',
        'executionCount',
        'execution_data',
        'node_statuses',
        'jobs',
        'job_status_summary',
        'timestamp',
      ], array_keys($entry));
    }
  }

  /**
   * The list pages newest first with limit and offset.
   *
   * Without a limit the list is as ever.
   *
   * The Runs list in the editor asks for a page: each entry carries its jobs
   * and data, so the unbounded list is the wrong thing to fetch for a list.
   * The paged entries are the same shape as the unpaged ones.
   */
  public function testWorkflowPipelinesListPages(): void {
    $workflow = $this->createStateGraphWorkflow('pipe_list_page', [
      $this->loggerNode('sink', 'ran'),
    ], []);
    $ids = [];
    for ($i = 0; $i < 3; $i++) {
      $ids[] = $this->launchAndWait($workflow)->pipelineId;
    }
    $workflowId = $workflow->id();
    $this->assertIsString($workflowId);
    $controller = $this->buildController();

    $page = static function (array $data): array {
      $pipelines = $data['pipelines'];
      return array_map(
        static fn (mixed $entry): string => is_array($entry) && is_scalar($entry['id'] ?? NULL) ? (string) $entry['id'] : '',
        is_array($pipelines) ? $pipelines : [],
      );
    };

    $query = static fn (array $parameters): Request => Request::create('/', 'GET', $parameters);
    $first = $this->successData($controller->getWorkflowPipelines($workflowId, $query(['limit' => '2'])));
    $this->assertSame(array_reverse($ids), array_merge($page($first), [$ids[0]]), 'newest first, two of three');
    $this->assertSame(2, $first['count']);

    $second = $this->successData($controller->getWorkflowPipelines($workflowId, $query(['limit' => '2', 'offset' => '2'])));
    $this->assertSame([$ids[0]], $page($second));

    // Malformed paging is ignored: the whole list, as before.
    $all = $this->successData($controller->getWorkflowPipelines($workflowId, $query(['limit' => 'many'])));
    $this->assertCount(3, $page($all));
    $this->assertSame(array_keys($first), array_keys($all));
  }

  /**
   * A workflow with no runs answers 200 with an empty list, not a 404.
   *
   * `count: 0` and `pipelines: []` are a legitimate answer — the editor opens
   * on a never-run workflow constantly.
   */
  public function testWorkflowWithNoPipelinesListsEmpty(): void {
    $workflow = $this->createStateGraphWorkflow('pipe_list_empty', [
      $this->loggerNode('sink', 'ran'),
    ], []);
    $workflowId = $workflow->id();
    $this->assertIsString($workflowId);

    $data = $this->successData($this->controller->getWorkflowPipelines($workflowId));

    $this->assertSame([], $data['pipelines']);
    $this->assertSame(0, $data['count']);
    $this->assertSame($workflowId, $data['workflow_id']);
  }

  /**
   * An unknown workflow is a 404 naming the id, in the error envelope.
   */
  public function testUnknownWorkflowIs404(): void {
    $this->assertErrorEnvelope(
      $this->controller->getWorkflowPipelines('no_such_workflow'),
      Response::HTTP_NOT_FOUND,
      'Workflow with ID no_such_workflow does not exist.',
      ApiErrorCode::NOT_FOUND,
    );
  }

  /**
   * Both pipeline routes answer 404 for a missing id, with the same message.
   */
  public function testUnknownPipelineIs404OnBothRoutes(): void {
    foreach (['getPipeline', 'getPipelineStatus', 'getPipelineLogs'] as $method) {
      $this->assertErrorEnvelope(
        $this->controller->{$method}('99999'),
        Response::HTTP_NOT_FOUND,
        'Pipeline with ID 99999 does not exist.',
        ApiErrorCode::NOT_FOUND,
      );
    }
  }

  /**
   * A denied pipeline is a 403 on every per-pipeline route.
   *
   * 404-before-403 (PIPE-6's accepted F6 trade) is the order for a *missing*
   * id; an existing-but-denied one must not leak its payload.
   */
  public function testDeniedPipelineIs403OnEveryRoute(): void {
    $pipelineId = $this->runWorkflow('pipe_denied');

    // A user with no pipeline permission at all.
    $this->setCurrentUser($this->createUser());
    $controller = $this->buildController();

    foreach (['getPipeline', 'getPipelineStatus', 'getPipelineLogs'] as $method) {
      $this->assertErrorEnvelope(
        $controller->{$method}($pipelineId),
        Response::HTTP_FORBIDDEN,
        'Access denied',
        ApiErrorCode::ACCESS_DENIED,
      );
    }
  }

  /**
   * The summary keeps its single `job_status_summary` shape with no jobs.
   *
   * The all-zero fallback comes from the same `emptyJobsData()` builder as
   * the real read, which is what stops the no-jobs case from publishing a
   * differently-shaped (or absent) summary.
   *
   * Covers spec-registry: PIPE-2 (one summary shape on every build path)
   */
  public function testSummaryKeepsItsShapeForPipelineWithoutJobs(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline');
    $pipeline = $storage->create([
      'label' => 'Jobless',
      'bundle' => 'default',
      'status' => PipelineStatus::Pending->value,
    ]);
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    $pipeline->save();
    $pipelineId = (string) $pipeline->id();

    $data = $this->successData($this->buildController()->getPipeline($pipelineId));

    $this->assertSame([], $data['jobs']);
    $this->assertSame([], $data['node_statuses']);
    $this->assertSame(0, $data['executionCount']);
    $this->assertSame(JobStatus::emptySummary(), $data['job_status_summary']);
    $this->assertSame(0, $this->assertArrayPath($data, 'job_status_summary.total'));
    // `createdAt` mirrors the entity's `created` stamp when one is recorded.
    // This fixture never clears the field, so `created` carries the
    // REQUEST_TIME that CreatedItem::applyDefaultValue() stamps on creation —
    // see testCreatedAtIsNullWhenCreatedIsCleared() for the NULL arm.
    $this->assertIsString($data['createdAt']);
    $created = $pipeline->get('created')->value;
    $this->assertIsNumeric($created);
    $this->assertSame(date('c', (int) $created), $data['createdAt']);

    // `lastExecuted` is NULL for a run that has never completed, and this
    // fixture reaches that arm WITHOUT clearing the field: the pipeline is
    // saved untouched and never finished. That is the whole assertion. The
    // `completed` base field was declared as the `created` field TYPE, whose
    // item class stamps REQUEST_TIME in applyDefaultValue() regardless of the
    // definition's own ->setDefaultValue(NULL), so every unfinished run used
    // to publish its creation time as its finish time. It is a plain
    // `timestamp` now — same int column, no default stamp.
    $this->assertNull($data['lastExecuted'],
      'An unfinished run must not publish a finish time it never had.');
    $this->assertNull(
      $this->successData($this->buildController()->getPipelineStatus($pipelineId))['lastExecuted'],
      'The lightweight poll reports the same NULL as the full payload.',
    );

    // And an explicit stamp is still published, so the NULL above is the
    // absence of a finish rather than the key having gone read-only.
    $pipeline->set('completed', 1735689600);
    $pipeline->save();
    $stamped = $this->successData($this->buildController()->getPipeline($pipelineId));
    $this->assertSame(date('c', 1735689600), $stamped['lastExecuted']);
  }

  /**
   * A cleared `created` publishes NULL as `createdAt`, not a substitute.
   *
   * `created` is stamped with REQUEST_TIME the moment the entity is created
   * (`CreatedItem::applyDefaultValue()`), so reaching the "no stamp"
   * branch means clearing the field explicitly after save, which is what
   * this test does. Before this fix, `formatPipelineData()` papered over a
   * missing stamp with `date('c')` — the request time, indistinguishable
   * from a real creation stamp — while the lightweight status document
   * already published NULL for the same case. PIPE-9 requires the two
   * documents to agree: NULL is NULL on both.
   *
   * Covers spec-registry: PIPE-9
   */
  public function testCreatedAtIsNullWhenCreatedIsCleared(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline');
    $pipeline = $storage->create([
      'label' => 'No creation stamp',
      'bundle' => 'default',
      'status' => PipelineStatus::Pending->value,
    ]);
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    $pipeline->save();

    // Clear the auto-stamp so the entity genuinely carries no `created`
    // value, then save again so the cleared value is what storage reloads.
    $pipeline->set('created', NULL);
    $pipeline->save();
    $pipelineId = (string) $pipeline->id();

    $data = $this->successData($this->buildController()->getPipeline($pipelineId));
    $this->assertNull($data['createdAt']);

    $this->assertNull(
      $this->successData($this->buildController()->getPipelineStatus($pipelineId))['createdAt'],
      'The lightweight poll and the full document report the same NULL.',
    );
  }

  /**
   * The logs route answers its documented shape with an empty list.
   *
   * `buildLogsResponse()` read `$pipeline->get('execution_logs')` and no such
   * field exists — `execution_logs` has no base-field definition and no
   * writer anywhere. `ContentEntityBase::get()` raises
   * `\InvalidArgumentException` for an unknown field, which is an
   * `\Exception`, so the method's own backstop swallowed it and reported
   * every client request as a server error: the 404 and 403 arms were the
   * only ones that ever produced their documented answer.
   *
   * The read is guarded on field existence now, so the success arm is
   * reachable. `logs` is empty and `count` is 0 because no run records logs
   * — the endpoint reports the absence rather than inventing entries — and
   * the guard means a later base-field definition starts publishing rows
   * through the same code with no change here.
   */
  public function testLogsRouteAnswersItsDocumentedShape(): void {
    $pipelineId = $this->runWorkflow('pipe_logs_shape');

    $data = $this->successData($this->controller->getPipelineLogs($pipelineId));

    $this->assertSame(['pipeline_id', 'logs', 'count', 'timestamp'], array_keys($data));
    $this->assertSame($pipelineId, $data['pipeline_id']);
    $this->assertSame([], $data['logs']);
    $this->assertSame(0, $data['count']);
    $this->assertIsString($data['timestamp']);
  }

  /**
   * Converts a camelCase key to its snake_case spelling.
   */
  private static function toSnake(string $key): string {
    return strtolower((string) preg_replace('/([a-z])([A-Z])/', '$1_$2', $key));
  }

  /**
   * Converts a snake_case key to its camelCase spelling.
   */
  private static function toCamel(string $key): string {
    return lcfirst(str_replace('_', '', ucwords($key, '_')));
  }

}
