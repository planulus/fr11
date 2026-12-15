<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_trigger\Kernel\Service;

use Drupal\Core\State\StateInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_trigger\Service\JitterHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;

/**
 * Tests cron schedule jitter.
 *
 * Jitter is a hold-back, and every failure mode of a hold-back is quiet: a
 * delay that never elapses means the trigger silently stops firing, a delay
 * that never persists means jitter is re-rolled on every cron pass (the
 * trigger is then held back forever, since a fresh roll is almost never
 * already elapsed), and a window computed outside [min, max] means a
 * workflow runs at a time nobody configured. None of those surface as an
 * error anywhere, so the bounds and the state round-trip are asserted
 * directly against the real State API.
 *
 * Covers spec-registry: TRIG-2 (jitter is rolled once, persisted, never
 * re-rolled, and cleared on release; max <= 0 writes no state).
 *
 * @group flowdrop
 * @group flowdrop_trigger
 */
#[Group('flowdrop')]
#[Group('flowdrop_trigger')]
#[CoversClass(JitterHandler::class)]
final class JitterHandlerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system'];

  /**
   * The handler under test.
   */
  private JitterHandler $jitter;

  /**
   * The Drupal state backend the handler writes its fire time to.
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
    $this->jitter = new JitterHandler($this->state, new NullLogger());
  }

  /**
   * Jitter disabled (max of 0 or less) never delays and never writes state.
   *
   * This is the default configuration, so it must cost nothing: a state write
   * per trigger per cron pass, for a feature nobody turned on, would be a
   * permanent tax on every site.
   */
  public function testDisabledJitterNeverDelaysAndWritesNoState(): void {
    $this->assertFalse($this->jitter->shouldDelay('t1', 0, 0));
    $this->assertFalse($this->jitter->shouldDelay('t1', 30, -1));

    $this->assertNull($this->state->get('flowdrop_trigger.jitter.t1'));
  }

  /**
   * The first pass rolls a delay, persists it, and holds the trigger back.
   */
  public function testFirstPassSchedulesAndHoldsBack(): void {
    $before = time();
    $this->assertTrue($this->jitter->shouldDelay('t1', 10, 60));
    $after = time();

    $fireAt = $this->state->get('flowdrop_trigger.jitter.t1');
    $this->assertIsInt($fireAt);
    $this->assertGreaterThanOrEqual($before + 10, $fireAt);
    $this->assertLessThanOrEqual($after + 60, $fireAt);
  }

  /**
   * A later pass inside the window keeps holding — and does not re-roll.
   *
   * Re-rolling would restart the wait on every cron pass, so a jittered
   * trigger would essentially never fire.
   */
  public function testSubsequentPassInsideTheWindowKeepsTheSameFireTime(): void {
    $this->assertTrue($this->jitter->shouldDelay('t1', 300, 600));
    $fireAt = $this->state->get('flowdrop_trigger.jitter.t1');

    $this->assertTrue($this->jitter->shouldDelay('t1', 300, 600));
    $this->assertSame($fireAt, $this->state->get('flowdrop_trigger.jitter.t1'));
  }

  /**
   * Once the delay has elapsed the trigger fires and the state is cleared.
   *
   * Clearing is what makes the next due window roll a fresh offset instead of
   * firing immediately forever.
   */
  public function testElapsedDelayFiresAndClearsState(): void {
    $this->state->set('flowdrop_trigger.jitter.t1', time() - 1);

    $this->assertFalse($this->jitter->shouldDelay('t1', 10, 60));
    $this->assertNull($this->state->get('flowdrop_trigger.jitter.t1'));
  }

  /**
   * The boundary is inclusive: a fire time of exactly now fires.
   */
  public function testFireTimeExactlyNowFires(): void {
    $this->state->set('flowdrop_trigger.jitter.t1', time());

    $this->assertFalse($this->jitter->shouldDelay('t1', 10, 60));
  }

  /**
   * A fire time in the future holds back, with the state left intact.
   */
  public function testFutureFireTimeHoldsBack(): void {
    $fireAt = time() + 120;
    $this->state->set('flowdrop_trigger.jitter.t1', $fireAt);

    $this->assertTrue($this->jitter->shouldDelay('t1', 10, 600));
    $this->assertSame($fireAt, $this->state->get('flowdrop_trigger.jitter.t1'));
  }

  /**
   * A zero-width window (min == max) is deterministic, not random.
   */
  public function testEqualBoundsProduceAnExactDelay(): void {
    $before = time();
    $this->assertTrue($this->jitter->shouldDelay('t1', 45, 45));
    $after = time();

    $fireAt = $this->state->get('flowdrop_trigger.jitter.t1');
    $this->assertIsInt($fireAt);
    $this->assertGreaterThanOrEqual($before + 45, $fireAt);
    $this->assertLessThanOrEqual($after + 45, $fireAt);
  }

  /**
   * A negative minimum is clamped to zero rather than rolled backwards.
   *
   * A negative offset would put the fire time in the past — jitter that fires
   * immediately, silently — and random_int() throws outright when handed a
   * minimum above its maximum.
   */
  public function testNegativeMinimumIsClampedToZero(): void {
    $before = time();
    $this->assertTrue($this->jitter->shouldDelay('t1', -100, 30));
    $after = time();

    $fireAt = $this->state->get('flowdrop_trigger.jitter.t1');
    $this->assertIsInt($fireAt);
    $this->assertGreaterThanOrEqual($before, $fireAt);
    $this->assertLessThanOrEqual($after + 30, $fireAt);
  }

  /**
   * An inverted window (min above max) is widened to min, never rejected.
   */
  public function testMinimumAboveMaximumIsUsedAsBothBounds(): void {
    $before = time();
    $this->assertTrue($this->jitter->shouldDelay('t1', 500, 100));
    $after = time();

    $fireAt = $this->state->get('flowdrop_trigger.jitter.t1');
    $this->assertIsInt($fireAt);
    $this->assertGreaterThanOrEqual($before + 500, $fireAt);
    $this->assertLessThanOrEqual($after + 500, $fireAt);
  }

  /**
   * Every trigger holds its own offset — that is the point of spreading them.
   */
  public function testStateIsScopedPerTriggerConfig(): void {
    $this->assertTrue($this->jitter->shouldDelay('t1', 10, 60));
    $this->state->set('flowdrop_trigger.jitter.t2', time() - 1);

    $this->assertFalse($this->jitter->shouldDelay('t2', 10, 60));
    // t1's hold-back is untouched by t2 firing.
    $this->assertIsInt($this->state->get('flowdrop_trigger.jitter.t1'));
    $this->assertTrue($this->jitter->shouldDelay('t1', 10, 60));
  }

  /**
   * Delays land inside the configured window across many rolls.
   *
   * One roll cannot show a bound is respected; the spread is the feature.
   */
  public function testRolledDelaysStayInsideTheConfiguredWindow(): void {
    $seen = [];
    for ($i = 0; $i < 25; $i++) {
      $id = 't' . $i;
      $now = time();
      $this->assertTrue($this->jitter->shouldDelay($id, 100, 200));
      $fireAt = $this->state->get('flowdrop_trigger.jitter.' . $id);
      $this->assertIsInt($fireAt);
      $delay = $fireAt - $now;
      $this->assertGreaterThanOrEqual(100, $delay);
      $this->assertLessThanOrEqual(200, $delay);
      $seen[$delay] = TRUE;
    }

    // Spreading, not a constant: 25 rolls over a 101-wide window landing on a
    // single value would mean the randomness is gone.
    $this->assertGreaterThan(1, count($seen));
  }

}
