<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_trigger\Unit\Form;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_trigger\Service\EventTypePluginManager;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests what the trigger form's interval select shows for a stored schedule.
 *
 * @group flowdrop_trigger
 *
 * @phpstan-import-type TriggerConditionsArray from \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface
 */
#[Group('flowdrop_trigger')]
class TriggerConditionsFormTraitTest extends UnitTestCase {

  /**
   * A saved trigger that fires every pass is shown as "Every cron pass".
   *
   * That is a stored schedule with no interval, or a saved cron trigger with
   * no schedule stored at all.
   *
   * CronScheduleMatcher fires such a schedule on every cron pass. The select
   * pre-selected "Every hour", so the form showed a schedule the trigger does
   * not have and saving it untouched would have slowed the trigger down. New
   * triggers, real intervals and advanced schedules keep the plain select.
   *
   * spec-registry: CRON-2
   */
  public function testIntervalSelectShowsWhatTheMatcherDoes(): void {
    $everyPass = $this->intervalElement(['cron_schedule' => ['max_executions' => 3]]);
    $this->assertSame('', $everyPass['#default_value']);
    $this->assertIsArray($everyPass['#options']);
    $this->assertSame('', array_key_first($everyPass['#options']));

    $unknownKey = $this->intervalElement(['cron_schedule' => ['mode' => 'simple', 'interval' => 'every_fortnight']]);
    $this->assertSame('', $unknownKey['#default_value']);

    // A saved cron trigger with no schedule at all also fires every pass.
    $savedNoSchedule = $this->intervalElement([], TRUE);
    $this->assertSame('', $savedNoSchedule['#default_value']);
    $this->assertIsArray($savedNoSchedule['#options']);
    $this->assertSame('', array_key_first($savedNoSchedule['#options']));

    // A saved trigger with a real interval or an advanced schedule is not
    // affected by being saved.
    $savedDaily = $this->intervalElement(['cron_schedule' => ['mode' => 'simple', 'interval' => 'daily']], TRUE);
    $this->assertSame('daily', $savedDaily['#default_value']);
    $advanced = ['mode' => 'advanced', 'cron_expression' => '0 * * * *'];
    $savedAdvanced = $this->intervalElement(['cron_schedule' => $advanced], TRUE);
    $this->assertSame('every_hour', $savedAdvanced['#default_value']);

    foreach ([
      'new trigger, no schedule' => [[], 'every_hour'],
      'real interval' => [['cron_schedule' => ['mode' => 'simple', 'interval' => 'daily']], 'daily'],
      'advanced' => [['cron_schedule' => ['mode' => 'advanced', 'cron_expression' => '0 * * * *']], 'every_hour'],
    ] as $case => [$conditions, $expected]) {
      $element = $this->intervalElement($conditions);
      $this->assertSame($expected, $element['#default_value'], $case);
      $this->assertIsArray($element['#options']);
      $this->assertArrayNotHasKey('', $element['#options'], $case);
    }
  }

  /**
   * Builds the cron conditions form and returns the interval select.
   *
   * @param TriggerConditionsArray $conditions
   *   The stored conditions.
   * @param bool $isSavedCronTrigger
   *   Whether the entity is a saved cron trigger.
   *
   * @return array<string, mixed>
   *   The interval form element.
   */
  private function intervalElement(array $conditions, bool $isSavedCronTrigger = FALSE): array {
    $builder = new TriggerConditionsFormBuilderStub($this->eventTypeManager([]), 'cron');
    $builder->setStringTranslation($this->getStringTranslationStub());

    $form = [];
    $builder->buildConditionsForm($form, 'cron.run', $conditions, $isSavedCronTrigger);

    $this->assertIsArray($form['cron_schedule']);
    $this->assertIsArray($form['cron_schedule']['simple_settings']);
    $element = $form['cron_schedule']['simple_settings']['interval'];
    $this->assertIsArray($element);
    /** @var array<string, mixed> $element */
    return $element;
  }

  /**
   * Only observe-only event types get the note, in the plugin's own words.
   */
  public function testObserveOnlyNoteComesFromTheDefinition(): void {
    $note = new TranslatableMarkup('Runs and only observes.');
    $manager = $this->eventTypeManager([
      'entity.presave' => ['observeOnly' => TRUE, 'description' => $note],
      'entity.insert' => ['observeOnly' => FALSE, 'description' => new TranslatableMarkup('Runs after insert.')],
    ]);
    $builder = new TriggerConditionsFormBuilderStub($manager, NULL);
    $builder->setStringTranslation($this->getStringTranslationStub());

    $form = [];
    $builder->buildConditionsForm($form, 'entity.presave', []);
    $this->assertArrayHasKey('observe_only_note', $form);
    $this->assertIsArray($form['observe_only_note']);
    $this->assertSame($note, $form['observe_only_note']['#markup']);

    foreach (['entity.insert', 'unknown', NULL] as $eventType) {
      $form = [];
      $builder->buildConditionsForm($form, $eventType, []);
      $this->assertArrayNotHasKey('observe_only_note', $form, (string) $eventType);
    }
  }

  /**
   * Builds a plugin manager stub that serves the given definitions.
   *
   * @param array<string, array<string, mixed>> $definitions
   *   Definitions keyed by plugin ID.
   */
  private function eventTypeManager(array $definitions): EventTypePluginManager {
    $manager = $this->createStub(EventTypePluginManager::class);
    $manager->method('getDefinition')->willReturnCallback(
      static fn (string $id): ?array => $definitions[$id] ?? NULL,
    );
    return $manager;
  }

}
