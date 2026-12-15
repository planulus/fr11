<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_trigger\Kernel\Service;

use Drupal\Core\State\StateInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_trigger\Service\CronTriggerStateService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the per-trigger cron execution state.
 *
 * This service is the module's answer to "did we already fire this?": the
 * interval arm of `CronScheduleMatcher` and its max-executions guard both
 * decide from nothing else. A last_run that fails to persist re-fires an
 * unattended workflow on every cron pass; a run_count that fails to increment
 * makes a capped trigger uncapped. Both failures are silent on a live site,
 * so the round-trip through the real State API is asserted here rather than
 * against a mock that cannot disagree.
 *
 * The state values are untyped, and the shapes exercised below (a non-array
 * value, non-numeric counters, a string-keyed history) are what a partially
 * written or hand-edited state row actually looks like — the normalizer in
 * `getState()` exists for them, so they are pinned rather than assumed.
 *
 * Covers spec-registry: TRIG-3 (a skip is recorded but is not an execution;
 * history is newest-first and capped at ten; stored state is normalised).
 *
 * @group flowdrop
 * @group flowdrop_trigger
 */
#[Group('flowdrop')]
#[Group('flowdrop_trigger')]
#[CoversClass(CronTriggerStateService::class)]
final class CronTriggerStateServiceTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system'];

  /**
   * The service under test.
   */
  private CronTriggerStateService $stateService;

  /**
   * The Drupal state backend the service writes through.
   */
  private StateInterface $state;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $state = $this->container->get('state');
    self::assertInstanceOf(StateInterface::class, $state);
    $this->state = $state;
    $this->stateService = new CronTriggerStateService($this->state);
  }

  /**
   * A trigger that never ran reports zeroes, not NULLs.
   */
  public function testUnknownTriggerReportsEmptyState(): void {
    $this->assertSame(
      ['last_run' => 0, 'run_count' => 0, 'history' => []],
      $this->stateService->getState('t1'),
    );
    $this->assertSame(0, $this->stateService->getLastRun('t1'));
    $this->assertSame(0, $this->stateService->getRunCount('t1'));
    $this->assertSame([], $this->stateService->getHistory('t1'));
    $this->assertFalse($this->stateService->hasRun('t1'));
    $this->assertNull($this->stateService->getTimeSinceLastRun('t1'));
  }

  /**
   * Recording an execution stamps the run, counts it, and logs it.
   */
  public function testRecordExecutionUpdatesRunStampCountAndHistory(): void {
    $before = time();
    $this->stateService->recordExecution('t1', 'success', 'ran fine', 42);
    $after = time();

    $state = $this->stateService->getState('t1');
    $this->assertGreaterThanOrEqual($before, $state['last_run']);
    $this->assertLessThanOrEqual($after, $state['last_run']);
    $this->assertSame(1, $state['run_count']);
    $this->assertCount(1, $state['history']);

    $entry = $state['history'][0];
    $this->assertSame('success', $entry['status'] ?? NULL);
    $this->assertSame('ran fine', $entry['message'] ?? NULL);
    $this->assertSame(1, $entry['execution_number'] ?? NULL);
    $this->assertSame(42, $entry['duration'] ?? NULL);

    $this->assertTrue($this->stateService->hasRun('t1'));
    $this->assertNotNull($this->stateService->getTimeSinceLastRun('t1'));
    $this->assertLessThanOrEqual(1, $this->stateService->getTimeSinceLastRun('t1'));
  }

  /**
   * Omitting the duration leaves the key off entirely.
   */
  public function testRecordExecutionWithoutDurationOmitsTheKey(): void {
    $this->stateService->recordExecution('t1');

    $entry = $this->stateService->getHistory('t1')[0];
    $this->assertArrayNotHasKey('duration', $entry);
    $this->assertSame('success', $entry['status'] ?? NULL);
    $this->assertSame('', $entry['message'] ?? NULL);
  }

  /**
   * Each execution increments the count and prepends newest-first.
   */
  public function testHistoryIsNewestFirstAndCountsAccumulate(): void {
    $this->stateService->recordExecution('t1', 'success', 'first');
    $this->stateService->recordExecution('t1', 'error', 'second');

    $this->assertSame(2, $this->stateService->getRunCount('t1'));
    $history = $this->stateService->getHistory('t1');
    $this->assertCount(2, $history);
    $this->assertSame('second', $history[0]['message'] ?? NULL);
    $this->assertSame(2, $history[0]['execution_number'] ?? NULL);
    $this->assertSame('first', $history[1]['message'] ?? NULL);
    $this->assertSame(1, $history[1]['execution_number'] ?? NULL);
  }

  /**
   * History is capped, so a minute-interval trigger cannot grow state forever.
   */
  public function testHistoryIsTrimmedToTenEntries(): void {
    for ($i = 1; $i <= 13; $i++) {
      $this->stateService->recordExecution('t1', 'success', 'run ' . $i);
    }

    $history = $this->stateService->getHistory('t1');
    $this->assertCount(10, $history);
    $this->assertSame('run 13', $history[0]['message'] ?? NULL);
    $this->assertSame('run 4', $history[9]['message'] ?? NULL);
    // The count is not trimmed with the history.
    $this->assertSame(13, $this->stateService->getRunCount('t1'));
  }

  /**
   * A skip is recorded for diagnosis only — it is not an execution.
   *
   * If a skip moved last_run, the interval arm would restart its clock every
   * time the schedule said no, and a windowed trigger would never fire again.
   */
  public function testRecordSkippedLeavesLastRunAndCountUntouched(): void {
    $this->stateService->recordExecution('t1', 'success', 'ran');
    $lastRun = $this->stateService->getLastRun('t1');

    $this->stateService->recordSkipped('t1', 'outside time window');

    $this->assertSame($lastRun, $this->stateService->getLastRun('t1'));
    $this->assertSame(1, $this->stateService->getRunCount('t1'));

    $entry = $this->stateService->getHistory('t1')[0];
    $this->assertSame('skipped', $entry['status'] ?? NULL);
    $this->assertSame('outside time window', $entry['message'] ?? NULL);
    $this->assertArrayHasKey('execution_number', $entry);
    $this->assertNull($entry['execution_number']);
  }

  /**
   * Skips are capped by the same history bound as executions.
   */
  public function testSkippedHistoryIsAlsoTrimmed(): void {
    for ($i = 1; $i <= 12; $i++) {
      $this->stateService->recordSkipped('t1', 'skip ' . $i);
    }

    $history = $this->stateService->getHistory('t1');
    $this->assertCount(10, $history);
    $this->assertSame('skip 12', $history[0]['message'] ?? NULL);
    $this->assertSame(0, $this->stateService->getRunCount('t1'));
    $this->assertFalse($this->stateService->hasRun('t1'));
  }

  /**
   * A skip recorded before any run still produces a well-formed state.
   */
  public function testRecordSkippedBeforeAnyRunEverHappened(): void {
    $this->stateService->recordSkipped('t1', 'never ran yet');

    $state = $this->stateService->getState('t1');
    $this->assertSame(0, $state['last_run']);
    $this->assertSame(0, $state['run_count']);
    $this->assertCount(1, $state['history']);
  }

  /**
   * Reset and delete both clear the row outright.
   */
  public function testResetAndDeleteClearState(): void {
    $this->stateService->recordExecution('t1');
    $this->stateService->resetState('t1');
    $this->assertSame(
      ['last_run' => 0, 'run_count' => 0, 'history' => []],
      $this->stateService->getState('t1'),
    );

    $this->stateService->recordExecution('t1');
    $this->stateService->deleteState('t1');
    $this->assertSame(0, $this->stateService->getRunCount('t1'));
    $this->assertNull($this->state->get('flowdrop_trigger.cron_state.t1'));
  }

  /**
   * State is keyed per trigger — one trigger's runs never count for another.
   */
  public function testStateIsScopedPerTrigger(): void {
    $this->stateService->recordExecution('t1');
    $this->stateService->recordExecution('t1');
    $this->stateService->recordExecution('t2');

    $this->assertSame(2, $this->stateService->getRunCount('t1'));
    $this->assertSame(1, $this->stateService->getRunCount('t2'));
    $this->assertSame(0, $this->stateService->getRunCount('t3'));
  }

  /**
   * The max-executions cap is exclusive of zero and inclusive at the bound.
   *
   * A cap of 0 means unlimited; reaching the cap disables further firing, so
   * the boundary is asserted on both sides of it.
   */
  public function testHasReachedMaxExecutions(): void {
    $this->assertFalse($this->stateService->hasReachedMaxExecutions('t1', 0));
    $this->assertFalse($this->stateService->hasReachedMaxExecutions('t1', -5));
    $this->assertFalse($this->stateService->hasReachedMaxExecutions('t1', 2));

    $this->stateService->recordExecution('t1');
    $this->assertFalse($this->stateService->hasReachedMaxExecutions('t1', 2));

    $this->stateService->recordExecution('t1');
    $this->assertTrue($this->stateService->hasReachedMaxExecutions('t1', 2));

    $this->stateService->recordExecution('t1');
    $this->assertTrue($this->stateService->hasReachedMaxExecutions('t1', 2));
  }

  /**
   * Every id asked for gets an answer, including ids that never ran.
   */
  public function testGetMultipleStates(): void {
    $this->stateService->recordExecution('t1');

    $states = $this->stateService->getMultipleStates(['t1', 't2']);

    $this->assertSame(['t1', 't2'], array_keys($states));
    $this->assertSame(1, $states['t1']['run_count']);
    $this->assertSame(0, $states['t2']['run_count']);
    $this->assertSame([], $this->stateService->getMultipleStates([]));
  }

  /**
   * Time since last run is measured from the stamp, not from the count.
   */
  public function testGetTimeSinceLastRunUsesTheStoredStamp(): void {
    $this->state->set('flowdrop_trigger.cron_state.t1', [
      'last_run' => time() - 3600,
      'run_count' => 1,
      'history' => [],
    ]);

    $elapsed = $this->stateService->getTimeSinceLastRun('t1');
    $this->assertNotNull($elapsed);
    $this->assertGreaterThanOrEqual(3600, $elapsed);
    $this->assertLessThan(3605, $elapsed);
  }

  /**
   * A state row that is not an array at all normalizes to "never ran".
   *
   * The alternative is a fatal in cron, unattended.
   */
  public function testNonArrayStoredStateNormalizesToEmpty(): void {
    $this->state->set('flowdrop_trigger.cron_state.t1', 'corrupt');

    $this->assertSame(
      ['last_run' => 0, 'run_count' => 0, 'history' => []],
      $this->stateService->getState('t1'),
    );
  }

  /**
   * Numeric-string counters are coerced; non-numeric ones fall back to zero.
   */
  public function testStoredCountersAreNormalized(): void {
    $this->state->set('flowdrop_trigger.cron_state.t1', [
      'last_run' => '1700000000',
      'run_count' => '7',
      'history' => [],
    ]);
    $this->assertSame(1700000000, $this->stateService->getLastRun('t1'));
    $this->assertSame(7, $this->stateService->getRunCount('t1'));

    $this->state->set('flowdrop_trigger.cron_state.t2', [
      'last_run' => 'never',
      'run_count' => ['nonsense'],
    ]);
    $this->assertSame(0, $this->stateService->getLastRun('t2'));
    $this->assertSame(0, $this->stateService->getRunCount('t2'));
    $this->assertSame([], $this->stateService->getHistory('t2'));
  }

  /**
   * A string-keyed or non-array history is re-indexed to a list.
   *
   * Callers iterate the history positionally (newest first), so a row that
   * lost its keys must not come back as a map.
   */
  public function testStoredHistoryIsReindexedToPlainList(): void {
    $this->state->set('flowdrop_trigger.cron_state.t1', [
      'last_run' => 1,
      'run_count' => 1,
      'history' => ['b' => ['message' => 'newest'], 'a' => ['message' => 'older']],
    ]);

    $history = $this->stateService->getHistory('t1');
    $this->assertSame([0, 1], array_keys($history));
    $this->assertSame('newest', $history[0]['message'] ?? NULL);

    $this->state->set('flowdrop_trigger.cron_state.t2', ['history' => 'not-a-list']);
    $this->assertSame([], $this->stateService->getHistory('t2'));
  }

}
