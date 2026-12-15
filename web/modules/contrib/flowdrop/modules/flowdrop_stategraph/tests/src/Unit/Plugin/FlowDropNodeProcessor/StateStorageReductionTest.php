<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_stategraph\Unit\Plugin\FlowDropNodeProcessor;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop_stategraph\DTO\GraphState;
use Drupal\flowdrop_stategraph\DTO\StateUpdate;
use Drupal\flowdrop_stategraph\Plugin\FlowDropNodeProcessor\StateStorageNode;
use Drupal\flowdrop_stategraph\Reducer\AppendReducer;
use Drupal\flowdrop_stategraph\Reducer\MergeReducer;
use Drupal\flowdrop_stategraph\Reducer\ReplaceReducer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins what actually reaches graph state when a State Storage node runs.
 *
 * StateStorageNodeTest covers the processor in isolation. This covers the seam:
 * the delta the processor returns under `state_update.data` is folded into
 * GraphState through the reducer the `data` field declares, which is `merge`
 * (SG-1). The two only compose if the write is shaped to suit the fold, and
 * three of the six original operations proved they were not.
 *
 * A merge adds and overwrites; it cannot prune a key, and it concatenates lists
 * rather than replacing them. So:
 *
 * - `append` now sends only the NEW element and lets the concatenation do the
 *   accumulating. It previously sent the complete list, which the reducer
 *   concatenated onto the stored one — every element re-added each pass, the
 *   list growing as 2^n - 1. The tests below are that defect, inverted.
 * - `set` and `increment` send a single-path delta, so a sibling key written by
 *   a parallel branch survives instead of being clobbered by a stale whole-map
 *   write.
 * - `delete` and `clear` are gone. Removal cannot be expressed through an
 *   additive reducer at all, and there is no per-update reducer override to ask
 *   for different semantics (`GraphState::withUpdate()` reads the `StateField`
 *   attribute and nothing else). They are refused in the processor rather than
 *   shipped as the silent no-ops they had been.
 *
 * The whole-value alternative would also be coherent — Langflow's Notify
 * component reads, appends locally and writes the whole list back, but through
 * a per-key REPLACE. What does not work is the combination this code had:
 * a whole-value write folded by an additive reducer.
 *
 * Covers spec-registry: SG-1, SG-3
 *
 * @group flowdrop_stategraph
 */
#[Group('flowdrop_stategraph')]
#[CoversClass(StateStorageNode::class)]
class StateStorageReductionTest extends UnitTestCase {

  /**
   * Map of reducer ID to reducer instance, as the state manager holds them.
   *
   * @var array<string, \Drupal\flowdrop_stategraph\Reducer\ReducerInterface>
   */
  private array $reducers;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $append = new AppendReducer();
    $replace = new ReplaceReducer();
    $merge = new MergeReducer();

    $this->reducers = [
      $append->getId() => $append,
      $replace->getId() => $replace,
      $merge->getId() => $merge,
    ];
  }

  /**
   * Runs one State Storage operation against a state and returns the new state.
   *
   * Mirrors the orchestrator's own sequence: inject `__data__` from the state,
   * run the node, lift `state_update` off the raw output, reduce it in.
   *
   * @param \Drupal\flowdrop_stategraph\DTO\GraphState $state
   *   The state the node runs against.
   * @param array<string, mixed> $params
   *   The node's parameters, without `__data__`.
   *
   * @return \Drupal\flowdrop_stategraph\DTO\GraphState
   *   The state after the update is reduced in.
   */
  private function apply(GraphState $state, array $params): GraphState {
    $processor = new StateStorageNode([], 'state_storage', ['id' => 'state_storage']);
    $output = $processor->process(new ParameterBag($params + ['__data__' => $state->data]));

    if (!isset($output['state_update']) || !is_array($output['state_update'])) {
      return $state;
    }
    $update = [];
    foreach ($output['state_update'] as $key => $value) {
      $update[(string) $key] = $value;
    }

    return $state->withUpdate(StateUpdate::create($update), $this->reducers);
  }

  /**
   * Tests set reaches state — the operation the merge reducer suits.
   */
  public function testSetReachesState(): void {
    $state = $this->apply(new GraphState(data: ['kept' => 1]), [
      'operation' => 'set',
      'key' => 'greeting',
      'value' => 'hello',
    ]);

    $this->assertSame(['kept' => 1, 'greeting' => 'hello'], $state->data);
  }

  /**
   * Tests set overwrites an existing scalar rather than merging around it.
   */
  public function testSetOverwritesExistingValue(): void {
    $state = $this->apply(new GraphState(data: ['greeting' => 'hello']), [
      'operation' => 'set',
      'key' => 'greeting',
      'value' => 'goodbye',
    ]);

    $this->assertSame(['greeting' => 'goodbye'], $state->data);
  }

  /**
   * Tests increment accumulates correctly across repeated runs.
   *
   * The accumulate-across-iterations case the node exists for, and the reason
   * `data` merges in the first place — each pass reads its own previous write.
   */
  public function testIncrementAccumulatesAcrossRuns(): void {
    $state = new GraphState();
    for ($i = 0; $i < 3; $i++) {
      $state = $this->apply($state, ['operation' => 'increment', 'key' => 'hits']);
    }

    $this->assertSame(['hits' => 3], $state->data);
  }

  /**
   * Tests append accumulates linearly across runs.
   *
   * The inverted defect. This previously produced
   * `[a, a, b, a, a, b, c]` — 2^n - 1 entries, with the item appended on pass
   * k appearing 2^(n-k) times — because the node sent the complete list into a
   * reducer that concatenates. It now sends one element per pass.
   */
  public function testAppendAccumulatesLinearlyAcrossRuns(): void {
    $state = new GraphState();

    $state = $this->apply($state, ['operation' => 'append', 'key' => 'log', 'value' => 'a']);
    $this->assertSame(['log' => ['a']], $state->data);

    $state = $this->apply($state, ['operation' => 'append', 'key' => 'log', 'value' => 'b']);
    $this->assertSame(['log' => ['a', 'b']], $state->data);

    $state = $this->apply($state, ['operation' => 'append', 'key' => 'log', 'value' => 'c']);
    $this->assertSame(['log' => ['a', 'b', 'c']], $state->data);
  }

  /**
   * Tests a ten-iteration loop stores ten items, not 1 023.
   *
   * The scale the old shape failed at. Worth its own case because the defect
   * was invisible at n = 1 and merely odd at n = 2.
   */
  public function testAppendOverTenIterationsStoresTenItems(): void {
    $state = new GraphState();
    for ($i = 1; $i <= 10; $i++) {
      $state = $this->apply($state, ['operation' => 'append', 'key' => 'log', 'value' => "S$i"]);
    }

    $stored = $state->data['log'] ?? NULL;
    $this->assertIsArray($stored);
    $this->assertCount(10, $stored);
    $this->assertSame(['S1', 'S2', 'S3', 'S4', 'S5', 'S6', 'S7', 'S8', 'S9', 'S10'], $stored);
  }

  /**
   * Tests append accumulates through a dot-notation path.
   */
  public function testNestedAppendAccumulatesLinearly(): void {
    $state = new GraphState();
    $state = $this->apply($state, ['operation' => 'append', 'key' => 'stats.log', 'value' => 'a']);
    $state = $this->apply($state, ['operation' => 'append', 'key' => 'stats.log', 'value' => 'b']);

    $this->assertSame(['stats' => ['log' => ['a', 'b']]], $state->data);
  }

  /**
   * Tests appending onto a stored scalar keeps the scalar.
   *
   * The case the delta cannot express, verified end to end: the processor
   * sends the complete list, the reducer replaces the scalar with it, and
   * nothing is lost.
   */
  public function testAppendOntoStoredScalarKeepsBothValues(): void {
    $state = $this->apply(
      new GraphState(data: ['log' => 'first']),
      ['operation' => 'append', 'key' => 'log', 'value' => 'second'],
    );

    $this->assertSame(['log' => ['first', 'second']], $state->data);
  }

  /**
   * Tests a delta write leaves a sibling key written meanwhile alone.
   *
   * What the delta shape buys beyond correctness. The node reads state, a
   * second writer lands `other` before the update is folded, and the fold
   * still keeps both — a whole-map write would have carried a stale `other`
   * and clobbered it.
   */
  public function testDeltaWriteDoesNotClobberConcurrentSibling(): void {
    $seen = new GraphState(data: ['counter' => 1]);

    // The node computes its update from $seen...
    $processor = new StateStorageNode([], 'state_storage', ['id' => 'state_storage']);
    $output = $processor->process(new ParameterBag([
      'operation' => 'set',
      'key' => 'counter',
      'value' => 2,
      '__data__' => $seen->data,
    ]));
    $update = $output['state_update'];
    $this->assertIsArray($update);

    // ...but another branch writes first.
    $moved = $seen->withUpdate(
      StateUpdate::create(['data' => ['other' => 'written']]),
      $this->reducers,
    );

    $typed = [];
    foreach ($update as $key => $value) {
      $typed[(string) $key] = $value;
    }
    $final = $moved->withUpdate(StateUpdate::create($typed), $this->reducers);

    $this->assertSame(['counter' => 2, 'other' => 'written'], $final->data);
  }

  /**
   * Tests delete and clear are refused before they can reach the reducer.
   *
   * They are the operations a merge reducer cannot serve. Pinned here as well
   * as in the unit test so the reason travels with the composition evidence.
   */
  public function testRemovalOperationsAreRefused(): void {
    foreach (['delete', 'clear'] as $operation) {
      try {
        $this->apply(new GraphState(data: ['a' => 1]), ['operation' => $operation, 'key' => 'a']);
        $this->fail("Expected \"$operation\" to be refused.");
      }
      catch (\RuntimeException $e) {
        $this->assertStringContainsString($operation, $e->getMessage());
      }
    }
  }

  /**
   * Tests get never writes to state.
   */
  public function testGetLeavesStateUntouched(): void {
    $before = new GraphState(data: ['greeting' => 'hello']);
    $after = $this->apply($before, ['operation' => 'get', 'key' => 'greeting']);

    $this->assertSame(['greeting' => 'hello'], $after->data);
  }

}
