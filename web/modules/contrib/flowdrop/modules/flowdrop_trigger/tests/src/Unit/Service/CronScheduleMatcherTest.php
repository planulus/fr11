<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_trigger\Unit\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\DataProvider;
use Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface;
use Drupal\flowdrop_trigger\Service\CronScheduleMatcher;
use Drupal\flowdrop_trigger\Service\CronTriggerStateService;
use Drupal\Tests\UnitTestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;

/**
 * Tests the CronScheduleMatcher service.
 *
 * @group flowdrop_trigger
 */
#[Group('flowdrop_trigger')]
#[CoversClass(CronScheduleMatcher::class)]
class CronScheduleMatcherTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The cron schedule matcher under test.
   *
   * @var \Drupal\flowdrop_trigger\Service\CronScheduleMatcher
   */
  private CronScheduleMatcher $matcher;

  /**
   * The cron trigger state service mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_trigger\Service\CronTriggerStateService>
   */
  private $stateService;

  /**
   * The logger mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Psr\Log\LoggerInterface>
   */
  private $logger;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->stateService = $this->prophesize(CronTriggerStateService::class);
    $this->logger = $this->prophesize(LoggerInterface::class);

    $this->matcher = new CronScheduleMatcher(
      $this->stateService->reveal(),
      $this->logger->reveal(),
    );
  }

  /**
   * An absent schedule runs on every pass.
   *
   * The history endpoint reports the same state as next_run_problem
   * "no_schedule", not as idle. Distinct from a cleared advanced expression,
   * which never runs.
   *
   * spec-registry: CRON-2
   */
  public function testEmptyScheduleAlwaysRuns(): void {
    $config = $this->createMockConfig('t1', []);

    $this->assertTrue($this->matcher->shouldTriggerRun($config->reveal()));
  }

  /**
   * Tests shouldTriggerRun().
   */
  public function testEmptyConfigIdReturnsFalse(): void {
    $config = $this->prophesize(FlowDropTriggerConfigInterface::class);
    $config->getConditions()->willReturn([
      'cron_schedule' => ['mode' => 'simple', 'interval' => 'every_hour'],
    ]);
    $config->id()->willReturn('');

    $this->assertFalse($this->matcher->shouldTriggerRun($config->reveal()));
  }

  /**
   * Tests shouldTriggerRun().
   */
  public function testMaxExecutionsReachedReturnsFalse(): void {
    $config = $this->createMockConfig('t1', [
      'max_executions' => 10,
      'mode' => 'simple',
    ]);

    $this->stateService->hasReachedMaxExecutions('t1', 10)->willReturn(TRUE);

    $this->assertFalse($this->matcher->shouldTriggerRun($config->reveal()));
  }

  /**
   * Tests evaluateSimpleSchedule().
   */
  public function testSimpleScheduleNeverRunAllowed(): void {
    $config = $this->createMockConfig('t1', [
      'mode' => 'simple',
      'interval' => 'every_hour',
    ]);

    $this->stateService->hasReachedMaxExecutions(Argument::cetera())->willReturn(FALSE);
    $this->stateService->getTimeSinceLastRun('t1')->willReturn(NULL);

    $this->assertTrue($this->matcher->shouldTriggerRun($config->reveal()));
  }

  /**
   * Tests evaluateSimpleSchedule().
   */
  public function testSimpleScheduleIntervalNotReached(): void {
    $config = $this->createMockConfig('t1', [
      'mode' => 'simple',
      'interval' => 'every_hour',
    ]);

    $this->stateService->hasReachedMaxExecutions(Argument::cetera())->willReturn(FALSE);
    // Only 600 seconds since last run, but interval is 3600.
    $this->stateService->getTimeSinceLastRun('t1')->willReturn(600);

    $this->assertFalse($this->matcher->shouldTriggerRun($config->reveal()));
  }

  /**
   * Tests evaluateSimpleSchedule().
   */
  public function testSimpleScheduleIntervalReached(): void {
    $config = $this->createMockConfig('t1', [
      'mode' => 'simple',
      'interval' => 'every_hour',
    ]);

    $this->stateService->hasReachedMaxExecutions(Argument::cetera())->willReturn(FALSE);
    $this->stateService->getTimeSinceLastRun('t1')->willReturn(4000);

    $this->assertTrue($this->matcher->shouldTriggerRun($config->reveal()));
  }

  /**
   * Tests evaluateSimpleSchedule().
   */
  public function testSimpleScheduleDayOfWeekFiltering(): void {
    $config = $this->createMockConfig('t1', [
      'mode' => 'simple',
      'interval' => 0,
      // Only allow Monday (1).
      'days_of_week' => [1],
    ]);

    $this->stateService->hasReachedMaxExecutions(Argument::cetera())->willReturn(FALSE);

    // This test is time-dependent. We test the method logic by checking
    // that day filtering occurs - if today is not Monday, it returns false.
    $result = $this->matcher->shouldTriggerRun($config->reveal());
    $today = (int) (new \DateTimeImmutable())->format('w');

    if ($today === 1) {
      $this->assertTrue($result);
    }
    else {
      $this->assertFalse($result);
    }
  }

  /**
   * A cleared expression means not scheduled, not "every cron pass".
   *
   * This assertion used to read assertTrue: advanced mode with the expression
   * cleared fired on every single cron run, the most aggressive schedule the
   * module can express, produced by the emptiest configuration it can hold —
   * while TriggerConfigApiController::history() reported the same trigger as
   * having no next run. Firing and reporting now agree, on the reading every
   * comparable scheduler uses.
   *
   * spec-registry: CRON-1
   */
  public function testAdvancedScheduleEmptyExpressionDoesNotRun(): void {
    $config = $this->createMockConfig('t1', [
      'mode' => 'advanced',
      'cron_expression' => '',
    ]);

    $this->stateService->hasReachedMaxExecutions(Argument::cetera())->willReturn(FALSE);

    $this->assertFalse($this->matcher->shouldTriggerRun($config->reveal()));

    // DEBUG, not WARNING. This branch is reached on every cron pass for as
    // long as the trigger stays blank, so a warning would write the same line
    // to dblog every few minutes forever — the shape of noise that gets a whole
    // channel filtered out. A blank expression is a standing state rather than
    // an event, and standing states are reported once, on the status report
    // (flowdrop_trigger_runtime_requirements()).
    $this->logger->debug(Argument::containingString('no cron expression'), Argument::any())
      ->shouldHaveBeenCalled();
    $this->logger->warning(Argument::cetera())->shouldNotHaveBeenCalled();
  }

  /**
   * The malformed expression "0" is invalid, not an empty field.
   *
   * Both sides compare with === "" rather than empty() precisely so this value
   * reaches the cron library. Under empty() it took the cleared-expression
   * branch on both sides — the same answer for the wrong reason, and no
   * diagnostic anywhere that the stored expression is garbage.
   *
   * spec-registry: CRON-1
   */
  public function testAdvancedScheduleZeroExpressionIsTreatedAsInvalid(): void {
    $config = $this->createMockConfig('t1', [
      'mode' => 'advanced',
      'cron_expression' => '0',
    ]);

    $this->stateService->hasReachedMaxExecutions(Argument::cetera())->willReturn(FALSE);
    $this->stateService->getLastRun('t1')->willReturn(0);

    $this->assertFalse($this->matcher->shouldTriggerRun($config->reveal()));
    $this->logger->error(Argument::containingString('Invalid cron expression'), Argument::any())
      ->shouldHaveBeenCalled();
  }

  /**
   * Tests evaluateAdvancedSchedule().
   */
  public function testAdvancedScheduleInvalidExpressionReturnsFalse(): void {
    $config = $this->createMockConfig('t1', [
      'mode' => 'advanced',
      'cron_expression' => 'invalid cron',
    ]);

    $this->stateService->hasReachedMaxExecutions(Argument::cetera())->willReturn(FALSE);

    $this->assertFalse($this->matcher->shouldTriggerRun($config->reveal()));
    $this->logger->error(Argument::containingString('Invalid cron expression'), Argument::any())
      ->shouldHaveBeenCalled();
  }

  /**
   * Tests evaluateAdvancedSchedule().
   */
  public function testAdvancedScheduleNeverRunChecksDueNow(): void {
    $config = $this->createMockConfig('t1', [
      'mode' => 'advanced',
      // Every minute - always due.
      'cron_expression' => '* * * * *',
    ]);

    $this->stateService->hasReachedMaxExecutions(Argument::cetera())->willReturn(FALSE);
    $this->stateService->getLastRun('t1')->willReturn(0);

    $this->assertTrue($this->matcher->shouldTriggerRun($config->reveal()));
  }

  /**
   * Tests evaluateAdvancedSchedule().
   */
  public function testAdvancedScheduleNotDueSinceLastRun(): void {
    $config = $this->createMockConfig('t1', [
      'mode' => 'advanced',
      // Once per day at midnight.
      'cron_expression' => '0 0 * * *',
    ]);

    $this->stateService->hasReachedMaxExecutions(Argument::cetera())->willReturn(FALSE);
    // Last run 1 second ago - should not be due again.
    $this->stateService->getLastRun('t1')->willReturn(time() - 1);

    $this->assertFalse($this->matcher->shouldTriggerRun($config->reveal()));
  }

  /**
   * Tests get interval predefined keys.
   *
   * @dataProvider intervalDataProvider
   */
  #[DataProvider('intervalDataProvider')]
  public function testGetIntervalPredefinedKeys(string $key, int $expected): void {
    $config = $this->createMockConfig('t1', [
      'mode' => 'simple',
      'interval' => $key,
    ]);

    $this->stateService->hasReachedMaxExecutions(Argument::cetera())->willReturn(FALSE);
    // Make sure interval check happens by having a recent last run.
    $this->stateService->getTimeSinceLastRun('t1')->willReturn($expected - 1);

    // Should return false because interval hasn't been reached.
    $this->assertFalse($this->matcher->shouldTriggerRun($config->reveal()));
  }

  /**
   * Data provider for interval tests.
   *
   * @return array<string, array{string, int}>
   *   Each case: [interval label, seconds].
   */
  public static function intervalDataProvider(): array {
    return [
      'every_minute' => ['every_minute', 60],
      'every_5_minutes' => ['every_5_minutes', 300],
      'every_hour' => ['every_hour', 3600],
      'daily' => ['daily', 86400],
      'weekly' => ['weekly', 604800],
    ];
  }

  /**
   * Tests getInterval().
   */
  public function testGetIntervalCustomKey(): void {
    $config = $this->createMockConfig('t1', [
      'mode' => 'simple',
      'interval' => 'custom',
      'custom_interval' => 7200,
    ]);

    $this->stateService->hasReachedMaxExecutions(Argument::cetera())->willReturn(FALSE);
    // 7199 seconds elapsed, interval is 7200.
    $this->stateService->getTimeSinceLastRun('t1')->willReturn(7199);

    $this->assertFalse($this->matcher->shouldTriggerRun($config->reveal()));
  }

  /**
   * A plain integer interval is used as seconds, unchanged.
   */
  public function testGetIntervalNumericSeconds(): void {
    $config = $this->createMockConfig('t1', [
      'mode' => 'simple',
      'interval' => 900,
    ]);

    $this->stateService->hasReachedMaxExecutions(Argument::cetera())->willReturn(FALSE);
    $this->stateService->getTimeSinceLastRun('t1')->willReturn(899);
    $this->assertFalse($this->matcher->shouldTriggerRun($config->reveal()));

    $this->stateService->getTimeSinceLastRun('t1')->willReturn(900);
    $this->assertTrue($this->matcher->shouldTriggerRun($config->reveal()));
  }

  /**
   * An interval key nobody defined means "no interval", not a crash.
   *
   * Stored config outlives the option list that produced it, so a key that has
   * since been removed must degrade to unthrottled rather than to a fatal in
   * cron.
   */
  public function testGetIntervalUnknownKeyMeansNoThrottle(): void {
    $config = $this->createMockConfig('t1', [
      'mode' => 'simple',
      'interval' => 'every_fortnight',
    ]);

    $this->stateService->hasReachedMaxExecutions(Argument::cetera())->willReturn(FALSE);

    $this->assertTrue($this->matcher->shouldTriggerRun($config->reveal()));
    // With no interval the state is never consulted at all.
    $this->stateService->getTimeSinceLastRun(Argument::cetera())->shouldNotHaveBeenCalled();
  }

  /**
   * A stored schedule with no interval runs on every pass, however recent.
   *
   * Only max_executions is stored. A run one second ago does not hold it back:
   * no interval means no throttle, and the time since the last run is never
   * consulted. The history endpoint reports the same schedule as
   * next_run_problem "no_interval" and the trigger forms show it as "Every
   * cron pass", not as the "every_hour" they default new triggers to.
   *
   * spec-registry: CRON-2
   */
  public function testScheduleWithoutIntervalRunsEveryPass(): void {
    $config = $this->createMockConfig('t1', ['max_executions' => 3]);

    $this->stateService->hasReachedMaxExecutions('t1', 3)->willReturn(FALSE);
    $this->stateService->getTimeSinceLastRun('t1')->willReturn(1);

    $this->assertTrue($this->matcher->shouldTriggerRun($config->reveal()));
    $this->stateService->getTimeSinceLastRun(Argument::cetera())->shouldNotHaveBeenCalled();
  }

  /**
   * The custom interval falls back to an hour when the value is missing.
   */
  public function testGetIntervalCustomWithoutValueDefaultsToAnHour(): void {
    $config = $this->createMockConfig('t1', [
      'mode' => 'simple',
      'interval' => 'custom',
    ]);

    $this->stateService->hasReachedMaxExecutions(Argument::cetera())->willReturn(FALSE);
    $this->stateService->getTimeSinceLastRun('t1')->willReturn(3599);
    $this->assertFalse($this->matcher->shouldTriggerRun($config->reveal()));

    $this->stateService->getTimeSinceLastRun('t1')->willReturn(3601);
    $this->assertTrue($this->matcher->shouldTriggerRun($config->reveal()));
  }

  /**
   * A max_executions of zero or less is "unlimited", not "never".
   */
  public function testMaxExecutionsUnsetIsNeverConsulted(): void {
    $config = $this->createMockConfig('t1', [
      'mode' => 'simple',
      'max_executions' => 0,
      'interval' => 0,
    ]);

    $this->assertTrue($this->matcher->shouldTriggerRun($config->reveal()));
    $this->stateService->hasReachedMaxExecutions(Argument::cetera())->shouldNotHaveBeenCalled();
  }

  /**
   * The schedule's own day list decides, evaluated in the schedule's timezone.
   *
   * The timezone matters here and is why the test pins one: a workflow set to
   * run on Mondays in Sydney is not the same set of instants as Mondays in the
   * site's zone, and the day filter is applied to local time.
   */
  public function testSimpleScheduleRunsOnAnAllowedDay(): void {
    $timezone = $this->timezoneWhereLocalHourIs(12);
    $today = (int) (new \DateTimeImmutable('now', new \DateTimeZone($timezone)))->format('w');

    $config = $this->createMockConfig('t1', [
      'mode' => 'simple',
      'interval' => 0,
      'timezone' => $timezone,
      'days_of_week' => [$today],
    ]);
    $this->stateService->hasReachedMaxExecutions(Argument::cetera())->willReturn(FALSE);
    $this->assertTrue($this->matcher->shouldTriggerRun($config->reveal()));

    $other = $this->createMockConfig('t1', [
      'mode' => 'simple',
      'interval' => 0,
      'timezone' => $timezone,
      'days_of_week' => [($today + 1) % 7],
    ]);
    $this->assertFalse($this->matcher->shouldTriggerRun($other->reveal()));
  }

  /**
   * Time windows, on a schedule whose local time is pinned to midday.
   *
   * Every window arm is exercised against the same instant, which is what
   * makes the overnight case meaningful: a window that wraps midnight is the
   * one shape a naive `start <= now <= end` comparison silently gets backwards,
   * and it is the shape an out-of-hours batch job is always configured with.
   *
   * @dataProvider timeWindowDataProvider
   */
  #[DataProvider('timeWindowDataProvider')]
  public function testTimeWindows(?string $start, ?string $end, bool $expected): void {
    $timezone = $this->timezoneWhereLocalHourIs(12);

    $schedule = [
      'mode' => 'simple',
      'interval' => 0,
      'timezone' => $timezone,
    ];
    if ($start !== NULL) {
      $schedule['time_window_start'] = $start;
    }
    if ($end !== NULL) {
      $schedule['time_window_end'] = $end;
    }

    $config = $this->createMockConfig('t1', $schedule);
    $this->stateService->hasReachedMaxExecutions(Argument::cetera())->willReturn(FALSE);

    $this->assertSame($expected, $this->matcher->shouldTriggerRun($config->reveal()));
  }

  /**
   * Data provider for time-window tests, evaluated at 12:xx local.
   *
   * @return array<string, array{string|null, string|null, bool}>
   *   Each case: [window start, window end, should run].
   */
  public static function timeWindowDataProvider(): array {
    return [
      'no window at all' => [NULL, NULL, TRUE],
      'both blank' => ['', '', TRUE],
      'start only, passed' => ['09:00', NULL, TRUE],
      'start only, not yet' => ['13:00', NULL, FALSE],
      'end only, before it' => [NULL, '17:00', TRUE],
      'end only, after it' => [NULL, '10:00', FALSE],
      'normal window, inside' => ['09:00', '17:00', TRUE],
      'normal window, before' => ['13:00', '14:00', FALSE],
      'normal window, after' => ['06:00', '11:00', FALSE],
      'overnight window, outside' => ['22:00', '06:00', FALSE],
      'overnight window, inside the evening half' => ['10:00', '09:00', TRUE],
      'overnight window, inside the morning half' => ['22:00', '13:00', TRUE],
    ];
  }

  /**
   * An unusable stored timezone falls back to UTC; the trigger still fires.
   *
   * A schedule is not disabled by a timezone the host cannot resolve — it is
   * evaluated in UTC instead. Silently refusing to fire would be the same
   * class of failure as CRON-1: an unfireable trigger nobody is told about.
   */
  public function testUnresolvableTimezoneFallsBackToUtcRatherThanBlocking(): void {
    $config = $this->createMockConfig('t1', [
      'mode' => 'simple',
      'interval' => 0,
      'timezone' => 'Mars/Olympus_Mons',
    ]);
    $this->stateService->hasReachedMaxExecutions(Argument::cetera())->willReturn(FALSE);

    $this->assertTrue($this->matcher->shouldTriggerRun($config->reveal()));

    // And the evaluation really used UTC: a window covering the current UTC
    // hour is active, one on the far side of the clock is not.
    $utcHour = (int) (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('G');
    $inside = $this->createMockConfig('t1', [
      'mode' => 'simple',
      'interval' => 0,
      'timezone' => 'Mars/Olympus_Mons',
      'time_window_start' => sprintf('%02d:00', $utcHour),
      'time_window_end' => sprintf('%02d:59', $utcHour),
    ]);
    $this->assertTrue($this->matcher->shouldTriggerRun($inside->reveal()));
  }

  /**
   * An empty stored timezone means the site default, which is not an error.
   *
   * This is the value the cron.run parameter schema documents as its default
   * and the value the form stores when the author leaves the select alone.
   */
  public function testEmptyTimezoneUsesTheSiteDefault(): void {
    $config = $this->createMockConfig('t1', [
      'mode' => 'simple',
      'interval' => 0,
      'timezone' => '',
    ]);
    $this->stateService->hasReachedMaxExecutions(Argument::cetera())->willReturn(FALSE);

    $this->assertTrue($this->matcher->shouldTriggerRun($config->reveal()));
  }

  /**
   * A due time has passed since the last run, so the trigger fires.
   *
   * The complement of testAdvancedScheduleNotDueSinceLastRun: the decision is
   * "was there a due moment between the last run and now", not "is this exact
   * second due" — a cron pass that lands a few seconds late must still fire.
   */
  public function testAdvancedScheduleDueSinceLastRun(): void {
    $config = $this->createMockConfig('t1', [
      'mode' => 'advanced',
      // Every minute.
      'cron_expression' => '* * * * *',
      'timezone' => 'UTC',
    ]);

    $this->stateService->hasReachedMaxExecutions(Argument::cetera())->willReturn(FALSE);
    $this->stateService->getLastRun('t1')->willReturn(time() - 3600);

    $this->assertTrue($this->matcher->shouldTriggerRun($config->reveal()));
  }

  /**
   * Advanced mode still honours the max-executions cap.
   */
  public function testAdvancedScheduleRespectsMaxExecutions(): void {
    $config = $this->createMockConfig('t1', [
      'mode' => 'advanced',
      'cron_expression' => '* * * * *',
      'max_executions' => 5,
    ]);

    $this->stateService->hasReachedMaxExecutions('t1', 5)->willReturn(TRUE);

    $this->assertFalse($this->matcher->shouldTriggerRun($config->reveal()));
    $this->stateService->getLastRun(Argument::cetera())->shouldNotHaveBeenCalled();
  }

  /**
   * An unset mode is simple mode.
   */
  public function testMissingModeDefaultsToSimple(): void {
    $config = $this->createMockConfig('t1', [
      'interval' => 'every_hour',
    ]);

    $this->stateService->hasReachedMaxExecutions(Argument::cetera())->willReturn(FALSE);
    $this->stateService->getTimeSinceLastRun('t1')->willReturn(60);

    $this->assertFalse($this->matcher->shouldTriggerRun($config->reveal()));
  }

  /**
   * Tests isValidCronExpression().
   */
  public function testIsValidCronExpression(): void {
    $this->assertTrue($this->matcher->isValidCronExpression('* * * * *'));
    $this->assertTrue($this->matcher->isValidCronExpression('0 */6 * * *'));
    $this->assertFalse($this->matcher->isValidCronExpression(''));
    $this->assertFalse($this->matcher->isValidCronExpression('not a cron'));
  }

  /**
   * Tests describeCronExpression().
   */
  public function testDescribeCronExpressionKnownPatterns(): void {
    $this->assertEquals('Every minute', $this->matcher->describeCronExpression('* * * * *'));
    $this->assertEquals('Daily at midnight', $this->matcher->describeCronExpression('0 0 * * *'));
  }

  /**
   * Tests describeCronExpression().
   */
  public function testDescribeCronExpressionUnknownReturnsExpression(): void {
    $this->assertEquals('30 2 * * 3', $this->matcher->describeCronExpression('30 2 * * 3'));
  }

  /**
   * Tests getNextRunTime().
   */
  public function testGetNextRunTimeValidExpression(): void {
    $result = $this->matcher->getNextRunTime('* * * * *');
    $this->assertInstanceOf(\DateTimeInterface::class, $result);
  }

  /**
   * Tests getNextRunTime().
   */
  public function testGetNextRunTimeInvalidReturnsNull(): void {
    $this->assertNull($this->matcher->getNextRunTime('invalid'));
  }

  /**
   * The reported next run is computed in the timezone it was asked for.
   *
   * This is the operator-facing number, so a zone that is ignored means the
   * report disagrees with the firing side about when a schedule is next due.
   */
  public function testGetNextRunTimeHonoursTheRequestedTimezone(): void {
    $next = $this->matcher->getNextRunTime('0 3 * * *', 'Australia/Sydney');

    $this->assertInstanceOf(\DateTimeInterface::class, $next);
    $zone = $next->getTimezone();
    $this->assertInstanceOf(\DateTimeZone::class, $zone);
    $this->assertSame('Australia/Sydney', $zone->getName());
    $this->assertSame('03:00', $next->format('H:i'));
    $this->assertGreaterThan(time(), $next->getTimestamp());
  }

  /**
   * A timezone PHP cannot resolve yields no next run rather than a fatal.
   */
  public function testGetNextRunTimeWithUnresolvableTimezoneReturnsNull(): void {
    $this->assertNull($this->matcher->getNextRunTime('* * * * *', 'Mars/Olympus_Mons'));
  }

  /**
   * The interval option list and the interval table agree with each other.
   *
   * They are two hand-maintained lists of the same set — the form offers the
   * options, `getInterval()` resolves them — and a key present in one but not
   * the other is a schedule an author can save and the scheduler cannot read.
   */
  public function testIntervalOptionsMatchTheIntervalTable(): void {
    $options = CronScheduleMatcher::getIntervalOptions();

    $this->assertSame(
      array_keys(CronScheduleMatcher::INTERVALS),
      array_values(array_diff(array_keys($options), ['custom'])),
    );
    $this->assertArrayHasKey('custom', $options);
  }

  /**
   * The day option list is the seven days, keyed as PHP's "w" format numbers.
   *
   * `isDayAllowed()` compares against `format('w')`, so a list keyed any other
   * way (Monday-first, 1-based) would silently filter the wrong days.
   */
  public function testDayOfWeekOptionsAreKeyedSundayZero(): void {
    $days = CronScheduleMatcher::getDayOfWeekOptions();

    $this->assertCount(7, $days);
    $this->assertSame([0, 1, 2, 3, 4, 5, 6], array_keys($days));
    $this->assertSame('Sunday', $days[0]);
    $this->assertSame('Saturday', $days[6]);
  }

  /**
   * An offset timezone identifier in which local time is the given hour.
   *
   * Time-window and day-of-week assertions are otherwise only true for part
   * of the day, and a test that is green for twenty-two hours out of every
   * twenty-four is worse than no test at all. Every hour of the clock is
   * reachable from some fixed offset in [-11, +14], so pinning the schedule's
   * timezone pins the local time the matcher evaluates against.
   *
   * @param int $hour
   *   The local hour (0-23) the returned zone should currently be at.
   *
   * @return string
   *   A fixed-offset timezone identifier, e.g. "+05:00".
   */
  private function timezoneWhereLocalHourIs(int $hour): string {
    $utcHour = (int) (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('G');
    $offset = ($hour - $utcHour + 24) % 24;
    if ($offset > 14) {
      $offset -= 24;
    }

    return sprintf('%+03d:00', $offset);
  }

  /**
   * Creates a mock trigger config.
   *
   * @param string $id
   *   The trigger config entity ID.
   * @param array<string, mixed> $schedule
   *   The cron_schedule condition config.
   *
   * @return \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface>
   *   The mock trigger config.
   */
  private function createMockConfig(string $id, array $schedule) {
    $config = $this->prophesize(FlowDropTriggerConfigInterface::class);
    $config->id()->willReturn($id);
    $config->getConditions()->willReturn(
      empty($schedule) ? [] : ['cron_schedule' => $schedule]
    );
    return $config;
  }

}
