<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_trigger\Unit\Plugin\FlowDropEventType;

use Drupal\Core\Entity\EntityInterface;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_trigger\Enum\EventCategory;
use Drupal\flowdrop_trigger\Enum\TriggerExecutionMode;
use Drupal\flowdrop_trigger\Plugin\FlowDropEventType\CronRun;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests the CronRun event type plugin.
 *
 * CronRun has no cron-schedule-matching logic of its own (that lives in
 * CronScheduleMatcher, covered separately) — it is the trigger-data
 * extraction and parameter-schema plugin invoked once a scheduled run has
 * already been decided. Coverage here focuses on the schema shape (the
 * simple/advanced schedule branches a form/validator would read), the
 * trigger-data defaults vs. supplied-context edges, and the "cron events
 * have no entity" contract.
 *
 * @group flowdrop_trigger
 */
#[Group('flowdrop_trigger')]
#[CoversClass(CronRun::class)]
class CronRunTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The plugin under test.
   */
  private CronRun $plugin;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->plugin = new CronRun(
      [],
      'cron.run',
      [
        'id' => 'cron.run',
        'label' => 'Cron Run',
        'description' => 'Triggered when Drupal cron runs',
        'category' => EventCategory::Cron,
        'defaultOrchestrator' => OrchestratorHelperInterface::ASYNCHRONOUS,
        'defaultExecutionMode' => TriggerExecutionMode::Async,
        'supportedEntityTypes' => [],
      ],
    );
  }

  /**
   * Cron events are never entity-specific.
   *
   * This overrides the base class's "empty list == all types" default.
   */
  public function testSupportsEntityTypeAlwaysFalse(): void {
    $this->assertFalse($this->plugin->supportsEntityType('node'));
    $this->assertFalse($this->plugin->supportsEntityType('user'));
    $this->assertFalse($this->plugin->supportsEntityType(''));
  }

  /**
   * Tests definition accessors inherited from the base class.
   *
   * The getEventId()/getCategory()/getDefaultExecutionMode() accessors surface
   * the attribute-discovered definition.
   */
  public function testDefinitionAccessors(): void {
    $this->assertSame('cron.run', $this->plugin->getEventId());
    $this->assertSame(EventCategory::Cron, $this->plugin->getCategory());
    $this->assertSame(TriggerExecutionMode::Async, $this->plugin->getDefaultExecutionMode());
    $this->assertSame(OrchestratorHelperInterface::ASYNCHRONOUS, $this->plugin->getDefaultOrchestrator());
  }

  /**
   * Tests extractTriggerData() defaults when no context is supplied.
   *
   * It falls back to NULL for the optional cron_key/last_run keys and
   * empty string for the id fields — never an undefined-index notice.
   */
  public function testExtractTriggerDataDefaultsWithEmptyContext(): void {
    $before = time();
    $data = $this->plugin->extractTriggerData(NULL, NULL, []);
    $after = time();

    $this->assertSame('cron.run', $data['event_type']);
    $this->assertSame('cron_run', $data['operation']);
    $this->assertNull($data['cron_key']);
    $this->assertNull($data['last_run']);
    $this->assertSame('', $data['trigger_config_id']);
    $this->assertSame('', $data['trigger_node_id']);
    $this->assertTrue($data['trigger_execution']);
    $this->assertSame('cron_trigger', $data['execution_source']);
    $this->assertSame('cron', $data['trigger_type']);

    $this->assertIsInt($data['timestamp']);
    $this->assertGreaterThanOrEqual($before, $data['timestamp']);
    $this->assertLessThanOrEqual($after, $data['timestamp']);
    $this->assertSame($data['timestamp'], $data['trigger_timestamp']);
  }

  /**
   * Tests that supplied context values are threaded straight through.
   *
   * The caller here is the cron trigger subscriber; every value it
   * supplies must win over the defaults.
   */
  public function testExtractTriggerDataUsesSuppliedContext(): void {
    $data = $this->plugin->extractTriggerData(NULL, NULL, [
      'cron_key' => 'my-cron-key',
      'last_run' => 1700000000,
      'trigger_config_id' => 'trigger_123',
      'trigger_node_id' => 'node_456',
    ]);

    $this->assertSame('my-cron-key', $data['cron_key']);
    $this->assertSame(1700000000, $data['last_run']);
    $this->assertSame('trigger_123', $data['trigger_config_id']);
    $this->assertSame('node_456', $data['trigger_node_id']);
  }

  /**
   * Tests that a supplied entity argument is silently ignored.
   *
   * Cron events carry no entity, but the interface contract is nullable —
   * passing an entity (which cron never does in practice) is simply
   * ignored rather than rejected.
   *
   * Pinned-as-found: extractTriggerData() never inspects $entity or
   * $originalEntity, so a caller passing a real entity here would not
   * surface any entity data in the trigger payload. This matches the
   * documented "cron events don't have an associated entity" contract, so
   * it is pinned rather than treated as a defect.
   */
  public function testExtractTriggerDataIgnoresEntityArguments(): void {
    $entity = $this->prophesize(EntityInterface::class)->reveal();

    $data = $this->plugin->extractTriggerData($entity, $entity, []);

    $this->assertSame('cron_run', $data['operation']);
    $this->assertArrayNotHasKey('entity_type', $data);
    $this->assertArrayNotHasKey('entity_id', $data);
  }

  /**
   * Tests the parameter schema's top-level shape and mode switch.
   *
   * The simple/advanced mode field is the branch a trigger-config form
   * reads to decide which sub-fields to show.
   */
  public function testParameterSchemaTopLevelShape(): void {
    $schema = $this->plugin->getParameterSchema();

    $this->assertSame('object', $schema['type']);
    $properties = $this->toArray($schema['properties']);
    $this->assertArrayHasKey('cron_schedule', $properties);

    $cronSchedule = $this->toArray($properties['cron_schedule']);
    $this->assertSame('object', $cronSchedule['type']);

    $cronScheduleProps = $this->toArray($cronSchedule['properties']);
    $mode = $this->toArray($cronScheduleProps['mode']);
    $this->assertSame('simple', $mode['default']);

    $oneOf = $this->toArray($mode['oneOf']);
    $this->assertCount(2, $oneOf);
    $first = $this->toArray($oneOf[0]);
    $second = $this->toArray($oneOf[1]);
    $this->assertSame('simple', $first['const']);
    $this->assertSame('advanced', $second['const']);
  }

  /**
   * Tests the simple-mode schema fields.
   *
   * Covers interval choices (including the "custom" escape hatch backed
   * by custom_interval), and the day-of-week enumeration used for
   * filtering.
   */
  public function testParameterSchemaSimpleModeFields(): void {
    $cronSchedule = $this->getCronScheduleProperties();

    $interval = $this->toArray($cronSchedule['interval']);
    $intervalConsts = $this->constsOf($this->toArray($interval['oneOf']));
    $this->assertContains('every_hour', $intervalConsts);
    $this->assertContains('custom', $intervalConsts);
    $this->assertSame('every_hour', $interval['default']);

    $customInterval = $this->toArray($cronSchedule['custom_interval']);
    $this->assertSame(3600, $customInterval['default']);
    $this->assertSame(60, $customInterval['minimum']);
    $this->assertSame(2592000, $customInterval['maximum']);

    $daysOfWeek = $this->toArray($cronSchedule['days_of_week']);
    $items = $this->toArray($daysOfWeek['items']);
    $dayConsts = $this->constsOf($this->toArray($items['oneOf']));
    $this->assertSame([0, 1, 2, 3, 4, 5, 6], $dayConsts);
    $this->assertTrue($daysOfWeek['uniqueItems']);
    $this->assertSame([], $daysOfWeek['default']);
  }

  /**
   * Tests the advanced-mode cron_expression field.
   *
   * Covers its default and its validation pattern (five whitespace-
   * separated fields).
   */
  public function testParameterSchemaAdvancedModeFields(): void {
    $cronSchedule = $this->getCronScheduleProperties();
    $cronExpression = $this->toArray($cronSchedule['cron_expression']);

    $this->assertSame('0 * * * *', $cronExpression['default']);
    $pattern = $cronExpression['pattern'];
    $this->assertIsString($pattern);
    $this->assertSame(1, preg_match('/' . $pattern . '/', '*/5 9-17 * * 1-5'));
  }

  /**
   * Tests the common settings shared by both schedule modes.
   *
   * Covers unlimited-by-default max executions and a blank (site-default)
   * timezone.
   */
  public function testParameterSchemaCommonFields(): void {
    $cronSchedule = $this->getCronScheduleProperties();

    $maxExecutions = $this->toArray($cronSchedule['max_executions']);
    $this->assertSame(0, $maxExecutions['default']);
    $this->assertSame(0, $maxExecutions['minimum']);

    $timezone = $this->toArray($cronSchedule['timezone']);
    $this->assertSame('', $timezone['default']);
  }

  /**
   * The static help-text catalogue used by the trigger config UI.
   */
  public function testGetCronExpressionExamples(): void {
    $examples = CronRun::getCronExpressionExamples();

    $this->assertSame('Every minute', $examples['* * * * *']);
    $this->assertSame('Weekdays at 9:00 AM', $examples['0 9 * * 1-5']);
    $this->assertCount(10, $examples);
  }

  /**
   * Gets the cron_schedule sub-schema's properties, type-narrowed.
   *
   * @return array<array-key, mixed>
   *   The cron_schedule properties keyed by field name.
   */
  private function getCronScheduleProperties(): array {
    $schema = $this->plugin->getParameterSchema();
    $properties = $this->toArray($schema['properties']);
    $cronSchedule = $this->toArray($properties['cron_schedule']);
    return $this->toArray($cronSchedule['properties']);
  }

  /**
   * Asserts a mixed value is an array and returns it, narrowed.
   *
   * Schema fragments come back as `array<string, mixed>` from
   * getParameterSchema(), so nested lookups are `mixed` at PHPStan level
   * 8; this narrows one level at a time instead of casting.
   *
   * @param mixed $value
   *   The value to narrow.
   *
   * @return array<array-key, mixed>
   *   The same value, narrowed to an array.
   */
  private function toArray(mixed $value): array {
    $this->assertIsArray($value);
    return $value;
  }

  /**
   * Extracts the 'const' value from each item of a JSON-schema oneOf list.
   *
   * @param array<array-key, mixed> $oneOf
   *   The oneOf list.
   *
   * @return array<int, mixed>
   *   The 'const' values, in order.
   */
  private function constsOf(array $oneOf): array {
    $consts = [];
    foreach ($oneOf as $item) {
      $entry = $this->toArray($item);
      $consts[] = $entry['const'];
    }
    return $consts;
  }

}
