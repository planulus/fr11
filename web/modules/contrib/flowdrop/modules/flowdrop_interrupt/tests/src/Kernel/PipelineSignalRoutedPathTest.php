<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Kernel;

use Drupal\flowdrop_interrupt\Api\InterruptErrorCode;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pins the HTTP boundary of the pipeline Cancel / Pause / Resume signals.
 *
 * POST /api/flowdrop/pipeline/{id}/{cancel,pause,resume} are the
 * operator-facing signalling surface. The security contract lives entirely
 * at the routing layer (the controller actions never re-check), so this
 * test drives the real routes — access callbacks, CSRF requirement, and
 * POST-only methods — rather than calling the controller in isolation.
 *
 * The matrix pinned here:
 * - owner-of-pipeline always reaches the controller (no permission needed);
 * - a non-owner needs the matching `cancel|pause any flowdrop workflow`
 *   permission — view-only and anonymous callers are denied (403);
 * - one user's signal must never reach another user's pipeline (cross-tenant
 *   isolation);
 * - terminal pipelines reject signals with 409, not 403 — access is granted
 *   but the business rule refuses;
 * - duplicate inward signals on the same pipeline are rejected with 409;
 * - all three routes carry the CSRF request-header requirement and are
 *   POST-only;
 * - a denial thrown at the route is the coded JSON 403 (API-8), and the
 *   deprecated pre-move paths still reach the same controller.
 *
 * Fixtures are launched through the production path so ownership and the
 * paused (non-terminal) state are stamped exactly the way runtime stamps
 * them — a confirmation (HITL) node leaves the pipeline PAUSED.
 *
 * @group flowdrop_interrupt
 */
#[Group('flowdrop_interrupt')]
#[RunTestsInSeparateProcesses]
class PipelineSignalRoutedPathTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Burn uid 1: the superuser bypasses every access check.
    $this->createUser();
  }

  /**
   * Owner reaches the controller without any signalling permission.
   */
  public function testOwnerCanSignalWithoutPermission(): void {
    $owner = $this->createUser([]);
    $pipeline = $this->launchPausedPipeline('owner_signal', $owner);

    $this->setCurrentUser($owner);
    $response = $this->signal('cancel', $pipeline->id(), '{"reason": "stop"}');
    $this->assertSame(Response::HTTP_ACCEPTED, $response->getStatusCode(),
      'The pipeline owner may cancel without holding any permission.');
  }

  /**
   * A non-owner needs the matching permission; view-only is denied.
   */
  public function testNonOwnerRequiresPermission(): void {
    $owner = $this->createUser([]);
    $pipeline = $this->launchPausedPipeline('non_owner_perm', $owner);

    // Permission-less outsider: routing denies before the controller runs.
    $this->setCurrentUser($this->createUser([]));
    $response = $this->signal('cancel', $pipeline->id(), '{}');
    $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode(),
      'A non-owner without "cancel any flowdrop workflow" is denied.');

    // Permissioned outsider reaches the controller — the 403 doesn't
    // consume the pipeline, so this is still the first inward signal.
    $this->setCurrentUser($this->createUser(['cancel any flowdrop workflow']));
    $response = $this->signal('cancel', $pipeline->id(), '{}');
    $this->assertSame(Response::HTTP_ACCEPTED, $response->getStatusCode(),
      '"cancel any flowdrop workflow" lets a non-owner cancel.');
  }

  /**
   * Anonymous callers never reach the signalling controller.
   */
  public function testAnonymousIsDenied(): void {
    $owner = $this->createUser([]);
    $pipeline = $this->launchPausedPipeline('anon_signal', $owner);

    $this->setCurrentUser(new AnonymousUserSession());
    $response = $this->signal('cancel', $pipeline->id(), '{}');
    $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode(),
      'Anonymous callers cannot signal a pipeline.');
  }

  /**
   * The pause permission gates pause and resume; cancel permission does not.
   */
  public function testPausePermissionDoesNotGrantCancelAndViceVersa(): void {
    $owner = $this->createUser([]);
    $pipeline = $this->launchPausedPipeline('perm_split', $owner);

    // Holder of cancel-only cannot pause.
    $this->setCurrentUser($this->createUser(['cancel any flowdrop workflow']));
    $response = $this->signal('pause', $pipeline->id(), '{}');
    $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode(),
      '"cancel any flowdrop workflow" must not authorise a pause.');

    // Holder of pause-only cannot cancel.
    $this->setCurrentUser($this->createUser(['pause any flowdrop workflow']));
    $response = $this->signal('cancel', $pipeline->id(), '{}');
    $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode(),
      '"pause any flowdrop workflow" must not authorise a cancel.');
  }

  /**
   * One user's pipeline is invisible to another user's signal.
   */
  public function testCrossTenantSignalIsDenied(): void {
    $firstUser = $this->createUser([]);
    $pipeline = $this->launchPausedPipeline('cross_tenant', $firstUser);

    // A second user owns their own runs but holds no signalling permission
    // — the first user's pipeline must be off-limits to them.
    $this->setCurrentUser($this->createUser([]));
    $response = $this->signal('cancel', $pipeline->id(), '{}');
    $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode(),
      'A bare authenticated user cannot cancel another user\'s pipeline.');
  }

  /**
   * A duplicate inward signal on the same pipeline is rejected with 409.
   */
  public function testDuplicateSignalIsConflict(): void {
    $owner = $this->createUser([]);
    $pipeline = $this->launchPausedPipeline('dup_signal', $owner);
    $this->setCurrentUser($owner);

    $first = $this->signal('cancel', $pipeline->id(), '{}');
    $this->assertSame(Response::HTTP_ACCEPTED, $first->getStatusCode());

    $second = $this->signal('cancel', $pipeline->id(), '{}');
    $this->assertSame(Response::HTTP_CONFLICT, $second->getStatusCode(),
      'A second inward signal on the same pipeline is a 409, not a duplicate.');
  }

  /**
   * Access is granted on a terminal pipeline, but the signal 409s.
   *
   * The owner is authorised (no 403) yet the business rule refuses a
   * terminal pipeline — proving the access layer and the state guard are
   * independent.
   */
  public function testTerminalPipelineIsConflictNotForbidden(): void {
    $owner = $this->createUser([]);
    $this->setCurrentUser($owner);
    // A plain logger workflow runs to completion — a terminal pipeline.
    $workflow = $this->createStateGraphWorkflow('terminal_signal', [
      $this->loggerNode('sink', 'done'),
    ], []);
    $result = $this->launchAndWait($workflow);
    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Completed->value, $pipeline->getStatus(),
      $this->jobTrail($pipeline));

    $response = $this->signal('cancel', $pipeline->id(), '{}');
    $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode(),
      'A terminal pipeline rejects signals with 409 — access still passed.');
  }

  /**
   * Resuming a pipeline with no pending inward pause signal is a 409.
   */
  public function testResumeWithoutPauseIsConflict(): void {
    $owner = $this->createUser([]);
    $pipeline = $this->launchPausedPipeline('resume_no_pause', $owner);
    $this->setCurrentUser($owner);

    // The HITL pause is not an inward Pause signal, so resume finds none.
    $response = $this->signal('resume', $pipeline->id(), '{}');
    $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode(),
      'Resume with no active inward pause signal is a 409.');
  }

  /**
   * Each 409 carries its stable `error_code`.
   *
   * Covers spec-registry: INT-16 (refusals are distinguished by `error_code`;
   * wording is prose) and API-8 (every refusal carries a stable
   * machine-readable `error_code`). All three refusals share one status
   * code, so `@flowdrop/flowdrop`'s `classifyRefusal()` tells them apart by
   * reading `error_code` — the consumer has read the code, not the message,
   * since 2.3.0 (fddo pins `^2.8.0`), so the `error` string is free to change
   * without reclassifying anything.
   */
  public function testRefusalsCarryTheirStableErrorCode(): void {
    $owner = $this->createUser([]);
    $this->setCurrentUser($owner);

    // No-pending-pause: the HITL pause is not an inward Pause signal.
    $noPause = $this->launchPausedPipeline('msg_no_pause', $owner);
    $this->assertRefusal(
      $this->signal('resume', $noPause->id(), '{}'),
      'resume with nothing to resume',
      InterruptErrorCode::NO_ACTIVE_PAUSE,
    );

    // Duplicate: a second inward signal on the same pipeline.
    $dup = $this->launchPausedPipeline('msg_dup', $owner);
    $this->signal('cancel', $dup->id(), '{}');
    $this->assertRefusal(
      $this->signal('cancel', $dup->id(), '{}'),
      'a duplicate inward signal',
      InterruptErrorCode::INWARD_SIGNAL_ALREADY_PENDING,
    );

    // Terminal: a completed run refuses every signal.
    $workflow = $this->createStateGraphWorkflow('msg_terminal', [
      $this->loggerNode('sink', 'done'),
    ], []);
    $done = $this->loadPipeline($this->launchAndWait($workflow)->pipelineId);
    $this->assertRefusal(
      $this->signal('cancel', $done->id(), '{}'),
      'a signal against a finished run',
      InterruptErrorCode::PIPELINE_TERMINAL,
    );
    $this->assertRefusal(
      $this->signal('resume', $done->id(), '{}'),
      'a resume against a finished run',
      InterruptErrorCode::PIPELINE_TERMINAL,
    );
  }

  /**
   * Creating a signal answers 202; resolving a pause answers 200.
   *
   * Covers spec-registry: INT-16 (success codes and envelope). The client
   * treats any `ok` response as "accepted", but the two codes carry
   * different meaning — 202 created a pending signal the engine has not yet
   * observed, 200 resolved one that already existed — so neither may drift.
   */
  public function testSignalSuccessCodesAndEnvelope(): void {
    $owner = $this->createUser([]);
    $pipeline = $this->launchPausedPipeline('msg_success', $owner);
    $this->setCurrentUser($owner);

    $created = $this->signal('pause', $pipeline->id(), '{}');
    $this->assertSame(Response::HTTP_ACCEPTED, $created->getStatusCode(),
      'A newly created Pause signal is 202 Accepted — not yet observed.');
    $createdBody = $this->getJsonArray($created);
    $this->assertTrue($createdBody['success'],
      'A successful signal envelope carries success = TRUE.');

    $resolved = $this->signal('resume', $pipeline->id(), '{}');
    $this->assertSame(Response::HTTP_OK, $resolved->getStatusCode(),
      'A Resume that resolved a pending Pause is 200, not 202.');
    $resolvedBody = $this->getJsonArray($resolved);
    $this->assertTrue($resolvedBody['success']);
  }

  /**
   * Asserts a 409 whose `error_code` carries the client's discriminator.
   *
   * The consumer classifies a refusal by `error_code`, not by reading the
   * `error` message (spec-registry INT-16), so only the code is pinned here.
   * The `error` key must still be present and a non-empty string — the
   * envelope shape is contract even though its wording is not.
   *
   * @param \Symfony\Component\HttpFoundation\Response $response
   *   The refusal response.
   * @param string $case
   *   Human-readable description of the refusal, for failure messages.
   * @param string $code
   *   The stable `error_code` the refusal must carry (API-8).
   */
  private function assertRefusal(Response $response, string $case, string $code): void {
    $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode(),
      sprintf('%s must be a 409.', ucfirst($case)));
    $body = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($body, 'A refusal must answer JSON.');
    $this->assertFalse($body['success'] ?? NULL,
      'A refusal envelope carries success = FALSE.');
    $this->assertArrayHasKey('error', $body,
      'The client reads the `error` key; renaming it breaks every refusal.');
    $error = $body['error'];
    $this->assertIsString($error,
      'The client reads the `error` key as a string; reshaping it breaks every refusal.');
    $this->assertNotSame('', $error,
      'The `error` message must be a non-empty string, even though its wording is prose (spec-registry INT-16).');
    $this->assertSame($code, $body['error_code'] ?? NULL, sprintf(
      'The refusal for %s must carry the stable code %s (spec-registry API-8).',
      $case,
      $code,
    ));
  }

  /**
   * A missing pipeline reveals its absence only to a privileged caller.
   *
   * Covers spec-registry: INT-16 (403-vs-404 on an absent pipeline). Who may
   * learn that a pipeline does not exist is a permission question, because
   * these routes carry no `_permission` requirement — any authenticated user
   * reaches the access callback — and a pipeline is addressable by its
   * sequential entity ID. A 404/403 split visible to an unprivileged caller
   * would therefore be an enumerable existence oracle over the whole table.
   *
   * A holder of `cancel any flowdrop workflow` may already act on every
   * pipeline, so existence is not secret from them and an honest 404 beats a
   * 403 that reads as a permissions fault.
   */
  public function testUnknownPipelineIsNotFoundOnlyForPrivilegedCallers(): void {
    $this->setCurrentUser($this->createUser(['cancel any flowdrop workflow']));
    $privileged = $this->signal('cancel', 'does-not-exist', '{}');
    $this->assertSame(Response::HTTP_NOT_FOUND, $privileged->getStatusCode(),
      'A caller who may signal any pipeline is told the pipeline is absent.');
    $body = $this->getJsonArray($privileged);
    $this->assertSame('Pipeline not found', $body['error'] ?? NULL);
    $this->assertSame(ApiErrorCode::NOT_FOUND, $body['error_code'] ?? NULL,
      'The createInwardSignal() not-found site carries the shared NOT_FOUND code (API-8).');

    // No flowdrop permissions: absence must be indistinguishable from
    // "exists but is not yours".
    $this->setCurrentUser($this->createUser([]));
    $this->assertSame(
      Response::HTTP_FORBIDDEN,
      $this->signal('cancel', 'does-not-exist', '{}')->getStatusCode(),
      'An unprivileged caller learns nothing about a missing pipeline.',
    );
  }

  /**
   * Resume's own not-found site carries the shared NOT_FOUND code too.
   *
   * `resume()` has its own `loadPipeline()` guard, separate from
   * `createInwardSignal()`'s — both must carry the same code (API-8).
   */
  public function testResumeUnknownPipelineIsNotFound(): void {
    $this->setCurrentUser($this->createUser(['pause any flowdrop workflow']));
    $response = $this->signal('resume', 'does-not-exist', '{}');
    $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    $body = $this->getJsonArray($response);
    $this->assertSame('Pipeline not found', $body['error'] ?? NULL);
    $this->assertSame(ApiErrorCode::NOT_FOUND, $body['error_code'] ?? NULL);
  }

  /**
   * An expired pause signal is a 409 carrying INTERRUPT_EXPIRED (API-8).
   *
   * `findPendingInwardSignal()` matches on `status` alone, not `expires`, so
   * a signal can be found here as pending and still be expired by the time
   * `InterruptManager::resolveInterrupt()` re-checks it. The manager now
   * throws a typed refusal per condition, so this door publishes the same
   * `INTERRUPT_EXPIRED` the interrupt door does — a code names a condition,
   * not the door that reached it.
   */
  public function testResumeExpiredPauseSignalCarriesTheExpiredCode(): void {
    $owner = $this->createUser([]);
    $pipeline = $this->launchPausedPipeline('resume_expired', $owner);
    $this->setCurrentUser($owner);

    $created = $this->signal('pause', $pipeline->id(), '{}');
    $this->assertSame(Response::HTTP_ACCEPTED, $created->getStatusCode());
    $createdBody = $this->getJsonArray($created);
    $data = $createdBody['data'] ?? NULL;
    $this->assertIsArray($data);
    $signalId = $data['id'] ?? NULL;
    $this->assertIsString($signalId);

    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_interrupt');
    $entities = $storage->loadByProperties(['uuid' => $signalId]);
    $entity = reset($entities);
    $this->assertInstanceOf(ContentEntityInterface::class, $entity);
    $entity->set('expires', time() - 60);
    $entity->save();

    $response = $this->signal('resume', $pipeline->id(), '{}');
    $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
    $body = $this->getJsonArray($response);
    $this->assertSame(['success', 'error', 'error_code'], array_keys($body),
      'A coded refusal carries exactly success, error and error_code (API-8).');
    $this->assertSame(InterruptErrorCode::INTERRUPT_EXPIRED, $body['error_code'] ?? NULL,
      'Resume relays the manager\'s condition code unchanged (API-8).');
    $error = $body['error'] ?? NULL;
    $this->assertIsString($error);
    $this->assertStringContainsString('expired', strtolower($error));
  }

  /**
   * The opaque 403 is genuinely opaque: absent and unowned look identical.
   *
   * Covers spec-registry: INT-16 (the opaque 403 leg). The oracle only
   * closes if BOTH legs answer the same code for the same caller — asserting
   * the missing leg alone would pass even if an existing-but-unowned
   * pipeline leaked a 404.
   */
  public function testUnprivilegedCallerCannotDistinguishAbsentFromUnowned(): void {
    $someoneElse = $this->createUser([]);
    $pipeline = $this->launchPausedPipeline('oracle_check', $someoneElse);

    $this->setCurrentUser($this->createUser([]));
    $absent = $this->signal('cancel', 'does-not-exist', '{}')->getStatusCode();
    $unowned = $this->signal('cancel', $pipeline->id(), '{}')->getStatusCode();

    $this->assertSame(Response::HTTP_FORBIDDEN, $absent);
    $this->assertSame($unowned, $absent,
      'Absent and unowned must answer the same status, or the pair is an existence oracle.');
  }

  /**
   * All three signal routes are POST-only and CSRF-guarded.
   *
   * Pinned at the route level: the core CSRF check only enforces for
   * cookie-authenticated requests, which kernel-test requests are not, so
   * an end-to-end denial cannot be asserted here.
   */
  public function testRoutesAreCsrfGuardedAndPostOnly(): void {
    $provider = $this->container->get('router.route_provider');
    foreach (['cancel', 'pause', 'resume'] as $action) {
      foreach (['', '.legacy'] as $suffix) {
        $route = $provider->getRouteByName('flowdrop_interrupt.api.pipeline.' . $action . $suffix);
        $this->assertSame('TRUE', $route->getRequirement('_csrf_request_header_token'),
          sprintf('The %s%s route must require the CSRF request-header token.', $action, $suffix));
        $this->assertSame(['POST'], $route->getMethods(),
          sprintf('The %s%s route must be POST-only.', $action, $suffix));
      }
    }
  }

  /**
   * A denial thrown at the route is the coded JSON 403 on every signal.
   *
   * The routes live under `/api/flowdrop/pipeline/…`, so the access
   * callback's refusal is rendered by `FlowDropApiExceptionSubscriber`. The
   * message is the generic one: the subscriber's "view this pipeline"
   * wording is for reads under that prefix, and a signal is not a read.
   *
   * Covers spec-registry: API-8
   */
  public function testRouteDenialIsTheCodedAccessDenied(): void {
    $owner = $this->createUser([]);
    $pipeline = $this->launchPausedPipeline('denied_wire', $owner);

    $this->setCurrentUser($this->createUser([]));
    foreach (['cancel', 'pause', 'resume'] as $action) {
      $response = $this->signal($action, $pipeline->id(), '{}');
      $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode(), $action);
      $this->assertSame([
        'error' => 'Access denied',
        'message' => 'You do not have permission to access this resource.',
        'error_code' => 'ACCESS_DENIED',
      ], json_decode((string) $response->getContent(), TRUE), $action);
    }
  }

  /**
   * A wrong method on a signal route is the coded 405, `Allow` intact.
   *
   * The router refuses it before any door runs; under `/api/flowdrop/` the
   * subscriber renders it as JSON with `METHOD_NOT_ALLOWED` and keeps the
   * `Allow` header naming the one method the route accepts.
   *
   * Covers spec-registry: API-8
   */
  public function testWrongMethodIsTheCodedMethodNotAllowed(): void {
    $owner = $this->createUser([]);
    $pipeline = $this->launchPausedPipeline('wrong_method', $owner);
    $this->setCurrentUser($owner);

    $response = $this->container->get('http_kernel')->handle(
      Request::create(sprintf('/api/flowdrop/pipeline/%s/cancel', $pipeline->id()), 'GET'),
    );

    $this->assertSame(Response::HTTP_METHOD_NOT_ALLOWED, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame('POST', $response->headers->get('Allow'));
    $this->assertSame([
      'error' => 'Method not allowed',
      'message' => 'The requested resource does not accept this HTTP method.',
      'error_code' => 'METHOD_NOT_ALLOWED',
    ], json_decode((string) $response->getContent(), TRUE));
  }

  /**
   * The deprecated pre-move paths still reach the same controller.
   *
   * Each `.legacy` route carries the moved route's controller, access
   * callback and methods; one live signal on the old path shows the alias is
   * wired end to end. A refusal thrown there stays outside the subscriber's
   * prefix and so carries no `error_code`, as before the move.
   */
  public function testLegacyPathsStillReachTheController(): void {
    $provider = $this->container->get('router.route_provider');
    foreach (['cancel', 'pause', 'resume'] as $action) {
      $route = $provider->getRouteByName('flowdrop_interrupt.api.pipeline.' . $action);
      $legacy = $provider->getRouteByName('flowdrop_interrupt.api.pipeline.' . $action . '.legacy');
      $this->assertSame('/api/flowdrop/pipeline/{pipeline_id}/' . $action, $route->getPath());
      $this->assertSame('/flowdrop/api/pipelines/{pipeline_id}/' . $action, $legacy->getPath());
      $this->assertSame($route->getDefaults(), $legacy->getDefaults(), $action);
      $this->assertSame($route->getRequirements(), $legacy->getRequirements(), $action);
      $this->assertSame($route->getMethods(), $legacy->getMethods(), $action);
      $this->assertSame('flowdrop_interrupt.api.pipeline.' . $action, $legacy->getOption('_flowdrop_successor_route'), $action);
    }

    $owner = $this->createUser([]);
    $pipeline = $this->launchPausedPipeline('legacy_signal', $owner);

    $this->setCurrentUser($this->createUser([]));
    $denied = $this->signal('cancel', $pipeline->id(), '{}', TRUE);
    $this->assertSame(Response::HTTP_FORBIDDEN, $denied->getStatusCode());
    $this->assertStringNotContainsString('error_code', (string) $denied->getContent());
    $this->assertSame('@1791072000', $denied->headers->get('Deprecation'));

    $this->setCurrentUser($owner);
    $response = $this->signal('cancel', $pipeline->id(), '{}', TRUE);
    $this->assertSame(Response::HTTP_ACCEPTED, $response->getStatusCode(), (string) $response->getContent());
    // The alias says it is deprecated and names the path that replaces it.
    $this->assertSame('@1791072000', $response->headers->get('Deprecation'));
    $this->assertSame(
      sprintf('</api/flowdrop/pipeline/%s/cancel>; rel="successor-version"', $pipeline->id()),
      $response->headers->get('Link'),
    );
  }

  /**
   * Launches the HITL fixture as the given owner, returning a PAUSED run.
   *
   * @param string $id
   *   The workflow id (also seeds the pipeline fixture).
   * @param \Drupal\user\UserInterface $owner
   *   The user the pipeline is stamped to.
   *
   * @return \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface
   *   The paused, non-terminal pipeline.
   */
  protected function launchPausedPipeline(string $id, $owner): FlowDropPipelineRuntimeInterface {
    $this->setCurrentUser($owner);
    $workflow = $this->confirmationWorkflow($id);
    $result = $this->launchAndWait($workflow);
    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Paused->value, $pipeline->getStatus(),
      'The fixture must pause on its confirmation node: ' . $this->jobTrail($pipeline));
    return $pipeline;
  }

  /**
   * Builds a workflow that pauses on a confirmation (HITL) node.
   */
  protected function confirmationWorkflow(string $id): WorkflowDefinitionInterface {
    return $this->createStateGraphWorkflow($id, [
      $this->loggerNode('src', 'ready'),
      $this->confirmationNode('confirm', 'Proceed?'),
    ], [
      $this->edge('src', 'message', 'confirm', 'message'),
    ]);
  }

  /**
   * POSTs to a pipeline signal route as the current user with a CSRF token.
   *
   * @param string $action
   *   One of cancel, pause, resume.
   * @param int|string|null $pipelineId
   *   The pipeline id in the URL — accepts entity id() output directly, so
   *   call sites don't each need a cast; a saved pipeline's id is never NULL.
   * @param string $body
   *   The JSON request body.
   * @param bool $legacy
   *   TRUE to use the deprecated pre-move path.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   The HTTP response.
   */
  protected function signal(string $action, int|string|null $pipelineId, string $body, bool $legacy = FALSE): Response {
    $this->assertNotNull($pipelineId);
    // _format=json keeps denials on the JSON exception path — the HTML 403
    // page is rendered via a same-method subrequest, turning every POST
    // denial into a misleading 405.
    $request = Request::create(
      sprintf($legacy ? '/flowdrop/api/pipelines/%s/%s?_format=json' : '/api/flowdrop/pipeline/%s/%s?_format=json', $pipelineId, $action),
      'POST',
      server: ['CONTENT_TYPE' => 'application/json'],
      content: $body,
    );
    $request->headers->set('X-CSRF-Token', $this->container->get('csrf_token')->get('rest'));
    return $this->container->get('http_kernel')->handle($request);
  }

}
