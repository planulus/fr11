<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_trigger\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_trigger\Controller\TriggerConfigApiController;
use Drupal\flowdrop_trigger\Entity\FlowDropTriggerConfig;
use Drupal\flowdrop_trigger\Service\CronScheduleMatcher;
use Drupal\flowdrop_trigger\Service\CronTriggerStateService;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the history endpoint against schedules that really round-trip config.
 *
 * The unit coverage for this controller is prophecy-mocked and hand-builds
 * every schedule array, so it only ever exercises the shapes whoever wrote
 * the test thought of. That is precisely how the empty-timezone regression
 * got through a green suite: nobody hand-wrote `'timezone' => ''`, even
 * though it is the value the cron.run parameter schema declares as its
 * default and the value the trigger form stores when the author leaves the
 * select alone.
 *
 * These tests save real config entities and read them back through the entity
 * API, so the schedule under test is one the module can actually produce.
 *
 * @see https://git.drupalcode.org/project/flowdrop/-/work_items/3592396
 *
 * @group flowdrop
 * @group flowdrop_trigger
 */
#[Group('flowdrop')]
#[Group('flowdrop_trigger')]
class TriggerHistoryStoredScheduleTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    "system",
    "user",
    "flowdrop",
    "flowdrop_node_category",
    "flowdrop_node_type",
    "flowdrop_orchestration",
    "flowdrop_workflow",
    "flowdrop_runtime",
    "flowdrop_pipeline",
    "flowdrop_trigger",
  ];

  /**
   * The controller under test.
   */
  protected TriggerConfigApiController $controller;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installConfig(["flowdrop_trigger"]);
    $this->installEntitySchema("user");

    $this->controller = TriggerConfigApiController::create($this->container);
  }

  /**
   * Saves a cron trigger carrying the given stored schedule.
   *
   * @param array<string, mixed> $schedule
   *   The cron_schedule conditions value to store.
   *
   * @return string
   *   The saved trigger's ID.
   */
  protected function saveCronTrigger(array $schedule): string {
    $id = "wf_test__n1";

    FlowDropTriggerConfig::create([
      "id" => $id,
      "label" => "Test cron trigger",
      "workflow_id" => "wf_test",
      "node_id" => "n1",
      "event_type" => "cron.run",
      "status" => TRUE,
      "conditions" => ["cron_schedule" => $schedule],
    ])->save();

    return $id;
  }

  /**
   * Reads execution_state out of a history() response.
   *
   * @param string $id
   *   The trigger ID.
   *
   * @return array<mixed, mixed>
   *   The execution_state payload.
   */
  protected function executionStateFor(string $id): array {
    $response = $this->controller->history($id);
    $this->assertSame(200, $response->getStatusCode());

    $content = $response->getContent();
    $this->assertIsString($content);

    $decoded = json_decode($content, TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertIsArray($decoded);
    $this->assertArrayHasKey("data", $decoded);
    $this->assertIsArray($decoded["data"]);
    $this->assertIsArray($decoded["data"]["execution_state"]);

    return $decoded["data"]["execution_state"];
  }

  /**
   * The documented "leave empty for site default" timezone is not a problem.
   *
   * This is the regression test proper: an empty timezone is what the schema
   * defaults to, the scheduler treats it as the site default, and the
   * endpoint must agree rather than declaring the trigger broken.
   */
  public function testStoredEmptyTimezoneReportsNoProblem(): void {
    $id = $this->saveCronTrigger([
      "mode" => "advanced",
      "cron_expression" => "0 0 * * *",
      "timezone" => "",
    ]);

    $executionState = $this->executionStateFor($id);

    $this->assertIsInt($executionState["next_run"]);
    $this->assertNull($executionState["next_run_problem"]);
  }

  /**
   * A stored simple-mode schedule reports a next run and no problem.
   *
   * The default write path for a cron trigger — guards against the problem
   * field appearing on schedules that have nothing wrong with them.
   */
  public function testStoredSimpleScheduleReportsNoProblem(): void {
    $id = $this->saveCronTrigger([
      "mode" => "simple",
      "interval" => "every_hour",
      "timezone" => "",
    ]);

    $executionState = $this->executionStateFor($id);

    $this->assertIsInt($executionState["next_run"]);
    $this->assertNull($executionState["next_run_problem"]);
  }

  /**
   * A stored unusable timezone still yields a next run, plus a problem code.
   *
   * CronScheduleMatcher falls back to UTC and keeps firing the trigger, so
   * the endpoint reports the substitution rather than claiming no next run.
   */
  public function testStoredInvalidTimezoneStillReportsNextRun(): void {
    $id = $this->saveCronTrigger([
      "mode" => "advanced",
      "cron_expression" => "0 0 * * *",
      "timezone" => "Not/ARealZone",
    ]);

    $executionState = $this->executionStateFor($id);

    $this->assertIsInt($executionState["next_run"]);
    $this->assertIsArray($executionState["next_run_problem"]);
    $this->assertSame("invalid_timezone", $executionState["next_run_problem"]["code"]);
  }

  /**
   * A stored unparseable expression reports no next run, and says why.
   */
  public function testStoredInvalidExpressionReportsProblem(): void {
    $id = $this->saveCronTrigger([
      "mode" => "advanced",
      "cron_expression" => "not a cron expression",
      "timezone" => "UTC",
    ]);

    $executionState = $this->executionStateFor($id);

    $this->assertNull($executionState["next_run"]);
    $this->assertIsArray($executionState["next_run_problem"]);
    $this->assertSame("invalid_expression", $executionState["next_run_problem"]["code"]);
  }

  /**
   * A cleared expression reports its own code, not a bare NULL next run.
   *
   * A bare NULL next_run is ambiguous — it is equally what a healthy
   * schedule with nothing currently due reports. Advanced mode with the
   * expression cleared is a misconfiguration that will never fire, so it is
   * named rather than left as an absence.
   *
   * spec-registry: CRON-2
   */
  public function testStoredEmptyExpressionReportsItsOwnProblem(): void {
    $id = $this->saveCronTrigger([
      "mode" => "advanced",
      "cron_expression" => "",
      "timezone" => "UTC",
    ]);

    $executionState = $this->executionStateFor($id);

    $this->assertNull($executionState["next_run"]);
    $this->assertIsArray($executionState["next_run_problem"]);
    $this->assertSame("no_expression", $executionState["next_run_problem"]["code"]);
  }

  /**
   * A trigger saved with no schedule at all fires, and the endpoint says so.
   *
   * The matcher and the history endpoint read the same stored value. The
   * matcher fires a schedule-less trigger on every cron pass (the behaviour
   * before per-trigger scheduling existed, and the one a trigger created
   * through the API without a cron_schedule gets). The endpoint used to report
   * the same trigger with a bare NULL next_run, which reads as idle.
   *
   * spec-registry: CRON-2
   */
  public function testStoredAbsentScheduleFiresAndIsReportedAsSuch(): void {
    $id = "wf_test__n1";
    $trigger = FlowDropTriggerConfig::create([
      "id" => $id,
      "label" => "Test cron trigger",
      "workflow_id" => "wf_test",
      "node_id" => "n1",
      "event_type" => "cron.run",
      "status" => TRUE,
      "conditions" => [],
    ]);
    $trigger->save();

    $matcher = $this->container->get("flowdrop_trigger.cron_schedule_matcher");
    $this->assertInstanceOf(CronScheduleMatcher::class, $matcher);
    $this->assertTrue($matcher->shouldTriggerRun($trigger));

    $executionState = $this->executionStateFor($id);
    $this->assertNull($executionState["next_run"]);
    $this->assertIsArray($executionState["next_run_problem"]);
    $this->assertSame("no_schedule", $executionState["next_run_problem"]["code"]);
  }

  /**
   * A stored schedule with no interval fires every pass; the endpoint agrees.
   *
   * Only max_executions is stored, so mode reads as simple and the interval
   * resolves to none. The matcher has always read that as unthrottled; the
   * endpoint read it as "every_hour" and promised a next run an hour after the
   * last one. The run recorded just now proves the throttle really is absent:
   * with any interval the matcher would refuse.
   *
   * spec-registry: CRON-2
   */
  public function testStoredIntervalLessScheduleFiresEveryPassAndIsReportedAsSuch(): void {
    $id = $this->saveCronTrigger(["max_executions" => 3]);
    $trigger = FlowDropTriggerConfig::load($id);
    $this->assertInstanceOf(FlowDropTriggerConfig::class, $trigger);

    $state = $this->container->get("flowdrop_trigger.cron_state_service");
    $this->assertInstanceOf(CronTriggerStateService::class, $state);
    $state->recordExecution($id);

    $matcher = $this->container->get("flowdrop_trigger.cron_schedule_matcher");
    $this->assertInstanceOf(CronScheduleMatcher::class, $matcher);
    $this->assertTrue($matcher->shouldTriggerRun($trigger));

    $executionState = $this->executionStateFor($id);
    $this->assertNull($executionState["next_run"]);
    $this->assertNull($executionState["next_run_formatted"]);
    $this->assertIsArray($executionState["next_run_problem"]);
    $this->assertSame("no_interval", $executionState["next_run_problem"]["code"]);
    $this->assertSame(3, $executionState["max_executions"]);
    $this->assertSame(2, $executionState["remaining_executions"]);
  }

  /**
   * Saving the form untouched on a schedule-less trigger keeps it every pass.
   *
   * The trigger form pre-selects "Every cron pass" for a saved cron trigger
   * with no schedule stored, and an untouched save writes the shape below
   * (TriggerConfigForm::save() fills every key from the form's defaults, with
   * interval ""). The stored shape changes from absent to interval-less, so
   * the endpoint's code moves from no_schedule to no_interval, but the trigger
   * fires exactly as it did: on every pass, even right after a run.
   *
   * spec-registry: CRON-2
   */
  public function testUntouchedFormSaveOfScheduleLessTriggerStillFiresEveryPass(): void {
    $id = $this->saveCronTrigger([
      "mode" => "simple",
      "schedule_type" => "recurring",
      "interval" => "",
      "custom_interval" => 3600,
      "time_window_start" => "",
      "time_window_end" => "",
      "days_of_week" => [],
      "cron_expression" => "0 * * * *",
      "max_executions" => 0,
      "timezone" => "",
    ]);
    $trigger = FlowDropTriggerConfig::load($id);
    $this->assertInstanceOf(FlowDropTriggerConfig::class, $trigger);

    $state = $this->container->get("flowdrop_trigger.cron_state_service");
    $this->assertInstanceOf(CronTriggerStateService::class, $state);
    $state->recordExecution($id);

    $matcher = $this->container->get("flowdrop_trigger.cron_schedule_matcher");
    $this->assertInstanceOf(CronScheduleMatcher::class, $matcher);
    $this->assertTrue($matcher->shouldTriggerRun($trigger));

    $executionState = $this->executionStateFor($id);
    $this->assertNull($executionState["next_run"]);
    $this->assertIsArray($executionState["next_run_problem"]);
    $this->assertSame("no_interval", $executionState["next_run_problem"]["code"]);
  }

  /**
   * A cleared advanced expression never fires, and the endpoint agrees.
   *
   * The counterpart of the absent-schedule case: the two must not be
   * conflated. Same trigger, both readers.
   *
   * spec-registry: CRON-1
   */
  public function testStoredEmptyExpressionDoesNotFireOnTheMatcherEither(): void {
    $id = $this->saveCronTrigger([
      "mode" => "advanced",
      "cron_expression" => "",
      "timezone" => "UTC",
    ]);
    $trigger = FlowDropTriggerConfig::load($id);
    $this->assertInstanceOf(FlowDropTriggerConfig::class, $trigger);

    $matcher = $this->container->get("flowdrop_trigger.cron_schedule_matcher");
    $this->assertInstanceOf(CronScheduleMatcher::class, $matcher);
    $this->assertFalse($matcher->shouldTriggerRun($trigger));

    $executionState = $this->executionStateFor($id);
    $this->assertNull($executionState["next_run"]);
    $this->assertIsArray($executionState["next_run_problem"]);
    $this->assertSame("no_expression", $executionState["next_run_problem"]["code"]);
  }

  /**
   * The malformed expression "0" is reported as invalid, not as empty.
   *
   * The reporting half of the === "" comparison. Under empty() this took the
   * cleared-expression branch and was reported as an unfilled field, which
   * tells an operator to go fill in something that is already filled in.
   *
   * spec-registry: CRON-1
   */
  public function testStoredZeroExpressionReportsAnInvalidExpression(): void {
    $id = $this->saveCronTrigger([
      "mode" => "advanced",
      "cron_expression" => "0",
      "timezone" => "UTC",
    ]);

    $executionState = $this->executionStateFor($id);

    $this->assertNull($executionState["next_run"]);
    $this->assertIsArray($executionState["next_run_problem"]);
    $this->assertSame("invalid_expression", $executionState["next_run_problem"]["code"]);
  }

}
