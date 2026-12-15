<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Kernel;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_job\Constants\Permissions;
use Drupal\flowdrop_pipeline\Constants\Permissions as PipelinePermissions;
use Drupal\flowdrop_pipeline\Controller\PipelineJobApiController;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pins the JSON payload shapes of the pipeline-scoped job endpoints.
 *
 * These two endpoints (`/api/flowdrop/pipeline/{id}/jobs` and
 * `.../job-status`) and the coverage below moved here from
 * `flowdrop_job`'s `JobApiControllerPayloadShapeTest` when the routes moved
 * into the module that owns the pipeline entity. The paths, the envelopes
 * and the `{error, message}` error shape are unchanged; the route names and
 * the owning module are not part of the contract.
 *
 * `CLAUDE.md` names the pipeline API's JSON payloads "a snake_case polling
 * contract consumed by fdnpm ... not internal state to freely reshape", and
 * `getPipelineJobStatus()` builds `status_summary` from the exact same
 * `JobStatus::emptySummary()` builder `PipelineApiController` uses for
 * `job_status_summary` (PIPE-2). A field rename here breaks fdnpm silently,
 * in a consumer that lives in a different repo with a different release
 * cadence.
 *
 * Covers spec-registry: PIPE-2 (job_status_summary/status_summary share one
 * shape, one counter per JobStatus case)
 * Covers spec-registry: PIPE-3 (the vocabulary guard covers the summary only;
 * a raw per-node status is unguarded)
 * Covers spec-registry: PIPE-5 (a pipeline's jobs are the ones its own
 * `job_id` reference field names, not whatever carries a metadata stamp)
 * Covers spec-registry: PIPE-6 (pipeline access is enforced at the route with
 * its cacheability intact; a missing pipeline is `allowed()`, never
 * `neutral()`, so the documented 404 survives)
 * Covers spec-registry: PIPE-7 (the `jobs[]` entries are the shared
 * formatter's key set, in its order)
 * Covers spec-registry: API-8 (every refusal on this door — the returned 404
 * and 500, the route's 403 rendered by the subscriber — is exactly
 * `{error, message, error_code}`)
 *
 * @group flowdrop_pipeline
 */
#[Group('flowdrop_pipeline')]
#[RunTestsInSeparateProcesses]
class PipelineJobApiPayloadShapeTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * The controller under test.
   */
  protected PipelineJobApiController $controller;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Burn uid 1 (bypasses access), then run as a user with the endpoints'
    // required permissions so behaviour matches a real request. The pipeline
    // permission is part of that baseline: the endpoints are pipeline-scoped
    // and their route access callback resolves `$pipeline->access('view')`,
    // so a caller holding only the job permission is refused (PIPE-5) —
    // which is what
    // `testDeniedPipelineIsRefusedOnBothListEndpointsWithoutLeaking` covers
    // by dropping back to the `own` tier.
    $this->createUser();
    $this->setCurrentUser($this->createUser([
      Permissions::VIEW_ANY,
      PipelinePermissions::VIEW_ANY,
    ]));

    $controller = $this->container->get('class_resolver')
      ->getInstanceFromDefinition(PipelineJobApiController::class);
    $this->assertInstanceOf(PipelineJobApiController::class, $controller);
    $this->controller = $controller;
  }

  /**
   * Narrows a mixed decoded-JSON value to an array, asserting the shape.
   *
   * @return array<array-key, mixed>
   *   The same value, narrowed.
   */
  private function arr(mixed $value): array {
    $this->assertIsArray($value);
    return $value;
  }

  /**
   * Narrows a mixed decoded-JSON scalar to a string, asserting the type.
   *
   * Accepts int/float/string, matching JSON's scalar id representations.
   */
  private function str(mixed $value): string {
    if (!is_scalar($value)) {
      $this->fail('Value is not a JSON scalar.');
    }
    return (string) $value;
  }

  /**
   * The exact keys `job_status_summary`/`status_summary` must share.
   *
   * @return string[]
   *   'total' followed by every JobStatus value.
   */
  protected function expectedSummaryKeys(): array {
    return array_merge(['total'], array_map(
      static fn (JobStatus $status): string => $status->value,
      JobStatus::cases(),
    ));
  }

  /**
   * Launches a one-node StateGraph workflow and returns its pipeline id.
   */
  protected function launchPipeline(string $id): string {
    $workflow = $this->createStateGraphWorkflow($id, [
      $this->loggerNode('sink', 'ran'),
    ], []);

    return $this->launchAndWait($workflow)->pipelineId;
  }

  /**
   * Stamps `metadata.pipeline_id` onto every job of a pipeline and saves it.
   *
   * `JobGenerationService` never writes this key, so no real job carries it.
   * The endpoints no longer depend on it — they resolve jobs from the
   * pipeline's own `job_id` reference field, the same source
   * `PipelineApiController` reads — but an externally stamped value is still
   * honoured as the reported `pipeline_id`. This helper exercises that
   * supplementary path; `testRealPipelineJobsAreResolvedFromThePipeline`
   * below covers the unstamped production case.
   */
  protected function stampPipelineIdMetadata(string $pipelineId): void {
    $pipeline = $this->loadPipeline($pipelineId);
    foreach ($pipeline->getJobs() as $job) {
      $job->setMetadataValue('pipeline_id', $pipelineId);
      $job->save();
    }
  }

  /**
   * The exact key set `JobPayloadFormatter::format()` produces for one job.
   *
   * The union shape (plan D3): the pipeline-scoped list gained
   * `execution_time_us` from the sibling implementation it now shares, and
   * the pipeline API's own `jobs[]` gained `priority` and `pipeline_id` from
   * this one. Strictly additive — no key was removed or renamed.
   *
   * @return string[]
   *   The expected snake_case job keys, in produced order.
   */
  protected function expectedJobKeys(): array {
    return [
      'id', 'label', 'status', 'priority', 'node_id', 'pipeline_id',
      'created_at', 'started', 'completed', 'execution_time_us',
      'retry_count', 'max_retries', 'error_message', 'input_data',
      'output_data', 'metadata', 'timestamp',
    ];
  }

  /**
   * The jobs-list endpoint returns the envelope plus one formatted job.
   *
   * Covers spec-registry: PIPE-7
   */
  public function testGetPipelineJobsReturnsTheEnvelopeAndJobShape(): void {
    $pipelineId = $this->launchPipeline('job_api_jobs');
    $this->stampPipelineIdMetadata($pipelineId);
    $pipeline = $this->loadPipeline($pipelineId);
    $jobs = $pipeline->getJobs();
    $this->assertNotEmpty($jobs, 'The launch produced jobs to list.');

    $response = $this->controller->getPipelineJobs($pipelineId);
    $this->assertSame(200, $response->getStatusCode());
    $data = $this->getJsonArray($response);

    $this->assertSame(
      ['pipeline_id', 'pipeline_name', 'jobs', 'count'],
      array_keys($data),
    );
    $this->assertSame($pipelineId, $data['pipeline_id']);
    $this->assertInstanceOf(EntityInterface::class, $pipeline);
    $this->assertSame($pipeline->label(), $data['pipeline_name']);
    $count = $data['count'];
    $this->assertSame(count($jobs), $count);
    $jobsList = $this->arr($data['jobs']);
    $this->assertCount(is_int($count) ? $count : 0, $jobsList);

    $job = $this->arr($jobsList[0]);
    $this->assertSame($this->expectedJobKeys(), array_keys($job));
    $this->assertSame($pipelineId, $job['pipeline_id']);
    $this->assertIsString($job['node_id']);
    $this->assertIsArray($job['input_data']);
    $this->assertIsArray($job['output_data']);
    $this->assertIsArray($job['metadata']);
  }

  /**
   * A real, unstamped pipeline's jobs are visible to both list endpoints.
   *
   * Nothing in `JobGenerationService` (the only production job creator) ever
   * writes `metadata.pipeline_id` — the pipeline holds a reference to its
   * jobs, not the other way round. While both endpoints matched SOLELY on
   * that metadata key they reported zero jobs for every real pipeline, in a
   * contract fdnpm consumes from another repo. They now resolve jobs from
   * the pipeline's `job_id` reference field, the same source
   * `PipelineApiController` reads, so a freshly launched pipeline reports
   * its real jobs with no stamping involved.
   *
   * Covers spec-registry: PIPE-5
   */
  public function testRealPipelineJobsAreResolvedFromThePipeline(): void {
    $pipelineId = $this->launchPipeline('job_api_no_metadata_stamp');
    $pipeline = $this->loadPipeline($pipelineId);
    $jobs = $pipeline->getJobs();
    $this->assertNotEmpty($jobs, 'The launch produced real jobs.');

    $jobsData = $this->getJsonArray($this->controller->getPipelineJobs($pipelineId));
    $this->assertSame(count($jobs), $jobsData['count']);
    $this->assertCount(count($jobs), $this->arr($jobsData['jobs']));

    // The reported `pipeline_id` is resolved even though no job carries the
    // metadata key.
    $job = $this->arr($this->arr($jobsData['jobs'])[0]);
    $this->assertSame($pipelineId, $job['pipeline_id']);

    $statusData = $this->getJsonArray($this->controller->getPipelineJobStatus($pipelineId));
    $this->assertSame(count($jobs), $this->arr($statusData['status_summary'])['total']);
    $this->assertNotEmpty($statusData['node_statuses']);
  }

  /**
   * Jobs of an unrelated pipeline never leak into another's payload.
   *
   * The old whole-table scan was filtered by a metadata key; the reference
   * field replaces it, so this pins that the replacement is still scoped.
   *
   * Covers spec-registry: PIPE-5
   */
  public function testJobsOfAnotherPipelineAreNotIncluded(): void {
    $mine = $this->launchPipeline('job_api_scoping_mine');
    $theirs = $this->launchPipeline('job_api_scoping_theirs');
    $this->assertNotSame($mine, $theirs);

    $theirJobIds = array_map(
      static fn ($job): string => (string) $job->id(),
      $this->loadPipeline($theirs)->getJobs(),
    );
    $this->assertNotEmpty($theirJobIds);

    $data = $this->getJsonArray($this->controller->getPipelineJobs($mine));
    foreach ($this->arr($data['jobs']) as $job) {
      $this->assertNotContains($this->str($this->arr($job)['id']), $theirJobIds);
      $this->assertSame($mine, $this->arr($job)['pipeline_id']);
    }
  }

  /**
   * The `_custom_access` callback the two moved routes must both declare.
   */
  protected const ACCESS_CALLBACK = '\Drupal\flowdrop_pipeline\Controller\PipelineJobApiController::accessPipelineJobs';

  /**
   * The `_permission` requirement the two moved routes must both declare.
   *
   * `+` is OR, and `view any flowdrop_job` is one of the alternatives — a
   * caller holding only that permission clears `_permission` outright. The
   * entity check in `_custom_access` is the only thing standing between them
   * and a foreign pipeline's `pipeline_name`/`status_summary`.
   */
  protected const ROUTE_PERMISSION = 'view own flowdrop_pipeline+view any flowdrop_pipeline+view any flowdrop_job+administer flowdrop';

  /**
   * Asserts one moved route is wired, at the router, to the access callback.
   *
   * Calling `accessPipelineJobs()` as a method proves the callback denies; it
   * proves nothing about the route being connected to it. Everything here
   * goes through the route provider and `AccessManager` instead, so deleting
   * the `_custom_access:` line from `flowdrop_pipeline.routing.yml` fails the
   * test rather than silently opening the endpoint to every holder of
   * `view any flowdrop_job`.
   *
   * @param string $routeName
   *   The route to check.
   * @param string $path
   *   The path it must still answer on — the fdnpm-facing contract.
   * @param string $pipelineId
   *   A real pipeline the denied tiers do not own.
   */
  protected function assertRouteIsGatedByTheAccessCallback(string $routeName, string $path, string $pipelineId): void {
    $this->container->get('router.builder')->rebuild();

    $route = $this->container->get('router.route_provider')->getRouteByName($routeName);
    $this->assertSame($path, $route->getPath(), 'The fdnpm-facing path is unchanged.');
    $this->assertSame(self::ACCESS_CALLBACK, $route->getRequirement('_custom_access'));
    $this->assertSame(self::ROUTE_PERMISSION, $route->getRequirement('_permission'));

    $accessManager = $this->container->get('access_manager');
    $parameters = ['pipeline_id' => $pipelineId];

    // A caller who may view any job but only their OWN pipelines. The
    // ownership tier resolves through `AccessResult::allowedIf($is_owner)`,
    // which is neutral — not forbidden — for a non-owner. `AccessManager`
    // ANDs the route's checks and refuses anything short of `isAllowed()`,
    // so neutral is the refusal here.
    $ownTier = $this->createUser([Permissions::VIEW_ANY, PipelinePermissions::VIEW_OWN]);
    $denied = $accessManager->checkNamedRoute($routeName, $parameters, $ownTier, TRUE);
    $this->assertInstanceOf(AccessResultInterface::class, $denied);
    $this->assertFalse(
      $denied->isAllowed(),
      sprintf('%s must refuse a pipeline the caller does not own.', $routeName),
    );

    // A caller with the job permission and no pipeline authority at all
    // clears `_permission` and is stopped only by the entity check.
    $jobOnly = $this->createUser([Permissions::VIEW_ANY]);
    $forbidden = $accessManager->checkNamedRoute($routeName, $parameters, $jobOnly, TRUE);
    $this->assertInstanceOf(AccessResultInterface::class, $forbidden);
    $this->assertTrue(
      $forbidden->isForbidden(),
      sprintf('%s must forbid a caller holding only "view any flowdrop_job".', $routeName),
    );

    // And the route is not simply denying everyone: the view-any tier passes.
    $viewer = $this->createUser([Permissions::VIEW_ANY, PipelinePermissions::VIEW_ANY]);
    $allowed = $accessManager->checkNamedRoute($routeName, $parameters, $viewer, TRUE);
    $this->assertInstanceOf(AccessResultInterface::class, $allowed);
    $this->assertTrue(
      $allowed->isAllowed(),
      sprintf('%s must still serve a caller who may view any pipeline.', $routeName),
    );
  }

  /**
   * GETs one of the endpoints over the real HTTP kernel as the current user.
   *
   * `_format=json` keeps refusals on the JSON exception path instead of the
   * HTML 403 page.
   */
  protected function endpointRequest(string $path): Response {
    return $this->container->get('http_kernel')->handle(
      Request::create($path . '?_format=json', 'GET'),
    );
  }

  /**
   * Asserts a refusal carried none of the pipeline's data with it.
   *
   * The three keys are the ones the old `flowdrop_job`-side test asserted
   * absent before the routes moved: the job list, the status summary and the
   * pipeline's label. A denial that still leaked any of them would be no
   * denial at all.
   */
  protected function assertNoPipelinePayloadLeaked(Response $response, string $pipelineLabel): void {
    $body = (string) $response->getContent();
    $decoded = json_decode($body, TRUE);
    if (is_array($decoded)) {
      $this->assertArrayNotHasKey('jobs', $decoded);
      $this->assertArrayNotHasKey('status_summary', $decoded);
      $this->assertArrayNotHasKey('pipeline_name', $decoded);
      $this->assertArrayNotHasKey('node_statuses', $decoded);
    }
    $this->assertStringNotContainsString('status_summary', $body);
    $this->assertStringNotContainsString('pipeline_name', $body);
    $this->assertStringNotContainsString($pipelineLabel, $body);
  }

  /**
   * The jobs route is gated by the access callback at the router, not by hand.
   *
   * Covers spec-registry: PIPE-6
   */
  public function testPipelineJobsRouteIsWiredToTheAccessCallback(): void {
    $pipelineId = $this->launchPipeline('job_api_jobs_route_wiring');
    $this->assertRouteIsGatedByTheAccessCallback(
      'flowdrop_pipeline.api.pipeline_jobs',
      '/api/flowdrop/pipeline/{pipeline_id}/jobs',
      $pipelineId,
    );
  }

  /**
   * The job-status route is gated by the same callback at the router.
   *
   * Covers spec-registry: PIPE-6
   */
  public function testPipelineJobStatusRouteIsWiredToTheAccessCallback(): void {
    $pipelineId = $this->launchPipeline('job_api_status_route_wiring');
    $this->assertRouteIsGatedByTheAccessCallback(
      'flowdrop_pipeline.api.pipeline_job_status',
      '/api/flowdrop/pipeline/{pipeline_id}/job-status',
      $pipelineId,
    );
  }

  /**
   * A pipeline the caller may not view is refused at the route, not served.
   *
   * `view any flowdrop_job` gates the route, but it is not authority over a
   * pipeline — the pipeline entity carries its own ownership-based access,
   * which `PipelineApiController::getPipeline()` has always enforced per
   * entity. While these endpoints matched jobs on a metadata key nothing
   * writes they returned an empty list regardless, so the missing check was
   * inert; resolving jobs from the pipeline's reference field made it a way
   * to read another owner's run.
   *
   * The refusal now happens in the shared `_custom_access` callback rather
   * than in a hand-rolled 403 body, so nothing about the pipeline — not its
   * jobs, not its `status_summary`, not its label — is ever assembled: the
   * controller is not reached at all. The callback returns the entity's own
   * `AccessResultInterface` verbatim, so the cacheability that a bool cast
   * used to discard reaches the render cache.
   *
   * Covers spec-registry: PIPE-6
   */
  public function testDeniedPipelineIsRefusedOnBothListEndpointsWithoutLeaking(): void {
    $pipelineId = $this->launchPipeline('job_api_denied_pipeline');
    $pipeline = $this->loadPipeline($pipelineId);
    $this->assertNotEmpty($pipeline->getJobs());
    $this->assertInstanceOf(EntityInterface::class, $pipeline);
    $label = (string) $pipeline->label();

    // A user who may view any job but only their OWN pipelines — and this
    // pipeline is not theirs.
    $ownTier = $this->createUser([
      Permissions::VIEW_ANY,
      PipelinePermissions::VIEW_OWN,
    ]);
    $this->setCurrentUser($ownTier);

    $result = $this->controller->accessPipelineJobs($ownTier, $pipelineId);
    $this->assertInstanceOf(AccessResult::class, $result);
    // The ownership tier resolves through `AccessResult::allowedIf($is_owner)`,
    // which is neutral — not forbidden — for a non-owner. `AccessManager`
    // ANDs the route's checks and refuses anything short of `isAllowed()`,
    // so neutral is the refusal here; asserting `isAllowed()` is what the
    // router actually acts on.
    $this->assertFalse($result->isAllowed(), 'A foreign pipeline is refused at the route.');

    // F1: the cacheability the old bool cast threw away is propagated.
    $this->assertContains('user.permissions', $result->getCacheContexts());
    $this->assertContains('user', $result->getCacheContexts());
    $this->assertContains('flowdrop_pipeline:' . $pipelineId, $result->getCacheTags());

    // Both endpoints, over the real HTTP kernel: refused, and nothing about
    // the pipeline rides along with the refusal. The controller is never
    // reached, so no payload is assembled in the first place — these are the
    // no-leak assertions the pre-move `flowdrop_job` test made per endpoint.
    $this->container->get('router.builder')->rebuild();
    foreach ([
      '/api/flowdrop/pipeline/' . $pipelineId . '/jobs',
      '/api/flowdrop/pipeline/' . $pipelineId . '/job-status',
    ] as $path) {
      $response = $this->endpointRequest($path);
      $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode(), $path);
      $this->assertNoPipelinePayloadLeaked($response, $label);
    }

    // A caller with no pipeline authority at all is forbidden outright.
    $noPipelineAuthority = $this->createUser([Permissions::VIEW_ANY]);
    $this->setCurrentUser($noPipelineAuthority);
    $forbidden = $this->controller->accessPipelineJobs($noPipelineAuthority, $pipelineId);
    $this->assertTrue($forbidden->isForbidden());
    $this->assertInstanceOf(AccessResult::class, $forbidden);
    $this->assertContains('user.permissions', $forbidden->getCacheContexts());

    foreach ([
      '/api/flowdrop/pipeline/' . $pipelineId . '/jobs',
      '/api/flowdrop/pipeline/' . $pipelineId . '/job-status',
    ] as $path) {
      $response = $this->endpointRequest($path);
      $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode(), $path);
      $this->assertNoPipelinePayloadLeaked($response, $label);
    }
  }

  /**
   * A pipeline id that does not exist yields the documented 404 shape.
   *
   * F6: the access callback deliberately allows a missing pipeline through
   * so the controller answers 404 rather than the router answering 403.
   *
   * Covers spec-registry: PIPE-6
   * Covers spec-registry: API-8
   */
  public function testGetPipelineJobsUnknownPipelineIs404(): void {
    $account = $this->container->get('current_user');
    $this->assertInstanceOf(AccountInterface::class, $account);
    $access = $this->controller->accessPipelineJobs($account, 'does-not-exist');
    $this->assertTrue($access->isAllowed(), 'A missing pipeline is not gated at the route.');

    $this->assertRefusal(
      $this->controller->getPipelineJobs('does-not-exist'),
      Response::HTTP_NOT_FOUND,
      'Pipeline not found',
      'Pipeline with ID does-not-exist does not exist.',
      ApiErrorCode::NOT_FOUND,
    );
  }

  /**
   * The status summary shares PipelineApiController's exact shape and keys.
   *
   * Covers spec-registry: PIPE-2
   */
  public function testGetPipelineJobStatusSummaryShape(): void {
    $pipelineId = $this->launchPipeline('job_api_status_summary');
    $this->stampPipelineIdMetadata($pipelineId);
    $pipeline = $this->loadPipeline($pipelineId);
    $jobs = $pipeline->getJobs();
    $this->assertNotEmpty($jobs);

    $response = $this->controller->getPipelineJobStatus($pipelineId);
    $this->assertSame(200, $response->getStatusCode());
    $data = $this->getJsonArray($response);

    $this->assertSame(
      ['pipeline_id', 'pipeline_name', 'status_summary', 'node_statuses', 'timestamp'],
      array_keys($data),
    );
    $statusSummary = $this->arr($data['status_summary']);
    $this->assertSame($this->expectedSummaryKeys(), array_keys($statusSummary));
    $this->assertSame(count($jobs), $statusSummary['total']);

    foreach ($statusSummary as $count) {
      $this->assertIsInt($count);
    }

    // One node_statuses entry per distinct node id, with the documented
    // per-node keys.
    $nodeStatuses = $this->arr($data['node_statuses']);
    $nodeEntry = $this->arr(reset($nodeStatuses));
    $this->assertSame(
      ['status', 'job_id', 'started', 'completed', 'error_message', 'retry_count', 'executions'],
      array_keys($nodeEntry),
    );
  }

  /**
   * The "pipeline vanished" fallback still emits the documented 404 shape.
   *
   * Covers spec-registry: API-8
   */
  public function testGetPipelineJobStatusUnknownPipelineIs404(): void {
    $this->assertRefusal(
      $this->controller->getPipelineJobStatus('does-not-exist'),
      Response::HTTP_NOT_FOUND,
      'Pipeline not found',
      'Pipeline with ID does-not-exist does not exist.',
      ApiErrorCode::NOT_FOUND,
    );
  }

  /**
   * A missing pipeline reaches the wire as the coded 404 on both endpoints.
   *
   * Over the real HTTP kernel, so what is pinned is what a client receives:
   * the route lets a missing pipeline through (PIPE-6's F6 trade) and the
   * controller's own body is served untouched — the subscriber never sees
   * it, because nothing was thrown.
   *
   * Covers spec-registry: API-8
   */
  public function testUnknownPipelineReachesTheWireAsNotFound(): void {
    $this->container->get('router.builder')->rebuild();
    foreach (['jobs', 'job-status'] as $endpoint) {
      $this->assertRefusal(
        $this->endpointRequest('/api/flowdrop/pipeline/does-not-exist/' . $endpoint),
        Response::HTTP_NOT_FOUND,
        'Pipeline not found',
        'Pipeline with ID does-not-exist does not exist.',
        ApiErrorCode::NOT_FOUND,
      );
    }
  }

  /**
   * A denied pipeline reaches the wire as the coded 403 on both endpoints.
   *
   * The refusal is thrown at the route (`accessPipelineJobs()`), so the body
   * is `FlowDropApiExceptionSubscriber`'s, with the pipeline-path message the
   * endpoints' removed `accessDeniedResponse()` helper used to send — the
   * same `{error, message}` envelope this door returns, plus the code.
   *
   * Covers spec-registry: API-8
   */
  public function testDeniedPipelineReachesTheWireAsAccessDenied(): void {
    $pipelineId = $this->launchPipeline('job_api_denied_wire');
    $this->setCurrentUser($this->createUser([
      Permissions::VIEW_ANY,
      PipelinePermissions::VIEW_OWN,
    ]));

    $this->container->get('router.builder')->rebuild();
    foreach (['jobs', 'job-status'] as $endpoint) {
      $this->assertRefusal(
        $this->endpointRequest('/api/flowdrop/pipeline/' . $pipelineId . '/' . $endpoint),
        Response::HTTP_FORBIDDEN,
        'Access denied',
        'You do not have permission to view this pipeline.',
        ApiErrorCode::ACCESS_DENIED,
      );
    }
  }

  /**
   * An unexpected failure is the opaque, coded 500 on both endpoints.
   *
   * The storage is swapped for one that throws, which is the only way to
   * reach the backstop: the cause is logged, never published, and the body
   * names nothing but `INTERNAL_ERROR`.
   *
   * Covers spec-registry: API-8
   */
  public function testUnexpectedFailureIsTheCodedInternalError(): void {
    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')
      ->willThrowException(new \RuntimeException('Storage is down.'));
    (new \ReflectionProperty(ControllerBase::class, 'entityTypeManager'))
      ->setValue($this->controller, $entityTypeManager);

    $this->assertRefusal(
      $this->controller->getPipelineJobs('1'),
      Response::HTTP_INTERNAL_SERVER_ERROR,
      'Internal server error',
      'Failed to fetch jobs for pipeline.',
      ApiErrorCode::INTERNAL_ERROR,
    );
    $this->assertRefusal(
      $this->controller->getPipelineJobStatus('1'),
      Response::HTTP_INTERNAL_SERVER_ERROR,
      'Internal server error',
      'Failed to fetch job status for pipeline.',
      ApiErrorCode::INTERNAL_ERROR,
    );
  }

  /**
   * Asserts a refusal is exactly this door's coded `{error, message}` body.
   *
   * The whole decoded body is compared, so the key set and its order are
   * pinned along with the values: `error_code` is additive to the envelope
   * fdnpm already parses, and nothing else may ride along.
   */
  private function assertRefusal(Response $response, int $status, string $error, string $message, string $errorCode): void {
    $this->assertSame($status, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame(
      ['error' => $error, 'message' => $message, 'error_code' => $errorCode],
      $this->getJsonArray($response),
    );
  }

  /**
   * An out-of-vocabulary status is excluded from the summary counters.
   *
   * It still appears, raw, as the per-node `status` value.
   *
   * Covers spec-registry: PIPE-3
   */
  public function testUnknownStatusIsExcludedFromSummaryButSurvivesInNodeStatuses(): void {
    $pipelineId = $this->launchPipeline('job_api_unknown_status');
    $this->stampPipelineIdMetadata($pipelineId);
    $pipeline = $this->loadPipeline($pipelineId);
    $jobs = $pipeline->getJobs();
    $job = reset($jobs);
    $this->assertNotFalse($job);
    $nodeId = $job->getNodeId();

    $job->set('status', 'from_the_future');
    $job->save();

    $data = $this->getJsonArray($this->controller->getPipelineJobStatus($pipelineId));
    $statusSummary = $this->arr($data['status_summary']);

    $this->assertSame($this->expectedSummaryKeys(), array_keys($statusSummary));
    $this->assertArrayNotHasKey('from_the_future', $statusSummary);
    // The job still counts towards the total.
    $this->assertSame(count($jobs), $statusSummary['total']);

    // The raw, unguarded per-node status carries the out-of-vocabulary
    // value verbatim — the same asymmetry PIPE-3 pins for
    // `node_statuses[*].status_counts` on the pipeline API.
    $nodeStatuses = $this->arr($data['node_statuses']);
    $this->assertSame('from_the_future', $this->arr($nodeStatuses[$nodeId])['status']);
  }

}
