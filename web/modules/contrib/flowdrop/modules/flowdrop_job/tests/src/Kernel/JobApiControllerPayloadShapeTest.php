<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_job\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop\Constants\Permissions as FlowDropPermissions;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop_job\Constants\Permissions;
use Drupal\flowdrop_job\Controller\JobApiController;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Constants\Permissions as PipelinePermissions;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipeline;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pins the JSON payload shape of the single-job endpoint and its access rule.
 *
 * `CLAUDE.md` names the pipeline API's JSON payloads "a snake_case polling
 * contract consumed by fdnpm ... not internal state to freely reshape", and
 * `JobPayloadFormatter` — the single owner of the job payload shape both API
 * halves publish — says the same of the keys it produces. A field rename here
 * breaks fdnpm silently, in a consumer that lives in a different repo with a
 * different release cadence.
 *
 * The pipeline-scoped endpoints (`/pipeline/{id}/jobs` and `/job-status`) and
 * their payload cases now live in `flowdrop_pipeline`, which owns them; the
 * PIPE-2 and PIPE-3 status-summary coverage moved with them. What remains here
 * is the job module's own surface.
 *
 * Covers spec-registry: PIPE-5 (the owning pipeline a job reports is resolved
 * from the pipeline side and access-checked before its id is published)
 * Covers spec-registry: PIPE-6 (route-level `_custom_access` with cacheability
 * propagated; a missing job is `allowed()`, never `neutral()`, so the
 * documented 404 survives)
 * Covers spec-registry: PIPE-7 (the entry `getJob()` publishes is the shared
 * formatter's key set, in its order)
 * Covers spec-registry: API-8 (every refusal on this door — the returned 404
 * and 500, the route's 403 rendered by the subscriber — is exactly
 * `{error, message, error_code}`)
 *
 * @group flowdrop_job
 */
#[Group('flowdrop_job')]
#[RunTestsInSeparateProcesses]
class JobApiControllerPayloadShapeTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * The controller under test.
   */
  protected JobApiController $controller;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Burn uid 1 (bypasses access), then run as a user with the job API's
    // required permission so behaviour matches a real request. The pipeline
    // permission is part of that baseline: the owning-pipeline lookup gates on
    // `$pipeline->access('view')`, so a caller holding only the job permission
    // learns nothing about the run (PIPE-5) — which is what
    // `testOwningPipelineIdIsWithheldWhenThePipelineIsDenied` covers by
    // dropping back to the `own` tier.
    $this->createUser();
    $this->setCurrentUser($this->createUser([
      Permissions::VIEW_ANY,
      PipelinePermissions::VIEW_ANY,
    ]));

    $controller = $this->container->get('class_resolver')
      ->getInstanceFromDefinition(JobApiController::class);
    $this->assertInstanceOf(JobApiController::class, $controller);
    $this->controller = $controller;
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
   * Launches a one-node StateGraph workflow and returns its pipeline id.
   */
  protected function launchPipeline(string $id): string {
    $workflow = $this->createStateGraphWorkflow($id, [
      $this->loggerNode('sink', 'ran'),
    ], []);

    return $this->launchAndWait($workflow)->pipelineId;
  }

  /**
   * Launches a one-node workflow and returns the first job it produced.
   *
   * @param string $id
   *   The workflow id to launch under.
   *
   * @return \Drupal\flowdrop_job\FlowDropJobInterface
   *   The pipeline's first job.
   */
  protected function firstJobOfNewPipeline(string $id): FlowDropJobInterface {
    $jobs = $this->loadPipeline($this->launchPipeline($id))->getJobs();
    $job = reset($jobs);
    $this->assertNotFalse($job);

    return $job;
  }

  /**
   * The exact key set `JobPayloadFormatter::format()` produces for one job.
   *
   * @return string[]
   *   The expected snake_case job keys, in produced order.
   */
  protected function expectedJobKeys(): array {
    return [
      'id', 'label', 'status', 'priority', 'node_id', 'pipeline_id',
      'created_at', 'started', 'completed', 'execution_time_us', 'retry_count',
      'max_retries', 'error_message', 'input_data', 'output_data', 'metadata',
      'timestamp',
    ];
  }

  /**
   * The owning-pipeline lookup does not publish a denied pipeline's id.
   *
   * Seeing a job is not authority to learn which run it belonged to, so
   * `jobs[].pipeline_id` resolves to null rather than leaking the id.
   *
   * Covers spec-registry: PIPE-5
   */
  public function testOwningPipelineIdIsWithheldWhenThePipelineIsDenied(): void {
    $pipelineId = $this->launchPipeline('job_api_denied_owner_lookup');
    $jobs = $this->loadPipeline($pipelineId)->getJobs();
    $job = reset($jobs);
    $this->assertNotFalse($job);

    $this->setCurrentUser($this->createUser([
      Permissions::VIEW_ANY,
      PipelinePermissions::VIEW_OWN,
    ]));

    $response = $this->controller->getJob((string) $job->id());

    // The job itself is still served — `view any flowdrop_job` covers it.
    $this->assertSame(200, $response->getStatusCode());
    $data = $this->getJsonArray($response);
    $this->assertSame((string) $job->id(), $this->str($data['id']));
    // But the run it belonged to is not disclosed.
    $this->assertArrayHasKey('pipeline_id', $data);
    $this->assertNull($data['pipeline_id']);
  }

  /**
   * Creates an extra pipeline that references an already-owned job.
   *
   * Nothing in production shares a job between pipelines —
   * `PipelineRerunService` regenerates jobs instead — but nothing enforces it
   * either, which is exactly the situation the lookup has to answer stably.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $template
   *   An existing pipeline to copy bundle and workflow from.
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job the new pipeline should also reference.
   * @param int $ownerId
   *   The uid to own the new pipeline.
   *
   * @return string
   *   The new pipeline's id.
   */
  private function createPipelineAlsoReferencing(FlowDropPipelineRuntimeInterface $template, FlowDropJobInterface $job, int $ownerId): string {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline');
    $this->assertInstanceOf(FlowDropPipeline::class, $template);

    $pipeline = $storage->create([
      'bundle' => $template->bundle(),
      'label' => 'Second pipeline referencing job ' . $job->id(),
      'workflow_id' => $template->getWorkflowId(),
      'uid' => $ownerId,
    ]);
    $this->assertInstanceOf(FlowDropPipeline::class, $pipeline);
    $pipeline->addJob($job);
    $pipeline->save();

    return (string) $pipeline->id();
  }

  /**
   * Two pipelines referencing one job resolve to the most recent one.
   *
   * Without an explicit sort the lookup returns whichever row storage handed
   * back first, so two identical requests can disagree. The order is
   * `sort('id', 'DESC')`: if a job is ever shared, the cause is a rerun path
   * that reused it, and the run a caller is polling is the newest one — the
   * lowest id is the stalest answer available.
   *
   * The repeat below resets every entity static cache first. Calling the
   * controller twice inside one request otherwise proves nothing: the second
   * call reads the same statically cached pipeline objects, so the assertion
   * would hold even for a lookup that re-queried in a different order. Only a
   * repeat that actually re-hits storage tests determinism.
   *
   * Covers spec-registry: PIPE-5
   */
  public function testOwningPipelineIdIsTheMostRecentReferencingPipeline(): void {
    $pipelineId = $this->launchPipeline('job_api_two_owners_stable');
    $pipeline = $this->loadPipeline($pipelineId);
    $jobs = $pipeline->getJobs();
    $job = reset($jobs);
    $this->assertNotFalse($job);

    $account = $this->container->get('current_user')->getAccount();
    $secondId = $this->createPipelineAlsoReferencing($pipeline, $job, (int) $account->id());
    // The launched pipeline was created first, so it holds the lower id — the
    // answer this lookup must NOT give.
    $this->assertGreaterThan((int) $pipelineId, (int) $secondId);

    $first = $this->getJsonArray($this->controller->getJob((string) $job->id()));
    $this->assertSame($secondId, $first['pipeline_id']);
    $this->assertNotSame($pipelineId, $first['pipeline_id']);

    // Re-resolve from cold storage, not from the entity static cache.
    $entityTypeManager = $this->container->get('entity_type.manager');
    $entityTypeManager->getStorage('flowdrop_pipeline')->resetCache();
    $entityTypeManager->getStorage('flowdrop_job')->resetCache();

    $second = $this->getJsonArray($this->controller->getJob((string) $job->id()));
    $this->assertSame($first['pipeline_id'], $second['pipeline_id']);
  }

  /**
   * A job shared between pipelines is reported, not silently tiebroken.
   *
   * Picking the most recent candidate is a tiebreak, not an answer: a job
   * belonging to two runs means the invariant `PipelineRerunService` maintains
   * (regenerate jobs, never share them) has been broken somewhere. The pick
   * keeps the endpoint answering; the warning is how anyone finds out.
   *
   * Covers spec-registry: PIPE-5
   */
  public function testSharedJobWarnsNamingEveryCandidatePipeline(): void {
    // Registered on the factory rather than swapping a `logger.channel.*`
    // service: `LoggerChannelFactory::get()` builds channels itself and never
    // looks that service up, so overriding it would capture nothing.
    $spy = new class() extends AbstractLogger {

      /**
       * Every logged message, placeholders substituted.
       *
       * @var list<string>
       */
      public array $messages = [];

      /**
       * {@inheritdoc}
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        $replacements = [];
        foreach ($context as $key => $value) {
          // Only Drupal's `@placeholder` keys. `LoggerChannel::log()` also
          // seeds context with bare keys like `ip` and `uid`, and substituting
          // those as substrings rewrites innocent words in the message.
          if (str_starts_with((string) $key, '@') && is_scalar($value)) {
            $replacements[(string) $key] = (string) $value;
          }
        }
        $this->messages[] = strtr((string) $message, $replacements);
      }

    };
    $this->container->get('logger.factory')->addLogger($spy);

    $pipelineId = $this->launchPipeline('job_api_shared_job_warns');
    $pipeline = $this->loadPipeline($pipelineId);
    $jobs = $pipeline->getJobs();
    $job = reset($jobs);
    $this->assertNotFalse($job);

    // One owner: no ambiguity, nothing to report.
    $this->controller->getJob((string) $job->id());
    $this->assertSame([], $this->sharedJobWarnings($spy->messages));

    $account = $this->container->get('current_user')->getAccount();
    $secondId = $this->createPipelineAlsoReferencing($pipeline, $job, (int) $account->id());

    $this->controller->getJob((string) $job->id());

    $reported = $this->sharedJobWarnings($spy->messages);
    $this->assertCount(1, $reported);
    $message = (string) reset($reported);
    $this->assertStringContainsString((string) $job->id(), $message);
    $this->assertStringContainsString($pipelineId, $message);
    $this->assertStringContainsString($secondId, $message);
  }

  /**
   * Filters captured warnings down to the shared-job announcement.
   *
   * @param list<string> $warnings
   *   Every captured warning, placeholders substituted.
   *
   * @return list<string>
   *   The warnings announcing a job with more than one owning pipeline.
   */
  private function sharedJobWarnings(array $warnings): array {
    return array_values(array_filter(
      $warnings,
      static fn (string $message): bool => str_contains($message, 'referenced by more than one pipeline'),
    ));
  }

  /**
   * A denied sorted-first pipeline does not withhold a viewable later one.
   *
   * The old lookup took one arbitrary pipeline with `range(0, 1)` and returned
   * NULL if that one happened to be denied — withholding an id the caller was
   * entitled to. Candidates are now walked until one is viewable; only "none
   * is viewable" is NULL, which
   * `testOwningPipelineIdIsWithheldWhenThePipelineIsDenied` still pins.
   *
   * The property is orthogonal to sort direction, so the fixture is arranged
   * around the current one: under `sort('id', 'DESC')` the *newest* pipeline is
   * the one visited first, so that is the one made denied here.
   *
   * Covers spec-registry: PIPE-5
   */
  public function testDeniedFirstPipelineFallsThroughToTheViewableSecondOne(): void {
    $ownerOfTheSecondPipeline = (int) $this->container->get('current_user')->id();

    $pipelineId = $this->launchPipeline('job_api_denied_first_owner');
    $pipeline = $this->loadPipeline($pipelineId);
    $jobs = $pipeline->getJobs();
    $job = reset($jobs);
    $this->assertNotFalse($job);

    // A user who may see any job but only their own pipelines. The launched
    // pipeline is handed to them, so it is viewable; the second, newer
    // pipeline stays with the setUp user and is denied.
    $account = $this->createUser([
      Permissions::VIEW_ANY,
      PipelinePermissions::VIEW_OWN,
    ]);
    $this->assertInstanceOf(FlowDropPipeline::class, $pipeline);
    $pipeline->set('uid', (int) $account->id());
    $pipeline->save();

    $secondId = $this->createPipelineAlsoReferencing($pipeline, $job, $ownerOfTheSecondPipeline);
    // The denied pipeline is the higher id, so DESC order visits it first.
    $this->assertGreaterThan((int) $pipelineId, (int) $secondId);

    $this->setCurrentUser($account);
    $data = $this->getJsonArray($this->controller->getJob((string) $job->id()));

    $this->assertSame($pipelineId, $data['pipeline_id']);
  }

  /**
   * The single-job endpoint returns the bare job shape, with no envelope.
   *
   * Covers spec-registry: PIPE-7
   */
  public function testGetJobReturnsTheJobShape(): void {
    $pipelineId = $this->launchPipeline('job_api_get_job');
    $pipeline = $this->loadPipeline($pipelineId);
    $jobs = $pipeline->getJobs();
    $job = reset($jobs);
    $this->assertNotFalse($job);

    $response = $this->controller->getJob((string) $job->id());
    $this->assertSame(200, $response->getStatusCode());
    $data = $this->getJsonArray($response);

    $this->assertSame($this->expectedJobKeys(), array_keys($data));
    $this->assertSame((string) $job->id(), $this->str($data['id']));
    $this->assertSame($job->getStatus(), $data['status']);
    $this->assertSame($job->getNodeId(), $data['node_id']);
    // No pipeline is in hand on this endpoint and the job carries no
    // metadata stamp, so `pipeline_id` comes from the owning-pipeline
    // lookup rather than being reported as null.
    $this->assertSame($pipelineId, $data['pipeline_id']);
  }

  /**
   * An unknown job id yields the documented 404 shape.
   *
   * Covers spec-registry: API-8
   */
  public function testGetJobUnknownJobIs404(): void {
    $this->assertRefusal(
      $this->controller->getJob('does-not-exist'),
      Response::HTTP_NOT_FOUND,
      'Job not found',
      'Job with ID does-not-exist does not exist.',
      ApiErrorCode::NOT_FOUND,
    );
  }

  /**
   * The door's refusals reach the wire coded: the 404 and the route's 403.
   *
   * Over the real HTTP kernel. The 404 is the controller's own body, served
   * untouched; the 403 is thrown at the route (`_permission`) and rendered
   * by `FlowDropApiExceptionSubscriber` in the same `{error, message}` shape
   * plus `ACCESS_DENIED`.
   *
   * Covers spec-registry: API-8
   */
  public function testRefusalsReachTheWireCoded(): void {
    $job = $this->firstJobOfNewPipeline('job_api_wire_refusals');
    $this->container->get('router.builder')->rebuild();

    $this->assertRefusal(
      $this->jobRequest('does-not-exist'),
      Response::HTTP_NOT_FOUND,
      'Job not found',
      'Job with ID does-not-exist does not exist.',
      ApiErrorCode::NOT_FOUND,
    );

    // A caller without the route permission is refused before the controller
    // runs; the subscriber renders the denial.
    $this->setCurrentUser($this->createUser([]));
    $this->assertRefusal(
      $this->jobRequest((string) $job->id()),
      Response::HTTP_FORBIDDEN,
      'Access denied',
      'You do not have permission to access this resource.',
      ApiErrorCode::ACCESS_DENIED,
    );
  }

  /**
   * An unexpected failure is the opaque, coded 500.
   *
   * The storage is swapped for one that throws — the only way to reach the
   * backstop. The cause is logged, never published.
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
      $this->controller->getJob('1'),
      Response::HTTP_INTERNAL_SERVER_ERROR,
      'Internal server error',
      'Failed to fetch job.',
      ApiErrorCode::INTERNAL_ERROR,
    );
  }

  /**
   * GETs the single-job endpoint over the real HTTP kernel.
   */
  private function jobRequest(string $jobId): Response {
    return $this->container->get('http_kernel')->handle(
      Request::create('/api/flowdrop/job/' . $jobId . '?_format=json', 'GET'),
    );
  }

  /**
   * Asserts a refusal is exactly this door's coded `{error, message}` body.
   */
  private function assertRefusal(Response $response, int $status, string $error, string $message, string $errorCode): void {
    $this->assertSame($status, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame(
      ['error' => $error, 'message' => $message, 'error_code' => $errorCode],
      $this->getJsonArray($response),
    );
  }

  /**
   * The access callback denies a permissionless user for a real job.
   *
   * The callback delegates to `FlowDropJobAccessControlHandler`, whose 'view'
   * branch ends in `forbidden()->cachePerPermissions()` once every permission
   * tier has missed — so the answer is permission-dependent and says so, rather
   * than being cached as a flat forbidden for everyone.
   *
   * Covers spec-registry: PIPE-6
   */
  public function testAccessJobDeniedWithoutPermission(): void {
    $job = $this->firstJobOfNewPipeline('job_api_access_denied');

    $account = $this->createUser([]);
    $result = $this->controller->accessJob($account, (string) $job->id());

    $this->assertTrue($result->isForbidden());
    $this->assertInstanceOf(AccessResult::class, $result);
    $this->assertContains('user.permissions', $result->getCacheContexts());
  }

  /**
   * A missing job is allowed at the access layer so the controller can 404.
   *
   * This is the inverse of what one might expect and it is deliberate. The
   * route wires this callback as `_custom_access`; `AccessManager::check()`
   * seeds the chain with `allowed()` and `andIf()`s each check, so anything
   * that is not allowed — `forbidden()` and `neutral()` alike — makes
   * `AccessAwareRouter` throw `AccessDeniedHttpException` and replaces the
   * documented 404 body with a 403. Allowing the request through is what lets
   * `getJob()` answer `{error: 'Job not found', message, error_code}`.
   *
   * The result carries the job list cache tags so it is invalidated the moment
   * a job with this id exists.
   *
   * Covers spec-registry: PIPE-6
   */
  public function testMissingJobIsAllowedAtTheAccessLayerSoTheControllerCan404(): void {
    $account = $this->createUser([Permissions::VIEW_ANY]);
    $result = $this->controller->accessJob($account, 'does-not-exist');

    $this->assertTrue($result->isAllowed());
    $this->assertInstanceOf(AccessResult::class, $result);
    $this->assertContains('user.permissions', $result->getCacheContexts());

    $listCacheTags = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_job')
      ->getEntityType()
      ->getListCacheTags();
    $this->assertNotEmpty($listCacheTags);
    foreach ($listCacheTags as $tag) {
      $this->assertContains($tag, $result->getCacheTags());
    }
  }

  /**
   * The route's real access chain lets a missing job reach the 404 controller.
   *
   * `AccessManager::checkNamedRoute()` runs the same `andIf()` chain the router
   * runs, over the requirements actually declared in
   * `flowdrop_job.routing.yml`. It is what proves the wiring is live and that
   * `allowed()` — not `neutral()` — was necessary in
   * `JobApiController::accessJob()`: a neutral result would fail this
   * assertion, and the 404 body below would become a 403 in production.
   *
   * Covers spec-registry: PIPE-6
   */
  public function testMissingJobStill404sThroughTheWiredRouteAccessChain(): void {
    $this->container->get('router.builder')->rebuild();

    $route = $this->container->get('router.route_provider')
      ->getRouteByName('flowdrop_job.api.job');
    $this->assertSame(
      '\Drupal\flowdrop_job\Controller\JobApiController::accessJob',
      $route->getRequirement('_custom_access'),
    );
    // The permission requirement is kept alongside it; Drupal ANDs the two.
    $this->assertSame(
      'view any flowdrop_job+administer flowdrop',
      $route->getRequirement('_permission'),
    );

    $account = $this->createUser([Permissions::VIEW_ANY]);
    $result = $this->container->get('access_manager')->checkNamedRoute(
      'flowdrop_job.api.job',
      ['job_id' => 'does-not-exist'],
      $account,
      TRUE,
    );

    $this->assertInstanceOf(AccessResultInterface::class, $result);
    $this->assertTrue(
      $result->isAllowed(),
      'A missing job must pass route access so the controller renders the documented 404.',
    );

    // And the controller behind that access chain answers the 404 body.
    $this->setCurrentUser($account);
    $this->assertRefusal(
      $this->controller->getJob('does-not-exist'),
      Response::HTTP_NOT_FOUND,
      'Job not found',
      'Job with ID does-not-exist does not exist.',
      ApiErrorCode::NOT_FOUND,
    );
  }

  /**
   * The access callback allows a real job for a user with the permission.
   *
   * The callback hands back `FlowDropJobAccessControlHandler`'s result
   * verbatim, so the cacheability asserted here is the handler's: the
   * `view any` tier answers from permissions alone, hence `user.permissions`
   * and no entity dependency. The entity-dependent shape belongs to the
   * ownership tier and is pinned by
   * `testAccessJobOwnershipTierReachesTheRoute()`.
   *
   * Covers spec-registry: PIPE-6
   */
  public function testAccessJobAllowedForExistingJob(): void {
    $job = $this->firstJobOfNewPipeline('job_api_access_allowed');

    $account = $this->createUser([Permissions::VIEW_ANY]);
    $result = $this->controller->accessJob($account, (string) $job->id());

    $this->assertTrue($result->isAllowed());
    $this->assertInstanceOf(AccessResult::class, $result);
    $this->assertContains('user.permissions', $result->getCacheContexts());

    $handlerResult = $job->access('view', $account, TRUE);
    $this->assertInstanceOf(AccessResult::class, $handlerResult);
    $this->assertEquals(
      $handlerResult->getCacheTags(),
      $result->getCacheTags(),
      'The callback must not add cacheability the handler did not report.',
    );
  }

  /**
   * The `administer flowdrop` permission alone admits a caller to the route.
   *
   * The route ANDs `_permission` ('view any flowdrop_job+administer flowdrop',
   * an OR) with this `_custom_access` callback, so a callback that re-decided
   * authorization on `view any flowdrop_job` alone locked out every role that
   * held only the global admin permission — a permission the entity access
   * handler treats as a full bypass. Delegating to the handler is what keeps
   * the two halves of the route agreeing, and `checkNamedRoute()` is what
   * proves the combination admits them rather than only the callback in
   * isolation.
   *
   * Covers spec-registry: PIPE-6
   */
  public function testAdministerFlowdropAloneIsAllowedOnTheJobRoute(): void {
    $job = $this->firstJobOfNewPipeline('job_api_access_admin_only');

    $account = $this->createUser([FlowDropPermissions::ADMINISTER_FLOWDROP]);
    $this->assertFalse($account->hasPermission(Permissions::VIEW_ANY));

    $this->assertTrue(
      $this->controller->accessJob($account, (string) $job->id())->isAllowed(),
      'A global FlowDrop administrator must be allowed to view a job.',
    );

    $this->container->get('router.builder')->rebuild();
    $result = $this->container->get('access_manager')->checkNamedRoute(
      'flowdrop_job.api.job',
      ['job_id' => (string) $job->id()],
      $account,
      TRUE,
    );

    $this->assertInstanceOf(AccessResultInterface::class, $result);
    $this->assertTrue(
      $result->isAllowed(),
      'The route\'s _permission and _custom_access requirements must both admit a global FlowDrop administrator.',
    );
  }

  /**
   * The ownership tier reaches this route: own job allowed, other job denied.
   *
   * `view own flowdrop_job` is one of the four tiers
   * `FlowDropJobAccessControlHandler` encodes, and before the callback
   * delegated it could not influence this endpoint at all. The allowed result
   * also carries the ownership tier's cacheability — `user`, plus the job
   * entity — because the handler's result is returned unwrapped.
   *
   * Covers spec-registry: PIPE-6
   */
  public function testAccessJobOwnershipTierReachesTheRoute(): void {
    $own = $this->firstJobOfNewPipeline('job_api_access_own_job');
    $other = $this->firstJobOfNewPipeline('job_api_access_other_job');

    $account = $this->createUser([Permissions::VIEW_OWN]);
    $own->setOwnerId((int) $account->id());
    $own->save();

    $result = $this->controller->accessJob($account, (string) $own->id());
    $this->assertTrue($result->isAllowed());
    $this->assertInstanceOf(AccessResult::class, $result);
    $this->assertContains('user', $result->getCacheContexts());
    foreach ($own->getCacheTags() as $tag) {
      $this->assertContains($tag, $result->getCacheTags());
    }

    $this->assertNotSame((int) $account->id(), (int) $other->getOwnerId());
    $this->assertFalse(
      $this->controller->accessJob($account, (string) $other->id())->isAllowed(),
      'A `view own` holder must not reach a job owned by somebody else.',
    );
  }

}
