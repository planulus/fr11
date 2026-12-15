<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_trigger\Unit\Controller;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Access\AccessManagerInterface;
use Drupal\Core\Config\Entity\ConfigEntityStorageInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Pager\Pager;
use Drupal\Core\Pager\PagerManagerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\Url;
use Drupal\flowdrop\ListBuilder\ListCells;
use Drupal\flowdrop_trigger\Controller\TriggerConfigListBuilder;
use Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface;
use Drupal\flowdrop_trigger\Form\TriggerConfigFilterForm;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Drupal\Tests\UnitTestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests TriggerConfigListBuilder's row/column contract and page assembly.
 *
 * No specification-registry rule names this class (a grep for "trigger" in
 * specification-registry.md only turns up EDGE-3, unrelated), so this file
 * pins behaviour and branch coverage rather than binding a registry id.
 *
 * `ConfigEntityListBuilder::load()` (a core method this class's `load()`
 * calls via `parent::load()`) sorts entities with
 * `uasort($entities, [$this->entityType->getClass(), 'sort'])` — a static
 * callback resolved from the *entity type's declared class*, not from the
 * entity instances themselves. Rather than fight that with real
 * `FlowDropTriggerConfig` entities (which would drag in the global
 * container for `label()`/`getEntityType()`), the entity type mock's
 * `getClass()` is pointed at `NoopSortableEntity` below: a harmless stand-in
 * whose `sort()` always reports equality. PHP's array sorts are stable as of
 * PHP 8.0, so this leaves entities in their original (fixture) order for
 * that first pass — and `TriggerConfigListBuilder::load()` immediately
 * re-sorts everything itself via `sortValue()`, so the stand-in's
 * behaviour is inert for every assertion in this file.
 *
 * @group flowdrop_trigger
 */
#[Group('flowdrop_trigger')]
#[CoversClass(TriggerConfigListBuilder::class)]
class TriggerConfigListBuilderTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The entity type mock passed to the constructor.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Entity\EntityTypeInterface>
   */
  private $entityType;

  /**
   * The trigger config storage mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Config\Entity\ConfigEntityStorageInterface>
   */
  private $storage;

  /**
   * The entity type manager mock (resolves workflow storage).
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Entity\EntityTypeManagerInterface>
   */
  private $entityTypeManager;

  /**
   * The pager manager mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Pager\PagerManagerInterface>
   */
  private $pagerManager;

  /**
   * The request stack mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Symfony\Component\HttpFoundation\RequestStack>
   */
  private $requestStack;

  /**
   * The form builder mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Form\FormBuilderInterface>
   */
  private $formBuilder;

  /**
   * The workflow storage mock, resolved via the entity type manager.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Entity\EntityStorageInterface>
   */
  private $workflowStorage;

  /**
   * The shared cell renderers, real, over the mocked workflow storage.
   */
  private ListCells $cells;

  /**
   * The list builder under test.
   */
  private TestableTriggerConfigListBuilder $builder;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->entityType = $this->prophesize(EntityTypeInterface::class);
    // EntityListBuilder::__construct() eagerly resolves the entity type ID.
    $this->entityType->id()->willReturn('flowdrop_trigger_config');
    $this->entityType->getClass()->willReturn(NoopSortableEntity::class);
    $this->entityType->hasKey('status')->willReturn(FALSE);
    $this->entityType->getListCacheContexts()->willReturn([]);
    $this->entityType->getListCacheTags()->willReturn(['config:flowdrop_trigger_config_list']);
    $this->entityType->getPluralLabel()->willReturn('Trigger configurations');

    $this->storage = $this->prophesize(ConfigEntityStorageInterface::class);

    $this->workflowStorage = $this->prophesize(EntityStorageInterface::class);
    $this->entityTypeManager = $this->prophesize(EntityTypeManagerInterface::class);
    $this->entityTypeManager->getStorage('flowdrop_workflow')->willReturn($this->workflowStorage->reveal());
    $this->entityTypeManager->hasDefinition('flowdrop_workflow')->willReturn(TRUE);
    $this->cells = new ListCells($this->entityTypeManager->reveal(), $this->prophesize(DateFormatterInterface::class)->reveal());
    $this->cells->setStringTranslation($this->getStringTranslationStub());

    // The label cell checks the trigger route's access through the container.
    $accessManager = $this->prophesize(AccessManagerInterface::class);
    $accessManager->checkNamedRoute(Argument::cetera())->willReturn(AccessResult::allowed());
    $container = new ContainerBuilder();
    $container->set('access_manager', $accessManager->reveal());
    \Drupal::setContainer($container);

    $this->requestStack = $this->prophesize(RequestStack::class);
    $this->pagerManager = $this->prophesize(PagerManagerInterface::class);
    // The real pager manager reads the current page from the request. Prophecy
    // rebinds $this inside the callback, so capture the stack.
    $requestStack = $this->requestStack;
    $this->pagerManager->createPager(Argument::cetera())->will(
      static fn (array $args): Pager => new Pager(
        is_numeric($args[0]) ? (int) $args[0] : 0,
        is_numeric($args[1]) ? (int) $args[1] : 0,
        $requestStack->reveal()->getCurrentRequest()?->query->getInt('page') ?? 0,
      ),
    );
    $this->requestStack->getCurrentRequest()->willReturn(Request::create('/admin/flowdrop/triggers'));
    $this->formBuilder = $this->prophesize(FormBuilderInterface::class);
    $this->formBuilder->getForm(TriggerConfigFilterForm::class)->willReturn(['#type' => 'form']);

    $this->builder = new TestableTriggerConfigListBuilder(
      $this->entityType->reveal(),
      $this->storage->reveal(),
      $this->cells,
      $this->pagerManager->reveal(),
      $this->requestStack->reveal(),
      $this->formBuilder->reveal(),
    );

    $moduleHandler = $this->prophesize(ModuleHandlerInterface::class);
    $moduleHandler->invokeAll(Argument::cetera())->willReturn([]);
    $moduleHandler->alter(Argument::cetera())->willReturn(NULL);
    $this->builder->setModuleHandler($moduleHandler->reveal());

    // TranslatableMarkup::render() calls translateString($this), not
    // translate(): the trait's t() helper only ever constructs the markup
    // object lazily, the actual lookup happens when it is rendered/cast to
    // string.
    $translation = $this->prophesize(TranslationInterface::class);
    $translation->translateString(Argument::any())
      ->will(static function (array $args): string {
        self::assertInstanceOf(TranslatableMarkup::class, $args[0]);
        return $args[0]->getUntranslatedString();
      });
    $this->builder->setStringTranslation($translation->reveal());
  }

  /**
   * Builds a request with the given query parameters, wired into the stack.
   *
   * @param array<string, mixed> $query
   *   The query parameters.
   */
  private function setRequestQuery(array $query): void {
    $this->requestStack->getCurrentRequest()
      ->willReturn(Request::create('/admin/flowdrop/triggers', 'GET', $query));
  }

  /**
   * Stubs the storage with $count weight-ordered entities wf__n0, wf__n1, ...
   *
   * @param int $count
   *   How many entities.
   */
  private function stubEntities(int $count): void {
    $ids = [];
    $entities = [];
    for ($i = 0; $i < $count; $i++) {
      $ids[] = "wf__n$i";
      $entities["wf__n$i"] = $this->mockEntity(['id' => "wf__n$i", 'weight' => $i])->reveal();
    }
    $this->mockQueryIds($ids);
    $this->storage->loadMultipleOverrideFree($ids)->willReturn($entities);
  }

  /**
   * Builds a trigger config entity mock.
   *
   * @param array<string, mixed> $overrides
   *   Value overrides.
   *
   * @return \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface>
   *   The entity prophecy, not yet revealed.
   */
  private function mockEntity(array $overrides = []) {
    $defaults = [
      'id' => 'wf__node',
      'label' => 'Trigger: entity.insert',
      'workflow_id' => 'wf',
      'event_type' => 'entity.insert',
      'conditions' => [],
      'status' => TRUE,
      'weight' => 0,
    ];
    $values = $overrides + $defaults;

    $entity = $this->prophesize(FlowDropTriggerConfigInterface::class);
    $entity->id()->willReturn($values['id']);
    $entity->label()->willReturn($values['label']);
    $entity->getWorkflowId()->willReturn($values['workflow_id']);
    $entity->getEventType()->willReturn($values['event_type']);
    $entity->getConditions()->willReturn($values['conditions']);
    $entity->status()->willReturn($values['status']);
    $entity->getWeight()->willReturn($values['weight']);
    $entity->bundle()->willReturn('flowdrop_trigger_config');
    // Every access check is forbidden so parent::getDefaultOperations()
    // never reaches hasLinkTemplate()/toUrl(), which would otherwise need
    // a real routing container.
    $entity->access(Argument::any(), Argument::any(), TRUE)->willReturn(AccessResult::forbidden());

    return $entity;
  }

  /**
   * Configures the workflow storage to answer a load() for $id.
   *
   * @param string $id
   *   The workflow entity ID.
   * @param string|null $label
   *   The workflow's label, or NULL if the workflow does not exist.
   */
  private function mockWorkflow(string $id, ?string $label): void {
    if ($label === NULL) {
      $this->workflowStorage->loadMultiple([$id])->willReturn([]);
      return;
    }
    $workflow = $this->prophesize(ConfigEntityInterface::class);
    $workflow->label()->willReturn($label);
    $workflow->id()->willReturn($id);
    $workflow->getEntityTypeId()->willReturn('flowdrop_workflow');
    $workflow->hasLinkTemplate('edit-form')->willReturn(TRUE);
    $workflow->access('update', NULL, TRUE)->willReturn(AccessResult::allowed());
    $workflow->getCacheContexts()->willReturn([]);
    $workflow->getCacheTags()->willReturn([]);
    $workflow->getCacheMaxAge()->willReturn(-1);
    $this->workflowStorage->loadMultiple([$id])->willReturn([$id => $workflow->reveal()]);
  }

  /**
   * Wires the storage query chain to answer the given entity IDs.
   *
   * @param string[] $ids
   *   The entity IDs the query should return.
   */
  private function mockQueryIds(array $ids): void {
    $query = $this->prophesize(QueryInterface::class);
    $query->accessCheck(TRUE)->willReturn($query->reveal());
    $query->execute()->willReturn($ids);
    $this->storage->getQuery()->willReturn($query->reveal());
  }

  // -------------------------------------------------------------------
  // createInstance().
  // -------------------------------------------------------------------

  /**
   * The static factory pulls every collaborator from the container.
   */
  public function testCreateInstancePullsServicesFromContainer(): void {
    $entityType = $this->prophesize(EntityTypeInterface::class);
    $entityType->id()->willReturn('flowdrop_trigger_config');

    $container = $this->prophesize(ContainerInterface::class);
    $container->get('entity_type.manager')->willReturn($this->entityTypeManager->reveal());
    $this->entityTypeManager->getStorage('flowdrop_trigger_config')->willReturn($this->storage->reveal());
    $container->get('pager.manager')->willReturn($this->pagerManager->reveal());
    $container->get('request_stack')->willReturn($this->requestStack->reveal());
    $container->get('flowdrop.list_cells')->willReturn($this->cells);
    $container->get('form_builder')->willReturn($this->formBuilder->reveal());

    $instance = TriggerConfigListBuilder::createInstance($container->reveal(), $entityType->reveal());

    $this->assertInstanceOf(TriggerConfigListBuilder::class, $instance);
  }

  // -------------------------------------------------------------------
  // buildHeader().
  // -------------------------------------------------------------------

  /**
   * The custom columns precede the base "operations" column, in order.
   */
  public function testBuildHeaderColumnOrderAndShape(): void {
    $header = $this->builder->buildHeader();

    $this->assertSame(
      ['label', 'status', 'event_type', 'workflow', 'conditions', 'weight', 'operations'],
      array_keys($header),
    );

    foreach (['label', 'status', 'event_type', 'workflow', 'conditions', 'weight'] as $key) {
      $this->assertArrayHasKey('field', $header[$key]);
      $this->assertArrayHasKey('specifier', $header[$key]);
      $this->assertSame($key, $header[$key]['field']);
    }

    // Weight is the declared default sort column.
    $this->assertSame('asc', $header['weight']['sort']);
    $this->assertArrayNotHasKey('sort', $header['label']);
  }

  // -------------------------------------------------------------------
  // sortValue().
  // -------------------------------------------------------------------

  /**
   * Every declared sort field reads the documented entity accessor.
   */
  public function testGetEntitySortValueEveryField(): void {
    $entity = $this->mockEntity([
      'label' => 'Zebra Trigger',
      'event_type' => 'Entity.Insert',
      'workflow_id' => 'WF-Upper',
      'conditions' => ['roles' => ['a', 'b']],
      'status' => TRUE,
      'weight' => 7,
    ])->reveal();

    $this->assertSame('zebra trigger', $this->builder->exposeSortValue($entity, 'label'));
    $this->assertSame('entity.insert', $this->builder->exposeSortValue($entity, 'event_type'));
    $this->assertSame('wf-upper', $this->builder->exposeSortValue($entity, 'workflow'));
    $this->assertSame(1, $this->builder->exposeSortValue($entity, 'conditions'));
    $this->assertSame(1, $this->builder->exposeSortValue($entity, 'status'));
    $this->assertSame(7, $this->builder->exposeSortValue($entity, 'weight'));
  }

  /**
   * A disabled entity sorts as 0, distinct from an enabled entity's 1.
   */
  public function testGetEntitySortValueStatusDisabled(): void {
    $entity = $this->mockEntity(['status' => FALSE])->reveal();
    $this->assertSame(0, $this->builder->exposeSortValue($entity, 'status'));
  }

  // -------------------------------------------------------------------
  // formatConditions().
  // -------------------------------------------------------------------

  /**
   * No condition keys set summarizes to the localized "All".
   */
  public function testFormatConditionsEmptyIsAll(): void {
    $this->assertSame('All', $this->builder->exposeFormatConditions([]));
  }

  /**
   * Each condition kind contributes its own labeled segment.
   */
  public function testFormatConditionsEachKindLabeled(): void {
    $this->assertSame(
      'Types: node, user',
      $this->builder->exposeFormatConditions(['entity_types' => ['node', 'user']]),
    );
    $this->assertSame(
      'Bundles: article',
      $this->builder->exposeFormatConditions(['bundles' => ['article']]),
    );
    $this->assertSame(
      'Roles: admin',
      $this->builder->exposeFormatConditions(['roles' => ['admin']]),
    );
  }

  /**
   * Multiple condition kinds join with "; ", in declaration order.
   */
  public function testFormatConditionsMultipleKindsJoined(): void {
    $summary = $this->builder->exposeFormatConditions([
      'entity_types' => ['node'],
      'bundles' => ['article'],
      'roles' => ['admin'],
    ]);
    $this->assertSame('Types: node; Bundles: article; Roles: admin', $summary);
  }

  // -------------------------------------------------------------------
  // Paging through load().
  // -------------------------------------------------------------------

  /**
   * The pager is created against the full count, and page 0 lists from 0.
   */
  public function testLoadFirstPage(): void {
    $this->setRequestQuery([]);
    $this->stubEntities(5);

    $this->assertCount(5, $this->builder->load());
    $this->pagerManager->createPager(5, 50)->shouldHaveBeenCalled();
  }

  /**
   * A later page offsets the slice by page * limit.
   */
  public function testLoadLaterPageOffsets(): void {
    $this->setRequestQuery(['page' => '1']);
    $this->stubEntities(52);

    // Page 1 (0-indexed) starts at offset 50: only the 2 remaining entities.
    $this->assertSame(['wf__n50', 'wf__n51'], array_values(array_map(
      static fn (EntityInterface $e): int|string|null => $e->id(),
      $this->builder->load(),
    )));
    $this->pagerManager->createPager(52, 50)->shouldHaveBeenCalled();
  }

  // -------------------------------------------------------------------
  // getDefaultOperations().
  // -------------------------------------------------------------------

  /**
   * Tests that "view" is always added, at weight -10, regardless of access.
   *
   * Production behaviour pinned as-is, not a claim it is correct: unlike
   * every operation `EntityListBuilder::getDefaultOperations()` itself
   * adds (edit/delete/view), this "view" operation is appended
   * unconditionally — it is not gated behind
   * `$entity->access('view')`. An admin with the list permission but no
   * per-entity view access still gets a working "View" link. Flagged here
   * rather than fixed, per instructions to pin rather than change
   * production code.
   */
  public function testGetDefaultOperationsAlwaysAddsView(): void {
    $entity = $this->mockEntity(['id' => 'wf__n1'])->reveal();

    $operations = $this->builder->getDefaultOperations($entity, new CacheableMetadata());

    $this->assertArrayHasKey('view', $operations);
    $this->assertIsArray($operations['view']);
    $this->assertSame(-10, $operations['view']['weight']);
    $this->assertInstanceOf(Url::class, $operations['view']['url']);
  }

  // -------------------------------------------------------------------
  // buildRow().
  // -------------------------------------------------------------------

  /**
   * A non-trigger-config entity is handed straight to the parent builder.
   *
   * @phpstan-ignore-next-line staticMethod.impossibleType — a plain
   * EntityInterface double deliberately does not implement
   * FlowDropTriggerConfigInterface; that mismatch is exactly the branch
   * under test.
   */
  public function testBuildRowNonTriggerConfigEntityDelegatesToParent(): void {
    $entity = $this->prophesize(EntityInterface::class);
    $entity->id()->willReturn('other');
    $entity->bundle()->willReturn('other');
    $entity->label()->willReturn('Other entity');
    $entity->access(Argument::any(), Argument::any(), TRUE)->willReturn(AccessResult::forbidden());

    $row = $this->builder->buildRow($entity->reveal());

    // The custom columns are entirely absent: this went straight through
    // EntityListBuilder::buildRow(), which only knows "operations".
    $this->assertSame(['operations'], array_keys($row));
  }

  /**
   * Tests that a trigger config entity gets the full custom column set.
   *
   * "operations" comes from the parent on top of the custom columns.
   */
  public function testBuildRowTriggerConfigEntityFullShape(): void {
    $this->mockWorkflow('wf', 'My Workflow');
    $entity = $this->mockEntity([
      'id' => 'wf__n',
      'label' => 'My Trigger',
      'event_type' => 'entity.insert',
      'workflow_id' => 'wf',
      'conditions' => ['roles' => ['admin']],
      'weight' => 3,
    ])->reveal();

    $row = $this->builder->buildRow($entity);

    $this->assertSame(
      ['label', 'status', 'event_type', 'workflow', 'conditions', 'weight', 'operations'],
      array_keys($row),
    );
    $this->assertIsArray($row['label']);
    $this->assertIsArray($row['label']['data']);
    $this->assertSame('link', $row['label']['data']['#type']);
    $this->assertSame('My Trigger', $row['label']['data']['#title']);
    $this->assertIsArray($row['event_type']);
    $this->assertIsArray($row['event_type']['data']);
    $this->assertIsString($row['event_type']['data']['#markup']);
    $this->assertStringContainsString('entity.insert', $row['event_type']['data']['#markup']);
    $this->assertIsArray($row['workflow']);
    $this->assertIsArray($row['workflow']['data']);
    $this->assertSame('My Workflow', $row['workflow']['data']['#title']);
    $this->assertIsArray($row['conditions']);
    $this->assertIsArray($row['conditions']['data']);
    $this->assertIsString($row['conditions']['data']['#markup']);
    $this->assertStringContainsString('Roles: admin', $row['conditions']['data']['#markup']);
    $this->assertSame(3, $row['weight']);
  }

  // -------------------------------------------------------------------
  // load().
  // -------------------------------------------------------------------

  /**
   * With no filters or explicit order, entities are sorted by weight asc.
   */
  public function testLoadDefaultSortIsWeightAscending(): void {
    $this->setRequestQuery([]);
    $this->mockQueryIds(['b', 'a']);
    $entityB = $this->mockEntity(['id' => 'b', 'weight' => 5])->reveal();
    $entityA = $this->mockEntity(['id' => 'a', 'weight' => 1])->reveal();
    $this->storage->loadMultipleOverrideFree(['b', 'a'])->willReturn(['b' => $entityB, 'a' => $entityA]);

    $loaded = $this->builder->load();

    $this->assertSame(['a', 'b'], array_map(static fn (EntityInterface $e): int|string|null => $e->id(), array_values($loaded)));
  }

  /**
   * The `workflow` query parameter narrows the list to a single workflow.
   */
  public function testLoadWorkflowFilterNarrowsResults(): void {
    $this->setRequestQuery(['workflow' => 'wf1']);
    $this->mockQueryIds(['a', 'b']);
    $entityA = $this->mockEntity(['id' => 'a', 'workflow_id' => 'wf1'])->reveal();
    $entityB = $this->mockEntity(['id' => 'b', 'workflow_id' => 'wf2'])->reveal();
    $this->storage->loadMultipleOverrideFree(['a', 'b'])->willReturn(['a' => $entityA, 'b' => $entityB]);

    $loaded = $this->builder->load();

    $this->assertCount(1, $loaded);
    $this->assertSame('a', reset($loaded)->id());
  }

  /**
   * Tests that status=enabled keeps only status() === TRUE entities.
   */
  public function testLoadStatusEnabledFilter(): void {
    $this->setRequestQuery(['status' => 'enabled']);
    $this->mockQueryIds(['a', 'b']);
    $entityA = $this->mockEntity(['id' => 'a', 'status' => TRUE])->reveal();
    $entityB = $this->mockEntity(['id' => 'b', 'status' => FALSE])->reveal();
    $this->storage->loadMultipleOverrideFree(['a', 'b'])->willReturn(['a' => $entityA, 'b' => $entityB]);

    $loaded = $this->builder->load();

    $this->assertCount(1, $loaded);
    $this->assertSame('a', reset($loaded)->id());
  }

  /**
   * Tests that status=disabled keeps only status() === FALSE entities.
   */
  public function testLoadStatusDisabledFilter(): void {
    $this->setRequestQuery(['status' => 'disabled']);
    $this->mockQueryIds(['a', 'b']);
    $entityA = $this->mockEntity(['id' => 'a', 'status' => TRUE])->reveal();
    $entityB = $this->mockEntity(['id' => 'b', 'status' => FALSE])->reveal();
    $this->storage->loadMultipleOverrideFree(['a', 'b'])->willReturn(['a' => $entityA, 'b' => $entityB]);

    $loaded = $this->builder->load();

    $this->assertCount(1, $loaded);
    $this->assertSame('b', reset($loaded)->id());
  }

  /**
   * Tests that a recognized `order` header label switches the sort field.
   *
   * The `sort` parameter controls the direction.
   */
  public function testLoadOrderByLabelDescending(): void {
    $this->setRequestQuery(['order' => 'Label', 'sort' => 'desc']);
    $this->mockQueryIds(['a', 'b']);
    $entityA = $this->mockEntity(['id' => 'a', 'label' => 'Alpha'])->reveal();
    $entityB = $this->mockEntity(['id' => 'b', 'label' => 'Beta'])->reveal();
    $this->storage->loadMultipleOverrideFree(['a', 'b'])->willReturn(['a' => $entityA, 'b' => $entityB]);

    $loaded = $this->builder->load();

    $this->assertSame(['b', 'a'], array_map(static fn (EntityInterface $e): int|string|null => $e->id(), array_values($loaded)));
  }

  /**
   * Tests that an `order` value absent from the header field map is ignored.
   *
   * The default weight-ascending sort still applies.
   */
  public function testLoadUnrecognizedOrderFallsBackToDefault(): void {
    $this->setRequestQuery(['order' => 'Not A Real Column']);
    $this->mockQueryIds(['a', 'b']);
    $entityA = $this->mockEntity(['id' => 'a', 'weight' => 9])->reveal();
    $entityB = $this->mockEntity(['id' => 'b', 'weight' => 1])->reveal();
    $this->storage->loadMultipleOverrideFree(['a', 'b'])->willReturn(['a' => $entityA, 'b' => $entityB]);

    $loaded = $this->builder->load();

    $this->assertSame(['b', 'a'], array_map(static fn (EntityInterface $e): int|string|null => $e->id(), array_values($loaded)));
  }

  // -------------------------------------------------------------------
  // render().
  // -------------------------------------------------------------------

  /**
   * Tests that a non-empty list renders the full page shape.
   *
   * The tablesort class, filter form, description, and pager are all
   * present, with no "empty" message.
   */
  public function testRenderNonEmptyListShape(): void {
    $this->setRequestQuery([]);
    $this->mockQueryIds(['a']);
    $entity = $this->mockEntity(['id' => 'a'])->reveal();
    $this->storage->loadMultipleOverrideFree(['a'])->willReturn(['a' => $entity]);

    $build = $this->builder->render();

    $this->assertIsArray($build['table']);
    $this->assertIsArray($build['table']['#attributes']);
    $this->assertIsArray($build['table']['#attributes']['class']);
    $this->assertContains('sortable-table', $build['table']['#attributes']['class']);
    $this->assertIsArray($build['filter_form']);
    $this->assertSame(-15, $build['filter_form']['#weight']);
    $this->assertIsArray($build['description']);
    $this->assertSame(-10, $build['description']['#weight']);
    $this->assertArrayNotHasKey('empty', $build);
    $this->assertIsArray($build['pager']);
    $this->assertSame('pager', $build['pager']['#type']);
  }

  /**
   * An empty list adds the "no trigger configurations" admin message.
   */
  public function testRenderEmptyListAddsEmptyMessage(): void {
    $this->setRequestQuery([]);
    $this->mockQueryIds([]);
    $this->storage->loadMultipleOverrideFree([])->willReturn([]);

    $build = $this->builder->render();

    $this->assertArrayHasKey('empty', $build);
    $this->assertIsArray($build['empty']);
    $this->assertIsString($build['empty']['#markup']);
    $this->assertStringContainsString('No trigger configurations found', $build['empty']['#markup']);
  }

}

/**
 * Exposes protected members of TriggerConfigListBuilder for direct testing.
 *
 * @phpstan-import-type TriggerConditionsArray from \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface
 *
 * @internal test-only.
 */
class TestableTriggerConfigListBuilder extends TriggerConfigListBuilder {

  /**
   * Exposes the protected sortValue() for assertion.
   *
   * @param \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface $entity
   *   The entity to read the sort value from.
   * @param string $field
   *   The field name.
   *
   * @return mixed
   *   The sort value for that field.
   */
  public function exposeSortValue(FlowDropTriggerConfigInterface $entity, string $field): mixed {
    return $this->sortValue($entity, $field);
  }

  /**
   * Exposes the protected formatConditions() for assertion.
   *
   * @param TriggerConditionsArray $conditions
   *   The conditions array.
   *
   * @return string
   *   The formatted conditions summary.
   */
  public function exposeFormatConditions(array $conditions): string {
    return $this->formatConditions($conditions);
  }

}

/**
 * A harmless `[class, 'sort']` stand-in for `ConfigEntityListBuilder::load()`.
 *
 * @see TriggerConfigListBuilderTest for why this exists.
 *
 * @internal test-only.
 */
class NoopSortableEntity {

  /**
   * Reports every pair as equal, leaving the incoming order untouched.
   */
  public static function sort(mixed $a, mixed $b): int {
    return 0;
  }

}
