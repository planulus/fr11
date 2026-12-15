<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptStatus;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_interrupt\Exception\InterruptRequiredException;
use Drupal\flowdrop_interrupt\Message\HitlInterruptMessage;
use Drupal\flowdrop_interrupt\Service\ConfirmationGate;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_orchestration\Exception\ConfirmationDeclinedException;
use Drupal\flowdrop_orchestration\Gate\ConfirmationGateRequest;

/**
 * Pins the confirmation gate's consent protocol at the service level.
 *
 * The protocol is args-hash bound, consume-once, re-ask on any doubt. Each
 * transition of the consent table is driven directly against the service so
 * the runtime suites can stay end-to-end:
 *
 * - a confirmed consent is consumed exactly once — the second entry with
 *   identical args pauses again instead of silently reusing the approval
 *   (an agent loop re-issuing the same call re-asks every iteration);
 * - an args-hash mismatch never reuses a consent, whatever its verdict;
 * - declined / cancelled / expired consents are consumed and become the
 *   decline verdict (fail closed — only an explicit affirmative proceeds);
 * - a still-pending gate interrupt for the same call is re-thrown
 *   entity-shape rather than duplicated, and a stale pending question for
 *   different args is withdrawn before the new one is asked;
 * - the check-consume sequence is lock-guarded and decides against current
 *   storage — a stale pre-lock read never authorizes a second execution,
 *   and a contended entry pauses without minting a duplicate question;
 * - every raised question is bounded by the configured `gate_expiry` TTL,
 *   and a question found already past its expiry on re-entry declines;
 * - a raised question is assigned to the execution initiator (the job
 *   owner), and a run with no initiator raises it unassigned.
 *
 * Covers spec-registry: RT-GATE-1 (expiry arm), RT-GATE-2 (consume-once),
 * RT-GATE-3 (hash mismatch re-asks), RT-GATE-13 (initiator assignment).
 *
 * @group flowdrop_interrupt
 */
#[Group('flowdrop_interrupt')]
#[RunTestsInSeparateProcesses]
class ConfirmationGateProtocolTest extends WorkflowExecutionTestBase {

  /**
   * The args every request in these cases carries.
   */
  private const ARGS = ['message' => 'send it', 'level' => 'info'];

  /**
   * Returns the gate service under test.
   */
  private function gate(): ConfirmationGate {
    $gate = $this->container->get('flowdrop_interrupt.confirmation_gate');
    $this->assertInstanceOf(ConfirmationGate::class, $gate);
    return $gate;
  }

  /**
   * Creates a minimal job entity to correlate consent against.
   *
   * @param int|null $ownerUid
   *   The job owner (the execution initiator). NULL keeps the entity
   *   default — the current user, which is uid 0 in kernel tests, i.e. a
   *   background run with no initiator.
   */
  private function createJob(?int $ownerUid = NULL): FlowDropJobInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_job');
    $values = [
      'label' => 'gated node job',
      'bundle' => 'default',
      'status' => JobStatus::Running->value,
    ];
    if ($ownerUid !== NULL) {
      $values['uid'] = $ownerUid;
    }
    /** @var \Drupal\flowdrop_job\FlowDropJobInterface $job */
    $job = $storage->create($values);
    $job->save();
    return $job;
  }

  /**
   * Builds a gate request against the given job.
   *
   * @param int|null $jobId
   *   The executing job id.
   * @param array<string, mixed> $args
   *   The consent args.
   */
  private function request(?int $jobId, array $args = self::ARGS): ConfirmationGateRequest {
    return new ConfirmationGateRequest(
      executionId: 'exec-1',
      nodeId: 'audit',
      jobId: $jobId,
      nodeLabel: 'Audit log',
      nodeTypeLabel: 'Logger',
      consentArgs: $args,
      promptArgs: $args,
    );
  }

  /**
   * Creates a persisted gate interrupt in the given state.
   *
   * @param int $jobId
   *   The owning job id.
   * @param array<string, mixed> $args
   *   The args whose hash the interrupt records.
   * @param \Drupal\flowdrop_interrupt\Enum\InterruptStatus $status
   *   The interrupt status.
   * @param mixed $response
   *   The response data for resolved interrupts.
   */
  private function createGateInterrupt(int $jobId, array $args, InterruptStatus $status, mixed $response = NULL): FlowDropInterruptInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_interrupt');
    $interrupt = $storage->create([
      'workflow_id' => 'wf',
      'node_id' => 'audit',
      'type' => InterruptType::SchemaForm->value,
      'message' => 'Approve?',
      'status' => $status->value,
    ]);
    $this->assertInstanceOf(FlowDropInterruptInterface::class, $interrupt);
    $interrupt->setJobId($jobId);
    $interrupt->setContext([
      ConfirmationGate::CONTEXT_KEY => [
        'args_hash' => $this->gate()->hashArgs('audit', $args),
        'consumed_at' => NULL,
      ],
    ]);
    if ($status !== InterruptStatus::Pending) {
      $interrupt->setResolvedAt(time());
    }
    if ($response !== NULL) {
      $interrupt->setResponseData($response);
      $interrupt->setResolvedBy(7);
    }
    $interrupt->save();
    return $interrupt;
  }

  /**
   * Reloads an interrupt fresh from storage.
   */
  private function reload(FlowDropInterruptInterface $interrupt): FlowDropInterruptInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_interrupt');
    $storage->resetCache([(string) $interrupt->id()]);
    $reloaded = $storage->load((string) $interrupt->id());
    $this->assertInstanceOf(FlowDropInterruptInterface::class, $reloaded);
    return $reloaded;
  }

  /**
   * A confirmed consent proceeds once, then the same call re-asks.
   *
   * Covers spec-registry: RT-GATE-2 (consent consumed exactly once; a
   * second entry re-asks).
   */
  public function testConfirmedConsentIsConsumedExactlyOnce(): void {
    $job = $this->createJob();
    $interrupt = $this->createGateInterrupt((int) $job->id(), self::ARGS, InterruptStatus::Resolved, TRUE);

    // First entry: consumed, execution may proceed.
    $this->gate()->enforce($this->request((int) $job->id()));
    $marker = $this->reload($interrupt)->getContext()[ConfirmationGate::CONTEXT_KEY];
    $this->assertIsArray($marker);
    $this->assertNotNull($marker['consumed_at'], 'The consent carries the consumed-once stamp.');

    // Second entry with identical args: the consumed consent is not reused —
    // the gate pauses again with a NEW interrupt.
    try {
      $this->gate()->enforce($this->request((int) $job->id()));
      $this->fail('The second entry must re-ask, not proceed.');
    }
    catch (InterruptRequiredException $e) {
      $this->assertNotNull($e->getInterruptMessage(), 'The re-ask is a fresh message-shape pause.');
    }
  }

  /**
   * A consent read before another worker consumed it is never reused.
   *
   * Simulates the two-worker double-approval race in one process: worker B
   * loads the interrupt, worker A consumes the consent and proceeds, then B
   * enters with its pre-consume copy still in the entity static cache. The
   * gate decides against current storage (fresh re-load inside the lock),
   * so B re-asks instead of authorizing a second side effect.
   *
   * Covers spec-registry: RT-GATE-2 (lock-guarded consume — a stale read
   * never authorizes a second execution).
   */
  public function testStaleReadNeverAuthorizesSecondExecution(): void {
    $job = $this->createJob();
    $interrupt = $this->createGateInterrupt((int) $job->id(), self::ARGS, InterruptStatus::Resolved, TRUE);

    // Worker B's read: the entity before anyone consumed the consent.
    $stale = $this->reload($interrupt);

    // Worker A consumes the consent and proceeds.
    $this->gate()->enforce($this->request((int) $job->id()));
    $marker = $this->reload($interrupt)->getContext()[ConfirmationGate::CONTEXT_KEY];
    $this->assertIsArray($marker);
    $this->assertNotNull($marker['consumed_at'], 'Worker A consumed the consent.');

    // Re-seed the entity static cache with B's pre-consume copy. In a real
    // race the workers are separate processes and B's copy predates A's
    // save; one process can only reproduce that stale read by poisoning the
    // cache the way a pre-lock load would have.
    $staleMarker = $stale->getContext()[ConfirmationGate::CONTEXT_KEY];
    $this->assertIsArray($staleMarker);
    $this->assertNull($staleMarker['consumed_at'], 'B holds the pre-consume copy.');
    $this->container->get('entity.memory_cache')
      ->set('values:flowdrop_interrupt:' . $interrupt->id(), $stale);

    // Worker B's entry must re-ask, not run the side effect a second time.
    $this->expectException(InterruptRequiredException::class);
    $this->gate()->enforce($this->request((int) $job->id()));
  }

  /**
   * A contended entry pauses on the winner's question, minting nothing.
   *
   * Covers spec-registry: RT-GATE-2 (contention is not "no consent" — the
   * loser of the gate lock pauses entity-shape on the existing interrupt
   * instead of raising a duplicate question).
   */
  public function testContendedEntryPausesWithoutMintingDuplicate(): void {
    $job = $this->createJob();
    $pending = $this->createGateInterrupt((int) $job->id(), self::ARGS, InterruptStatus::Pending);

    // A second backend instance stands in for the other worker: the shared
    // lock service re-enters its own locks, so in-process contention needs
    // a distinct lock owner.
    $database = $this->container->get('database');
    $contender = new DatabaseLockBackend($database);
    $lockName = sprintf('flowdrop_interrupt_gate_%d_audit', (int) $job->id());
    $this->assertTrue($contender->acquire($lockName, 60), 'The other worker holds the gate lock.');

    try {
      $this->gate()->enforce($this->request((int) $job->id()));
      $this->fail('A contended entry must pause, not proceed.');
    }
    catch (InterruptRequiredException $e) {
      $this->assertSame(
        (string) $pending->uuid(),
        $e->getInterrupt()?->uuid(),
        "The loser pauses entity-shape on the winner's question — no duplicate is minted.",
      );
    }
    finally {
      $contender->release($lockName);
    }

    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_interrupt');
    $this->assertCount(1, $storage->loadMultiple(NULL), 'Exactly one gate interrupt exists.');
  }

  /**
   * A consent recorded for different args never authorizes this call.
   *
   * Covers spec-registry: RT-GATE-3 (args-hash mismatch re-asks; consent is
   * never reused across calls).
   */
  public function testHashMismatchReAsksInsteadOfReusingConsent(): void {
    $job = $this->createJob();
    $this->createGateInterrupt((int) $job->id(), ['message' => 'something else'], InterruptStatus::Resolved, TRUE);

    $this->expectException(InterruptRequiredException::class);
    $this->gate()->enforce($this->request((int) $job->id()));
  }

  /**
   * Declined, cancelled and expired consents all become the decline verdict.
   */
  public function testTerminalNonConfirmedConsentsDecline(): void {
    foreach ([
      [InterruptStatus::Resolved, FALSE, 'declined'],
      [InterruptStatus::Cancelled, NULL, 'cancelled'],
      [InterruptStatus::Expired, NULL, 'expired'],
    ] as [$status, $response, $expectedReason]) {
      $job = $this->createJob();
      $interrupt = $this->createGateInterrupt((int) $job->id(), self::ARGS, $status, $response);
      try {
        $this->gate()->enforce($this->request((int) $job->id()));
        $this->fail("A {$expectedReason} consent must not authorize execution.");
      }
      catch (ConfirmationDeclinedException $e) {
        $this->assertSame($expectedReason, $e->reason);
        $this->assertSame((string) $interrupt->uuid(), $e->interruptId);
      }
      // The verdict is consumed too: a decline never re-fires.
      $marker = $this->reload($interrupt)->getContext()[ConfirmationGate::CONTEXT_KEY];
      $this->assertIsArray($marker);
      $this->assertNotNull($marker['consumed_at']);
    }
  }

  /**
   * A pending question for the same call is re-entered, not duplicated.
   */
  public function testPendingSameCallRethrowsTheExistingInterrupt(): void {
    $job = $this->createJob();
    $interrupt = $this->createGateInterrupt((int) $job->id(), self::ARGS, InterruptStatus::Pending);

    try {
      $this->gate()->enforce($this->request((int) $job->id()));
      $this->fail('A pending consent must keep the run paused.');
    }
    catch (InterruptRequiredException $e) {
      $this->assertSame(
        (string) $interrupt->uuid(),
        $e->getInterrupt()?->uuid(),
        'The existing pending interrupt is re-thrown entity-shape — no duplicate question.',
      );
    }
  }

  /**
   * A pending question for DIFFERENT args is withdrawn before the re-ask.
   */
  public function testPendingStaleArgsIsCancelledAndReAsked(): void {
    $job = $this->createJob();
    $stale = $this->createGateInterrupt((int) $job->id(), ['message' => 'old args'], InterruptStatus::Pending);

    try {
      $this->gate()->enforce($this->request((int) $job->id()));
      $this->fail('Drifted args must pause for a fresh decision.');
    }
    catch (InterruptRequiredException $e) {
      $this->assertNotNull($e->getInterruptMessage(), 'The re-ask is a fresh message-shape pause.');
    }
    $this->assertSame(
      InterruptStatus::Cancelled,
      $this->reload($stale)->getStatus(),
      'The stale pending question was withdrawn from the inbox.',
    );
  }

  /**
   * Without a job to correlate against, the gate always pauses fresh.
   */
  public function testStatelessExecutionAlwaysPauses(): void {
    $this->expectException(InterruptRequiredException::class);
    $this->gate()->enforce($this->request(NULL));
  }

  /**
   * A raised gate question carries the configured expiry TTL.
   *
   * Covers spec-registry: RT-GATE-1 (every raised gate interrupt carries
   * the configured `gate_expiry` — default 72h, deliberately below
   * `cleanup_max_age` — so an abandoned run is swept instead of holding an
   * immortal inbox entry).
   */
  public function testRaisedInterruptCarriesTheConfiguredExpiry(): void {
    $job = $this->createJob();

    // The shipped default from config/install.
    try {
      $this->gate()->enforce($this->request((int) $job->id()));
      $this->fail('An unconsented entry must pause.');
    }
    catch (InterruptRequiredException $e) {
      $message = $e->getInterruptMessage();
      $this->assertInstanceOf(HitlInterruptMessage::class, $message);
      $this->assertSame(259200, $message->expiresIn);
    }

    // A site-configured TTL is what gets stamped instead.
    $this->config('flowdrop_interrupt.settings')->set('gate_expiry', 3600)->save();
    try {
      $this->gate()->enforce($this->request((int) $job->id()));
      $this->fail('An unconsented entry must pause.');
    }
    catch (InterruptRequiredException $e) {
      $message = $e->getInterruptMessage();
      $this->assertInstanceOf(HitlInterruptMessage::class, $message);
      $this->assertSame(3600, $message->expiresIn);
    }
  }

  /**
   * A raised gate question is assigned to the execution initiator.
   *
   * The gate raises from whatever context executes the node — a queue
   * worker runs as uid 0, and an interrupt owned by uid 0 matches no
   * `*_own` permission. Assigning the job owner (stamped in the launching
   * user's context) puts the question in the initiator's inbox instead.
   *
   * Covers spec-registry: RT-GATE-13 (initiator assignment arm).
   */
  public function testRaisedInterruptIsAssignedToTheJobOwner(): void {
    $job = $this->createJob(42);

    try {
      $this->gate()->enforce($this->request((int) $job->id()));
      $this->fail('An unconsented entry must pause.');
    }
    catch (InterruptRequiredException $e) {
      $message = $e->getInterruptMessage();
      $this->assertInstanceOf(HitlInterruptMessage::class, $message);
      $this->assertSame(42, $message->assignedToUid, 'The question is assigned to the job owner, not the executing context.');
    }
  }

  /**
   * A run with no initiator raises its question unassigned.
   *
   * Cron/webhook/anonymous-trigger runs create their jobs as uid 0 — there
   * is no initiator to assign to. The question persists unassigned and
   * surfaces through the inbox's resolve-any fallback instead of being
   * pinned to the anonymous user.
   *
   * Covers spec-registry: RT-GATE-13 (no-initiator arm).
   */
  public function testRaisedInterruptStaysUnassignedWithoutInitiator(): void {
    // Kernel tests run as uid 0, so the entity-default owner IS the
    // background case: a job created with no initiating user.
    $job = $this->createJob();

    try {
      $this->gate()->enforce($this->request((int) $job->id()));
      $this->fail('An unconsented entry must pause.');
    }
    catch (InterruptRequiredException $e) {
      $message = $e->getInterruptMessage();
      $this->assertInstanceOf(HitlInterruptMessage::class, $message);
      $this->assertNull($message->assignedToUid, 'No initiator means no assignee — never uid 0 as a real owner.');
    }
  }

  /**
   * A pending question found past its expiry declines on re-entry.
   *
   * Covers spec-registry: RT-GATE-1 (an interrupt found already expired on
   * re-entry takes the decline path — consumed, reason `expired`; sweeper
   * expiry on a persisted run is the reaper's cancellation instead).
   */
  public function testExpiredPendingConsentDeclinesOnReEntry(): void {
    $job = $this->createJob();
    $interrupt = $this->createGateInterrupt((int) $job->id(), self::ARGS, InterruptStatus::Pending);
    $interrupt->setExpires(time() - 60);
    $interrupt->save();

    try {
      $this->gate()->enforce($this->request((int) $job->id()));
      $this->fail('An expired consent must decline, never keep the run pausable or authorize execution.');
    }
    catch (ConfirmationDeclinedException $e) {
      $this->assertSame('expired', $e->reason);
      $this->assertSame((string) $interrupt->uuid(), $e->interruptId);
    }

    // The verdict is consumed too: the lapsed question never re-fires.
    $marker = $this->reload($interrupt)->getContext()[ConfirmationGate::CONTEXT_KEY];
    $this->assertIsArray($marker);
    $this->assertNotNull($marker['consumed_at']);
  }

}
