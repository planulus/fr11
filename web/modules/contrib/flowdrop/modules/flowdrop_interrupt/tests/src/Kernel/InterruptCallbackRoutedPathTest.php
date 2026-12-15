<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Kernel;

use Drupal\Core\Http\ClientFactory;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptDirection;
use Drupal\flowdrop_interrupt\Enum\InterruptStatus;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pins the machine-facing interrupt callback route.
 *
 * POST /api/flowdrop/interrupts/{uuid}/callback is how an outbound
 * call-and-wait gets answered. The human resolve route requires a
 * session-bound CSRF token that a machine caller cannot obtain, so this route
 * exists with the machine's threat model instead: basic auth only, no token,
 * a dedicated permission, and an unguessable UUID.
 *
 * The whole security contract is at the routing layer plus the guards in the
 * action, so this drives the real route rather than calling the controller.
 *
 * spec-registry: INT-19
 *
 * @group flowdrop_interrupt
 */
#[Group('flowdrop_interrupt')]
#[RunTestsInSeparateProcesses]
class InterruptCallbackRoutedPathTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * The callback permission.
   */
  private const PERMISSION = 'resolve flowdrop interrupts via callback';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Burn uid 1: the superuser bypasses every access check.
    $this->createUser();
  }

  /**
   * A callback resolves the interrupt and lets the run continue.
   *
   * No CSRF token is sent — that is the point of the route.
   */
  public function testCallbackResolvesTheInterruptWithoutCsrfToken(): void {
    $pipeline = $this->launchPausedExternalCall('callback_ok');
    $interrupt = $this->pendingInterruptFor($pipeline);

    $this->setCurrentUser($this->createUser([self::PERMISSION]));
    $response = $this->postCallback($interrupt->uuid(), '{"value": true}');

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode(),
      'A permitted machine caller resolves without a CSRF token.');
    $this->assertSame(
      InterruptStatus::Resolved,
      $this->reloadInterrupt($interrupt)->getStatus(),
    );
    $this->assertNotSame(
      PipelineStatus::Paused->value,
      $this->loadPipeline((string) $pipeline->id())->getStatus(),
      'Resolving through the callback resumes the run like any other resolution.',
    );
  }

  /**
   * The callback permission is its own grant, in both directions.
   *
   * A service account answering an outbound call must not thereby gain the
   * human inbox, and an inbox user must not gain a CSRF-free endpoint.
   */
  public function testHumanResolvePermissionsDoNotGrantTheCallbackRoute(): void {
    $pipeline = $this->launchPausedExternalCall('callback_perm');
    $interrupt = $this->pendingInterruptFor($pipeline);

    $this->setCurrentUser($this->createUser(['resolve any flowdrop interrupts']));
    $this->assertSame(
      Response::HTTP_FORBIDDEN,
      $this->postCallback($interrupt->uuid(), '{"value": true}')->getStatusCode(),
      '"resolve any flowdrop interrupts" must not open the callback route.',
    );

    $this->setCurrentUser($this->createUser([]));
    $this->assertSame(
      Response::HTTP_FORBIDDEN,
      $this->postCallback($interrupt->uuid(), '{"value": true}')->getStatusCode(),
      'A permission-less caller is denied.',
    );
  }

  /**
   * An inward signal is not answerable through the callback.
   *
   * Resolving a pending inward Pause is what resumes a run. That is an
   * operator action, not something a callback credential should reach.
   */
  public function testInwardSignalsAreRefused(): void {
    $pipeline = $this->launchPausedExternalCall('callback_inward');
    $signal = $this->createInwardSignal((string) $pipeline->id());

    $this->setCurrentUser($this->createUser([self::PERMISSION]));
    $response = $this->postCallback($signal->uuid(), '{"value": true}');

    $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
    $this->assertSame(
      InterruptStatus::Pending,
      $this->reloadInterrupt($signal)->getStatus(),
      'The refused signal stays pending.',
    );
  }

  /**
   * A human's prompt is not answerable through the callback either.
   *
   * HITL interrupts are OUTWARD, exactly like the external call this route
   * exists for, so direction cannot be what scopes the route: the machine
   * TYPE has to. Otherwise the callback permission — which promises to grant
   * neither of the human resolve permissions — would let a service account
   * approve a human's approval prompt, and the run would resume as though a
   * person had answered it.
   */
  public function testHitlInterruptsAreRefused(): void {
    $pipeline = $this->launchPausedHitl('callback_hitl');
    // The confirmation node ships as the universal schema-driven HITL shape.
    $interrupt = $this->pendingInterruptFor($pipeline, InterruptType::SchemaForm);

    $this->setCurrentUser($this->createUser([self::PERMISSION]));
    $response = $this->postCallback($interrupt->uuid(), '{"value": true}');

    $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode(),
      'The callback permission must not reach a human approval prompt.');
    $this->assertSame(
      InterruptStatus::Pending,
      $this->reloadInterrupt($interrupt)->getStatus(),
      'The human prompt stays unanswered.',
    );
    $this->assertSame(
      PipelineStatus::Paused->value,
      $this->loadPipeline((string) $pipeline->id())->getStatus(),
      'A refused callback must not resume the run either.',
    );
  }

  /**
   * An already-resolved interrupt is refused, not silently re-resolved.
   */
  public function testSecondCallbackIsRefused(): void {
    $pipeline = $this->launchPausedExternalCall('callback_replay');
    $interrupt = $this->pendingInterruptFor($pipeline);

    $this->setCurrentUser($this->createUser([self::PERMISSION]));
    $this->assertSame(
      Response::HTTP_OK,
      $this->postCallback($interrupt->uuid(), '{"value": true}')->getStatusCode(),
    );
    $this->assertSame(
      Response::HTTP_CONFLICT,
      $this->postCallback($interrupt->uuid(), '{"value": true}')->getStatusCode(),
      'A replayed callback must not resolve the interrupt twice.',
    );
  }

  /**
   * A body with no "value" key is a 400, and an unknown UUID a 404.
   */
  public function testMalformedAndUnknownRequests(): void {
    $this->setCurrentUser($this->createUser([self::PERMISSION]));

    $this->assertSame(
      Response::HTTP_BAD_REQUEST,
      $this->postCallback('does-not-exist', '{}')->getStatusCode(),
      'The missing-field check runs before the lookup.',
    );
    $this->assertSame(
      Response::HTTP_NOT_FOUND,
      $this->postCallback('does-not-exist', '{"value": true}')->getStatusCode(),
    );
  }

  /**
   * The route is POST-only, basic-auth only, and deliberately CSRF-free.
   *
   * The core CSRF check only enforces for cookie-authenticated requests,
   * which kernel-test requests are not, so its ABSENCE cannot be proven by
   * driving the route — it is pinned on the route definition instead. The
   * `_auth` restriction is what makes dropping it safe: no browser session
   * authenticates here, so there is no session to ride.
   */
  public function testRouteShapeIsTheSecurityContract(): void {
    $route = $this->container->get('router.route_provider')
      ->getRouteByName('flowdrop_interrupt.api.callback');

    $this->assertSame(['POST'], $route->getMethods());
    $this->assertNull($route->getRequirement('_csrf_request_header_token'),
      'The callback route must not require a token a machine caller cannot obtain.');
    $this->assertSame(['basic_auth'], $route->getOption('_auth'),
      'Only basic auth may authenticate here — cookie auth would reintroduce CSRF exposure.');
    $this->assertSame(self::PERMISSION, $route->getRequirement('_permission'),
      'The callback permission is the sole grant; the human resolve permissions must not appear.');
  }

  /**
   * Posts a callback body, deliberately without a CSRF token.
   */
  private function postCallback(?string $uuid, string $body): Response {
    $this->assertNotNull($uuid);
    // _format=json keeps denials on the JSON exception path — the HTML 403
    // page renders via a same-method subrequest, turning a POST denial into
    // a misleading 405.
    $request = Request::create(
      sprintf('/api/flowdrop/interrupts/%s/callback?_format=json', $uuid),
      'POST',
      server: ['CONTENT_TYPE' => 'application/json'],
      content: $body,
    );
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * Launches the outbound call-and-wait fixture, returning a PAUSED run.
   *
   * This is the one interrupt shape the callback route exists to answer, so
   * it is what every success-path assertion here runs against.
   */
  private function launchPausedExternalCall(string $id): FlowDropPipelineRuntimeInterface {
    $this->mockOutboundCall();
    $this->setCurrentUser($this->createUser([]));
    $result = $this->launchAndWait($this->callAndWaitWorkflow($id));
    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Paused->value, $pipeline->getStatus(),
      'The fixture must pause on its call_and_wait node: ' . $this->jobTrail($pipeline));
    return $pipeline;
  }

  /**
   * Launches the HITL fixture, returning a PAUSED run.
   */
  private function launchPausedHitl(string $id): FlowDropPipelineRuntimeInterface {
    $this->setCurrentUser($this->createUser([]));
    $result = $this->launchAndWait($this->confirmationWorkflow($id));
    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Paused->value, $pipeline->getStatus(),
      'The fixture must pause on its confirmation node: ' . $this->jobTrail($pipeline));
    return $pipeline;
  }

  /**
   * Builds a workflow that pauses on an outbound call-and-wait node.
   */
  private function callAndWaitWorkflow(string $id): WorkflowDefinitionInterface {
    return $this->createStateGraphWorkflow($id, [
      $this->node('call', 'call_and_wait', [
        'url' => 'https://example.com/hook',
        // Skips DNS resolution, which a kernel test must not depend on.
        'allow_internal_requests' => TRUE,
        'expires_in' => 600,
        // Side-effecting node: waive the confirmation gate — this test is
        // about the external_call pause, not the consent gate.
        ReservedName::REQUIRES_CONFIRMATION => FALSE,
      ], [
        'name' => 'Call and Wait',
        'category' => 'tools',
      ]),
    ], []);
  }

  /**
   * Answers the node's outbound request without leaving the test process.
   */
  private function mockOutboundCall(): void {
    $this->container->set(
      'http_client_factory',
      new ClientFactory(HandlerStack::create(new MockHandler([new GuzzleResponse(202)]))),
    );
  }

  /**
   * Builds a workflow that pauses on a confirmation (HITL) node.
   */
  private function confirmationWorkflow(string $id): WorkflowDefinitionInterface {
    return $this->createStateGraphWorkflow($id, [
      $this->loggerNode('src', 'ready'),
      $this->confirmationNode('confirm', 'Proceed?'),
    ], [
      $this->edge('src', 'message', 'confirm', 'message'),
    ]);
  }

  /**
   * Returns the single pending outward interrupt of a paused pipeline.
   *
   * The direction assertion is the point of the HITL case: both shapes are
   * OUTWARD, which is why direction cannot scope this route.
   */
  private function pendingInterruptFor(
    FlowDropPipelineRuntimeInterface $pipeline,
    InterruptType $expectedType = InterruptType::ExternalCall,
  ): FlowDropInterruptInterface {
    $interrupts = $this->container->get('flowdrop_interrupt.manager')
      ->getPendingInterruptsForPipeline((string) $pipeline->id());
    $this->assertCount(1, $interrupts, 'The paused fixture must hold one interrupt.');
    $interrupt = reset($interrupts);
    $this->assertInstanceOf(FlowDropInterruptInterface::class, $interrupt);
    $this->assertSame(InterruptDirection::Outward, $interrupt->getDirection());
    $this->assertSame($expectedType, $interrupt->getType());
    return $interrupt;
  }

  /**
   * Creates a pending inward Pause signal against a pipeline.
   */
  private function createInwardSignal(string $pipelineId): FlowDropInterruptInterface {
    /** @var \Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface $signal */
    $signal = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_interrupt')
      ->create([
        'workflow_id' => 'callback_inward',
        'node_id' => 'operator',
        'type' => InterruptType::Pause->value,
        'status' => InterruptStatus::Pending->value,
        'direction' => InterruptDirection::Inward->value,
        'message' => 'Operator pause',
      ]);
    $signal->setPipelineId($pipelineId);
    $signal->save();
    return $signal;
  }

  /**
   * Reloads an interrupt fresh from storage.
   */
  private function reloadInterrupt(FlowDropInterruptInterface $interrupt): FlowDropInterruptInterface {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_interrupt');
    $id = $interrupt->id();
    $this->assertNotNull($id);
    $storage->resetCache([$id]);
    $reloaded = $storage->load($id);
    $this->assertInstanceOf(FlowDropInterruptInterface::class, $reloaded);
    return $reloaded;
  }

}
