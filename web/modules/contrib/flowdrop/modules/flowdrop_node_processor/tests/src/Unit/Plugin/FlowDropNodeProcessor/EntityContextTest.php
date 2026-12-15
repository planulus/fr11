<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ExecutionContextDTO;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop\Exception\EntityProcessingException;
use Drupal\flowdrop\Exception\InvalidNodeConfigurationException;
use Drupal\flowdrop\Service\EntitySerializer;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\EntityContext;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Tests the EntityContext node processor.
 *
 * `entity_context` ships with no flowdrop_node_type config of its own
 * (unlike the other node processors, which are all referenced from shipped
 * config), so per the coverage plan it was flagged "confirm live first".
 * That confirmation is done: it is live, because
 * flowdrop_node_session/src/Service/NodeSessionService.php:343
 * string-matches `$node["data"]["metadata"]["executor_plugin"]` against the
 * literal `'flowdrop_node_processor:entity_context'` at runtime, in a
 * SEPARATE git repository with its own release cadence. Renaming this
 * plugin id (or the module that provides it) would silently break that
 * consumer with no compile-time signal on either side.
 * {@see testPluginIdIsExactlyEntityContext()} pins the base id this file
 * owns; the namespaced `flowdrop_node_processor:entity_context` form the
 * consumer actually matches on is pinned at the Kernel level, where the
 * real plugin manager namespacing is observable
 * (see EntityContextPluginIdKernelTest).
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(EntityContext::class)]
class EntityContextTest extends TestCase {

  /**
   * The entity type manager mock.
   */
  private MockObject&EntityTypeManagerInterface $entityTypeManager;

  /**
   * The entity storage mock.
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
   * The entity serializer mock.
   */
  private MockObject&EntitySerializer $entitySerializer;

  /**
   * The processor under test.
   */
  private EntityContext $processor;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    // @phpstan-ignore-next-line drupal.entityStoragePropertyAssignment — a fresh test double, not the DI anti-pattern the rule targets (see the property's docblock).
    $this->storage = $this->createMock(EntityStorageInterface::class);
    $this->entitySerializer = $this->createMock(EntitySerializer::class);

    $this->entityTypeManager->method('getStorage')->willReturn($this->storage);
    $this->entitySerializer->method('serialize')->willReturn(['entity_type' => 'node', 'id' => '1']);

    $this->processor = new EntityContext(
      [],
      'entity_context',
      ['id' => 'entity_context'],
      $this->entityTypeManager,
      $this->entitySerializer,
    );
  }

  /**
   * Builds an entity mock, optionally revisionable.
   *
   * @param array<string, mixed> $overrides
   *   Method return-value overrides keyed by method name.
   * @param bool $revisionable
   *   Whether the double should also implement RevisionableInterface (so
   *   `method_exists($entity, 'isDefaultRevision')` is TRUE).
   *
   * @return \PHPUnit\Framework\MockObject\MockObject
   *   The entity double.
   */
  private function mockEntity(array $overrides = [], bool $revisionable = FALSE): MockObject {
    if ($revisionable) {
      $revisionableEntity = $this->createMock(RevisionableInterface::class);
      $revisionableEntity->method('id')->willReturn($overrides['id'] ?? '42');
      $revisionableEntity->method('bundle')->willReturn($overrides['bundle'] ?? 'article');
      $revisionableEntity->method('isDefaultRevision')->willReturn($overrides['isDefaultRevision'] ?? TRUE);
      return $revisionableEntity;
    }

    $entity = $this->createMock(EntityInterface::class);
    $entity->method('id')->willReturn($overrides['id'] ?? '42');
    $entity->method('bundle')->willReturn($overrides['bundle'] ?? 'article');
    return $entity;
  }

  /**
   * The `#[FlowDropNodeProcessor]` attribute declares the base id.
   *
   * Flowdrop_node_session's string match uses this id once namespaced by
   * the plugin manager. Spec-registry: none — this is the cross-repo
   * contract check described in the class docblock, not a registered rule.
   * A rename here is invisible to this repo's tests but breaks
   * flowdrop_node_session/src/Service/NodeSessionService.php:343 at runtime.
   */
  public function testPluginIdIsExactlyEntityContext(): void {
    $reflection = new \ReflectionClass(EntityContext::class);
    $attributes = $reflection->getAttributes(FlowDropNodeProcessor::class);
    $this->assertCount(1, $attributes, 'EntityContext must declare exactly one FlowDropNodeProcessor attribute.');

    /** @var \Drupal\flowdrop\Attribute\FlowDropNodeProcessor $instance */
    $instance = $attributes[0]->newInstance();
    $this->assertSame('entity_context', $instance->id);
  }

  /**
   * Create() wires the two services from the container by name.
   */
  public function testCreateInstantiatesFromContainer(): void {
    $container = $this->createMock(ContainerInterface::class);
    $container->method('get')->willReturnMap([
      ['entity_type.manager', ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE, $this->entityTypeManager],
      ['flowdrop.entity_serializer', ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE, $this->entitySerializer],
    ]);

    $instance = EntityContext::create($container, [], 'entity_context', ['id' => 'entity_context']);

    $this->assertInstanceOf(EntityContext::class, $instance);
  }

  /**
   * GetParameterSchema() declares the documented parameter surface.
   */
  public function testGetParameterSchemaShape(): void {
    $schema = $this->processor->getParameterSchema();

    $this->assertSame('object', $schema['type'] ?? NULL);
    $properties = $schema['properties'] ?? [];
    $this->assertIsArray($properties);
    foreach ([
      'entity_type', 'entity_id', 'bundle', 'revision_id', 'entity',
      'is_default_revision',
    ] as $key) {
      $this->assertArrayHasKey($key, $properties, "Missing parameter: {$key}");
    }
    $entityTypeProperty = $properties['entity_type'] ?? [];
    $this->assertIsArray($entityTypeProperty);
    $this->assertSame('node', $entityTypeProperty['default'] ?? NULL);
    $isDefaultRevisionProperty = $properties['is_default_revision'] ?? [];
    $this->assertIsArray($isDefaultRevisionProperty);
    $this->assertTrue($isDefaultRevisionProperty['default'] ?? NULL);
  }

  /**
   * GetOutputSchema() declares the documented output surface.
   */
  public function testGetOutputSchemaShape(): void {
    $schema = $this->processor->getOutputSchema();

    $this->assertSame('object', $schema['type'] ?? NULL);
    $properties = $schema['properties'] ?? [];
    $this->assertIsArray($properties);
    foreach ([
      'entity', 'entity_type', 'entity_id', 'bundle', 'revision_id',
      'is_default_revision', 'loaded_from',
    ] as $key) {
      $this->assertArrayHasKey($key, $properties, "Missing output: {$key}");
    }
    $entityProperty = $properties['entity'] ?? [];
    $this->assertIsArray($entityProperty);
    $entitySubProperties = $entityProperty['properties'] ?? [];
    $this->assertIsArray($entitySubProperties);
    $this->assertArrayHasKey('fields', $entitySubProperties);
    $loadedFromProperty = $properties['loaded_from'] ?? [];
    $this->assertIsArray($loadedFromProperty);
    $this->assertSame(['session_context', 'parameters'], $loadedFromProperty['enum'] ?? NULL);
  }

  /**
   * Pre-injected entity data (string-keyed) is returned directly.
   *
   * The entity type manager is never touched.
   */
  public function testProcessReturnsInjectedEntityDataDirectly(): void {
    $this->entityTypeManager->expects($this->never())->method('getStorage');

    $result = $this->processor->process(new ParameterBag([
      'entity' => ['entity_type' => 'node', 'id' => '9', 'bundle' => 'article'],
    ]));

    $this->assertSame('session_context', $result['loaded_from']);
    $this->assertSame('node', $result['entity_type']);
    $this->assertSame('9', $result['entity_id']);
    $this->assertSame('article', $result['bundle']);
    $this->assertTrue($result['is_default_revision']);
  }

  /**
   * Parameters override the defaults taken from the injected entity data.
   */
  public function testProcessInjectedEntityDataParametersOverrideDefaults(): void {
    $result = $this->processor->process(new ParameterBag([
      'entity' => ['entity_type' => 'node', 'id' => '9', 'bundle' => 'article'],
      'entity_type' => 'user',
      'entity_id' => '99',
      'bundle' => 'authenticated',
      'revision_id' => '3',
      'is_default_revision' => FALSE,
    ]));

    $this->assertSame('user', $result['entity_type']);
    $this->assertSame('99', $result['entity_id']);
    $this->assertSame('authenticated', $result['bundle']);
    $this->assertSame('3', $result['revision_id']);
    $this->assertFalse($result['is_default_revision']);
  }

  /**
   * A positional (non-string-keyed) `entity` value is not pre-injected data.
   *
   * The `ARRAY_FILTER_USE_KEY` guard in process() filters it out, so the
   * processor falls through to loading by parameters instead.
   */
  public function testProcessIgnoresEntityParamWithOnlyPositionalKeys(): void {
    $this->storage->expects($this->never())->method('load');

    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessage('Entity ID is required');

    // getArray('entity', []) on a JSON-decoded list yields int keys; none
    // survive the is_string key filter, so $preInjectedEntity is empty and
    // process() falls through to loadAndSerializeEntity() — entity_type
    // then defaults to "node" (not empty), so it is entity_id that trips
    // the validation error.
    $this->processor->process(new ParameterBag([
      'entity' => ['not-a-real-entity-payload'],
    ]));
  }

  /**
   * A missing entity_type fails before any storage lookup.
   *
   * With no injected data and no execution context, this is the first
   * validation to run. spec-registry: ERR-1 ( a processor's own
   * validation failure is a \RuntimeException, taking the error-edge path
   * rather than failing the run outright; asserted on the thrown type since
   * InvalidNodeConfigurationException extends FlowDropException extends
   * \RuntimeException).
   */
  public function testProcessThrowsWhenEntityTypeMissing(): void {
    $this->entityTypeManager->expects($this->never())->method('getStorage');

    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessage('Entity type is required');

    $this->processor->process(new ParameterBag(['entity_type' => '']));
  }

  /**
   * Missing entity_id fails before any storage lookup.
   */
  public function testProcessThrowsWhenEntityIdMissing(): void {
    $this->storage->expects($this->never())->method('load');

    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessage('Entity ID is required');

    $this->processor->process(new ParameterBag(['entity_type' => 'node']));
  }

  /**
   * A non-existent entity_id, with no revision, fails with the plain message.
   *
   * The message names only the type and id (not the revision phrasing).
   * spec-registry: ERR-1 ( same \RuntimeException-subclass contract
   * as above, this time for the "not found" branch).
   */
  public function testProcessThrowsWhenEntityNotFound(): void {
    $this->storage->method('load')->with('99')->willReturn(NULL);

    $this->expectException(EntityProcessingException::class);
    $this->expectExceptionMessage('Entity not found: node with ID 99');

    $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'entity_id' => '99',
    ]));
  }

  /**
   * A non-existent entity_id at a specific revision reports the revision.
   *
   * The revision id appears in the exception message.
   */
  public function testProcessThrowsWhenEntityNotFoundAtRevision(): void {
    $storage = $this->createMock(RevisionableStorageInterface::class);
    $storage->method('loadRevision')->with(5)->willReturn(NULL);
    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')->with('node')->willReturn($storage);
    $processor = new EntityContext(
      [], 'entity_context', ['id' => 'entity_context'],
      $entityTypeManager, $this->entitySerializer,
    );

    $this->expectException(EntityProcessingException::class);
    $this->expectExceptionMessage('Entity not found: node with ID 99 at revision 5');

    $processor->process(new ParameterBag([
      'entity_type' => 'node',
      'entity_id' => '99',
      'revision_id' => '5',
    ]));
  }

  /**
   * A revision belonging to a different entity id is treated as not found.
   *
   * It is never silently substituted.
   */
  public function testProcessRevisionBelongingToDifferentEntityIsNotFound(): void {
    $wrongEntity = $this->mockEntity(['id' => '77']);
    $storage = $this->createMock(RevisionableStorageInterface::class);
    $storage->method('loadRevision')->with(5)->willReturn($wrongEntity);
    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')->with('node')->willReturn($storage);
    $processor = new EntityContext(
      [], 'entity_context', ['id' => 'entity_context'],
      $entityTypeManager, $this->entitySerializer,
    );

    $this->expectException(EntityProcessingException::class);
    $this->expectExceptionMessage('Entity not found: node with ID 99 at revision 5');

    $processor->process(new ParameterBag([
      'entity_type' => 'node',
      'entity_id' => '99',
      'revision_id' => '5',
    ]));
  }

  /**
   * A matching revision loads successfully via loadRevision(), not load().
   */
  public function testProcessLoadsMatchingRevision(): void {
    $entity = $this->mockEntity(['id' => '99']);
    $storage = $this->createMock(RevisionableStorageInterface::class);
    $storage->expects($this->never())->method('load');
    $storage->method('loadRevision')->with(5)->willReturn($entity);
    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')->with('node')->willReturn($storage);
    $processor = new EntityContext(
      [], 'entity_context', ['id' => 'entity_context'],
      $entityTypeManager, $this->entitySerializer,
    );

    $result = $processor->process(new ParameterBag([
      'entity_type' => 'node',
      'entity_id' => '99',
      'revision_id' => '5',
    ]));

    $this->assertSame('5', $result['revision_id']);
    $this->assertSame('parameters', $result['loaded_from']);
  }

  /**
   * A bundle mismatch fails after the entity loads successfully.
   */
  public function testProcessThrowsWhenBundleMismatch(): void {
    $entity = $this->mockEntity(['bundle' => 'page']);
    $this->storage->method('load')->willReturn($entity);

    $this->expectException(EntityProcessingException::class);
    $this->expectExceptionMessage('Entity bundle mismatch: expected article, got page');

    $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'entity_id' => '42',
      'bundle' => 'article',
    ]));
  }

  /**
   * A successful load with no revision or bundle constraint reports defaults.
   *
   * `loaded_from = parameters`, and `is_default_revision` defaults to TRUE
   * when the entity does not implement RevisionableInterface.
   */
  public function testProcessLoadsEntityByParametersDefaultRevisionTrue(): void {
    $entity = $this->mockEntity();
    $this->storage->method('load')->with('42')->willReturn($entity);

    $result = $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'entity_id' => '42',
    ]));

    $this->assertSame('parameters', $result['loaded_from']);
    $this->assertSame('42', $result['entity_id']);
    $this->assertSame('node', $result['entity_type']);
    $this->assertSame('article', $result['bundle']);
    $this->assertTrue($result['is_default_revision']);
    $this->assertSame('', $result['revision_id']);
    $this->assertSame(['entity_type' => 'node', 'id' => '1'], $result['entity']);
  }

  /**
   * Reading is_default_revision from a RevisionableInterface entity.
   *
   * It is not left at the TRUE fallback in that case.
   */
  public function testProcessReadsIsDefaultRevisionFromRevisionableEntity(): void {
    $entity = $this->mockEntity(['isDefaultRevision' => FALSE], revisionable: TRUE);
    $this->storage->method('load')->with('42')->willReturn($entity);

    $result = $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'entity_id' => '42',
    ]));

    $this->assertFalse($result['is_default_revision']);
  }

  /**
   * A valid entity_id in initialData resolves via the execution context path.
   *
   * SetExecutionContext() plus that id resolves the entity WITHOUT ever
   * reading entity_id from params, and reports
   * `loaded_from = execution_context`.
   */
  public function testProcessResolvesEntityFromExecutionContext(): void {
    $entity = $this->mockEntity(['id' => '55']);
    $this->storage->method('load')->with('55')->willReturn($entity);

    $this->processor->setExecutionContext(new ExecutionContextDTO(
      initialData: ['entity_id' => '55', 'entity_type' => 'node'],
      workflowId: 'wf',
      pipelineId: 'pl',
      executionId: 'ex',
      nodeId: 'ctx',
    ));

    $result = $this->processor->process(new ParameterBag([]));

    $this->assertSame('execution_context', $result['loaded_from']);
    $this->assertSame('55', $result['entity_id']);
  }

  /**
   * InitialData's `id` key is accepted as an alias for `entity_id`.
   */
  public function testProcessExecutionContextAcceptsIdAsEntityIdAlias(): void {
    $entity = $this->mockEntity(['id' => '55']);
    $this->storage->method('load')->with('55')->willReturn($entity);

    $this->processor->setExecutionContext(new ExecutionContextDTO(
      initialData: ['id' => '55'],
      workflowId: 'wf',
      pipelineId: 'pl',
      executionId: 'ex',
      nodeId: 'ctx',
    ));

    $result = $this->processor->process(new ParameterBag([]));

    $this->assertSame('execution_context', $result['loaded_from']);
  }

  /**
   * A context with no entity id still resolves via the context path.
   *
   * GetEntityInfoFromExecutionContext() itself falls back to reading
   * entity_id from params — so an active execution context still resolves
   * via the context path (`loaded_from = execution_context`), NOT the plain
   * parameters path, as long as params supply an id. Only a bag with no id
   * anywhere at all reaches loadAndSerializeEntity().
   */
  public function testProcessContextWithNoContextEntityIdStillUsesParamsIdViaContextPath(): void {
    $entity = $this->mockEntity(['id' => '77']);
    $this->storage->method('load')->with('77')->willReturn($entity);

    $this->processor->setExecutionContext(new ExecutionContextDTO(
      initialData: [],
      workflowId: 'wf',
      pipelineId: 'pl',
      executionId: 'ex',
      nodeId: 'ctx',
    ));

    $result = $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'entity_id' => '77',
    ]));

    $this->assertSame('execution_context', $result['loaded_from']);
    $this->assertSame('77', $result['entity_id']);
  }

  /**
   * With no entity id anywhere at all, the context path yields to params.
   *
   * With an active execution context but NO entity id anywhere (neither
   * initialData nor params), getEntityInfoFromExecutionContext() returns
   * NULL and process() falls all the way through to
   * loadAndSerializeEntity(), which then fails on the missing entity_id the
   * same way it would with no context at all.
   */
  public function testProcessContextWithNoEntityIdAnywhereFallsThroughToParametersError(): void {
    $this->storage->expects($this->never())->method('load');

    $this->processor->setExecutionContext(new ExecutionContextDTO(
      initialData: [],
      workflowId: 'wf',
      pipelineId: 'pl',
      executionId: 'ex',
      nodeId: 'ctx',
    ));

    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessage('Entity ID is required');

    $this->processor->process(new ParameterBag(['entity_type' => 'node']));
  }

  /**
   * A non-scalar initialData entity_id is treated the same as "no id".
   *
   * An entity_id that cannot be represented as a string (e.g. a nested
   * array) makes process() fall through to the parameters path rather
   * than erroring or coercing it.
   */
  public function testProcessTreatsNonScalarContextEntityIdAsAbsent(): void {
    $entity = $this->mockEntity(['id' => '77']);
    $this->storage->method('load')->willReturnMap([
      ['77', $entity],
    ]);

    $this->processor->setExecutionContext(new ExecutionContextDTO(
      initialData: ['entity_id' => ['not', 'scalar']],
      workflowId: 'wf',
      pipelineId: 'pl',
      executionId: 'ex',
      nodeId: 'ctx',
    ));

    $result = $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'entity_id' => '77',
    ]));

    $this->assertSame('parameters', $result['loaded_from']);
  }

  /**
   * A bundle mismatch inside the execution-context path is NOT an error.
   *
   * Unlike the parameters path, it makes
   * getEntityInfoFromExecutionContext() return NULL, so process() silently
   * falls through and re-resolves from parameters instead.
   */
  public function testProcessContextBundleMismatchFallsThroughToParameters(): void {
    $contextEntity = $this->mockEntity(['id' => '55', 'bundle' => 'page']);
    $paramsEntity = $this->mockEntity(['id' => '77', 'bundle' => 'article']);
    $this->storage->method('load')->willReturnMap([
      ['55', $contextEntity],
      ['77', $paramsEntity],
    ]);

    $this->processor->setExecutionContext(new ExecutionContextDTO(
      initialData: ['entity_id' => '55', 'bundle' => 'article'],
      workflowId: 'wf',
      pipelineId: 'pl',
      executionId: 'ex',
      nodeId: 'ctx',
    ));

    $result = $this->processor->process(new ParameterBag([
      'entity_type' => 'node',
      'entity_id' => '77',
      'bundle' => 'article',
    ]));

    $this->assertSame('parameters', $result['loaded_from']);
    $this->assertSame('77', $result['entity_id']);
  }

}
