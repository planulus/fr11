<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Kernel;

use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_interrupt\DTO\InterruptCreationData;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptDirection;
use Drupal\flowdrop_interrupt\Enum\InterruptStatus;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_interrupt\Event\InterruptCancelledEvent;
use Drupal\flowdrop_interrupt\Event\InterruptExpiredEvent;
use Drupal\flowdrop_interrupt\Event\InterruptResolvedEvent;
use Drupal\flowdrop_interrupt\Service\InterruptManager;
use Drupal\flowdrop_interrupt\Service\InterruptManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Pins the HITL lifecycle around the confirmation gate.
 *
 * `ConfirmationGate` decides whether a question is asked; this is the
 * lifecycle that creates, routes, expires and resolves the question. The
 * arms that matter are the ones nothing else observes:
 *
 * - resolution is **lock-guarded and consume-once** — a second answer to the
 *   same interrupt is refused, and while one resolution is in flight the
 *   named lock is genuinely held (RT-GATE-2's consume-once discipline at the
 *   storage layer the gate sits on);
 * - **three distinct expiry behaviours**: the cron sweep expires overdue
 *   pending rows and announces each one (INT-18's trigger); an inline
 *   resolve of an overdue row expires it, persists that, and refuses without
 *   announcing; and an interrupt with no expiry sentinel is never swept at
 *   all;
 * - **uid-0 rows are addressable** — an unassigned interrupt (cron, webhook,
 *   anonymous trigger; RT-GATE-13) is retrievable by querying uid 0, which is
 *   the only handle the inbox fallback has on it.
 *
 * Covers spec-registry: RT-GATE-2 (consume-once, at the storage layer).
 * Covers spec-registry: RT-GATE-13 (unassigned rows stay addressable).
 * Covers spec-registry: INT-18 (the sweep that raises InterruptExpiredEvent).
 * Covers spec-registry: INT-23 (the 0/NULL no-expiry sentinel, and the one
 * observable that separates the sweep's expiry from the inline one: only the
 * sweep dispatches InterruptExpiredEvent).
 *
 * @group flowdrop_interrupt
 */
#[Group('flowdrop_interrupt')]
#[RunTestsInSeparateProcesses]
class InterruptManagerLifecycleTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * The interrupt manager under test.
   */
  protected InterruptManagerInterface $manager;

  /**
   * Events captured from the dispatcher, keyed by event name.
   *
   * @var array<string, array<int, object>>
   */
  protected array $captured = [];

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

    $dispatcher = $this->container->get('event_dispatcher');
    foreach ([
      InterruptResolvedEvent::NAME,
      InterruptCancelledEvent::NAME,
      InterruptExpiredEvent::NAME,
    ] as $name) {
      $this->captured[$name] = [];
      $dispatcher->addListener(
        $name,
        function (object $event) use ($name): void {
          $this->captured[$name][] = $event;
        },
        // After the module's own subscribers so nothing is missed.
        -1000
      );
    }
  }

  /**
   * Creates a persisted pending interrupt through the manager.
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
      workflowId: 'lifecycle_fixture',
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
   * Reloads an interrupt straight from storage, bypassing static caches.
   */
  protected function reload(FlowDropInterruptInterface $interrupt): FlowDropInterruptInterface {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_interrupt');
    $storage->resetCache([(int) $interrupt->id()]);
    $reloaded = $storage->load((int) $interrupt->id());
    self::assertInstanceOf(FlowDropInterruptInterface::class, $reloaded);
    return $reloaded;
  }

  /**
   * Creation persists a pending, outward-by-default, addressable interrupt.
   */
  public function testCreatePersistsPendingInterrupt(): void {
    $interrupt = $this->makeInterrupt(pipelineId: 'p-create', sessionId: 7);

    self::assertSame(InterruptStatus::Pending, $interrupt->getStatus());
    self::assertSame(InterruptDirection::Outward, $interrupt->getDirection());
    self::assertSame('p-create', $interrupt->getPipelineId());

    // The UUID is the only handle every other API takes.
    $found = $this->manager->getInterrupt($this->uuidOf($interrupt));
    self::assertInstanceOf(FlowDropInterruptInterface::class, $found);
    self::assertSame($interrupt->id(), $found->id());
  }

  /**
   * An unknown UUID resolves to NULL rather than throwing.
   */
  public function testGetInterruptUnknownUuidIsNull(): void {
    self::assertNull($this->manager->getInterrupt('00000000-0000-0000-0000-000000000000'));
    self::assertNull($this->manager->getInterrupt(''));
  }

  /**
   * Resolution stamps the answer, the answering user, and announces it.
   */
  public function testResolveInterruptStampsAnswerAndAnnounces(): void {
    $interrupt = $this->makeInterrupt();
    $uuid = $this->uuidOf($interrupt);

    $resolved = $this->manager->resolveInterrupt($uuid, ['approved' => TRUE], 42);

    self::assertInstanceOf(FlowDropInterruptInterface::class, $resolved);
    self::assertSame(InterruptStatus::Resolved, $resolved->getStatus());
    self::assertSame(['approved' => TRUE], $resolved->getResponseData());
    self::assertSame(42, $resolved->getResolvedBy());

    self::assertCount(1, $this->captured[InterruptResolvedEvent::NAME]);
    $event = $this->captured[InterruptResolvedEvent::NAME][0];
    self::assertInstanceOf(InterruptResolvedEvent::class, $event);
    self::assertSame(42, $event->resolvedBy);
    self::assertSame(['approved' => TRUE], $event->responseData);
  }

  /**
   * With no explicit user id the answer is attributed to the current user.
   *
   * An anonymous resolver leaves `resolvedBy` NULL rather than stamping uid 0
   * — uid 0 is "unassigned", not "answered by user zero".
   */
  public function testResolveInterruptAttributionFallsBackToCurrentUser(): void {
    $account = $this->createUser([]);
    $this->container->get('current_user')->setAccount($account);

    $authenticated = $this->makeInterrupt();
    $resolved = $this->manager->resolveInterrupt($this->uuidOf($authenticated), 'yes');
    self::assertInstanceOf(FlowDropInterruptInterface::class, $resolved);
    self::assertSame((int) $account->id(), $resolved->getResolvedBy());

    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $anonymous = $this->makeInterrupt();
    $resolvedAnon = $this->manager->resolveInterrupt($this->uuidOf($anonymous), 'yes');
    self::assertInstanceOf(FlowDropInterruptInterface::class, $resolvedAnon);
    self::assertNull($resolvedAnon->getResolvedBy());
  }

  /**
   * Resolving an unknown interrupt returns NULL and announces nothing.
   */
  public function testResolveUnknownInterruptReturnsNull(): void {
    self::assertNull(
      $this->manager->resolveInterrupt('00000000-0000-0000-0000-000000000000', 'yes')
    );
    self::assertSame([], $this->captured[InterruptResolvedEvent::NAME]);
  }

  /**
   * Consent is consumed once: the second answer to the same row is refused.
   *
   * The first resolution moves the row out of Pending, so the second entry
   * fails the resolvable-state check rather than silently overwriting the
   * first answer.
   */
  public function testConsentIsConsumedOnce(): void {
    $interrupt = $this->makeInterrupt();
    $uuid = $this->uuidOf($interrupt);

    $first = $this->manager->resolveInterrupt($uuid, 'first');
    self::assertInstanceOf(FlowDropInterruptInterface::class, $first);

    try {
      $this->manager->resolveInterrupt($uuid, 'second');
      self::fail('A second resolution of the same interrupt must be refused.');
    }
    catch (\InvalidArgumentException $e) {
      self::assertStringContainsString('not in a resolvable state', $e->getMessage());
      self::assertStringContainsString(InterruptStatus::Resolved->value, $e->getMessage());
    }

    // The first answer survives the refused second attempt.
    self::assertSame('first', $this->reload($interrupt)->getResponseData());
    self::assertCount(1, $this->captured[InterruptResolvedEvent::NAME]);
  }

  /**
   * The resolution lock is genuinely held for the duration of a resolution.
   *
   * A test that only consumes once proves nothing about the guard. The
   * contention is modelled with two independent `DatabaseLockBackend`
   * instances over the same database — a lock backend re-acquires its own
   * held lock silently, so a single backend can never observe its own
   * contention and a same-instance test would pass against no guard at all.
   * The foreign holder stands in for the concurrent request.
   */
  public function testResolutionIsLockGuarded(): void {
    $database = $this->container->get('database');
    // Two backends, two owners: this is the second request.
    $foreignLock = new DatabaseLockBackend($database);
    $manager = $this->managerWithLock(new DatabaseLockBackend($database));

    $interrupt = $this->makeInterrupt();
    $uuid = $this->uuidOf($interrupt);
    $lockName = "flowdrop_interrupt_resolve_{$uuid}";

    self::assertTrue(
      $foreignLock->acquire($lockName, 30),
      'The concurrent request must hold the lock first.'
    );

    try {
      $manager->resolveInterrupt($uuid, 'concurrent');
      self::fail('Resolution must refuse while the row lock is held elsewhere.');
    }
    catch (\InvalidArgumentException $e) {
      self::assertStringContainsString('already in progress', $e->getMessage());
    }

    // The refusal changed nothing — no partial resolution, no event.
    self::assertSame(InterruptStatus::Pending, $this->reload($interrupt)->getStatus());
    self::assertSame([], $this->captured[InterruptResolvedEvent::NAME]);

    $foreignLock->release($lockName);

    // With the lock free the same call succeeds.
    $resolved = $manager->resolveInterrupt($uuid, 'sequential');
    self::assertInstanceOf(FlowDropInterruptInterface::class, $resolved);

    // …and the manager released it again in its finally block, which the
    // foreign holder can only observe if the release really happened.
    self::assertTrue(
      $foreignLock->acquire($lockName, 30),
      'The manager must release the lock in its finally block.'
    );
    $foreignLock->release($lockName);
  }

  /**
   * An answer that lands between a caller's load and the lock is not repeated.
   *
   * Covers spec-registry: INT-3 (resolution is consume-once). The timer sweep
   * loads its due interrupts, then resolves each one; a person who answers in
   * between has already resolved it and resumed the run. The check made under
   * the lock must read the stored row, not the copy the request cached before
   * the lock was taken, or the sweep resolves and resumes a second time.
   */
  public function testAnswerBetweenLoadAndLockIsNotResolvedAgain(): void {
    $interrupt = $this->makeInterrupt();
    $uuid = $this->uuidOf($interrupt);

    // This request has the interrupt cached as pending (the sweep's load).
    $this->container->get('entity_type.manager')->getStorage('flowdrop_interrupt')->resetCache();
    $cached = $this->manager->getInterrupt($uuid);
    self::assertInstanceOf(FlowDropInterruptInterface::class, $cached);
    self::assertSame(InterruptStatus::Pending, $cached->getStatus());

    // A person answers meanwhile, in another request: written behind the cache.
    $this->container->get('database')->update('flowdrop_interrupt')
      ->fields(['status' => InterruptStatus::Resolved->value])
      ->condition('id', $interrupt->id())
      ->execute();

    try {
      $this->manager->resolveInterrupt($uuid, 'second answer');
      self::fail('An interrupt that is no longer pending must not be resolved again.');
    }
    catch (\InvalidArgumentException $e) {
      self::assertStringContainsString('not in a resolvable state', $e->getMessage());
    }
    self::assertSame([], $this->captured[InterruptResolvedEvent::NAME], 'No second resume is dispatched.');
  }

  /**
   * Builds a manager wired to a caller-supplied lock backend.
   *
   * Everything else comes from the container, so only the contention is
   * synthetic.
   */
  protected function managerWithLock(LockBackendInterface $lock): InterruptManagerInterface {
    return new InterruptManager(
      $this->container->get('entity_type.manager'),
      $this->container->get('current_user'),
      $this->container->get('logger.channel.flowdrop_interrupt'),
      $this->container->get('event_dispatcher'),
      $lock,
      $this->container->get('flowdrop_interrupt.factory'),
      $this->container->get('entity.repository'),
    );
  }

  /**
   * The lock is released even when resolution refuses the row.
   */
  public function testLockIsReleasedAfterRefusedResolution(): void {
    $database = $this->container->get('database');
    $manager = $this->managerWithLock(new DatabaseLockBackend($database));
    $foreignLock = new DatabaseLockBackend($database);

    $interrupt = $this->makeInterrupt();
    $uuid = $this->uuidOf($interrupt);
    $lockName = "flowdrop_interrupt_resolve_{$uuid}";

    self::assertTrue($manager->cancelInterrupt($uuid));

    try {
      $manager->resolveInterrupt($uuid, 'too late');
      self::fail('A cancelled interrupt is not resolvable.');
    }
    catch (\InvalidArgumentException) {
      // Expected: the throw happens inside the lock's try block.
    }

    // A refusal must not wedge the row: the next request can take the lock.
    self::assertTrue($foreignLock->acquire($lockName, 30));
    $foreignLock->release($lockName);
  }

  /**
   * Expiry arm 1 — the cron sweep expires overdue pending rows and announces.
   *
   * This is the arm INT-18 hangs off: each expired row raises an
   * InterruptExpiredEvent, which is what reaps the run it was holding open.
   */
  public function testExpiryArmSweepExpiresOverdueAndAnnounces(): void {
    $overdue = $this->makeInterrupt(overrides: ['expires' => time() - 60]);
    $future = $this->makeInterrupt(overrides: ['expires' => time() + 3600]);

    self::assertSame(1, $this->manager->expireOverdueInterrupts());

    self::assertSame(InterruptStatus::Expired, $this->reload($overdue)->getStatus());
    self::assertSame(InterruptStatus::Pending, $this->reload($future)->getStatus());

    self::assertCount(1, $this->captured[InterruptExpiredEvent::NAME]);
    $event = $this->captured[InterruptExpiredEvent::NAME][0];
    self::assertInstanceOf(InterruptExpiredEvent::class, $event);
    self::assertSame($overdue->id(), $event->interrupt->id());

    // A second sweep finds nothing left to do and announces nothing more.
    self::assertSame(0, $this->manager->expireOverdueInterrupts());
    self::assertCount(1, $this->captured[InterruptExpiredEvent::NAME]);
  }

  /**
   * Expiry arm 2 — an inline resolve of an overdue row expires it and refuses.
   *
   * Distinct from arm 1 in every observable: it is driven by the answering
   * request rather than cron, the expiry is persisted as a side effect of the
   * refusal, the caller gets an \InvalidArgumentException rather than a
   * count, and **no expired event is dispatched** — so this path does not
   * itself reap the pipeline.
   */
  public function testExpiryArmInlineResolveExpiresAndRefuses(): void {
    $interrupt = $this->makeInterrupt(overrides: ['expires' => time() - 60]);
    $uuid = $this->uuidOf($interrupt);

    try {
      $this->manager->resolveInterrupt($uuid, 'too late');
      self::fail('An overdue interrupt must not be resolvable.');
    }
    catch (\InvalidArgumentException $e) {
      self::assertStringContainsString('has expired', $e->getMessage());
    }

    // The refusal persisted the expiry rather than leaving a stale pending row.
    self::assertSame(InterruptStatus::Expired, $this->reload($interrupt)->getStatus());
    self::assertSame([], $this->captured[InterruptExpiredEvent::NAME]);
    self::assertSame([], $this->captured[InterruptResolvedEvent::NAME]);

    // Having already been expired inline, the sweep has nothing to expire.
    self::assertSame(0, $this->manager->expireOverdueInterrupts());
  }

  /**
   * Expiry arm 3 — the no-expiry sentinel is never swept.
   *
   * `expires` 0/NULL means "waits indefinitely". The sweep's `expires > 0`
   * guard is what keeps a sentinel row out of an `expires < now` match, and
   * without it every never-expiring interrupt would be expired on the first
   * cron tick. Distinct from arms 1 and 2 in that the row is untouched and
   * stays answerable.
   */
  public function testExpiryArmSentinelNeverExpires(): void {
    $sentinel = $this->makeInterrupt(overrides: ['expires' => 0]);
    $unset = $this->makeInterrupt();

    self::assertSame(0, $this->manager->expireOverdueInterrupts());
    self::assertSame([], $this->captured[InterruptExpiredEvent::NAME]);

    self::assertSame(InterruptStatus::Pending, $this->reload($sentinel)->getStatus());
    self::assertSame(InterruptStatus::Pending, $this->reload($unset)->getStatus());
    self::assertFalse($this->reload($sentinel)->isExpired());

    // And it stays answerable, which is the point of the sentinel.
    $resolved = $this->manager->resolveInterrupt($this->uuidOf($sentinel), 'still fine');
    self::assertInstanceOf(FlowDropInterruptInterface::class, $resolved);
    self::assertSame(InterruptStatus::Resolved, $resolved->getStatus());
  }

  /**
   * The sweep is bounded and drains oldest-expiry-first.
   */
  public function testExpireOverdueRespectsLimitAndOrdersByExpiry(): void {
    $now = time();
    $oldest = $this->makeInterrupt(overrides: ['expires' => $now - 300]);
    $middle = $this->makeInterrupt(overrides: ['expires' => $now - 200]);
    $newest = $this->makeInterrupt(overrides: ['expires' => $now - 100]);

    self::assertSame(2, $this->manager->expireOverdueInterrupts(2));
    self::assertSame(InterruptStatus::Expired, $this->reload($oldest)->getStatus());
    self::assertSame(InterruptStatus::Expired, $this->reload($middle)->getStatus());
    self::assertSame(InterruptStatus::Pending, $this->reload($newest)->getStatus());

    // An unbounded sweep drains the remainder.
    self::assertSame(1, $this->manager->expireOverdueInterrupts(NULL));
    self::assertSame(InterruptStatus::Expired, $this->reload($newest)->getStatus());
  }

  /**
   * Cleanup deletes settled rows past the age threshold and spares pending.
   */
  public function testCleanupOldInterruptsDeletesOnlySettledRows(): void {
    $settled = $this->makeInterrupt();
    $this->manager->cancelInterrupt($this->uuidOf($settled));
    $pending = $this->makeInterrupt();

    // Nothing is old enough yet.
    self::assertSame(0, $this->manager->cleanupOldInterrupts(86400));

    // Age the settled row past the threshold.
    $settledReloaded = $this->reload($settled);
    $settledReloaded->set('changed', time() - 90000)->save();

    self::assertSame(1, $this->manager->cleanupOldInterrupts(86400));

    $storage = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_interrupt');
    $storage->resetCache();
    self::assertNull($storage->load((int) $settled->id()));
    self::assertInstanceOf(
      FlowDropInterruptInterface::class,
      $storage->load((int) $pending->id())
    );
  }

  /**
   * Cleanup honours its per-run cap.
   */
  public function testCleanupOldInterruptsRespectsLimit(): void {
    for ($i = 0; $i < 3; $i++) {
      $interrupt = $this->makeInterrupt();
      $this->manager->cancelInterrupt($this->uuidOf($interrupt));
      $this->reload($interrupt)->set('changed', time() - 90000)->save();
    }

    self::assertSame(2, $this->manager->cleanupOldInterrupts(86400, 2));
    self::assertSame(1, $this->manager->cleanupOldInterrupts(86400, 2));
    self::assertSame(0, $this->manager->cleanupOldInterrupts(86400, 2));
  }

  /**
   * Session-scoped lookups list, count and test pending rows.
   */
  public function testSessionScopedLookups(): void {
    self::assertSame([], $this->manager->getPendingInterruptsForSession(11));
    self::assertFalse($this->manager->hasPendingInterruptsForSession(11));

    $first = $this->makeInterrupt(sessionId: 11);
    $this->makeInterrupt(sessionId: 11);
    $this->makeInterrupt(sessionId: 12);

    self::assertCount(2, $this->manager->getPendingInterruptsForSession(11));
    self::assertTrue($this->manager->hasPendingInterruptsForSession(11));
    self::assertCount(1, $this->manager->getPendingInterruptsForSession(12));

    // Settled rows drop out of the pending scope.
    $this->manager->cancelInterrupt($this->uuidOf($first));
    self::assertCount(1, $this->manager->getPendingInterruptsForSession(11));
  }

  /**
   * Pipeline-scoped lookups list, test and cancel pending rows.
   */
  public function testPipelineScopedLookups(): void {
    self::assertSame([], $this->manager->getPendingInterruptsForPipeline('p-1'));
    self::assertFalse($this->manager->hasPendingInterruptsForPipeline('p-1'));
    self::assertSame(0, $this->manager->cancelInterruptsForPipeline('p-1'));

    $this->makeInterrupt(pipelineId: 'p-1');
    $this->makeInterrupt(pipelineId: 'p-1');
    $other = $this->makeInterrupt(pipelineId: 'p-2');

    self::assertCount(2, $this->manager->getPendingInterruptsForPipeline('p-1'));
    self::assertTrue($this->manager->hasPendingInterruptsForPipeline('p-1'));

    self::assertSame(2, $this->manager->cancelInterruptsForPipeline('p-1'));
    self::assertCount(2, $this->captured[InterruptCancelledEvent::NAME]);
    self::assertSame([], $this->manager->getPendingInterruptsForPipeline('p-1'));
    self::assertSame(InterruptStatus::Pending, $this->reload($other)->getStatus());
  }

  /**
   * Cancelling a session's interrupts announces each one.
   */
  public function testCancelInterruptsForSession(): void {
    self::assertSame(0, $this->manager->cancelInterruptsForSession(21));

    $this->makeInterrupt(sessionId: 21);
    $this->makeInterrupt(sessionId: 21);
    $survivor = $this->makeInterrupt(sessionId: 22);

    self::assertSame(2, $this->manager->cancelInterruptsForSession(21));
    self::assertCount(2, $this->captured[InterruptCancelledEvent::NAME]);
    self::assertSame(InterruptStatus::Pending, $this->reload($survivor)->getStatus());
  }

  /**
   * Workflow-scoped listing filters by workflow and pending status.
   */
  public function testGetPendingInterruptsForWorkflow(): void {
    self::assertSame([], $this->manager->getPendingInterruptsForWorkflow('lifecycle_fixture'));

    $first = $this->makeInterrupt();
    $this->makeInterrupt();

    self::assertCount(2, $this->manager->getPendingInterruptsForWorkflow('lifecycle_fixture'));
    self::assertSame([], $this->manager->getPendingInterruptsForWorkflow('other_workflow'));

    $this->manager->cancelInterrupt($this->uuidOf($first));
    self::assertCount(1, $this->manager->getPendingInterruptsForWorkflow('lifecycle_fixture'));
  }

  /**
   * Type-scoped listing filters by type and pending status.
   */
  public function testGetPendingInterruptsByType(): void {
    self::assertSame([], $this->manager->getPendingInterruptsByType(InterruptType::Choice));

    $this->makeInterrupt(type: InterruptType::Choice);
    $this->makeInterrupt(type: InterruptType::Confirmation);

    self::assertCount(1, $this->manager->getPendingInterruptsByType(InterruptType::Choice));
    self::assertCount(1, $this->manager->getPendingInterruptsByType(InterruptType::Confirmation));
    self::assertSame([], $this->manager->getPendingInterruptsByType(InterruptType::Timer));
  }

  /**
   * An unassigned (uid 0) interrupt stays addressable through the inbox query.
   *
   * A run with no initiator — cron, webhook, anonymous trigger — persists its
   * question against uid 0. That is deliberate (RT-GATE-13), not the uid-0
   * ownership hazard: `getPendingInterruptsForUser()` is a plain uid filter
   * with no positive-uid guard, so querying uid 0 is exactly how the inbox
   * fallback finds unassigned rows. Pinned as current behaviour: nothing here
   * makes uid 0 an owner, and an assigned row never leaks into the uid-0
   * bucket.
   */
  public function testUnassignedInterruptsAreAddressableByUidZero(): void {
    $this->container->get('current_user')
      ->setAccount(new AnonymousUserSession());

    $unassigned = $this->makeInterrupt();
    self::assertSame(0, (int) $unassigned->getOwnerId());

    $assignee = $this->createUser([]);
    $assigned = $this->makeInterrupt(assignedToUid: (int) $assignee->id());

    $inboxOfNobody = $this->manager->getPendingInterruptsForUser(0);
    self::assertCount(1, $inboxOfNobody);
    self::assertSame($unassigned->id(), $inboxOfNobody[0]->id());
    self::assertSame(1, $this->manager->countPendingInterruptsForUser(0));

    $inboxOfAssignee = $this->manager->getPendingInterruptsForUser((int) $assignee->id());
    self::assertCount(1, $inboxOfAssignee);
    self::assertSame($assigned->id(), $inboxOfAssignee[0]->id());
    self::assertSame(1, $this->manager->countPendingInterruptsForUser((int) $assignee->id()));

    // A user with neither sees an empty inbox.
    $stranger = $this->createUser([]);
    self::assertSame([], $this->manager->getPendingInterruptsForUser((int) $stranger->id()));
    self::assertSame(0, $this->manager->countPendingInterruptsForUser((int) $stranger->id()));
  }

  /**
   * A pipeline's pending interrupt of a given type is found oldest-first.
   */
  public function testFindPendingInterruptOnPipeline(): void {
    // An empty pipeline id is refused before the query runs.
    self::assertNull(
      $this->manager->findPendingInterruptOnPipeline(InterruptType::Confirmation, '')
    );
    self::assertNull(
      $this->manager->findPendingInterruptOnPipeline(InterruptType::Confirmation, 'p-none')
    );

    $first = $this->makeInterrupt(
      type: InterruptType::Confirmation,
      pipelineId: 'p-find',
      overrides: ['created' => time() - 100],
    );
    $this->makeInterrupt(type: InterruptType::Confirmation, pipelineId: 'p-find');
    $this->makeInterrupt(type: InterruptType::Choice, pipelineId: 'p-find');

    $found = $this->manager->findPendingInterruptOnPipeline(
      InterruptType::Confirmation,
      'p-find'
    );
    self::assertInstanceOf(FlowDropInterruptInterface::class, $found);
    self::assertSame($first->id(), $found->id());

    // A settled row is not a match.
    $this->manager->cancelInterrupt($this->uuidOf($first));
    $next = $this->manager->findPendingInterruptOnPipeline(
      InterruptType::Confirmation,
      'p-find'
    );
    self::assertInstanceOf(FlowDropInterruptInterface::class, $next);
    self::assertNotSame($first->id(), $next->id());
  }

  /**
   * Linked interrupts are found by the id they are gated on.
   */
  public function testGetPendingInterruptsLinkedTo(): void {
    self::assertSame([], $this->manager->getPendingInterruptsLinkedTo(''));
    self::assertSame([], $this->manager->getPendingInterruptsLinkedTo('no-such-uuid'));

    $parent = $this->makeInterrupt();
    $parentUuid = $this->uuidOf($parent);

    $child = $this->makeInterrupt(overrides: ['linked_interrupt_id' => $parentUuid]);
    $this->makeInterrupt();

    $linked = $this->manager->getPendingInterruptsLinkedTo($parentUuid);
    self::assertCount(1, $linked);
    self::assertSame($child->id(), $linked[0]->id());

    $this->manager->cancelInterrupt($this->uuidOf($child));
    self::assertSame([], $this->manager->getPendingInterruptsLinkedTo($parentUuid));
  }

  /**
   * Inward signals are found by the pipeline they target, not the one they own.
   */
  public function testFindPendingInwardSignal(): void {
    self::assertNull($this->manager->findPendingInwardSignal('p-target'));

    // An outward interrupt on the same pipeline is not an inward signal.
    $this->makeInterrupt(pipelineId: 'p-target', direction: InterruptDirection::Outward);
    self::assertNull($this->manager->findPendingInwardSignal('p-target'));

    $signal = $this->makeInterrupt(
      type: InterruptType::Cancel,
      direction: InterruptDirection::Inward,
      overrides: ['target_pipeline_id' => 'p-target'],
    );

    // Observe through a handle resolved after the signal was created, so the
    // "now it is there" read is a genuinely independent observation of storage
    // rather than a repeat of the call expression that returned NULL above.
    $repository = $this->container->get('flowdrop_interrupt.manager');
    self::assertInstanceOf(InterruptManagerInterface::class, $repository);
    $found = $repository->findPendingInwardSignal('p-target');
    self::assertInstanceOf(FlowDropInterruptInterface::class, $found);
    self::assertSame($signal->id(), $found->id());
  }

  /**
   * Direction-scoped cancellation reaps only its own half of the pipeline.
   *
   * An outward interrupt is owned by the pipeline that raised it
   * (`pipeline_id`); an inward signal acts on a pipeline it does not own
   * (`target_pipeline_id`). The two reapers are deliberately separate and
   * neither touches the other's rows.
   */
  public function testDirectionScopedCancellationIsDisjoint(): void {
    self::assertSame(0, $this->manager->cancelOutwardInterruptsForPipeline('p-dir'));
    self::assertSame(0, $this->manager->cancelInwardSignalsForPipeline('p-dir'));

    $outward = $this->makeInterrupt(
      pipelineId: 'p-dir',
      direction: InterruptDirection::Outward,
    );
    $inward = $this->makeInterrupt(
      type: InterruptType::Pause,
      direction: InterruptDirection::Inward,
      overrides: ['target_pipeline_id' => 'p-dir'],
    );

    self::assertSame(1, $this->manager->cancelOutwardInterruptsForPipeline('p-dir'));
    self::assertSame(InterruptStatus::Cancelled, $this->reload($outward)->getStatus());
    self::assertSame(InterruptStatus::Pending, $this->reload($inward)->getStatus());

    self::assertSame(1, $this->manager->cancelInwardSignalsForPipeline('p-dir'));
    self::assertSame(InterruptStatus::Cancelled, $this->reload($inward)->getStatus());

    // Both reapers are idempotent once their rows are settled.
    self::assertSame(0, $this->manager->cancelOutwardInterruptsForPipeline('p-dir'));
    self::assertSame(0, $this->manager->cancelInwardSignalsForPipeline('p-dir'));
  }

  /**
   * Cancellation refuses an unknown or already-settled interrupt.
   */
  public function testCancelInterruptRefusesUnknownAndSettledRows(): void {
    self::assertFalse(
      $this->manager->cancelInterrupt('00000000-0000-0000-0000-000000000000')
    );

    $interrupt = $this->makeInterrupt();
    $uuid = $this->uuidOf($interrupt);

    self::assertTrue($this->manager->cancelInterrupt($uuid));
    self::assertSame(InterruptStatus::Cancelled, $this->reload($interrupt)->getStatus());
    self::assertCount(1, $this->captured[InterruptCancelledEvent::NAME]);

    // Cancelling twice is refused, not double-announced.
    self::assertFalse($this->manager->cancelInterrupt($uuid));
    self::assertCount(1, $this->captured[InterruptCancelledEvent::NAME]);
  }

  /**
   * The resolved answer for a node is the most recent one on that pipeline.
   */
  public function testGetResolvedInterruptForNode(): void {
    self::assertNull($this->manager->getResolvedInterruptForNode('p-node', 'node.1'));

    $pending = $this->makeInterrupt(pipelineId: 'p-node');
    // A pending row is not a resolved answer.
    self::assertNull($this->manager->getResolvedInterruptForNode('p-node', 'node.1'));

    $this->manager->resolveInterrupt($this->uuidOf($pending), 'older');
    $this->reload($pending)->set('resolved_at', time() - 500)->save();

    $newer = $this->makeInterrupt(pipelineId: 'p-node');
    $this->manager->resolveInterrupt($this->uuidOf($newer), 'newer');

    // Observe through a handle resolved after the rows were resolved, so the
    // "now there is an answer" read is a genuinely independent observation of
    // storage rather than a repeat of the call expression that returned NULL
    // above.
    $repository = $this->container->get('flowdrop_interrupt.manager');
    self::assertInstanceOf(InterruptManagerInterface::class, $repository);
    $found = $repository->getResolvedInterruptForNode('p-node', 'node.1');
    self::assertInstanceOf(FlowDropInterruptInterface::class, $found);
    self::assertSame('newer', $found->getResponseData());

    // Scoped by both pipeline and node.
    self::assertNull($this->manager->getResolvedInterruptForNode('p-other', 'node.1'));
    self::assertNull($this->manager->getResolvedInterruptForNode('p-node', 'node.other'));
  }

}
