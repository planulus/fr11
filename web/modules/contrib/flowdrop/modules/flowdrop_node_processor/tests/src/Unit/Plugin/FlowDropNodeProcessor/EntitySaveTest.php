<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Drupal\Component\Plugin\Exception\PluginNotFoundException;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\flowdrop\DTO\ExecutionContextDTO;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop\Exception\EntityProcessingException;
use Drupal\flowdrop\Exception\InvalidNodeConfigurationException;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\HasSideEffectsInterface;
use Drupal\flowdrop\Service\EntitySerializer;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\EntitySave;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Tests the EntitySave node processor.
 *
 * `entity_save` implements HasSideEffectsInterface and writes Drupal
 * entities directly; per the coverage plan this file was at exactly 0%
 * executed lines. These tests cover the processor's own logic (validation,
 * parameter handling, access-check resolution, error paths, schema shape).
 * The confirmation-gate derivation for this specific side-effecting
 * processor, and the actual entity write through the orchestrator, are
 * pinned separately at the Kernel level (see the Kernel EntitySaveTest in
 * this module) — that base exists specifically to pin orchestration
 * semantics that a unit test cannot observe.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(EntitySave::class)]
class EntitySaveTest extends TestCase {

  /**
   * The entity type manager mock.
   */
  private MockObject&EntityTypeManagerInterface $entityTypeManager;

  /**
   * The entity storage mock for the "node" entity type.
   *
   * Deliberately untyped (docblock-only) rather than a native
   * `EntityStorageInterface`-typed property: PHPStan's Drupal extension
   * flags any such typed property as the "store storage, not the manager"
   * DI anti-pattern, which does not apply to a test double built fresh
   * every setUp().
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Entity\EntityStorageInterface
   */
  private $storage;

  /**
   * The entity type definition mock for "node".
   */
  private MockObject&EntityTypeInterface $entityType;

  /**
   * The entity serializer mock.
   */
  private MockObject&EntitySerializer $entitySerializer;

  /**
   * The logger channel factory mock.
   */
  private MockObject&LoggerChannelFactoryInterface $loggerFactory;

  /**
   * The single logger channel the factory mock always returns.
   *
   * Kept as one shared double (rather than re-stubbing loggerFactory::get()
   * per test) because a second ->method('get') registered on the same
   * mock competes with, rather than replaces, the one from setUp() — see
   * processorWithUserStorage()'s docblock for the same PHPUnit mock-matcher
   * caveat.
   */
  private MockObject&LoggerChannelInterface $loggerChannel;

  /**
   * The processor under test.
   */
  private EntitySave $processor;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    // @phpstan-ignore-next-line drupal.entityStoragePropertyAssignment — a fresh test double, not the DI anti-pattern the rule targets (see the property's docblock).
    $this->storage = $this->createMock(EntityStorageInterface::class);
    $this->entityType = $this->createMock(EntityTypeInterface::class);
    $this->entitySerializer = $this->createMock(EntitySerializer::class);
    $this->loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);

    $this->entityTypeManager->method('getDefinition')->with('node')->willReturn($this->entityType);
    $this->entityTypeManager->method('getStorage')->willReturnMap([
      ['node', $this->storage],
    ]);
    $this->entityType->method('getKey')->with('bundle')->willReturn('type');
    $this->entitySerializer->method('serialize')->willReturn(['entity_type' => 'node']);
    // Baseline: any test that reaches loadTriggeringUser()'s no-uid warning
    // path gets a real (mocked) channel rather than NULL; tests asserting
    // on the warning itself set expectations on this same shared double.
    $this->loggerChannel = $this->createMock(LoggerChannelInterface::class);
    $this->loggerFactory->method('get')->willReturn($this->loggerChannel);

    $this->processor = new EntitySave(
      [],
      'entity_save',
      ['id' => 'entity_save'],
      $this->entityTypeManager,
      $this->entitySerializer,
      $this->loggerFactory,
    );
  }

  /**
   * Builds a minimal fieldable, revisionable entity mock.
   *
   * `NodeInterface` is used purely as a mocking convenience: PHP interface
   * inheritance already merges `ContentEntityInterface` (fieldable +
   * revisionable), `EntityChangedInterface` and `RevisionLogInterface` into
   * one type with no duplicate-method conflict, which lets a single
   * `createMock()` stand in for any of process()'s entity branches —
   * PHPUnit's own `createMockForIntersectionOfInterfaces()` cannot combine
   * those same interfaces itself, because it flags any method name shared
   * through their common EntityInterface ancestry as a conflict even when
   * the signatures agree. Nothing here depends on the `node` module being
   * installed; only the interface's autoloadable declaration is used.
   *
   * @param array<string, mixed> $overrides
   *   Method return-value overrides keyed by method name.
   *
   * @return \PHPUnit\Framework\MockObject\MockObject&\Drupal\node\NodeInterface
   *   The entity double.
   */
  private function mockEntity(array $overrides = []): MockObject {
    $entity = $this->createMock(NodeInterface::class);
    $entity->method('isNew')->willReturn($overrides['isNew'] ?? TRUE);
    $entity->method('id')->willReturn($overrides['id'] ?? '42');
    $entity->method('uuid')->willReturn($overrides['uuid'] ?? 'uuid-42');
    $entity->method('label')->willReturn($overrides['label'] ?? 'Test entity');
    $entity->method('bundle')->willReturn($overrides['bundle'] ?? 'article');
    $entity->method('getEntityTypeId')->willReturn('node');
    $entity->method('access')->willReturn($overrides['access'] ?? TRUE);
    return $entity;
  }

  /**
   * Builds a processor whose entity type manager also resolves "user".
   *
   * Used by the access_check_user_id / triggering-user tests that load a
   * user account. Built as a fresh mock rather than mutating the shared
   * $this->entityTypeManager, because PHPUnit resolves a mocked method by
   * the first registered matcher whose method name matches — a second
   * ->method('getStorage') call on the same double would compete with (not
   * extend) the one already registered in setUp().
   *
   * @param \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Entity\EntityStorageInterface $userStorage
   *   The user storage double.
   *
   * @return \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\EntitySave
   *   The processor.
   */
  private function processorWithUserStorage(MockObject $userStorage): EntitySave {
    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getDefinition')->with('node')->willReturn($this->entityType);
    $entityTypeManager->method('getStorage')->willReturnMap([
      ['node', $this->storage],
      ['user', $userStorage],
    ]);
    return new EntitySave(
      [], 'entity_save', ['id' => 'entity_save'],
      $entityTypeManager, $this->entitySerializer, $this->loggerFactory,
    );
  }

  /**
   * The `entity_save` plugin declares itself side-effecting.
   *
   * This is the fail-safe assertion the whole wave exists for:
   * `NodeRuntimeService::deriveFromPlugin()` (NodeRuntimeService.php:641)
   * gates a node whose executor plugin implements HasSideEffectsInterface
   * when no explicit policy is stored, and that derivation had never been
   * exercised against a real entity-writing processor. Pinning it here as a
   * plain instanceof check keeps it true independently of any Kernel
   * fixture, and the Kernel test below exercises the same derivation
   * end-to-end for this plugin specifically.
   *
   * spec-registry: RT-GATE-7 (unset policy derives from the executor
   * plugin's HasSideEffectsInterface at gate time).
   */
  public function testImplementsHasSideEffectsInterface(): void {
    $this->assertInstanceOf(HasSideEffectsInterface::class, $this->processor);
  }

  /**
   * Create() wires the three services from the container by name.
   */
  public function testCreateInstantiatesFromContainer(): void {
    $container = $this->createMock(ContainerInterface::class);
    $container->method('get')->willReturnMap([
      ['entity_type.manager', ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE, $this->entityTypeManager],
      ['flowdrop.entity_serializer', ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE, $this->entitySerializer],
      ['logger.factory', ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE, $this->loggerFactory],
    ]);

    $instance = EntitySave::create($container, [], 'entity_save', ['id' => 'entity_save']);

    $this->assertInstanceOf(EntitySave::class, $instance);
  }

  /**
   * The parameter schema declares the documented parameter surface.
   */
  public function testGetParameterSchemaShape(): void {
    $schema = $this->processor->getParameterSchema();

    $this->assertSame('object', $schema['type'] ?? NULL);
    $properties = $schema['properties'] ?? [];
    $this->assertIsArray($properties);
    foreach ([
      'entity_type', 'bundle', 'entity_id', 'values', 'allowed_fields',
      'patch_mode', 'new_revision', 'revision_log_message',
      'access_check', 'access_check_user', 'access_check_user_id',
    ] as $key) {
      $this->assertArrayHasKey($key, $properties, "Missing parameter: {$key}");
    }
    $entityTypeProperty = $properties['entity_type'] ?? [];
    $this->assertIsArray($entityTypeProperty);
    $this->assertSame('node', $entityTypeProperty['default'] ?? NULL);
    $accessCheckUserProperty = $properties['access_check_user'] ?? [];
    $this->assertIsArray($accessCheckUserProperty);
    $this->assertSame(
      ['triggering_user', 'current_system_user', 'specific_user', 'bypass'],
      $accessCheckUserProperty['enum'] ?? NULL,
    );
  }

  /**
   * The output schema declares the documented output surface.
   */
  public function testGetOutputSchemaShape(): void {
    $schema = $this->processor->getOutputSchema();

    $this->assertSame('object', $schema['type'] ?? NULL);
    $properties = $schema['properties'] ?? [];
    $this->assertIsArray($properties);
    foreach ([
      'entity_id', 'entity_type', 'bundle', 'is_new', 'label', 'uuid',
      'created', 'changed', 'revision_id', 'skipped_fields', 'entity',
    ] as $key) {
      $this->assertArrayHasKey($key, $properties, "Missing output: {$key}");
    }
    $entityProperty = $properties['entity'] ?? [];
    $this->assertIsArray($entityProperty);
    $this->assertSame('object', $entityProperty['type'] ?? NULL);
    $entitySubProperties = $entityProperty['properties'] ?? [];
    $this->assertIsArray($entitySubProperties);
    $this->assertArrayHasKey('fields', $entitySubProperties);
  }

  /**
   * Empty entity_type is rejected before any storage lookup.
   *
   * Spec-registry: RT-ERR (a processor's own validation failure is a
   * \RuntimeException so it can take the error-edge path; asserted directly
   * on the thrown type since InvalidNodeConfigurationException extends
   * FlowDropException extends \RuntimeException).
   */
  public function testProcessThrowsWhenEntityTypeMissing(): void {
    $this->entityTypeManager->expects($this->never())->method('getStorage');

    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessage('Entity type is required');

    $this->processor->process(new ParameterBag(['entity_type' => '']));
  }

  /**
   * An unresolvable entity type wraps the manager's exception.
   *
   * Spec-registry: RT-ERR (wrapped in a \RuntimeException subclass, not
   * left as the caught \Exception, so it takes the error-edge path).
   */
  public function testProcessThrowsWhenEntityTypeInvalid(): void {
    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getDefinition')
      ->with('not_a_real_type')
      ->willThrowException(new PluginNotFoundException('not_a_real_type'));

    $processor = new EntitySave(
      [], 'entity_save', ['id' => 'entity_save'],
      $entityTypeManager, $this->entitySerializer, $this->loggerFactory,
    );

    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessage('Invalid entity type: not_a_real_type');

    $processor->process(new ParameterBag(['entity_type' => 'not_a_real_type']));
  }

  /**
   * A non-scalar entity_id is rejected before any storage lookup.
   */
  public function testProcessThrowsWhenEntityIdNotScalar(): void {
    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessage('entity_id must be a scalar');

    $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'entity_id' => ['not', 'a', 'scalar'],
    ]));
  }

  /**
   * A float entity_id is coerced to string rather than rejected.
   */
  public function testProcessCoercesFloatEntityIdToString(): void {
    $this->storage->method('load')->with('4.5')->willReturn(NULL);

    $this->expectException(EntityProcessingException::class);

    $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'entity_id' => 4.5,
    ]));
  }

  /**
   * Patch_mode without an entity_id is a configuration error.
   */
  public function testProcessThrowsWhenPatchModeWithoutEntityId(): void {
    $this->storage->expects($this->never())->method('load');

    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessage('Entity ID is required when patch_mode is enabled');

    $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'patch_mode' => TRUE,
    ]));
  }

  /**
   * Loading a non-existent entity_id fails with EntityProcessingException.
   */
  public function testProcessThrowsWhenEntityNotFoundOnLoad(): void {
    $this->storage->method('load')->with('99')->willReturn(NULL);

    $this->expectException(EntityProcessingException::class);
    $this->expectExceptionMessage('Entity not found: node with ID 99');

    $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'entity_id' => '99',
    ]));
  }

  /**
   * A bundle-having entity type with no bundle supplied fails to create.
   */
  public function testProcessThrowsWhenBundleRequiredButMissing(): void {
    $this->storage->expects($this->never())->method('create');

    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessage('Bundle is required for entity type: node');

    $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'access_check' => FALSE,
    ]));
  }

  /**
   * A successful create wires bundle key, saves, and returns full output.
   */
  public function testProcessCreatesNewEntityWithBundleAndOutput(): void {
    $entity = $this->mockEntity(['isNew' => TRUE, 'bundle' => 'article']);
    $entity->expects($this->once())->method('save');

    $this->storage->expects($this->once())->method('create')
      ->with($this->callback(function (array $values): bool {
        return ($values['type'] ?? NULL) === 'article' && ($values['title'] ?? NULL) === 'Hello';
      }))
      ->willReturn($entity);

    $result = $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'bundle' => 'article',
      'values' => ['title' => 'Hello'],
      'access_check' => FALSE,
    ]));

    $this->assertSame('42', $result['entity_id']);
    $this->assertSame('node', $result['entity_type']);
    $this->assertTrue($result['is_new']);
    $this->assertSame('Test entity', $result['label']);
    $this->assertSame('uuid-42', $result['uuid']);
    $this->assertSame('article', $result['bundle']);
    $this->assertSame([], $result['skipped_fields']);
    $this->assertSame(['entity_type' => 'node'], $result['entity']);
  }

  /**
   * A non-string value key in `values` never reaches storage::create().
   *
   * Process() filters $params->getArray('values') to string keys only
   * (ARRAY_FILTER_USE_KEY): a positional/int key is not a field name.
   */
  public function testProcessFiltersNonStringValueKeys(): void {
    $entity = $this->mockEntity();
    $entity->method('save')->willReturn(NULL);

    $this->storage->method('create')
      ->with($this->callback(fn (array $values): bool => !array_key_exists(0, $values) && ($values['title'] ?? NULL) === 'Hello'))
      ->willReturn($entity);

    $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'bundle' => 'article',
      'values' => ['title' => 'Hello', 0 => 'stray positional value'],
      'access_check' => FALSE,
    ]));
    $this->addToAssertionCount(1);
  }

  /**
   * Patch mode merges only the allowed fields onto the loaded entity.
   */
  public function testProcessPatchModeFiltersToAllowedFields(): void {
    $entity = $this->mockEntity(['isNew' => FALSE]);
    $entity->method('hasField')->willReturnMap([
      ['title', TRUE],
      ['body', TRUE],
    ]);
    $entity->expects($this->once())->method('set')->with('title', 'New title');
    $entity->expects($this->once())->method('save');

    $this->storage->method('load')->with('7')->willReturn($entity);

    $result = $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'entity_id' => '7',
      'patch_mode' => TRUE,
      'values' => ['title' => 'New title', 'body' => 'Ignored body'],
      'allowed_fields' => ['title'],
      'access_check' => FALSE,
    ]));

    $this->assertFalse($result['is_new']);
    $this->assertSame(['body'], $result['skipped_fields']);
  }

  /**
   * An allowed field the entity does not have is never set().
   */
  public function testProcessUpdateSkipsFieldsTheEntityDoesNotHave(): void {
    $entity = $this->mockEntity(['isNew' => FALSE]);
    $entity->method('hasField')->willReturnMap([
      ['nonexistent', FALSE],
    ]);
    $entity->expects($this->never())->method('set');
    $entity->method('save')->willReturn(NULL);

    $this->storage->method('load')->with('7')->willReturn($entity);

    $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'entity_id' => '7',
      'values' => ['nonexistent' => 'value'],
      'access_check' => FALSE,
    ]));
    $this->addToAssertionCount(1);
  }

  /**
   * Empty allowed_fields on update means "no field is skipped".
   */
  public function testProcessUpdateWithNoAllowedFieldsAllowsEverything(): void {
    $entity = $this->mockEntity(['isNew' => FALSE]);
    $entity->method('hasField')->willReturn(TRUE);
    $entity->method('save')->willReturn(NULL);

    $this->storage->method('load')->with('7')->willReturn($entity);

    $result = $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'entity_id' => '7',
      'values' => ['title' => 'x', 'body' => 'y'],
      'access_check' => FALSE,
    ]));

    $this->assertSame([], $result['skipped_fields']);
  }

  /**
   * New_revision forces a new revision and sets the log message.
   */
  public function testProcessNewRevisionSetsFlagAndLogMessage(): void {
    $entity = $this->mockEntity();
    $entity->expects($this->once())->method('setNewRevision')->with(TRUE);
    $entity->expects($this->once())->method('setRevisionLogMessage')->with('Because reasons');
    $entity->method('save')->willReturn(NULL);

    $this->storage->method('create')->willReturn($entity);

    $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'bundle' => 'article',
      'new_revision' => TRUE,
      'revision_log_message' => 'Because reasons',
      'access_check' => FALSE,
    ]));
    $this->addToAssertionCount(1);
  }

  /**
   * New_revision without a log message never calls setRevisionLogMessage().
   */
  public function testProcessNewRevisionWithoutLogMessageDoesNotSetOne(): void {
    $entity = $this->mockEntity();
    $entity->expects($this->once())->method('setNewRevision')->with(TRUE);
    $entity->expects($this->never())->method('setRevisionLogMessage');
    $entity->method('save')->willReturn(NULL);

    $this->storage->method('create')->willReturn($entity);

    $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'bundle' => 'article',
      'new_revision' => TRUE,
      'access_check' => FALSE,
    ]));
    $this->addToAssertionCount(1);
  }

  /**
   * Output carries created/changed/revision_id when the entity supports them.
   */
  public function testProcessOutputIncludesTimestampsAndRevisionWhenSupported(): void {
    $entity = $this->mockEntity();
    $entity->method('save')->willReturn(NULL);
    $entity->method('getCreatedTime')->willReturn(1000);
    $entity->method('getChangedTime')->willReturn(2000);
    $entity->method('getRevisionId')->willReturn(3);

    $this->storage->method('create')->willReturn($entity);

    $result = $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'bundle' => 'article',
      'access_check' => FALSE,
    ]));

    $this->assertSame(1000, $result['created']);
    $this->assertSame(2000, $result['changed']);
    $this->assertSame(3, $result['revision_id']);
  }

  /**
   * Output omits label fallback correctly when label() returns NULL.
   */
  public function testProcessOutputFallsBackToEmptyStringLabel(): void {
    $entity = $this->createMock(NodeInterface::class);
    $entity->method('isNew')->willReturn(TRUE);
    $entity->method('id')->willReturn('1');
    $entity->method('uuid')->willReturn('u');
    $entity->method('label')->willReturn(NULL);
    $entity->method('bundle')->willReturn('article');
    $entity->method('getEntityTypeId')->willReturn('node');
    $entity->method('save')->willReturn(NULL);

    $this->storage->method('create')->willReturn($entity);

    $result = $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'bundle' => 'article',
      'access_check' => FALSE,
    ]));

    $this->assertSame('', $result['label']);
  }

  /**
   * When the entity type has no bundle key, output omits the bundle field.
   */
  public function testProcessOutputOmitsBundleWhenEntityTypeHasNoBundleKey(): void {
    $entityType = $this->createMock(EntityTypeInterface::class);
    $entityType->method('getKey')->with('bundle')->willReturn(FALSE);
    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getDefinition')->with('user')->willReturn($entityType);
    $entityTypeManager->method('getStorage')->with('user')->willReturn($this->storage);

    $entity = $this->mockEntity();
    $entity->method('save')->willReturn(NULL);
    $this->storage->method('create')->with([])->willReturn($entity);

    $processor = new EntitySave(
      [], 'entity_save', ['id' => 'entity_save'],
      $entityTypeManager, $this->entitySerializer, $this->loggerFactory,
    );

    $result = $processor->process(new ParameterBag([
      'entity_type' => 'user',
      'access_check' => FALSE,
    ]));

    $this->assertArrayNotHasKey('bundle', $result);
  }

  /**
   * Access_check disabled means access() is never consulted.
   *
   * Spec-registry: RT-GATE (consent before a side effect is a runtime-gate
   * concern distinct from this per-instance access_check parameter; this
   * pins that the parameter's own bypass path never calls access()).
   */
  public function testProcessAccessCheckDisabledNeverCallsAccess(): void {
    $entity = $this->mockEntity();
    $entity->expects($this->never())->method('access');
    $entity->method('save')->willReturn(NULL);

    $this->storage->method('create')->willReturn($entity);

    $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'bundle' => 'article',
      'access_check' => FALSE,
    ]));
    $this->addToAssertionCount(1);
  }

  /**
   * Access_check_user "bypass" also skips the access() call.
   */
  public function testProcessAccessCheckUserBypassNeverCallsAccess(): void {
    $entity = $this->mockEntity();
    $entity->expects($this->never())->method('access');
    $entity->method('save')->willReturn(NULL);

    $this->storage->method('create')->willReturn($entity);

    $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'bundle' => 'article',
      'access_check_user' => 'bypass',
    ]));
    $this->addToAssertionCount(1);
  }

  /**
   * A denied access check fails the node with EntityProcessingException.
   *
   * Spec-registry: RT-ERR (the denial is a \RuntimeException so it can
   * take the error-edge path rather than an uncaught \Exception).
   */
  public function testProcessAccessCheckDeniedThrows(): void {
    $entity = $this->mockEntity(['isNew' => TRUE, 'access' => FALSE]);
    $entity->expects($this->never())->method('save');

    $this->storage->method('create')->willReturn($entity);

    $this->expectException(EntityProcessingException::class);
    $this->expectExceptionMessage('Access denied: cannot create entity of type node');

    // No execution context set: triggering_user resolves to NULL (ambient),
    // which is a valid account argument to pass to access().
    $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'bundle' => 'article',
    ]));
  }

  /**
   * A granted access check on an update passes the "update" operation.
   */
  public function testProcessAccessCheckAllowedProceedsWithUpdateOperation(): void {
    $entity = $this->mockEntity(['isNew' => FALSE, 'access' => TRUE]);
    $entity->expects($this->once())->method('access')->with('update')->willReturn(TRUE);
    $entity->expects($this->once())->method('save');

    $this->storage->method('load')->with('7')->willReturn($entity);

    $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'entity_id' => '7',
    ]));
    $this->addToAssertionCount(1);
  }

  /**
   * Access_check_user "specific_user" with uid 0 is a configuration error.
   */
  public function testProcessSpecificUserWithZeroUidThrows(): void {
    $entity = $this->mockEntity();
    $this->storage->method('create')->willReturn($entity);

    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessage("access_check_user is set to 'specific_user' but no access_check_user_id was provided");

    $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'bundle' => 'article',
      'access_check_user' => 'specific_user',
    ]));
  }

  /**
   * Access_check_user "specific_user" whose uid does not load is rejected.
   */
  public function testProcessSpecificUserWithUnloadableUidThrows(): void {
    $entity = $this->mockEntity();
    $this->storage->method('create')->willReturn($entity);
    $userStorage = $this->createMock(EntityStorageInterface::class);
    $userStorage->method('load')->with(99)->willReturn(NULL);
    $processor = $this->processorWithUserStorage($userStorage);

    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessage('99 does not correspond to an existing user account');

    $processor->process(new ParameterBag([
      'entity_type' => 'node',
      'bundle' => 'article',
      'access_check_user' => 'specific_user',
      'access_check_user_id' => 99,
    ]));
  }

  /**
   * Access_check_user "specific_user" with a valid uid loads that account.
   */
  public function testProcessSpecificUserWithValidUidPassesAccountToAccess(): void {
    $account = $this->createMock(AccountInterface::class);
    $userStorage = $this->createMock(EntityStorageInterface::class);
    $userStorage->method('load')->with(5)->willReturn($account);
    $processor = $this->processorWithUserStorage($userStorage);

    $entity = $this->mockEntity();
    $entity->expects($this->once())->method('access')->with('create', $account)->willReturn(TRUE);
    $entity->method('save')->willReturn(NULL);
    $this->storage->method('create')->willReturn($entity);

    $processor->process(new ParameterBag([
      'entity_type' => 'node',
      'bundle' => 'article',
      'access_check_user' => 'specific_user',
      'access_check_user_id' => 5,
    ]));
    $this->addToAssertionCount(1);
  }

  /**
   * Access_check_user "current_system_user" passes NULL (ambient user).
   */
  public function testProcessCurrentSystemUserPassesNullAccount(): void {
    $entity = $this->mockEntity();
    $entity->expects($this->once())->method('access')->with('create', NULL)->willReturn(TRUE);
    $entity->method('save')->willReturn(NULL);
    $this->storage->method('create')->willReturn($entity);

    $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'bundle' => 'article',
      'access_check_user' => 'current_system_user',
    ]));
    $this->addToAssertionCount(1);
  }

  /**
   * An unrecognized access_check_user mode resolves to the NULL default arm.
   *
   * ResolveAccessAccount()'s match() has no case for an arbitrary string;
   * it falls through to the `default => NULL` arm exactly like
   * current_system_user.
   */
  public function testProcessUnknownAccessCheckUserModeFallsBackToNullAccount(): void {
    $entity = $this->mockEntity();
    $entity->expects($this->once())->method('access')->with('create', NULL)->willReturn(TRUE);
    $entity->method('save')->willReturn(NULL);
    $this->storage->method('create')->willReturn($entity);

    $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'bundle' => 'article',
      'access_check_user' => 'some_unrecognized_mode',
    ]));
    $this->addToAssertionCount(1);
  }

  /**
   * Triggering_user mode with no execution context set logs and falls back.
   */
  public function testProcessTriggeringUserWithNoExecutionContextLogsWarning(): void {
    $this->loggerChannel->expects($this->once())->method('warning');

    $entity = $this->mockEntity();
    $entity->expects($this->once())->method('access')->with('create', NULL)->willReturn(TRUE);
    $entity->method('save')->willReturn(NULL);
    $this->storage->method('create')->willReturn($entity);

    // No setExecutionContext() call: executionContext stays NULL.
    $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'bundle' => 'article',
    ]));
    $this->addToAssertionCount(1);
  }

  /**
   * Triggering_user mode reads the uid from the execution context.
   *
   * It loads that account and logs no warning.
   */
  public function testProcessTriggeringUserReadsUidFromExecutionContext(): void {
    $account = $this->createMock(AccountInterface::class);
    $userStorage = $this->createMock(EntityStorageInterface::class);
    $userStorage->method('load')->with(3)->willReturn($account);
    $processor = $this->processorWithUserStorage($userStorage);

    $this->loggerChannel->expects($this->never())->method('warning');

    $entity = $this->mockEntity();
    $entity->expects($this->once())->method('access')->with('create', $account)->willReturn(TRUE);
    $entity->method('save')->willReturn(NULL);
    $this->storage->method('create')->willReturn($entity);

    $processor->setExecutionContext(new ExecutionContextDTO(
      initialData: ['user' => ['uid' => 3]],
      workflowId: 'wf1',
      pipelineId: 'pl1',
      executionId: 'ex1',
      nodeId: 'n1',
    ));

    $processor->process(new ParameterBag([
      'entity_type' => 'node',
      'bundle' => 'article',
    ]));
    $this->addToAssertionCount(1);
  }

  /**
   * A non-numeric-string uid in the execution context is coerced to int.
   */
  public function testProcessTriggeringUserCoercesScalarUidToInt(): void {
    $account = $this->createMock(AccountInterface::class);
    $userStorage = $this->createMock(EntityStorageInterface::class);
    $userStorage->method('load')->with(7)->willReturn($account);
    $processor = $this->processorWithUserStorage($userStorage);

    $entity = $this->mockEntity();
    $entity->method('access')->willReturn(TRUE);
    $entity->method('save')->willReturn(NULL);
    $this->storage->method('create')->willReturn($entity);

    // A truthy non-int/non-string scalar (bool TRUE) falls to (int) cast in
    // loadTriggeringUser()'s elseif branch -- exercised via a float uid.
    $processor->setExecutionContext(new ExecutionContextDTO(
      initialData: ['user' => ['uid' => 7.9]],
      workflowId: 'wf1',
      pipelineId: 'pl1',
      executionId: 'ex1',
      nodeId: 'n1',
    ));

    $processor->process(new ParameterBag([
      'entity_type' => 'node',
      'bundle' => 'article',
    ]));
    $this->addToAssertionCount(1);
  }

  /**
   * An execution context whose 'user' value is not an array yields no uid.
   */
  public function testProcessTriggeringUserWithNonArrayUserContextFallsBack(): void {
    $entity = $this->mockEntity();
    $entity->method('access')->with('create', NULL)->willReturn(TRUE);
    $entity->method('save')->willReturn(NULL);
    $this->storage->method('create')->willReturn($entity);

    $this->processor->setExecutionContext(new ExecutionContextDTO(
      initialData: ['user' => 'not-an-array'],
      workflowId: 'wf1',
      pipelineId: 'pl1',
      executionId: 'ex1',
      nodeId: 'n1',
    ));

    $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'bundle' => 'article',
    ]));
    $this->addToAssertionCount(1);
  }

}
