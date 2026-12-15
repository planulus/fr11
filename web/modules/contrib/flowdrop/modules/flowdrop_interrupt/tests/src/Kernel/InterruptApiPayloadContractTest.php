<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Kernel;

use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Lock\NullLockBackend;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop_interrupt\Api\InterruptErrorCode;
use Drupal\flowdrop_interrupt\Controller\InterruptApiController;
use Drupal\flowdrop_interrupt\DTO\InterruptCreationData;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptDirection;
use Drupal\flowdrop_interrupt\Enum\InterruptStatus;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_interrupt\Service\InterruptFactoryInterface;
use Drupal\flowdrop_interrupt\Service\InterruptManager;
use Drupal\flowdrop_interrupt\Service\InterruptManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pins the interrupt API's JSON payload contract.
 *
 * These payloads are read by fdnpm, in a different repo on a different
 * release cadence, so the key set and its spelling are the contract — not
 * internal state to reshape. A rename here breaks a consumer with nothing
 * failing on this side, which is exactly what this test exists to stop.
 *
 * What is pinned:
 *
 * - the envelope: success is `{success: true, data: …}`, error is
 *   `{success: false, error: "…"}` and never carries a `data` key;
 * - the **exact 24-key interrupt payload**, in order, all camelCase — the
 *   interrupt entry is uniformly camelCase, unlike the pipeline API's mixed
 *   `node_statuses`/`createdAt` split, and that difference is itself part of
 *   the contract fdnpm reads;
 * - the status code for every refusal arm: 404 not found, 403 access denied,
 *   400 missing field, 409 conflict (unresolvable, expired, wrong type,
 *   wrong direction);
 * - list endpoints answer with a JSON **array**, sequentially reindexed after
 *   access filtering, so a filtered list never serialises as an object.
 *
 * The interrupt entry's own key set now has a rule — INT-22, written from
 * this test rather than the other way round.
 *
 * Covers spec-registry: API-1 (this controller's JSON body decode).
 * Covers spec-registry: INT-19 (the machine-facing callback resolve route).
 * Covers spec-registry: INT-22 (the 24-key camelCase entry, its ISO-8601
 * timestamps, its present-and-NULL convention, and the reindexed lists).
 * Covers spec-registry: RT-GATE-13 (unassigned rows in the inbox endpoint).
 * Covers spec-registry: API-8 (this door's migrated `error_code`s — the
 * four shared reasons and the six `InterruptErrorCode` codes:
 * `CALLBACK_WRONG_TYPE`, `CALLBACK_WRONG_DIRECTION`, `NOT_CANCELLABLE`, and
 * the three conditions `InterruptManager::resolveInterrupt()` refuses on —
 * `RESOLUTION_IN_PROGRESS`, `INTERRUPT_NOT_PENDING`, `INTERRUPT_EXPIRED`.
 * Every refusal this door returns is coded, which is why
 * `assertErrorEnvelope()` takes no "uncoded" case.
 *
 * NB the inbox endpoint's own scope is deliberately NOT governed: it is
 * registry OPEN-11, and `::testAnonymousInboxReturnsUnassignedRows` pins what
 * happens today without claiming it is what was intended.
 *
 * @group flowdrop_interrupt
 */
#[Group('flowdrop_interrupt')]
#[RunTestsInSeparateProcesses]
class InterruptApiPayloadContractTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * The exact interrupt payload key set, in order.
   *
   * All camelCase. Any addition, removal or re-spelling here is a contract
   * change for fdnpm and must be a deliberate one.
   *
   * @var list<string>
   */
  protected const PAYLOAD_KEYS = [
    'id',
    'type',
    'status',
    'message',
    'nodeId',
    'workflowId',
    'pipelineId',
    'sessionId',
    'schema',
    'options',
    'context',
    'defaultValue',
    'responseData',
    'createdAt',
    'expiresAt',
    'scheduledAt',
    'resolvedAt',
    'resolvedBy',
    'direction',
    'jobId',
    'targetPipelineId',
    'initiatorUid',
    'reason',
    'linkedInterruptId',
  ];

  /**
   * The controller under test.
   */
  protected InterruptApiController $controller;

  /**
   * The interrupt manager.
   */
  protected InterruptManagerInterface $manager;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Burn uid 1: the superuser bypasses all access checks.
    $this->createUser();

    $manager = $this->container->get('flowdrop_interrupt.manager');
    self::assertInstanceOf(InterruptManagerInterface::class, $manager);
    $this->manager = $manager;

    $this->controller = InterruptApiController::create($this->container);
  }

  /**
   * Switches the current user, defaulting to anonymous.
   */
  protected function actAs(?AccountInterface $account = NULL): void {
    $this->container->get('current_user')
      ->setAccount($account ?? new AnonymousUserSession());
  }

  /**
   * Creates a persisted pending interrupt.
   *
   * @param \Drupal\flowdrop_interrupt\Enum\InterruptType $type
   *   The interrupt type.
   * @param string|null $pipelineId
   *   The owning pipeline id, if any.
   * @param int|null $sessionId
   *   The owning session id, if any.
   * @param int|null $assignedToUid
   *   Explicit assignee uid; NULL assigns to the current user.
   * @param \Drupal\flowdrop_interrupt\Enum\InterruptDirection|null $direction
   *   The direction; NULL defaults to Outward.
   * @param array<string, mixed> $overrides
   *   Field overrides applied after creation, keyed by entity field name.
   */
  protected function makeInterrupt(
    InterruptType $type = InterruptType::Confirmation,
    ?string $pipelineId = NULL,
    ?int $sessionId = NULL,
    ?int $assignedToUid = NULL,
    ?InterruptDirection $direction = NULL,
    array $overrides = [],
  ): FlowDropInterruptInterface {
    $interrupt = $this->manager->create(new InterruptCreationData(
      type: $type,
      workflowId: 'api_fixture',
      nodeId: 'node.1',
      message: 'Proceed?',
      pipelineId: $pipelineId,
      sessionId: $sessionId,
      assignedToUid: $assignedToUid,
      direction: $direction,
    ));

    if ($overrides !== []) {
      foreach ($overrides as $field => $value) {
        $interrupt->set($field, $value);
      }
      $interrupt->save();
    }

    return $interrupt;
  }

  /**
   * Returns the interrupt's UUID as a non-empty string.
   */
  protected function uuidOf(FlowDropInterruptInterface $interrupt): string {
    $uuid = $interrupt->uuid();
    self::assertIsString($uuid);
    self::assertNotSame('', $uuid);
    return $uuid;
  }

  /**
   * Decodes a JSON response body into an array.
   *
   * @return array<string, mixed>
   *   The decoded envelope.
   */
  protected function decode(JsonResponse $response): array {
    $content = $response->getContent();
    self::assertIsString($content);
    $decoded = json_decode($content, TRUE, 512, JSON_THROW_ON_ERROR);
    self::assertIsArray($decoded);
    /** @var array<string, mixed> $decoded */
    return $decoded;
  }

  /**
   * Asserts a success envelope and returns its `data` member.
   */
  protected function assertSuccessEnvelope(JsonResponse $response): mixed {
    self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    $decoded = $this->decode($response);
    self::assertSame(['success', 'data'], array_keys($decoded));
    self::assertTrue($decoded['success']);
    return $decoded['data'];
  }

  /**
   * Asserts an error envelope with the given status, returning the message.
   *
   * @param \Symfony\Component\HttpFoundation\JsonResponse $response
   *   The refusal response.
   * @param int $status
   *   The expected HTTP status code.
   * @param string $errorCode
   *   The expected stable `error_code` (API-8). Every refusal this door
   *   returns carries one, so there is no uncoded case to express.
   */
  protected function assertErrorEnvelope(JsonResponse $response, int $status, string $errorCode): string {
    self::assertSame($status, $response->getStatusCode());
    $decoded = $this->decode($response);
    self::assertSame(['success', 'error', 'error_code'], array_keys($decoded));
    self::assertSame($errorCode, $decoded['error_code']);
    self::assertFalse($decoded['success']);
    self::assertArrayNotHasKey('data', $decoded);
    $error = $decoded['error'];
    self::assertIsString($error);
    return $error;
  }

  /**
   * Asserts a decoded payload is exactly the contracted interrupt entry.
   *
   * @return array<string, mixed>
   *   The payload, narrowed.
   */
  protected function assertInterruptPayload(mixed $payload): array {
    self::assertIsArray($payload);
    /** @var array<string, mixed> $payload */
    self::assertSame(
      self::PAYLOAD_KEYS,
      array_keys($payload),
      'The interrupt payload key set and order are the fdnpm contract.'
    );
    return $payload;
  }

  /**
   * Builds a JSON POST request.
   */
  protected function jsonRequest(string $body): Request {
    return Request::create(
      '/api/flowdrop/interrupts/x',
      'POST',
      [],
      [],
      [],
      ['CONTENT_TYPE' => 'application/json'],
      $body
    );
  }

  /**
   * GET returns the full contracted payload, camelCase throughout.
   */
  public function testGetInterruptReturnsContractedPayload(): void {
    $viewer = $this->createUser(['view any flowdrop interrupts']);
    $this->actAs($viewer);

    $interrupt = $this->makeInterrupt(pipelineId: 'p-1', sessionId: 9);
    $uuid = $this->uuidOf($interrupt);

    $payload = $this->assertInterruptPayload(
      $this->assertSuccessEnvelope($this->controller->getInterrupt($uuid))
    );

    self::assertSame($uuid, $payload['id']);
    self::assertSame(InterruptType::Confirmation->value, $payload['type']);
    self::assertSame(InterruptStatus::Pending->value, $payload['status']);
    self::assertSame('Proceed?', $payload['message']);
    self::assertSame('node.1', $payload['nodeId']);
    self::assertSame('api_fixture', $payload['workflowId']);
    self::assertSame('p-1', $payload['pipelineId']);
    self::assertSame(9, $payload['sessionId']);
    self::assertSame(InterruptDirection::Outward->value, $payload['direction']);

    // Timestamps are ISO-8601 strings, never raw integers.
    $createdAt = $payload['createdAt'];
    self::assertIsString($createdAt);
    self::assertNotFalse(strtotime($createdAt));

    // Unset optional members are present-and-NULL, not omitted: an fdnpm
    // consumer reads the key, it does not test for its existence.
    self::assertNull($payload['resolvedAt']);
    self::assertNull($payload['resolvedBy']);
    self::assertNull($payload['expiresAt']);
    self::assertNull($payload['scheduledAt']);
    self::assertNull($payload['schema']);
    self::assertNull($payload['options']);
    self::assertNull($payload['context']);
  }

  /**
   * GET on an unknown UUID is a 404 error envelope.
   */
  public function testGetInterruptNotFound(): void {
    $this->actAs($this->createUser(['view any flowdrop interrupts']));

    self::assertSame(
      'Interrupt not found',
      $this->assertErrorEnvelope(
        $this->controller->getInterrupt('00000000-0000-0000-0000-000000000000'),
        Response::HTTP_NOT_FOUND,
        ApiErrorCode::NOT_FOUND
      )
    );
  }

  /**
   * GET without view access is a 403, not a 404 and not a payload.
   */
  public function testGetInterruptAccessDenied(): void {
    $owner = $this->createUser([]);
    $interrupt = $this->makeInterrupt(assignedToUid: (int) $owner->id());

    $this->actAs($this->createUser([]));

    self::assertSame(
      'Access denied',
      $this->assertErrorEnvelope(
        $this->controller->getInterrupt($this->uuidOf($interrupt)),
        Response::HTTP_FORBIDDEN,
        ApiErrorCode::ACCESS_DENIED
      )
    );
  }

  /**
   * A resolve answers with the resolved payload in the same shape.
   */
  public function testResolveInterruptReturnsResolvedPayload(): void {
    $owner = $this->createUser(['resolve own flowdrop interrupts']);
    $this->actAs($owner);
    $interrupt = $this->makeInterrupt(assignedToUid: (int) $owner->id());

    $response = $this->controller->resolveInterrupt(
      $this->uuidOf($interrupt),
      $this->jsonRequest('{"value": {"approved": true}}')
    );

    $payload = $this->assertInterruptPayload($this->assertSuccessEnvelope($response));
    self::assertSame(InterruptStatus::Resolved->value, $payload['status']);
    self::assertSame(['approved' => TRUE], $payload['responseData']);
    self::assertSame((int) $owner->id(), $payload['resolvedBy']);
    $resolvedAt = $payload['resolvedAt'];
    self::assertIsString($resolvedAt);
  }

  /**
   * A `value` key is required — and a NULL value is a legitimate answer.
   *
   * The check is `array_key_exists`, not `isset`, so `{"value": null}` is an
   * answer of NULL rather than a missing field.
   */
  public function testResolveInterruptRequiresValueKey(): void {
    $owner = $this->createUser(['resolve own flowdrop interrupts']);
    $this->actAs($owner);
    $interrupt = $this->makeInterrupt(assignedToUid: (int) $owner->id());
    $uuid = $this->uuidOf($interrupt);

    self::assertSame(
      'Missing required field: value',
      $this->assertErrorEnvelope(
        $this->controller->resolveInterrupt($uuid, $this->jsonRequest('{"other": 1}')),
        Response::HTTP_BAD_REQUEST,
        ApiErrorCode::INVALID_REQUEST_BODY
      )
    );

    $payload = $this->assertInterruptPayload($this->assertSuccessEnvelope(
      $this->controller->resolveInterrupt($uuid, $this->jsonRequest('{"value": null}'))
    ));
    self::assertSame(InterruptStatus::Resolved->value, $payload['status']);
    self::assertNull($payload['responseData']);
  }

  /**
   * Resolving an unknown interrupt is a 404, before any body validation runs.
   */
  public function testResolveInterruptNotFound(): void {
    $this->actAs($this->createUser(['resolve any flowdrop interrupts']));

    self::assertSame(
      'Interrupt not found',
      $this->assertErrorEnvelope(
        $this->controller->resolveInterrupt(
          '00000000-0000-0000-0000-000000000000',
          $this->jsonRequest('{"value": true}')
        ),
        Response::HTTP_NOT_FOUND,
        ApiErrorCode::NOT_FOUND
      )
    );
  }

  /**
   * Resolving someone else's interrupt is a 403.
   */
  public function testResolveInterruptAccessDenied(): void {
    $owner = $this->createUser([]);
    $interrupt = $this->makeInterrupt(assignedToUid: (int) $owner->id());

    $this->actAs($this->createUser(['resolve own flowdrop interrupts']));

    self::assertSame(
      'Access denied',
      $this->assertErrorEnvelope(
        $this->controller->resolveInterrupt(
          $this->uuidOf($interrupt),
          $this->jsonRequest('{"value": true}')
        ),
        Response::HTTP_FORBIDDEN,
        ApiErrorCode::ACCESS_DENIED
      )
    );
  }

  /**
   * Re-answering a settled interrupt is a 409 carrying the manager's wording.
   */
  public function testResolveInterruptAlreadySettledIsConflict(): void {
    $owner = $this->createUser(['resolve any flowdrop interrupts']);
    $this->actAs($owner);
    $interrupt = $this->makeInterrupt(assignedToUid: (int) $owner->id());
    $uuid = $this->uuidOf($interrupt);

    $this->assertSuccessEnvelope(
      $this->controller->resolveInterrupt($uuid, $this->jsonRequest('{"value": true}'))
    );

    // The manager's typed refusal names the condition (API-8): a settled row
    // is INTERRUPT_NOT_PENDING, never mistaken for the expiry case.
    $error = $this->assertErrorEnvelope(
      $this->controller->resolveInterrupt($uuid, $this->jsonRequest('{"value": false}')),
      Response::HTTP_CONFLICT,
      InterruptErrorCode::INTERRUPT_NOT_PENDING
    );
    self::assertStringContainsString('not in a resolvable state', $error);
  }

  /**
   * An expired interrupt is a 409, not a 404 and not a silent success.
   */
  public function testResolveExpiredInterruptIsConflict(): void {
    $owner = $this->createUser(['resolve any flowdrop interrupts']);
    $this->actAs($owner);
    $interrupt = $this->makeInterrupt(
      assignedToUid: (int) $owner->id(),
      overrides: ['expires' => time() - 60],
    );

    // Expiry is its own condition, and its own code: a caller that waited
    // too long is told exactly that, not "already answered".
    $error = $this->assertErrorEnvelope(
      $this->controller->resolveInterrupt(
        $this->uuidOf($interrupt),
        $this->jsonRequest('{"value": true}')
      ),
      Response::HTTP_CONFLICT,
      InterruptErrorCode::INTERRUPT_EXPIRED
    );
    self::assertStringContainsString('has expired', $error);
  }

  /**
   * A second resolution while the first holds the lock is its own refusal.
   *
   * Resolution is serialised per interrupt, and the refusal that comes out
   * of lock contention says nothing about the interrupt's state — it is
   * transient and retryable, which is why it carries its own code rather
   * than sharing one with the two settled conditions (API-8).
   *
   * The kernel `lock` service is `NullLockBackend`, which never refuses, so
   * contention is staged by wiring the manager to a backend that does.
   */
  public function testResolveUnderLockContentionIsItsOwnConflict(): void {
    $owner = $this->createUser(['resolve any flowdrop interrupts']);
    $this->actAs($owner);
    $interrupt = $this->makeInterrupt(assignedToUid: (int) $owner->id());

    $heldLock = new class() extends NullLockBackend {

      /**
       * The lock names this backend refused, in order.
       *
       * @var list<string>
       */
      public array $refused = [];

      /**
       * {@inheritdoc}
       */
      public function acquire($name, $timeout = 30.0) {
        $this->refused[] = (string) $name;
        return FALSE;
      }

    };

    $this->container->set('flowdrop_interrupt.manager', $this->managerWithLock($heldLock));
    $controller = InterruptApiController::create($this->container);

    $error = $this->assertErrorEnvelope(
      $controller->resolveInterrupt(
        $this->uuidOf($interrupt),
        $this->jsonRequest('{"value": true}')
      ),
      Response::HTTP_CONFLICT,
      InterruptErrorCode::RESOLUTION_IN_PROGRESS
    );
    self::assertStringContainsString('already in progress', $error);
    self::assertSame(
      ['flowdrop_interrupt_resolve_' . $this->uuidOf($interrupt)],
      $heldLock->refused,
      'The refusal came from the per-interrupt resolution lock, not elsewhere.'
    );

    // The refusal changed nothing: the row is still answerable.
    self::assertTrue(
      $this->manager->getInterrupt($this->uuidOf($interrupt))?->isPending() ?? FALSE
    );
  }

  /**
   * Builds a manager wired to the given lock backend.
   *
   * @param \Drupal\Core\Lock\LockBackendInterface $lock
   *   The lock backend the manager serialises resolution with.
   */
  private function managerWithLock(LockBackendInterface $lock): InterruptManager {
    $entityTypeManager = $this->container->get('entity_type.manager');
    self::assertInstanceOf(EntityTypeManagerInterface::class, $entityTypeManager);
    $currentUser = $this->container->get('current_user');
    self::assertInstanceOf(AccountProxyInterface::class, $currentUser);
    $logger = $this->container->get('logger.channel.flowdrop_interrupt');
    self::assertInstanceOf(LoggerInterface::class, $logger);
    $dispatcher = $this->container->get('event_dispatcher');
    self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
    $factory = $this->container->get('flowdrop_interrupt.factory');
    self::assertInstanceOf(InterruptFactoryInterface::class, $factory);
    $repository = $this->container->get('entity.repository');
    self::assertInstanceOf(EntityRepositoryInterface::class, $repository);

    return new InterruptManager(
      $entityTypeManager,
      $currentUser,
      $logger,
      $dispatcher,
      $lock,
      $factory,
      $repository,
    );
  }

  /**
   * The callback route answers an outward external_call and nothing else.
   *
   * The type guard is the substance: a direction-only guard would let a
   * callback credential answer a human's approval prompt.
   */
  public function testCallbackResolvesOnlyOutwardExternalCall(): void {
    $this->actAs();

    $external = $this->makeInterrupt(
      type: InterruptType::ExternalCall,
      direction: InterruptDirection::Outward,
    );

    $payload = $this->assertInterruptPayload($this->assertSuccessEnvelope(
      $this->controller->callbackResolveInterrupt(
        $this->uuidOf($external),
        $this->jsonRequest('{"value": {"ok": true}}')
      )
    ));
    self::assertSame(InterruptStatus::Resolved->value, $payload['status']);
    // A machine caller is not a user: the answer is unattributed.
    self::assertNull($payload['resolvedBy']);
  }

  /**
   * A HITL interrupt is refused by the callback route with a 409.
   */
  public function testCallbackRefusesNonExternalCallType(): void {
    $this->actAs();
    $confirmation = $this->makeInterrupt(type: InterruptType::Confirmation);
    $uuid = $this->uuidOf($confirmation);

    $error = $this->assertErrorEnvelope(
      $this->controller->callbackResolveInterrupt(
        $uuid,
        $this->jsonRequest('{"value": true}')
      ),
      Response::HTTP_CONFLICT,
      InterruptErrorCode::CALLBACK_WRONG_TYPE
    );
    self::assertStringContainsString('only external_call interrupts', $error);
    self::assertStringContainsString($uuid, $error);

    // The refusal left the row answerable by a human.
    self::assertSame(
      InterruptStatus::Pending,
      $this->manager->getInterrupt($uuid)?->getStatus()
    );
  }

  /**
   * An inward-stamped external_call is refused by the direction guard.
   */
  public function testCallbackRefusesInwardDirection(): void {
    $this->actAs();
    $inward = $this->makeInterrupt(
      type: InterruptType::ExternalCall,
      direction: InterruptDirection::Inward,
    );

    $error = $this->assertErrorEnvelope(
      $this->controller->callbackResolveInterrupt(
        $this->uuidOf($inward),
        $this->jsonRequest('{"value": true}')
      ),
      Response::HTTP_CONFLICT,
      InterruptErrorCode::CALLBACK_WRONG_DIRECTION
    );
    self::assertStringContainsString('inward signal', $error);
  }

  /**
   * The callback route's not-found and missing-field arms.
   */
  public function testCallbackNotFoundAndMissingValue(): void {
    $this->actAs();

    self::assertSame(
      'Missing required field: value',
      $this->assertErrorEnvelope(
        $this->controller->callbackResolveInterrupt(
          '00000000-0000-0000-0000-000000000000',
          $this->jsonRequest('{}')
        ),
        Response::HTTP_BAD_REQUEST,
        ApiErrorCode::INVALID_REQUEST_BODY
      )
    );

    self::assertSame(
      'Interrupt not found',
      $this->assertErrorEnvelope(
        $this->controller->callbackResolveInterrupt(
          '00000000-0000-0000-0000-000000000000',
          $this->jsonRequest('{"value": true}')
        ),
        Response::HTTP_NOT_FOUND,
        ApiErrorCode::NOT_FOUND
      )
    );
  }

  /**
   * A callback answer to an expired external call is a 409.
   */
  public function testCallbackExpiredIsConflict(): void {
    $this->actAs();
    $expired = $this->makeInterrupt(
      type: InterruptType::ExternalCall,
      direction: InterruptDirection::Outward,
      overrides: ['expires' => time() - 60],
    );

    // The callback door publishes the same code for the same condition as
    // the human resolve route — a code names a condition, not a door (API-8).
    $error = $this->assertErrorEnvelope(
      $this->controller->callbackResolveInterrupt(
        $this->uuidOf($expired),
        $this->jsonRequest('{"value": true}')
      ),
      Response::HTTP_CONFLICT,
      InterruptErrorCode::INTERRUPT_EXPIRED
    );
    self::assertStringContainsString('has expired', $error);
  }

  /**
   * Cancel answers with the cancelled payload, reloaded after the write.
   */
  public function testCancelInterruptReturnsCancelledPayload(): void {
    $owner = $this->createUser(['cancel own flowdrop interrupts']);
    $this->actAs($owner);
    $interrupt = $this->makeInterrupt(assignedToUid: (int) $owner->id());

    $payload = $this->assertInterruptPayload($this->assertSuccessEnvelope(
      $this->controller->cancelInterrupt($this->uuidOf($interrupt))
    ));
    self::assertSame(InterruptStatus::Cancelled->value, $payload['status']);
  }

  /**
   * Cancel's not-found, access-denied and already-settled arms.
   */
  public function testCancelInterruptRefusalArms(): void {
    $owner = $this->createUser(['cancel any flowdrop interrupts']);
    $this->actAs($owner);

    self::assertSame(
      'Interrupt not found',
      $this->assertErrorEnvelope(
        $this->controller->cancelInterrupt('00000000-0000-0000-0000-000000000000'),
        Response::HTTP_NOT_FOUND,
        ApiErrorCode::NOT_FOUND
      )
    );

    $interrupt = $this->makeInterrupt();
    $uuid = $this->uuidOf($interrupt);
    $this->assertSuccessEnvelope($this->controller->cancelInterrupt($uuid));

    $error = $this->assertErrorEnvelope(
      $this->controller->cancelInterrupt($uuid),
      Response::HTTP_CONFLICT,
      InterruptErrorCode::NOT_CANCELLABLE
    );
    self::assertSame(
      'Cannot cancel interrupt: status is ' . InterruptStatus::Cancelled->value,
      $error
    );

    // A viewer without cancel access gets 403, never the conflict detail.
    $stranger = $this->createUser([]);
    $victim = $this->makeInterrupt(assignedToUid: (int) $owner->id());
    $this->actAs($stranger);
    self::assertSame(
      'Access denied',
      $this->assertErrorEnvelope(
        $this->controller->cancelInterrupt($this->uuidOf($victim)),
        Response::HTTP_FORBIDDEN,
        ApiErrorCode::ACCESS_DENIED
      )
    );
  }

  /**
   * The session list is a JSON array of contracted payloads.
   */
  public function testListSessionInterruptsReturnsArrayOfPayloads(): void {
    $viewer = $this->createUser(['view any flowdrop interrupts']);
    $this->actAs($viewer);

    $session = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_session')
      ->create(['title' => 'API fixture']);
    $session->save();
    $sessionUuid = $session->uuid();
    self::assertIsString($sessionUuid);

    $this->makeInterrupt(sessionId: (int) $session->id());
    $this->makeInterrupt(sessionId: (int) $session->id());

    $data = $this->assertSuccessEnvelope(
      $this->controller->listSessionInterrupts($sessionUuid)
    );
    self::assertIsArray($data);
    self::assertCount(2, $data);
    self::assertSame([0, 1], array_keys($data));
    foreach ($data as $entry) {
      $this->assertInterruptPayload($entry);
    }
  }

  /**
   * An unknown session is a 404, not an empty list.
   */
  public function testListSessionInterruptsUnknownSession(): void {
    $this->actAs($this->createUser(['view any flowdrop interrupts']));

    self::assertSame(
      'Session not found',
      $this->assertErrorEnvelope(
        $this->controller->listSessionInterrupts('00000000-0000-0000-0000-000000000000'),
        Response::HTTP_NOT_FOUND,
        ApiErrorCode::NOT_FOUND
      )
    );
  }

  /**
   * The session list is access-filtered and stays a sequential array.
   *
   * `array_filter` preserves keys; without the reindex a list whose first
   * entry was filtered out would serialise as a JSON object and break every
   * consumer iterating it as an array.
   */
  public function testListSessionInterruptsIsFilteredAndReindexed(): void {
    $owner = $this->createUser(['view own flowdrop interrupts']);

    $session = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_session')
      ->create(['title' => 'API fixture']);
    $session->save();
    $sessionUuid = $session->uuid();
    self::assertIsString($sessionUuid);

    // The first row belongs to somebody else and must be filtered out.
    $stranger = $this->createUser([]);
    $this->makeInterrupt(
      sessionId: (int) $session->id(),
      assignedToUid: (int) $stranger->id(),
    );
    $mine = $this->makeInterrupt(
      sessionId: (int) $session->id(),
      assignedToUid: (int) $owner->id(),
    );

    $this->actAs($owner);
    $response = $this->controller->listSessionInterrupts($sessionUuid);
    $data = $this->assertSuccessEnvelope($response);
    self::assertIsArray($data);
    self::assertCount(1, $data);
    self::assertSame([0], array_keys($data));
    $payload = $this->assertInterruptPayload($data[0]);
    self::assertSame($this->uuidOf($mine), $payload['id']);

    // And it really is a JSON array on the wire, not an object.
    $content = $response->getContent();
    self::assertIsString($content);
    self::assertStringContainsString('"data":[{', $content);
  }

  /**
   * The pipeline list is access-filtered, reindexed, and scoped.
   */
  public function testListPipelineInterrupts(): void {
    $owner = $this->createUser(['view own flowdrop interrupts']);
    $stranger = $this->createUser([]);

    $this->makeInterrupt(
      pipelineId: 'p-list',
      assignedToUid: (int) $stranger->id(),
    );
    $mine = $this->makeInterrupt(
      pipelineId: 'p-list',
      assignedToUid: (int) $owner->id(),
    );
    $this->makeInterrupt(
      pipelineId: 'p-other',
      assignedToUid: (int) $owner->id(),
    );

    $this->actAs($owner);
    $data = $this->assertSuccessEnvelope(
      $this->controller->listPipelineInterrupts('p-list')
    );
    self::assertIsArray($data);
    self::assertSame([0], array_keys($data));
    $payload = $this->assertInterruptPayload($data[0]);
    self::assertSame($this->uuidOf($mine), $payload['id']);
    self::assertSame('p-list', $payload['pipelineId']);

    // A pipeline with no interrupts answers with an empty array, not an error.
    $empty = $this->assertSuccessEnvelope(
      $this->controller->listPipelineInterrupts('p-nothing')
    );
    self::assertSame([], $empty);
  }

  /**
   * The user inbox lists the caller's own pending interrupts.
   */
  public function testListUserInterruptsIsScopedToTheCaller(): void {
    $owner = $this->createUser([]);
    $stranger = $this->createUser([]);

    $mine = $this->makeInterrupt(assignedToUid: (int) $owner->id());
    $this->makeInterrupt(assignedToUid: (int) $stranger->id());

    $this->actAs($owner);
    $data = $this->assertSuccessEnvelope($this->controller->listUserInterrupts());
    self::assertIsArray($data);
    self::assertCount(1, $data);
    $payload = $this->assertInterruptPayload($data[0]);
    self::assertSame($this->uuidOf($mine), $payload['id']);

    // Settled rows leave the inbox.
    $this->manager->cancelInterrupt($this->uuidOf($mine));
    self::assertSame([], $this->assertSuccessEnvelope(
      $this->controller->listUserInterrupts()
    ));
  }

  /**
   * An anonymous caller's inbox is the uid-0 bucket of unassigned rows.
   *
   * `listUserInterrupts()` casts the current user's id and queries `uid`
   * directly, with no positive-uid guard and no access filter — so for an
   * anonymous caller it returns the unassigned (uid 0) interrupts a run with
   * no initiator raises (RT-GATE-13). Pinned as current behaviour; it is the
   * deliberate unassigned-visibility feature, not the uid-0 ownership hazard,
   * but note the endpoint does NOT apply the gate-only narrowing the inbox
   * form applies, and it does not `access()`-filter its results the way the
   * session and pipeline lists do.
   */
  public function testAnonymousInboxReturnsUnassignedRows(): void {
    $this->actAs();
    $unassigned = $this->makeInterrupt();

    $assignee = $this->createUser([]);
    $this->makeInterrupt(assignedToUid: (int) $assignee->id());

    $data = $this->assertSuccessEnvelope($this->controller->listUserInterrupts());
    self::assertIsArray($data);
    self::assertCount(1, $data);
    $payload = $this->assertInterruptPayload($data[0]);
    self::assertSame($this->uuidOf($unassigned), $payload['id']);
  }

}
