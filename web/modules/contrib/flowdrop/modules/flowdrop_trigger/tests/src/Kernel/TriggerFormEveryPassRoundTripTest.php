<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_trigger\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_trigger\Entity\FlowDropTriggerConfig;
use Drupal\flowdrop_trigger\Form\TriggerConfigForm;
use Drupal\flowdrop_trigger\Service\CronScheduleMatcher;
use Drupal\flowdrop_trigger\Service\CronTriggerStateService;
use PHPUnit\Framework\Attributes\Group;

/**
 * Round-trips the real trigger form for cron triggers that run every pass.
 *
 * The form's build is unit-tested, but the claim that matters spans three
 * layers: the form pre-selects "Every cron pass" for a saved cron trigger
 * with no interval, saving it untouched stores something, and the matcher
 * must still fire on that stored value. A hole in any layer would quietly
 * slow the trigger to hourly. These tests build the real entity form, submit
 * it programmatically without touching the interval, reload the entity and
 * ask the real CronScheduleMatcher.
 *
 * spec-registry: CRON-2
 *
 * @group flowdrop
 * @group flowdrop_trigger
 */
#[Group('flowdrop')]
#[Group('flowdrop_trigger')]
class TriggerFormEveryPassRoundTripTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    "system",
    "user",
    "field",
    "options",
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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installConfig(["flowdrop_trigger"]);
    $this->installEntitySchema("user");

    // The form validates that the referenced workflow exists.
    $this->container->get("entity_type.manager")
      ->getStorage("flowdrop_workflow")
      ->create(["id" => "wf_test", "label" => "Test workflow"])
      ->save();
  }

  /**
   * Saves a cron trigger, optionally with a stored schedule.
   *
   * @param array<string, mixed> $conditions
   *   The conditions to store.
   *
   * @return \Drupal\flowdrop_trigger\Entity\FlowDropTriggerConfig
   *   The saved trigger.
   */
  protected function saveCronTrigger(array $conditions): FlowDropTriggerConfig {
    $trigger = FlowDropTriggerConfig::create([
      "id" => "wf_test__n1",
      "label" => "Test cron trigger",
      "workflow_id" => "wf_test",
      "node_id" => "n1",
      "event_type" => "cron.run",
      "status" => TRUE,
      "conditions" => $conditions,
    ]);
    $trigger->save();
    return $trigger;
  }

  /**
   * Builds the real entity form and submits it with its own defaults.
   *
   * No input is supplied, so every element takes its #default_value, which is
   * exactly what saving the form untouched does. The form's save() handler
   * then stores the result, as the Save button's submit chain would.
   *
   * @param \Drupal\flowdrop_trigger\Entity\FlowDropTriggerConfig $trigger
   *   The trigger to edit.
   */
  protected function submitFormUntouched(FlowDropTriggerConfig $trigger): void {
    $formObject = $this->container->get("entity_type.manager")
      ->getFormObject("flowdrop_trigger_config", "edit");
    $this->assertInstanceOf(TriggerConfigForm::class, $formObject);
    $formObject->setEntity($trigger);

    $formState = new FormState();
    $this->container->get("form_builder")->submitForm($formObject, $formState);
    $this->assertSame(
      [],
      $formState->getErrors(),
      "The untouched form submits without validation errors."
    );

    // A programmatic submit has no triggering button, so only the form-level
    // handlers ran (submitForm() copies the values onto the entity). The
    // button's #submit chain runs ::save() next; do the same.
    /** @var array<string, mixed> $completeForm */
    $completeForm = $formState->getCompleteForm();
    $formObject->save($completeForm, $formState);
  }

  /**
   * Reloads the trigger and returns its stored schedule.
   *
   * @return array<string, mixed>
   *   The stored cron_schedule.
   */
  protected function reloadSchedule(): array {
    $reloaded = FlowDropTriggerConfig::load("wf_test__n1");
    $this->assertInstanceOf(FlowDropTriggerConfig::class, $reloaded);
    $schedule = $reloaded->getConditions()["cron_schedule"] ?? NULL;
    $this->assertIsArray($schedule, "The submit stored a cron_schedule.");
    return $schedule;
  }

  /**
   * Asserts the stored schedule has no interval and still fires every pass.
   *
   * The matcher is consulted right after a recorded run, so any interval at
   * all (hourly included) would throttle it and fail the assertion.
   */
  protected function assertStillFiresEveryPass(): void {
    $schedule = $this->reloadSchedule();
    $this->assertNotSame("every_hour", $schedule["interval"] ?? NULL);
    $this->assertSame("", $schedule["interval"] ?? NULL);

    $trigger = FlowDropTriggerConfig::load("wf_test__n1");
    $this->assertInstanceOf(FlowDropTriggerConfig::class, $trigger);

    $matcher = $this->container->get("flowdrop_trigger.cron_schedule_matcher");
    $this->assertInstanceOf(CronScheduleMatcher::class, $matcher);
    $state = $this->container->get("flowdrop_trigger.cron_state_service");
    $this->assertInstanceOf(CronTriggerStateService::class, $state);

    // The matcher's own interval rule resolves the stored value to none.
    $this->assertNotContains($schedule["interval"], array_keys(CronScheduleMatcher::INTERVALS));

    $state->recordExecution("wf_test__n1");
    $this->assertTrue($matcher->shouldTriggerRun($trigger));
  }

  /**
   * An untouched save of a stored interval-less schedule keeps every pass.
   *
   * The stored shape has only max_executions, so the form pre-selects "Every
   * cron pass" and the save writes an empty interval.
   *
   * spec-registry: CRON-2
   */
  public function testUntouchedSaveOfIntervalLessScheduleKeepsEveryPass(): void {
    $trigger = $this->saveCronTrigger(["cron_schedule" => ["max_executions" => 3]]);

    $this->submitFormUntouched($trigger);

    $schedule = $this->reloadSchedule();
    $this->assertSame(3, $schedule["max_executions"] ?? NULL, "Untouched settings survive.");
    $this->assertStillFiresEveryPass();
  }

  /**
   * An untouched save of a schedule-less saved trigger keeps every pass.
   *
   * Nothing is stored, so the form pre-selects "Every cron pass" rather than
   * the new-trigger default, and the save must not slow it to hourly.
   *
   * spec-registry: CRON-2
   */
  public function testUntouchedSaveOfScheduleLessTriggerKeepsEveryPass(): void {
    $trigger = $this->saveCronTrigger([]);

    $this->submitFormUntouched($trigger);

    $this->assertStillFiresEveryPass();
  }

  /**
   * Control: a new trigger's form still defaults the interval to every hour.
   *
   * The every-pass option is for saved triggers only.
   *
   * spec-registry: CRON-2
   */
  public function testNewTriggerFormStillDefaultsToEveryHour(): void {
    $formObject = $this->container->get("entity_type.manager")
      ->getFormObject("flowdrop_trigger_config", "add");
    $this->assertInstanceOf(TriggerConfigForm::class, $formObject);
    $formObject->setEntity(FlowDropTriggerConfig::create([
      "event_type" => "cron.run",
      "workflow_id" => "wf_test",
      "node_id" => "n1",
      "label" => "New cron trigger",
    ]));

    $formState = new FormState();
    $form = $this->container->get("form_builder")->buildForm($formObject, $formState);

    $this->assertIsArray($form["conditions"]);
    $this->assertIsArray($form["conditions"]["cron_schedule"]);
    $this->assertIsArray($form["conditions"]["cron_schedule"]["simple_settings"]);
    $interval = $form["conditions"]["cron_schedule"]["simple_settings"]["interval"];
    $this->assertIsArray($interval);
    $this->assertSame("every_hour", $interval["#default_value"]);
    $this->assertIsArray($interval["#options"]);
    $this->assertArrayNotHasKey("", $interval["#options"]);
  }

}
