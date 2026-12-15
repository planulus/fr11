<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_stategraph\Unit\DTO;

use Drupal\Component\Serialization\Json;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_orchestration\DTO\Snapshot\IteratorState;
use Drupal\flowdrop_orchestration\DTO\Snapshot\Message;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_stategraph\DTO\Checkpoint;
use Drupal\flowdrop_stategraph\DTO\GraphState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * The terminal outcome survives the checkpoint payload round-trip.
 *
 * `isComplete` alone cannot tell cancellation from completion, so the outcome
 * is persisted as a status string on the state. Payloads written before that
 * field existed carry no status and keep deriving their outcome the legacy
 * way — no migration, no broken old checkpoints.
 *
 * @group flowdrop_stategraph
 */
#[Group('flowdrop_stategraph')]
#[CoversClass(GraphState::class)]
#[CoversClass(Checkpoint::class)]
class CheckpointStatusRoundTripTest extends UnitTestCase {

  /**
   * Builds a live state with accumulated conversation content.
   *
   * @return \Drupal\flowdrop_stategraph\DTO\GraphState
   *   A non-terminal state.
   */
  private static function liveState(): GraphState {
    return new GraphState(
      messages: [new Message("user", "hello")],
      data: ["k" => "v"],
      metadata: ["m" => 1],
      currentNodeId: "node_a",
      iterationCount: 3,
      threadId: "thread_1",
    );
  }

  /**
   * Writes a checkpoint and reads it back through JSON, as storage does.
   *
   * @param \Drupal\flowdrop_stategraph\DTO\GraphState $state
   *   The state to checkpoint.
   *
   * @return \Drupal\flowdrop_stategraph\DTO\Checkpoint
   *   The checkpoint as read back from its serialized payload.
   */
  private static function roundTrip(GraphState $state): Checkpoint {
    $checkpoint = Checkpoint::create($state, "workflow_end");
    $decoded = Json::decode(Json::encode($checkpoint->toArray()));
    self::assertIsArray($decoded);
    $payload = [];
    foreach ($decoded as $key => $value) {
      $payload[(string) $key] = $value;
    }
    return Checkpoint::fromArray($payload);
  }

  /**
   * A cancelled state is still cancelled after write → read.
   *
   * Covers spec-registry: INT-13 (the checkpoint payload carries the status,
   * so CANCELLED survives instead of collapsing into COMPLETED).
   */
  public function testCancelledStateSurvivesTheRoundTrip(): void {
    $cancelled = self::liveState()->withCancelled();

    $restored = self::roundTrip($cancelled)->state;

    $this->assertSame(WorkflowSnapshot::STATUS_CANCELLED, $restored->status);
    $this->assertSame(WorkflowSnapshot::STATUS_CANCELLED, $restored->resolveSnapshotStatus());
    $this->assertTrue($restored->isCancelled());
    $this->assertTrue($restored->isTerminal());
    // The accumulated state rides along unchanged.
    $this->assertCount(1, $restored->messages);
    $this->assertSame(["k" => "v"], $restored->data);
    $this->assertSame("thread_1", $restored->threadId);
  }

  /**
   * Each terminal outcome round-trips as itself, none collapsing into another.
   *
   * Covers spec-registry: INT-13 (the round-trip preserves the terminal-status
   * distinction — completed, failed and cancelled stay distinct).
   *
   * @return array<string, array{GraphState, string}>
   *   Terminal states with the status they must report after a round-trip.
   */
  public static function terminalStateProvider(): array {
    return [
      'completed' => [self::liveState()->withComplete(), WorkflowSnapshot::STATUS_COMPLETED],
      'failed' => [self::liveState()->withError("boom"), WorkflowSnapshot::STATUS_FAILED],
      'cancelled' => [self::liveState()->withCancelled(), WorkflowSnapshot::STATUS_CANCELLED],
    ];
  }

  /**
   * Terminal outcomes stay distinct across the round-trip.
   *
   * Covers spec-registry: INT-13 (the persisted outcome, read back).
   *
   * @param \Drupal\flowdrop_stategraph\DTO\GraphState $state
   *   The terminal state to checkpoint.
   * @param string $expected
   *   The status it must report after the round-trip.
   */
  #[DataProvider('terminalStateProvider')]
  public function testTerminalOutcomesStayDistinct(GraphState $state, string $expected): void {
    $restored = self::roundTrip($state)->state;

    $this->assertSame($expected, $restored->status);
    $this->assertSame($expected, $restored->resolveSnapshotStatus());
    $this->assertTrue($restored->isTerminal());
  }

  /**
   * The checkpoint metadata mirrors the outcome for storage-level readers.
   *
   * Covers spec-registry: INT-13 (the persisted outcome, read back).
   */
  public function testCheckpointMetadataCarriesTheStatus(): void {
    $cancelled = self::liveState()->withCancelled();

    $checkpoint = self::roundTrip($cancelled);

    $this->assertSame(WorkflowSnapshot::STATUS_CANCELLED, $checkpoint->metadata["status"]);
    $this->assertTrue($checkpoint->metadata["is_complete"]);
    $this->assertNull(Checkpoint::create(self::liveState(), "node_a")->metadata["status"]);
  }

  /**
   * Legacy payloads without the status field read exactly as before.
   *
   * A checkpoint written before the field existed has no `status` key. Such a
   * state must deserialize with a NULL status and derive its outcome the old
   * way: error means failed, otherwise completion means completed, otherwise
   * the run is still running. Every other field is unaffected.
   *
   * Covers spec-registry: INT-13 (mandatory dual-read: absent status falls
   * back to the legacy derivation).
   *
   * @return array<string, array{array<string, mixed>, string}>
   *   Legacy state payloads with the status the legacy derivation yields.
   */
  public static function legacyPayloadProvider(): array {
    $live = self::liveState()->toArray();
    unset($live["status"]);

    $completed = self::liveState()->withComplete()->toArray();
    unset($completed["status"]);

    $failed = self::liveState()->withError("boom")->toArray();
    unset($failed["status"]);

    // The payload a cancelled run used to write: indistinguishable from a
    // completed one, which is the loss the new field repairs going forward.
    $cancelledLegacy = self::liveState()->withCancelled()->toArray();
    unset($cancelledLegacy["status"]);

    return [
      'live' => [$live, WorkflowSnapshot::STATUS_RUNNING],
      'completed' => [$completed, WorkflowSnapshot::STATUS_COMPLETED],
      'failed' => [$failed, WorkflowSnapshot::STATUS_FAILED],
      'cancelled-written-before-the-field' => [$cancelledLegacy, WorkflowSnapshot::STATUS_COMPLETED],
    ];
  }

  /**
   * A state payload without a status keeps the legacy derivation.
   *
   * Covers spec-registry: INT-13 (dual-read).
   *
   * @param array<string, mixed> $stateData
   *   The legacy state payload, without a status key.
   * @param string $expected
   *   The status the legacy derivation must yield.
   */
  #[DataProvider('legacyPayloadProvider')]
  public function testLegacyPayloadWithoutStatusReadsAsBefore(array $stateData, string $expected): void {
    $this->assertArrayNotHasKey("status", $stateData);

    $restored = GraphState::fromArray($stateData);

    $this->assertNull($restored->status);
    $this->assertFalse($restored->isCancelled());
    $this->assertSame($expected, $restored->resolveSnapshotStatus());
    // Nothing else about the legacy read changed.
    $this->assertSame($stateData["isComplete"], $restored->isComplete);
    $this->assertSame($stateData["error"], $restored->error);
    $this->assertSame($stateData["threadId"], $restored->threadId);
    $this->assertSame($stateData["iterationCount"], $restored->iterationCount);
    $this->assertSame($stateData["currentNodeId"], $restored->currentNodeId);
    $this->assertSame($stateData["data"], $restored->data);
  }

  /**
   * A legacy checkpoint whose whole payload predates the field still reads.
   *
   * Covers spec-registry: INT-13 (dual-read at the checkpoint level).
   */
  public function testLegacyCheckpointPayloadStillReads(): void {
    $payload = Checkpoint::create(self::liveState()->withComplete(), "workflow_end")->toArray();
    unset($payload["state"]["status"], $payload["metadata"]["status"]);

    $checkpoint = Checkpoint::fromArray($payload);

    $this->assertNull($checkpoint->state->status);
    $this->assertTrue($checkpoint->state->isTerminal());
    $this->assertSame(WorkflowSnapshot::STATUS_COMPLETED, $checkpoint->state->resolveSnapshotStatus());
    $this->assertArrayNotHasKey("status", $checkpoint->metadata);
  }

  /**
   * A finished state seeding a new turn keeps only what the THREAD accumulated.
   *
   * The split is thread-scoped versus run-scoped: the conversation carries
   * over, the previous run's verdict and execution position do not.
   *
   * Covers spec-registry: INT-13 and SG-12 (thread continuity restores the
   * accumulated state, not the previous turn's verdict or position).
   */
  public function testRunStateClearedKeepsAccumulatedStateOnly(): void {
    $seed = self::liveState()->withCancelled()->withRunStateCleared();

    // Thread-scoped: carried into the new turn.
    $this->assertCount(1, $seed->messages);
    $this->assertSame(["k" => "v"], $seed->data);
    $this->assertSame(["m" => 1], $seed->metadata);
    $this->assertSame("thread_1", $seed->threadId);

    // Run-scoped, outcome: the new turn reports its own result.
    $this->assertNull($seed->status);
    $this->assertFalse($seed->isComplete);
    $this->assertNull($seed->error);
    $this->assertSame(WorkflowSnapshot::STATUS_RUNNING, $seed->resolveSnapshotStatus());

    // Run-scoped, position: the new turn starts its loops from the beginning.
    $this->assertSame(0, $seed->iterationCount);
    $this->assertSame("", $seed->currentNodeId);
    $this->assertNull($seed->iterator);
  }

  /**
   * The deprecated ::withOutcomeCleared() still works and delegates.
   *
   * GraphState is @api, so the old name survives to 3.0.0 under the BC
   * policy. It delegates rather than preserving its original behaviour: that
   * behaviour was the defect.
   *
   * Covers spec-registry: SG-12 (the seed drops run-scoped execution state).
   */
  public function testDeprecatedOutcomeClearedDelegatesToRunStateCleared(): void {
    $finished = self::liveState()->withCancelled();

    // The BC layer keeps its test until the symbol is removed in 3.0.0 —
    // that is the policy, not an oversight.
    // @phpstan-ignore method.deprecated
    $deprecated = $finished->withOutcomeCleared();

    $this->assertEquals(
      $finished->withRunStateCleared(),
      $deprecated,
      "The deprecated alias must keep working and carry the corrected behaviour.",
    );
  }

  /**
   * An EXHAUSTED iterator never seeds the next turn.
   *
   * The regression this rule exists for: a ForEach that ran to completion
   * leaves its iterator at the final index with `hasMore` FALSE. Seeding the
   * next turn with it made that turn's loop emit a NULL item and fall through
   * without iterating at all — and because the non-iterating turn then wrote a
   * fresh iterator back, turns alternated between working and not.
   *
   * Covers spec-registry: SG-12 (the seed drops run-scoped execution state).
   */
  public function testExhaustedIteratorDoesNotSeedTheNextTurn(): void {
    $exhausted = new GraphState(
      iterator: new IteratorState(
        items: [1, 2, 3],
        currentIndex: 2,
        currentItem: NULL,
        hasMore: FALSE,
      ),
      threadId: "thread_1",
    );

    $seed = $exhausted->withComplete()->withRunStateCleared();

    $this->assertNull(
      $seed->iterator,
      "A finished turn's exhausted iterator must not seed the next turn, or that turn's loop never runs.",
    );
  }

  /**
   * A terminal WorkflowSnapshot converts into a state carrying its status.
   *
   * Covers spec-registry: INT-13 (the snapshot → state direction preserves
   * CANCELLED too; a live snapshot leaves the state's outcome open).
   */
  public function testFromWorkflowSnapshotCarriesTerminalStatusOnly(): void {
    $cancelled = WorkflowSnapshot::create("wf", "abcd1234abcd1234")
      ->withStatus(WorkflowSnapshot::STATUS_CANCELLED);
    $running = WorkflowSnapshot::create("wf", "abcd1234abcd1234")
      ->withStatus(WorkflowSnapshot::STATUS_RUNNING);

    $this->assertSame(
      WorkflowSnapshot::STATUS_CANCELLED,
      GraphState::fromWorkflowSnapshot($cancelled)->status,
    );
    $this->assertNull(GraphState::fromWorkflowSnapshot($running)->status);
  }

}
