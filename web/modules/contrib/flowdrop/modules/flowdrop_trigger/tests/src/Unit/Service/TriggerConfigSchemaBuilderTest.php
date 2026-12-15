<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_trigger\Unit\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Drupal\flowdrop_node_type\Service\UiSchemaGenerator;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorPluginManager;
use Drupal\flowdrop_trigger\FlowDropEventTypeInterface;
use Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface;
use Drupal\flowdrop_trigger\Service\EventTypePluginManager;
use Drupal\flowdrop_trigger\Service\TriggerConfigSchemaBuilder;
use Drupal\Tests\UnitTestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests the in-editor schema built by TriggerConfigSchemaBuilder.
 *
 * @group flowdrop_trigger
 */
#[Group('flowdrop_trigger')]
#[CoversClass(TriggerConfigSchemaBuilder::class)]
class TriggerConfigSchemaBuilderTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The event type plugin manager mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_trigger\Service\EventTypePluginManager>
   */
  private $eventTypeManager;

  /**
   * The entity type manager mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Entity\EntityTypeManagerInterface>
   */
  private $entityTypeManager;

  /**
   * The bundle info mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Entity\EntityTypeBundleInfoInterface>
   */
  private $bundleInfo;

  /**
   * The orchestrator plugin manager mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorPluginManager>
   */
  private $orchestratorManager;

  /**
   * The node metadata resolver mock (injects reserved config props).
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_node_type\Service\NodeMetadataResolver>
   */
  private $metadataResolver;

  /**
   * The uiSchema generator mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_node_type\Service\UiSchemaGenerator>
   */
  private $uiSchemaGenerator;

  /**
   * The schema builder under test.
   *
   * @var \Drupal\flowdrop_trigger\Service\TriggerConfigSchemaBuilder
   */
  private TriggerConfigSchemaBuilder $builder;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->eventTypeManager = $this->prophesize(EventTypePluginManager::class);
    $this->entityTypeManager = $this->prophesize(EntityTypeManagerInterface::class);
    $this->bundleInfo = $this->prophesize(EntityTypeBundleInfoInterface::class);
    $this->orchestratorManager = $this->prophesize(OrchestratorPluginManager::class);

    // Event type options for the event_type select.
    $this->eventTypeManager->getDefinitions()->willReturn([
      'entity.insert' => ['label' => 'Entity Insert'],
      'entity.presave' => ['label' => 'Entity Presave'],
      'user.login' => ['label' => 'User Login'],
      'form.submit' => ['label' => 'Form Submit'],
      'cron.run' => ['label' => 'Cron Run'],
    ]);

    // No content entity types / roles needed for these assertions.
    $this->entityTypeManager->getDefinitions()->willReturn([]);
    $roleStorage = $this->prophesize(EntityStorageInterface::class);
    $roleStorage->loadMultiple()->willReturn([]);
    $this->entityTypeManager->getStorage('user_role')->willReturn($roleStorage->reveal());

    // Cron schedule field is pulled from the cron.run event type plugin.
    $cronPlugin = $this->prophesize(FlowDropEventTypeInterface::class);
    $cronPlugin->getDefaultOrchestrator()->willReturn('flowdrop_runtime:asynchronous');
    $cronPlugin->getParameterSchema()->willReturn([
      'type' => 'object',
      'properties' => [
        'cron_schedule' => [
          'type' => 'object',
          'title' => 'Schedule Configuration',
          'properties' => ['mode' => ['type' => 'string']],
        ],
      ],
    ]);
    $this->eventTypeManager->hasDefinition('cron.run')->willReturn(TRUE);
    $this->eventTypeManager->createInstance('cron.run')->willReturn($cronPlugin->reveal());

    $this->metadataResolver = $this->prophesize(NodeMetadataResolver::class);
    $this->uiSchemaGenerator = $this->prophesize(UiSchemaGenerator::class);

    $this->builder = new TriggerConfigSchemaBuilder(
      $this->eventTypeManager->reveal(),
      $this->entityTypeManager->reveal(),
      $this->bundleInfo->reveal(),
      $this->orchestratorManager->reveal(),
      $this->metadataResolver->reveal(),
      $this->uiSchemaGenerator->reveal(),
    );
  }

  /**
   * Tests buildEditorSchema().
   */
  public function testEditorSchemaDefaultsEventTypeToRequestedType(): void {
    $schema = $this->builder->buildEditorSchema('user.login');

    $this->assertSame('object', $schema['type']);
    $this->assertSame(['event_type'], $schema['required']);
    $eventTypeField = self::arrayAt(self::arrayAt($schema, 'properties'), 'event_type');
    $this->assertSame('user.login', $eventTypeField['default']);
  }

  /**
   * Tests buildEditorSchema().
   */
  public function testUserEventExposesRolesFlatAndNothingElse(): void {
    $props = self::arrayAt($this->builder->buildEditorSchema('user.login'), 'properties');

    $this->assertArrayHasKey('roles', $props);
    // Condition fields are top-level, not nested under a "conditions" object.
    $this->assertArrayNotHasKey('conditions', $props);
    $this->assertArrayNotHasKey('entity_types', $props);
    $this->assertArrayNotHasKey('cron_schedule', $props);
  }

  /**
   * Tests buildEditorSchema().
   */
  public function testEntityPresaveAddsTriggerToggles(): void {
    $props = self::arrayAt($this->builder->buildEditorSchema('entity.presave'), 'properties');

    $this->assertArrayHasKey('entity_types', $props);
    $this->assertArrayHasKey('bundles', $props);
    $this->assertArrayHasKey('trigger_on_new', $props);
    $this->assertArrayHasKey('trigger_on_update', $props);
    $triggerOnNew = self::arrayAt($props, 'trigger_on_new');
    $this->assertSame('boolean', $triggerOnNew['type']);
  }

  /**
   * Tests buildEditorSchema() and buildCronScheduleField().
   */
  public function testCronEventExposesScheduleField(): void {
    $props = self::arrayAt($this->builder->buildEditorSchema('cron.run'), 'properties');

    $this->assertArrayHasKey('cron_schedule', $props);
    $cronScheduleField = self::arrayAt($props, 'cron_schedule');
    $this->assertArrayHasKey('mode', self::arrayAt($cronScheduleField, 'properties'));
  }

  /**
   * A saved trigger that fires every pass is shown as "every cron pass".
   *
   * The cron.run schema defaults interval to every_hour, which the editor
   * would show for a trigger CronScheduleMatcher fires on every pass: a stored
   * schedule with no interval, or a saved cron trigger with no schedule at
   * all. Only those get the extra choice; a new trigger and a schedule with a
   * real interval keep the plain schema.
   *
   * spec-registry: CRON-2
   */
  public function testIntervalLessScheduleIsShownAsEveryCronPass(): void {
    $cronPlugin = $this->prophesize(FlowDropEventTypeInterface::class);
    $cronPlugin->getParameterSchema()->willReturn([
      'type' => 'object',
      'properties' => [
        'cron_schedule' => [
          'type' => 'object',
          'properties' => [
            'interval' => [
              'type' => 'string',
              'oneOf' => [['const' => 'every_hour', 'title' => 'Every hour']],
              'default' => 'every_hour',
            ],
          ],
        ],
      ],
    ]);
    $this->eventTypeManager->createInstance('cron.run')->willReturn($cronPlugin->reveal());

    $intervalFor = function (array $conditions, bool $isNew = FALSE): array {
      $entity = $this->prophesize(FlowDropTriggerConfigInterface::class);
      $entity->getEventType()->willReturn('cron.run');
      $entity->getConditions()->willReturn($conditions);
      $entity->isNew()->willReturn($isNew);
      $props = self::arrayAt($this->builder->buildEditorSchema('cron.run', $entity->reveal()), 'properties');
      return self::arrayAt(self::arrayAt(self::arrayAt($props, 'cron_schedule'), 'properties'), 'interval');
    };

    $everyPass = $intervalFor(['cron_schedule' => ['max_executions' => 3]]);
    $this->assertSame('', $everyPass['default']);
    $this->assertSame(
      [['const' => '', 'title' => 'Every cron pass (no interval)'], ['const' => 'every_hour', 'title' => 'Every hour']],
      $everyPass['oneOf'],
    );

    // A saved cron trigger with no schedule at all fires every pass too.
    $this->assertSame('', $intervalFor([])['default']);

    foreach ([
      'new trigger, no schedule' => [[], TRUE],
      'real interval' => [['cron_schedule' => ['mode' => 'simple', 'interval' => 'daily']], FALSE],
      'advanced' => [['cron_schedule' => ['mode' => 'advanced', 'cron_expression' => '0 * * * *']], FALSE],
    ] as $case => [$conditions, $isNew]) {
      $this->assertSame('every_hour', $intervalFor($conditions, $isNew)['default'], $case);
    }

    // No entity at all (a node not yet saved) keeps the plain default.
    $props = self::arrayAt($this->builder->buildEditorSchema('cron.run'), 'properties');
    $interval = self::arrayAt(self::arrayAt(self::arrayAt($props, 'cron_schedule'), 'properties'), 'interval');
    $this->assertSame('every_hour', $interval['default']);
  }

  /**
   * Tests buildEditorSchema().
   */
  public function testMatchingEntityValuesAreBakedInAsDefaults(): void {
    $entity = $this->prophesize(FlowDropTriggerConfigInterface::class);
    $entity->getEventType()->willReturn('user.login');
    $entity->getConditions()->willReturn(['roles' => ['editor', 'admin']]);

    $props = self::arrayAt($this->builder->buildEditorSchema('user.login', $entity->reveal()), 'properties');

    $rolesField = self::arrayAt($props, 'roles');
    $this->assertSame(['editor', 'admin'], $rolesField['default']);
  }

  /**
   * Tests buildEditorSchema().
   */
  public function testMismatchedEntityDoesNotSeedDefaults(): void {
    // The author switched types: the stored conditions belong to the old one.
    $entity = $this->prophesize(FlowDropTriggerConfigInterface::class);
    $entity->getEventType()->willReturn('entity.insert');
    $entity->getConditions()->willReturn(['entity_types' => ['node']]);
    $entity->getNodeId()->willReturn(Argument::any());

    $props = self::arrayAt($this->builder->buildEditorSchema('user.login', $entity->reveal()), 'properties');

    // The roles field keeps its own (empty) default, not the old conditions.
    $rolesField = self::arrayAt($props, 'roles');
    $this->assertSame([], $rolesField['default']);
  }

  /**
   * Tests buildEditorForm().
   */
  public function testEditorFormHydratesReservedPropsAndGeneratesUiSchema(): void {
    // The narrow editor schema is hydrated with the reserved config props via
    // the main module (executable: TRUE), then a uiSchema is derived from the
    // hydrated schema. Assert the builder wires those two calls and returns
    // both halves — the injection/generation logic is covered by their own
    // unit tests.
    $hydrated = [
      'type' => 'object',
      'properties' => [
        'event_type' => ['type' => 'string'],
        'title' => ['type' => 'string', 'x-group' => 'general'],
        'maxRetries' => ['type' => 'integer', 'x-group' => 'execution'],
        'ports' => ['type' => 'object', 'x-group' => 'ports'],
      ],
    ];
    $uiSchema = ['type' => 'VerticalLayout', 'elements' => []];

    $this->metadataResolver
      ->injectReservedConfigProperties(Argument::type('array'), TRUE)
      ->willReturn($hydrated)
      ->shouldBeCalledOnce();
    $this->uiSchemaGenerator
      ->generate($hydrated)
      ->willReturn($uiSchema)
      ->shouldBeCalledOnce();

    $form = $this->builder->buildEditorForm('user.login');

    $this->assertSame($hydrated, $form['schema']);
    $this->assertSame($uiSchema, $form['uiSchema']);
  }

  /**
   * Tests buildSchema().
   *
   * Delegates to buildSchemaForEventType() using the entity's event type
   * and conditions.
   */
  public function testBuildSchemaDelegatesToEntityEventTypeAndConditions(): void {
    $this->eventTypeManager->hasDefinition('user.login')->willReturn(FALSE);
    $this->orchestratorManager->getDefinitions()->willReturn([]);

    $entity = $this->prophesize(FlowDropTriggerConfigInterface::class);
    $entity->getEventType()->willReturn('user.login');
    $entity->getConditions()->willReturn([]);

    $schema = $this->builder->buildSchema($entity->reveal());

    $this->assertSame('object', $schema['type']);
    $properties = self::arrayAt($schema, 'properties');
    $this->assertArrayHasKey('conditions', $properties);
    $conditions = self::arrayAt($properties, 'conditions');
    $this->assertArrayHasKey('roles', self::arrayAt($conditions, 'properties'));
  }

  /**
   * Tests buildSchemaForEventType().
   *
   * Checks the top-level shape and the admin-oriented nesting of condition
   * fields under "conditions" (unlike the flat editor schema built by
   * buildEditorSchema()).
   */
  public function testBuildSchemaForEventTypeNestsConditionsAndOrchestratorSettings(): void {
    $this->eventTypeManager->hasDefinition('entity.insert')->willReturn(FALSE);
    $this->orchestratorManager->getDefinitions()->willReturn([]);
    $this->bundleInfo->getBundleInfo('node')->willReturn([]);

    $schema = $this->builder->buildSchemaForEventType('entity.insert', ['entity_types' => ['node']]);

    $this->assertSame(['event_type'], $schema['required']);
    $properties = self::arrayAt($schema, 'properties');
    foreach (['label', 'description', 'event_type', 'conditions', 'orchestrator_settings', 'status', 'weight'] as $key) {
      $this->assertArrayHasKey($key, $properties);
    }
    $this->assertTrue(self::arrayAt($properties, 'status')['default']);
    $this->assertSame(0, self::arrayAt($properties, 'weight')['default']);
  }

  /**
   * Tests buildConditionsSchema() (via buildSchemaForEventType()).
   *
   * Filters non-string entries out of a mixed entity_types condition before
   * it is used to resolve bundles, and stays empty for an event type with no
   * matching condition builder.
   */
  public function testConditionsSchemaFiltersNonStringEntityTypesAndIgnoresUnknownEvents(): void {
    $this->eventTypeManager->hasDefinition('entity.insert')->willReturn(FALSE);
    $this->orchestratorManager->getDefinitions()->willReturn([]);
    $this->bundleInfo->getBundleInfo('node')->willReturn([
      'article' => ['label' => 'Article'],
    ]);

    $schema = $this->builder->buildSchemaForEventType('entity.insert', [
      // Mixed content: only the string is passed through to bundle lookup.
      'entity_types' => ['node', 42, NULL],
    ]);

    $conditions = self::arrayAt(self::arrayAt($schema, 'properties'), 'conditions');
    $conditionProps = self::arrayAt($conditions, 'properties');
    $this->assertArrayHasKey('bundles', $conditionProps);
    $bundlesField = self::arrayAt($conditionProps, 'bundles');
    $bundlesItems = self::arrayAt($bundlesField, 'items');
    $bundleOneOf = self::arrayAt($bundlesItems, 'oneOf');
    $this->assertSame(['const' => 'article', 'title' => 'node: Article'], self::arrayAt($bundleOneOf, 0));

    // An event type with no condition-building branch yields empty properties.
    $noopSchema = $this->builder->buildSchemaForEventType('cron.run', []);
    $noopConditions = self::arrayAt(self::arrayAt($noopSchema, 'properties'), 'conditions');
    $this->assertSame([], $noopConditions['properties']);
  }

  /**
   * Tests buildConditionsSchema() / buildEntityTypesField().
   *
   * Only content-group entity types are included, sorted alphabetically by
   * label.
   */
  public function testEntityTypesFieldIncludesOnlyContentGroupSortedByLabel(): void {
    $this->eventTypeManager->hasDefinition('entity.insert')->willReturn(FALSE);
    $this->orchestratorManager->getDefinitions()->willReturn([]);

    $nodeType = $this->prophesize(EntityTypeInterface::class);
    $nodeType->getGroup()->willReturn('content');
    $nodeType->getLabel()->willReturn('Zebra Content');
    $configType = $this->prophesize(EntityTypeInterface::class);
    $configType->getGroup()->willReturn('configuration');
    $configType->getLabel()->willReturn('A Config Entity');
    $userType = $this->prophesize(EntityTypeInterface::class);
    $userType->getGroup()->willReturn('content');
    $userType->getLabel()->willReturn('Alpha Content');

    $this->entityTypeManager->getDefinitions()->willReturn([
      'zebra' => $nodeType->reveal(),
      'config_entity' => $configType->reveal(),
      'alpha' => $userType->reveal(),
    ]);

    $schema = $this->builder->buildSchemaForEventType('entity.insert', []);
    $conditionProperties = self::arrayAt(self::arrayAt(self::arrayAt($schema, 'properties'), 'conditions'), 'properties');
    $entityTypesField = self::arrayAt($conditionProperties, 'entity_types');
    $entityTypesItems = self::arrayAt($entityTypesField, 'items');
    $oneOf = self::arrayAt($entityTypesItems, 'oneOf');

    // Only the two content-group types are present, and alphabetically sorted
    // by label ("Alpha Content" before "Zebra Content"), excluding the
    // configuration-group entity.
    $this->assertCount(2, $oneOf);
    $firstOption = self::arrayAt($oneOf, 0);
    $secondOption = self::arrayAt($oneOf, 1);
    $this->assertSame('alpha', $firstOption['const']);
    $this->assertSame('zebra', $secondOption['const']);
  }

  /**
   * Tests buildFormIdsField() (via buildEditorSchema()) for form.* events.
   */
  public function testFormEventExposesFormIdsFieldFlat(): void {
    $props = self::arrayAt($this->builder->buildEditorSchema('form.submit'), 'properties');

    $this->assertArrayHasKey('form_ids', $props);
    $formIds = self::arrayAt($props, 'form_ids');
    $this->assertSame('array', $formIds['type']);
    $this->assertSame([], $formIds['default']);
  }

  /**
   * Tests buildUiSchema().
   *
   * Delegates to buildUiSchemaForEventType() using the entity's event type.
   */
  public function testBuildUiSchemaDelegatesToEntityEventType(): void {
    $entity = $this->prophesize(FlowDropTriggerConfigInterface::class);
    $entity->getEventType()->willReturn('user.login');

    $uiSchema = $this->builder->buildUiSchema($entity->reveal());

    $this->assertSame(
      $this->builder->buildUiSchemaForEventType('user.login'),
      $uiSchema
    );
  }

  /**
   * Tests buildUiSchemaForEventType() static structure and field widgets.
   */
  public function testBuildUiSchemaForEventTypeDeclaresFieldOrderAndWidgets(): void {
    $uiSchema = $this->builder->buildUiSchemaForEventType('entity.insert');

    $this->assertSame([
      'label', 'event_type', 'conditions', 'orchestrator_settings',
      'status', 'weight', 'description',
    ], $uiSchema['ui:order']);
    $eventTypeField = self::arrayAt($uiSchema, 'event_type');
    $this->assertSame('select', $eventTypeField['ui:widget']);
    $orchestratorSettingsField = self::arrayAt($uiSchema, 'orchestrator_settings');
    $this->assertTrue($orchestratorSettingsField['ui:collapsed']);
    $pipelineIdField = self::arrayAt($orchestratorSettingsField, 'pipeline_id');
    $this->assertSame(
      ['orchestrator_settings.pipeline_mode' => 'reuse'],
      $pipelineIdField['ui:showIf']
    );
  }

  /**
   * Tests buildOrchestratorSettingsSchema() and buildOrchestratorOptions().
   *
   * The settings schema defaults the orchestrator from the event type
   * plugin, and buildOrchestratorOptions() folds registered orchestrators
   * (falling back to a humanized label when none is given) in after the
   * fixed "default" option.
   */
  public function testOrchestratorSettingsUsesEventDefaultAndListsRegisteredOrchestrators(): void {
    $plugin = $this->prophesize(FlowDropEventTypeInterface::class);
    $plugin->getDefaultOrchestrator()->willReturn('flowdrop_runtime:synchronous');
    $this->eventTypeManager->hasDefinition('entity.presave')->willReturn(TRUE);
    $this->eventTypeManager->createInstance('entity.presave')->willReturn($plugin->reveal());

    $this->orchestratorManager->getDefinitions()->willReturn([
      'flowdrop_runtime:synchronous' => ['label' => 'Synchronous'],
      'flowdrop_runtime:async_batch' => [],
    ]);

    $schema = $this->builder->buildSchemaForEventType('entity.presave', []);
    $orchestratorSettings = self::arrayAt(self::arrayAt($schema, 'properties'), 'orchestrator_settings');
    $typeField = self::arrayAt(self::arrayAt($orchestratorSettings, 'properties'), 'type');

    $this->assertSame('flowdrop_runtime:synchronous', $typeField['default']);
    $this->assertSame([
      ['const' => 'default', 'title' => 'Default (based on event)'],
      ['const' => 'flowdrop_runtime:synchronous', 'title' => 'Synchronous'],
      // No label supplied: humanized from the id (underscores to spaces).
      ['const' => 'flowdrop_runtime:async_batch', 'title' => 'Flowdrop runtime:async batch'],
    ], $typeField['oneOf']);
  }

  /**
   * Tests buildOrchestratorSettingsSchema().
   *
   * Falls back to the "default" orchestrator when the event type plugin
   * throws while resolving its default orchestrator.
   */
  public function testOrchestratorSettingsFallsBackWhenEventPluginThrows(): void {
    $this->eventTypeManager->hasDefinition('entity.presave')->willReturn(TRUE);
    $this->eventTypeManager->createInstance('entity.presave')->willThrow(new \RuntimeException('boom'));
    $this->orchestratorManager->getDefinitions()->willReturn([]);

    $schema = $this->builder->buildSchemaForEventType('entity.presave', []);
    $orchestratorSettingsProps = self::arrayAt(self::arrayAt(self::arrayAt($schema, 'properties'), 'orchestrator_settings'), 'properties');
    $typeField = self::arrayAt($orchestratorSettingsProps, 'type');

    $this->assertSame('default', $typeField['default']);
  }

  /**
   * Tests getDefaultValues().
   *
   * Uses the event type plugin's default orchestrator and the fixed
   * condition/orchestrator_settings shape.
   */
  public function testGetDefaultValuesUsesEventPluginOrchestrator(): void {
    $plugin = $this->prophesize(FlowDropEventTypeInterface::class);
    $plugin->getDefaultOrchestrator()->willReturn('flowdrop_runtime:synchronous');
    $this->eventTypeManager->hasDefinition('entity.presave')->willReturn(TRUE);
    $this->eventTypeManager->createInstance('entity.presave')->willReturn($plugin->reveal());

    $defaults = $this->builder->getDefaultValues('entity.presave');

    $this->assertSame('entity.presave', $defaults['event_type']);
    $orchestratorSettings = self::arrayAt($defaults, 'orchestrator_settings');
    $this->assertSame('flowdrop_runtime:synchronous', $orchestratorSettings['type']);
    $this->assertSame([
      'entity_types' => [],
      'bundles' => [],
      'roles' => [],
      'form_ids' => [],
    ], $defaults['conditions']);
    $this->assertTrue($defaults['status']);
  }

  /**
   * Tests getDefaultValues().
   *
   * Falls back to OrchestratorHelperInterface::ASYNCHRONOUS when the event
   * type has no registered plugin definition.
   */
  public function testGetDefaultValuesFallsBackToAsynchronousForUnknownEventType(): void {
    $this->eventTypeManager->hasDefinition('unknown.event')->willReturn(FALSE);

    $defaults = $this->builder->getDefaultValues('unknown.event');
    $orchestratorSettings = self::arrayAt($defaults, 'orchestrator_settings');

    $this->assertSame(
      OrchestratorHelperInterface::ASYNCHRONOUS,
      $orchestratorSettings['type']
    );
  }

  /**
   * Asserts a key holds an array and returns it, narrowing for PHPStan.
   *
   * @param mixed $value
   *   The array to index into.
   * @param int|string $key
   *   The key expected to hold an array.
   *
   * @return array<string, mixed>
   *   The nested array.
   */
  private static function arrayAt(mixed $value, int|string $key): array {
    static::assertIsArray($value);
    static::assertArrayHasKey($key, $value);
    $nested = $value[$key];
    static::assertIsArray($nested);
    /** @var array<string, mixed> $nested */
    return $nested;
  }

}
