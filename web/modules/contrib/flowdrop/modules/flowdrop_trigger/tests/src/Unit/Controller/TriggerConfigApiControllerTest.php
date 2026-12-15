<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_trigger\Unit\Controller;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_trigger\Api\TriggerErrorCode;
use Drupal\flowdrop_trigger\Controller\TriggerConfigApiController;
use Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface;
use Drupal\flowdrop_trigger\Service\CronTriggerStateService;
use Drupal\flowdrop_trigger\Service\EventTypePluginManager;
use Drupal\flowdrop_trigger\Service\TriggerConfigSchemaBuilder;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Drupal\Tests\UnitTestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests TriggerConfigApiController's JSON payload shape and error paths.
 *
 * No specification-registry rule names this controller specifically — a
 * grep for "trigger" in specification-registry.md turns up only EDGE-3 (edge
 * naming, unrelated). API-1 (every JSON-body controller decodes through the
 * shared gate) and STORE-1 (body size limit) are already exercised once, at
 * the trait level, by `DecodeJsonRequestTest`; this file does not re-bind
 * them; it pins the payload shape and branch behaviour that is otherwise
 * completely unowned by the registry.
 *
 * Payload shape matters here specifically because the workflow editor (a
 * different repo, `fdnpm`) reads these exact keys — a silent rename (or a
 * casing slip, e.g. `initial_data_mapping` vs `initialDataMapping`) breaks
 * that consumer with no signal on this side.
 *
 * @group flowdrop_trigger
 */
#[Group('flowdrop_trigger')]
#[CoversClass(TriggerConfigApiController::class)]
class TriggerConfigApiControllerTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The event type plugin manager mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_trigger\Service\EventTypePluginManager>
   */
  private $eventTypeManager;

  /**
   * The schema builder mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_trigger\Service\TriggerConfigSchemaBuilder>
   */
  private $schemaBuilder;

  /**
   * The cron trigger state service mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_trigger\Service\CronTriggerStateService>
   */
  private $cronStateService;

  /**
   * The trigger config storage mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Entity\EntityStorageInterface>
   */
  private $storage;

  /**
   * The controller under test.
   */
  private TriggerConfigApiController $controller;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->eventTypeManager = $this->prophesize(EventTypePluginManager::class);
    $this->schemaBuilder = $this->prophesize(TriggerConfigSchemaBuilder::class);
    $this->cronStateService = $this->prophesize(CronTriggerStateService::class);

    $this->storage = $this->prophesize(EntityStorageInterface::class);
    $entityTypeManager = $this->prophesize(EntityTypeManagerInterface::class);
    $entityTypeManager->getStorage('flowdrop_trigger_config')->willReturn($this->storage->reveal());

    // ControllerBase::entityTypeManager() pulls the service from the global
    // container (it is not constructor-injected), so wire the mock through
    // Drupal::setContainer(), mirroring PipelineSignalControllerAccessTest.
    $container = new ContainerBuilder();
    $container->set('entity_type.manager', $entityTypeManager->reveal());
    \Drupal::setContainer($container);

    $this->controller = new TriggerConfigApiController(
      $this->eventTypeManager->reveal(),
      $this->schemaBuilder->reveal(),
      $this->cronStateService->reveal(),
    );
  }

  /**
   * Decodes a JsonResponse body to an associative array.
   *
   * @return array<string, mixed>
   *   The decoded payload.
   */
  private function json(JsonResponse $response): array {
    $decoded = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($decoded);
    /** @var array<string, mixed> $decoded */
    return $decoded;
  }

  /**
   * Decodes a JsonResponse and returns its narrowed `data` payload.
   *
   * @return array<mixed, mixed>
   *   The `data` envelope key.
   */
  private function responseData(JsonResponse $response): array {
    $decoded = $this->json($response);
    $this->assertArrayHasKey('data', $decoded);
    $data = $decoded['data'];
    $this->assertIsArray($data);
    return $data;
  }

  /**
   * Narrows the `execution_state` key of a history/resetState payload.
   *
   * @param array<mixed, mixed> $data
   *   The response `data` payload.
   *
   * @return array<mixed, mixed>
   *   The narrowed `execution_state` array.
   */
  private function executionState(array $data): array {
    $this->assertArrayHasKey('execution_state', $data);
    $state = $data['execution_state'];
    $this->assertIsArray($state);
    return $state;
  }

  /**
   * Narrows the `event_types` list of an eventTypes() payload.
   *
   * @param array<mixed, mixed> $data
   *   The response `data` payload.
   *
   * @return array<mixed, mixed>
   *   The narrowed event type entries.
   */
  private function eventTypesList(array $data): array {
    $this->assertArrayHasKey('event_types', $data);
    $list = $data['event_types'];
    $this->assertIsArray($list);
    return $list;
  }

  /**
   * Narrows a single event type entry to an array.
   *
   * @param array<mixed, mixed> $list
   *   The event type entries, as returned by eventTypesList().
   * @param int $index
   *   The index to narrow.
   *
   * @return array<mixed, mixed>
   *   The narrowed event type entry.
   */
  private function eventTypeAt(array $list, int $index): array {
    $this->assertArrayHasKey($index, $list);
    $entry = $list[$index];
    $this->assertIsArray($entry);
    return $entry;
  }

  /**
   * Builds a POST request carrying a JSON body.
   *
   * @param array<string, mixed> $data
   *   The payload to encode.
   */
  private function jsonRequest(array $data): Request {
    return Request::create('/api/flowdrop/triggers', 'POST', [], [], [], [], (string) json_encode($data));
  }

  /**
   * Builds a full trigger config entity mock, values matching the given map.
   *
   * @param array<string, mixed> $overrides
   *   Value overrides keyed by the entityToValues() field name.
   *
   * @return \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface>
   *   The entity prophecy, not yet revealed.
   */
  private function mockEntity(array $overrides = []) {
    $defaults = [
      'id' => 'wf__node',
      'label' => 'Trigger: entity.insert',
      'description' => '',
      'workflow_id' => 'wf',
      'node_id' => 'node',
      'event_type' => 'entity.insert',
      'conditions' => [],
      'orchestrator_settings' => [],
      'initial_data_mapping' => [],
      'status' => TRUE,
      'weight' => 0,
    ];
    $values = $overrides + $defaults;

    $entity = $this->prophesize(FlowDropTriggerConfigInterface::class);
    $entity->id()->willReturn($values['id']);
    $entity->label()->willReturn($values['label']);
    $entity->getDescription()->willReturn($values['description']);
    $entity->getWorkflowId()->willReturn($values['workflow_id']);
    $entity->getNodeId()->willReturn($values['node_id']);
    $entity->getEventType()->willReturn($values['event_type']);
    $entity->getConditions()->willReturn($values['conditions']);
    $entity->getOrchestratorSettings()->willReturn($values['orchestrator_settings']);
    $entity->getInitialDataMapping()->willReturn($values['initial_data_mapping']);
    $entity->status()->willReturn($values['status']);
    $entity->getWeight()->willReturn($values['weight']);

    return $entity;
  }

  /**
   * The exact `values` key set entityToValues() produces, in produced order.
   *
   * @return string[]
   *   The expected keys, in produced order.
   */
  private function expectedValueKeys(): array {
    return [
      'id', 'label', 'description', 'workflow_id', 'node_id', 'event_type',
      'conditions', 'orchestrator_settings', 'initial_data_mapping',
      'status', 'weight', '_links',
    ];
  }

  // -------------------------------------------------------------------
  // createTriggerConfig().
  // -------------------------------------------------------------------

  /**
   * Missing workflow_id is a 400 before anything else runs.
   */
  public function testCreateMissingWorkflowIdIsRejected(): void {
    $this->expectException(BadRequestHttpException::class);
    $this->expectExceptionMessage('workflow_id is required');

    $this->controller->createTriggerConfig($this->jsonRequest(['node_id' => 'n1']));
  }

  /**
   * Missing node_id is a 400.
   */
  public function testCreateMissingNodeIdIsRejected(): void {
    $this->expectException(BadRequestHttpException::class);
    $this->expectExceptionMessage('node_id is required');

    $this->controller->createTriggerConfig($this->jsonRequest(['workflow_id' => 'wf1']));
  }

  /**
   * An unrecognized event_type is a 400 naming the offending value.
   */
  public function testCreateUnknownEventTypeIsRejected(): void {
    $this->eventTypeManager->hasDefinition('bogus.event')->willReturn(FALSE);

    $this->expectException(BadRequestHttpException::class);
    $this->expectExceptionMessage('Unknown event type: bogus.event');

    $this->controller->createTriggerConfig($this->jsonRequest([
      'workflow_id' => 'wf1',
      'node_id' => 'n1',
      'event_type' => 'bogus.event',
    ]));
  }

  /**
   * The event_type field defaults to entity.insert when omitted.
   */
  public function testCreateDefaultsEventTypeToEntityInsert(): void {
    $this->eventTypeManager->hasDefinition('entity.insert')->willReturn(TRUE);
    $this->storage->load('wf1__n1')->willReturn(NULL);
    $this->schemaBuilder->getDefaultValues('entity.insert')->willReturn([
      'conditions' => [],
      'orchestrator_settings' => [],
    ]);

    $entity = $this->mockEntity(['event_type' => 'entity.insert']);
    $this->storage->create(Argument::that(
      static fn (array $values): bool => $values['event_type'] === 'entity.insert',
    ))->willReturn($entity->reveal());
    $entity->save()->shouldBeCalledOnce();
    $this->schemaBuilder->buildSchema($entity->reveal())->willReturn(['type' => 'object']);
    $this->schemaBuilder->buildUiSchema($entity->reveal())->willReturn(['type' => 'VerticalLayout']);

    $response = $this->controller->createTriggerConfig($this->jsonRequest([
      'workflow_id' => 'wf1',
      'node_id' => 'n1',
    ]));

    $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode());
    $data = $this->json($response);
    $this->assertSame(['success', 'data'], array_keys($data));
    $this->assertTrue($data['success']);
    $payload = $this->responseData($response);
    $this->assertSame(['id', 'schema', 'uiSchema', 'values', 'created'], array_keys($payload));
    $this->assertTrue($payload['created']);
  }

  /**
   * A brand-new trigger is created with the defaults and reported as such.
   */
  public function testCreateNewEntityReturnsCreatedShape(): void {
    $this->eventTypeManager->hasDefinition('user.login')->willReturn(TRUE);
    $this->storage->load('my_workflow__node_123')->willReturn(NULL);
    $this->schemaBuilder->getDefaultValues('user.login')->willReturn([
      'conditions' => ['roles' => []],
      'orchestrator_settings' => ['type' => 'flowdrop_runtime:asynchronous'],
    ]);

    $entity = $this->mockEntity([
      'id' => 'my_workflow__node_123',
      'workflow_id' => 'my_workflow',
      'node_id' => 'node_123',
      'event_type' => 'user.login',
      'conditions' => ['roles' => []],
      'orchestrator_settings' => ['type' => 'flowdrop_runtime:asynchronous'],
    ]);

    $this->storage->create([
      'id' => 'my_workflow__node_123',
      'label' => 'Trigger: user.login',
      'workflow_id' => 'my_workflow',
      'node_id' => 'node_123',
      'event_type' => 'user.login',
      'conditions' => ['roles' => []],
      'orchestrator_settings' => ['type' => 'flowdrop_runtime:asynchronous'],
      'initial_data_mapping' => [],
      'status' => TRUE,
      'weight' => 0,
    ])->willReturn($entity->reveal());
    $entity->save()->shouldBeCalledOnce();

    $this->schemaBuilder->buildSchema($entity->reveal())->willReturn(['type' => 'object']);
    $this->schemaBuilder->buildUiSchema($entity->reveal())->willReturn(['type' => 'VerticalLayout']);

    $response = $this->controller->createTriggerConfig($this->jsonRequest([
      'workflow_id' => 'my_workflow',
      'node_id' => 'node_123',
      'event_type' => 'user.login',
    ]));

    $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode());
    $data = $this->responseData($response);
    $this->assertSame('my_workflow__node_123', $data['id']);
    $this->assertSame(['type' => 'object'], $data['schema']);
    $this->assertSame(['type' => 'VerticalLayout'], $data['uiSchema']);
    $this->assertTrue($data['created']);
    $values = $data['values'];
    $this->assertIsArray($values);
    $this->assertSame($this->expectedValueKeys(), array_keys($values));
  }

  /**
   * A repeat POST for the same workflow/node returns the existing entity.
   *
   * `created` is FALSE and the response status is the successResponse
   * default (200), not 201 — the duplicate-suppression branch returns before
   * `Response::HTTP_CREATED` is ever passed.
   */
  public function testCreateExistingEntityReturnsCreatedFalseAndStatus200(): void {
    $this->eventTypeManager->hasDefinition('entity.insert')->willReturn(TRUE);

    $entity = $this->mockEntity(['id' => 'wf1__n1']);
    $this->storage->load('wf1__n1')->willReturn($entity->reveal());
    $this->schemaBuilder->buildSchema($entity->reveal())->willReturn(['type' => 'object']);
    $this->schemaBuilder->buildUiSchema($entity->reveal())->willReturn(['type' => 'VerticalLayout']);

    // Neither create() nor save() must be called on the duplicate path.
    $this->storage->create(Argument::any())->shouldNotBeCalled();

    $response = $this->controller->createTriggerConfig($this->jsonRequest([
      'workflow_id' => 'wf1',
      'node_id' => 'n1',
    ]));

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    $data = $this->responseData($response);
    $this->assertFalse($data['created']);
    $this->assertSame('wf1__n1', $data['id']);
  }

  // -------------------------------------------------------------------
  // get().
  // -------------------------------------------------------------------

  /**
   * A known id returns the id/schema/uiSchema/values shape.
   */
  public function testGetReturnsEntityShape(): void {
    $entity = $this->mockEntity(['id' => 'wf__n']);
    $this->storage->load('wf__n')->willReturn($entity->reveal());
    $this->schemaBuilder->buildSchema($entity->reveal())->willReturn(['schema' => TRUE]);
    $this->schemaBuilder->buildUiSchema($entity->reveal())->willReturn(['ui' => TRUE]);

    $response = $this->controller->get('wf__n');

    $this->assertSame(200, $response->getStatusCode());
    $data = $this->responseData($response);
    $this->assertSame(['id', 'schema', 'uiSchema', 'values'], array_keys($data));
    $this->assertSame('wf__n', $data['id']);
    $this->assertSame(['schema' => TRUE], $data['schema']);
    $this->assertSame(['ui' => TRUE], $data['uiSchema']);
    $values = $data['values'];
    $this->assertIsArray($values);
    $this->assertSame($this->expectedValueKeys(), array_keys($values));
  }

  /**
   * An unknown id raises the documented 404, message included.
   */
  public function testGetUnknownIdThrows404(): void {
    $this->storage->load('missing')->willReturn(NULL);

    try {
      $this->controller->get('missing');
      $this->fail('Expected NotFoundHttpException.');
    }
    catch (NotFoundHttpException $e) {
      $this->assertSame(404, $e->getStatusCode());
      $this->assertSame('Trigger configuration not found: missing', $e->getMessage());
    }
  }

  // -------------------------------------------------------------------
  // update().
  // -------------------------------------------------------------------

  /**
   * Every allowed field is updated when present in the request body.
   */
  public function testUpdateAppliesAllAllowedFields(): void {
    $entity = $this->mockEntity(['id' => 'wf__n']);
    $this->storage->load('wf__n')->willReturn($entity->reveal());
    $this->eventTypeManager->hasDefinition('cron.run')->willReturn(TRUE);

    // Every mutator declares a `static` return type; Prophecy cannot
    // auto-generate one, so each expectation supplies the fluent self return
    // explicitly alongside the call-count expectation.
    $self = $entity->reveal();
    $entity->set('label', 'New label')->willReturn($self)->shouldBeCalledOnce();
    $entity->setDescription('New description')->willReturn($self)->shouldBeCalledOnce();
    $entity->setEventType('cron.run')->willReturn($self)->shouldBeCalledOnce();
    $entity->setConditions(['roles' => ['admin']])->willReturn($self)->shouldBeCalledOnce();
    $entity->setOrchestratorSettings(['type' => 'flowdrop_runtime:synchronous'])->willReturn($self)->shouldBeCalledOnce();
    $entity->setInitialDataMapping(['x' => 'y'])->willReturn($self)->shouldBeCalledOnce();
    $entity->set('status', FALSE)->willReturn($self)->shouldBeCalledOnce();
    $entity->setWeight(5)->willReturn($self)->shouldBeCalledOnce();
    $entity->save()->shouldBeCalledOnce();

    $this->schemaBuilder->buildSchema($entity->reveal())->willReturn([]);
    $this->schemaBuilder->buildUiSchema($entity->reveal())->willReturn([]);

    $response = $this->controller->update('wf__n', $this->jsonRequest([
      'label' => 'New label',
      'description' => 'New description',
      'event_type' => 'cron.run',
      'conditions' => ['roles' => ['admin']],
      'orchestrator_settings' => ['type' => 'flowdrop_runtime:synchronous'],
      'initial_data_mapping' => ['x' => 'y'],
      'status' => FALSE,
      'weight' => '5',
    ]));

    $this->assertSame(200, $response->getStatusCode());
    $data = $this->responseData($response);
    $this->assertSame(['id', 'schema', 'uiSchema', 'values'], array_keys($data));
  }

  /**
   * An absent field is left untouched — a partial PATCH, not a full replace.
   */
  public function testUpdateWithEmptyBodyTouchesNothing(): void {
    $entity = $this->mockEntity(['id' => 'wf__n']);
    $this->storage->load('wf__n')->willReturn($entity->reveal());

    $entity->set(Argument::any(), Argument::any())->shouldNotBeCalled();
    $entity->setEventType(Argument::any())->shouldNotBeCalled();
    $entity->setConditions(Argument::any())->shouldNotBeCalled();
    $entity->setOrchestratorSettings(Argument::any())->shouldNotBeCalled();
    $entity->setInitialDataMapping(Argument::any())->shouldNotBeCalled();
    $entity->setWeight(Argument::any())->shouldNotBeCalled();
    $entity->save()->shouldBeCalledOnce();

    $this->schemaBuilder->buildSchema($entity->reveal())->willReturn([]);
    $this->schemaBuilder->buildUiSchema($entity->reveal())->willReturn([]);

    $this->controller->update('wf__n', $this->jsonRequest([]));
  }

  /**
   * A non-array `conditions` value is silently ignored (guarded by is_array).
   */
  public function testUpdateNonArrayConditionsIsIgnored(): void {
    $entity = $this->mockEntity(['id' => 'wf__n']);
    $this->storage->load('wf__n')->willReturn($entity->reveal());

    $entity->setConditions(Argument::any())->shouldNotBeCalled();
    $entity->save()->shouldBeCalledOnce();
    $this->schemaBuilder->buildSchema($entity->reveal())->willReturn([]);
    $this->schemaBuilder->buildUiSchema($entity->reveal())->willReturn([]);

    $this->controller->update('wf__n', $this->jsonRequest(['conditions' => 'not-an-array']));
  }

  /**
   * A non-scalar weight value falls back to 0 rather than throwing.
   */
  public function testUpdateNonScalarWeightFallsBackToZero(): void {
    $entity = $this->mockEntity(['id' => 'wf__n']);
    $this->storage->load('wf__n')->willReturn($entity->reveal());

    $entity->setWeight(0)->willReturn($entity->reveal())->shouldBeCalledOnce();
    $entity->save()->shouldBeCalledOnce();
    $this->schemaBuilder->buildSchema($entity->reveal())->willReturn([]);
    $this->schemaBuilder->buildUiSchema($entity->reveal())->willReturn([]);

    $this->controller->update('wf__n', $this->jsonRequest(['weight' => ['not', 'scalar']]));
  }

  /**
   * An unknown event_type on update is a 400, entity left unmodified.
   */
  public function testUpdateUnknownEventTypeIsRejected(): void {
    $entity = $this->mockEntity(['id' => 'wf__n']);
    $this->storage->load('wf__n')->willReturn($entity->reveal());
    $this->eventTypeManager->hasDefinition('bogus.event')->willReturn(FALSE);

    $entity->setEventType(Argument::any())->shouldNotBeCalled();
    $entity->save()->shouldNotBeCalled();

    $this->expectException(BadRequestHttpException::class);
    $this->expectExceptionMessage('Unknown event type: bogus.event');

    $this->controller->update('wf__n', $this->jsonRequest(['event_type' => 'bogus.event']));
  }

  /**
   * Updating an unknown id raises the documented 404.
   */
  public function testUpdateUnknownIdThrows404(): void {
    $this->storage->load('missing')->willReturn(NULL);

    $this->expectException(NotFoundHttpException::class);
    $this->expectExceptionMessage('Trigger configuration not found: missing');

    $this->controller->update('missing', $this->jsonRequest(['label' => 'x']));
  }

  // -------------------------------------------------------------------
  // delete().
  // -------------------------------------------------------------------

  /**
   * Deleting a known id calls delete() and reports the deleted_id.
   */
  public function testDeleteReturnsDeletedId(): void {
    $entity = $this->mockEntity(['id' => 'wf__n']);
    $this->storage->load('wf__n')->willReturn($entity->reveal());
    $entity->delete()->shouldBeCalledOnce();

    $response = $this->controller->delete('wf__n');

    $this->assertSame(200, $response->getStatusCode());
    $data = $this->json($response);
    $this->assertSame(['success', 'data'], array_keys($data));
    $this->assertSame(['deleted_id' => 'wf__n'], $data['data']);
  }

  /**
   * Deleting an unknown id raises the documented 404, not a silent success.
   */
  public function testDeleteUnknownIdThrows404(): void {
    $this->storage->load('missing')->willReturn(NULL);

    $this->expectException(NotFoundHttpException::class);
    $this->expectExceptionMessage('Trigger configuration not found: missing');

    $this->controller->delete('missing');
  }

  // -------------------------------------------------------------------
  // schema().
  // -------------------------------------------------------------------

  /**
   * With no workflow/node query and no query event_type, the default wins.
   */
  public function testSchemaDefaultsWhenNoQueryParamsGiven(): void {
    $this->schemaBuilder->buildEditorForm('entity.insert', NULL)->willReturn([
      'schema' => ['type' => 'object'],
      'uiSchema' => ['type' => 'VerticalLayout'],
    ]);

    $request = Request::create('/api/flowdrop/triggers/schema', 'GET');
    $response = $this->controller->schema($request);

    $this->assertSame(200, $response->getStatusCode());
    $data = $this->json($response);
    $this->assertSame(['success', 'data', 'uiSchema'], array_keys($data));
    $this->assertSame(['type' => 'object'], $data['data']);
    $this->assertSame(['type' => 'VerticalLayout'], $data['uiSchema']);
  }

  /**
   * A valid query event_type wins over everything else.
   */
  public function testSchemaQueryEventTypeTakesPrecedence(): void {
    $this->eventTypeManager->hasDefinition('user.login')->willReturn(TRUE);
    $this->schemaBuilder->buildEditorForm('user.login', NULL)->willReturn([
      'schema' => ['type' => 'object'],
      'uiSchema' => [],
    ]);

    $request = Request::create('/api/flowdrop/triggers/schema', 'GET', ['event_type' => 'user.login']);
    $response = $this->controller->schema($request);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(['type' => 'object'], $this->json($response)['data']);
  }

  /**
   * An invalid query event_type is ignored; falls through to the default.
   */
  public function testSchemaInvalidQueryEventTypeFallsThrough(): void {
    $this->eventTypeManager->hasDefinition('bogus')->willReturn(FALSE);
    $this->schemaBuilder->buildEditorForm('entity.insert', NULL)->willReturn([
      'schema' => [],
      'uiSchema' => [],
    ]);

    $request = Request::create('/api/flowdrop/triggers/schema', 'GET', ['event_type' => 'bogus']);
    $response = $this->controller->schema($request);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame([], $this->json($response)['data']);
  }

  /**
   * An existing workflow+node config seeds both the event type and defaults.
   */
  public function testSchemaResolvesExistingEntityByWorkflowAndNode(): void {
    $entity = $this->mockEntity(['event_type' => 'cron.run']);
    $this->storage->load('wf1__n1')->willReturn($entity->reveal());
    $this->schemaBuilder->buildEditorForm('cron.run', $entity->reveal())->willReturn([
      'schema' => ['type' => 'object'],
      'uiSchema' => [],
    ])->shouldBeCalledOnce();

    $request = Request::create('/api/flowdrop/triggers/schema', 'GET', [
      'workflow' => 'wf1',
      'node' => 'n1',
    ]);
    $response = $this->controller->schema($request);

    $this->assertSame(200, $response->getStatusCode());
  }

  /**
   * A workflow/node pair that resolves to no entity still defaults cleanly.
   */
  public function testSchemaMissingEntityForWorkflowNodeStillDefaults(): void {
    $this->storage->load('wf1__n1')->willReturn(NULL);
    $this->schemaBuilder->buildEditorForm('entity.insert', NULL)->willReturn([
      'schema' => [],
      'uiSchema' => [],
    ]);

    $request = Request::create('/api/flowdrop/triggers/schema', 'GET', [
      'workflow' => 'wf1',
      'node' => 'n1',
    ]);
    $response = $this->controller->schema($request);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame([], $this->json($response)['data']);
  }

  // -------------------------------------------------------------------
  // eventTypes().
  // -------------------------------------------------------------------

  /**
   * The list is sorted by category then label, and each entry has full shape.
   */
  public function testEventTypesListedSortedByCategoryThenLabel(): void {
    $this->eventTypeManager->getDefinitions()->willReturn([
      'user.login' => ['label' => 'User Login', 'category' => 'user'],
      'entity.insert' => ['label' => 'Entity Insert', 'category' => 'entity'],
      'entity.delete' => ['label' => 'Entity Delete', 'category' => 'entity'],
    ]);

    $response = $this->controller->eventTypes(Request::create('/api/flowdrop/triggers/event-types', 'GET'));

    $this->assertSame(200, $response->getStatusCode());
    $data = $this->responseData($response);
    $this->assertSame(['event_types'], array_keys($data));
    $eventTypes = $this->eventTypesList($data);
    $ids = array_column($eventTypes, 'id');
    // "entity" sorts before "user"; within entity, Delete before Insert.
    $this->assertSame(['entity.delete', 'entity.insert', 'user.login'], $ids);

    $first = $this->eventTypeAt($eventTypes, 0);
    $this->assertSame(['id', 'label', 'description', 'category', 'defaultOrchestrator'], array_keys($first));
    $this->assertSame('entity.delete', $first['id']);
    $this->assertSame('Entity Delete', $first['label']);
    $this->assertSame('', $first['description']);
    $this->assertSame('entity', $first['category']);
  }

  /**
   * The defaultOrchestrator field falls back to ASYNCHRONOUS when undeclared.
   */
  public function testEventTypesDefaultOrchestratorFallsBackToAsynchronous(): void {
    $this->eventTypeManager->getDefinitions()->willReturn([
      'entity.insert' => ['label' => 'Entity Insert', 'category' => 'entity'],
    ]);

    $response = $this->controller->eventTypes(Request::create('/api/flowdrop/triggers/event-types', 'GET'));
    $data = $this->eventTypeAt($this->eventTypesList($this->responseData($response)), 0);

    $this->assertSame(OrchestratorHelperInterface::ASYNCHRONOUS, $data['defaultOrchestrator']);
  }

  /**
   * A category filter drops non-matching definitions.
   */
  public function testEventTypesCategoryFilterNarrowsTheList(): void {
    $this->eventTypeManager->getDefinitions()->willReturn([
      'user.login' => ['label' => 'User Login', 'category' => 'user'],
      'entity.insert' => ['label' => 'Entity Insert', 'category' => 'entity'],
    ]);

    $response = $this->controller->eventTypes(
      Request::create('/api/flowdrop/triggers/event-types', 'GET', ['category' => 'user']),
    );
    $eventTypes = $this->eventTypesList($this->responseData($response));

    $this->assertCount(1, $eventTypes);
    $this->assertSame('user.login', $this->eventTypeAt($eventTypes, 0)['id']);
  }

  /**
   * A definition missing "category" defaults to the "other" category string.
   */
  public function testEventTypesMissingCategoryDefaultsToOther(): void {
    $this->eventTypeManager->getDefinitions()->willReturn([
      'weird.event' => ['label' => 'Weird'],
    ]);

    $response = $this->controller->eventTypes(Request::create('/api/flowdrop/triggers/event-types', 'GET'));
    $data = $this->eventTypeAt($this->eventTypesList($this->responseData($response)), 0);

    $this->assertSame('other', $data['category']);
  }

  /**
   * A definition missing "label" falls back to the definition id.
   */
  public function testEventTypesMissingLabelFallsBackToId(): void {
    $this->eventTypeManager->getDefinitions()->willReturn([
      'unlabeled.event' => ['category' => 'entity'],
    ]);

    $response = $this->controller->eventTypes(Request::create('/api/flowdrop/triggers/event-types', 'GET'));
    $data = $this->eventTypeAt($this->eventTypesList($this->responseData($response)), 0);

    $this->assertSame('unlabeled.event', $data['label']);
  }

  // -------------------------------------------------------------------
  // history().
  // -------------------------------------------------------------------

  /**
   * A non-cron trigger's history endpoint answers a 400 error envelope.
   */
  public function testHistoryNonCronTriggerIs400(): void {
    $entity = $this->mockEntity(['id' => 'wf__n', 'event_type' => 'entity.insert']);
    $this->storage->load('wf__n')->willReturn($entity->reveal());

    $response = $this->controller->history('wf__n');

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    $data = $this->json($response);
    $this->assertSame(['success', 'error', 'error_code'], array_keys($data));
    $this->assertFalse($data['success']);
    $this->assertSame('Execution history is only available for cron triggers', $data['error']);
    $this->assertSame(TriggerErrorCode::NOT_A_CRON_TRIGGER, $data['error_code']);
  }

  /**
   * A cron trigger with no cron state service configured is a 503.
   */
  public function testHistoryNoCronStateServiceIs503(): void {
    $controller = new TriggerConfigApiController(
      $this->eventTypeManager->reveal(),
      $this->schemaBuilder->reveal(),
      NULL,
    );
    $entity = $this->mockEntity(['id' => 'wf__n', 'event_type' => 'cron.run']);
    $this->storage->load('wf__n')->willReturn($entity->reveal());

    $response = $controller->history('wf__n');

    $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
    $data = $this->json($response);
    $this->assertSame('Cron state service not available', $data['error']);
    $this->assertSame(TriggerErrorCode::CRON_STATE_UNAVAILABLE, $data['error_code']);
  }

  /**
   * A never-run cron trigger reports null formatted times and 0 counters.
   */
  public function testHistoryNeverRunCronTrigger(): void {
    $entity = $this->mockEntity([
      'id' => 'wf__n',
      'event_type' => 'cron.run',
      'status' => TRUE,
      'conditions' => ['cron_schedule' => ['mode' => 'simple', 'interval' => 'every_hour']],
    ]);
    $this->storage->load('wf__n')->willReturn($entity->reveal());
    $this->cronStateService->getState('wf__n')->willReturn([
      'last_run' => 0,
      'run_count' => 0,
      'history' => [],
    ]);

    $response = $this->controller->history('wf__n');

    $this->assertSame(200, $response->getStatusCode());
    $data = $this->responseData($response);
    $this->assertSame(
      ['trigger_id', 'event_type', 'status', 'execution_state', 'schedule', 'history'],
      array_keys($data),
    );
    $this->assertSame('wf__n', $data['trigger_id']);
    $this->assertSame('cron.run', $data['event_type']);
    $this->assertSame('enabled', $data['status']);
    $executionState = $this->executionState($data);
    $this->assertSame(
      [
        'last_run', 'last_run_formatted', 'run_count', 'max_executions',
        'remaining_executions', 'next_run', 'next_run_formatted',
        'next_run_problem',
      ],
      array_keys($executionState),
    );
    $this->assertSame(0, $executionState['last_run']);
    $this->assertNull($executionState['last_run_formatted']);
    $this->assertNull($executionState['remaining_executions']);
    // Never run + simple mode: next run is "now" (not NULL, and formatted).
    $this->assertIsInt($executionState['next_run']);
    $this->assertIsString($executionState['next_run_formatted']);
  }

  /**
   * A disabled trigger reports status "disabled".
   */
  public function testHistoryDisabledStatusLabel(): void {
    $entity = $this->mockEntity([
      'id' => 'wf__n',
      'event_type' => 'cron.run',
      'status' => FALSE,
      'conditions' => [],
    ]);
    $this->storage->load('wf__n')->willReturn($entity->reveal());
    $this->cronStateService->getState('wf__n')->willReturn([
      'last_run' => 0,
      'run_count' => 0,
      'history' => [],
    ]);

    $data = $this->responseData($this->controller->history('wf__n'));
    $this->assertSame('disabled', $data['status']);
    // Empty schedule: no next_run is calculated at all, and the absence is
    // named: the matcher fires a schedule-less trigger on every cron pass.
    $executionState = $this->executionState($data);
    $this->assertNull($executionState['next_run']);
    $problem = $executionState['next_run_problem'];
    $this->assertIsArray($problem);
    $this->assertSame('no_schedule', $problem['code']);
  }

  /**
   * Both max_executions and remaining_executions come from the schedule.
   */
  public function testHistoryMaxExecutionsAndRemaining(): void {
    $entity = $this->mockEntity([
      'id' => 'wf__n',
      'event_type' => 'cron.run',
      'conditions' => [
        'cron_schedule' => [
          'mode' => 'simple',
          'interval' => 'every_hour',
          'max_executions' => 5,
        ],
      ],
    ]);
    $this->storage->load('wf__n')->willReturn($entity->reveal());
    $this->cronStateService->getState('wf__n')->willReturn([
      'last_run' => 1000,
      'run_count' => 3,
      'history' => [['timestamp' => 1000, 'status' => 'success']],
    ]);

    $executionState = $this->executionState($this->responseData($this->controller->history('wf__n')));
    $this->assertSame(5, $executionState['max_executions']);
    $this->assertSame(2, $executionState['remaining_executions']);
    $this->assertSame(1000, $executionState['last_run']);
    // Formatted in the server's default timezone, so compare against the
    // same conversion rather than assuming UTC.
    $this->assertSame(date('Y-m-d H:i:s', 1000), $executionState['last_run_formatted']);
    // Simple mode, last_run=1000, every_hour -> next_run = 1000 + 3600.
    $this->assertSame(4600, $executionState['next_run']);
  }

  /**
   * The remaining_executions count floors at 0, never negative, past the cap.
   */
  public function testHistoryRemainingExecutionsFloorsAtZero(): void {
    $entity = $this->mockEntity([
      'id' => 'wf__n',
      'event_type' => 'cron.run',
      'conditions' => [
        'cron_schedule' => [
          'mode' => 'simple',
          'interval' => 'every_hour',
          'max_executions' => 2,
        ],
      ],
    ]);
    $this->storage->load('wf__n')->willReturn($entity->reveal());
    $this->cronStateService->getState('wf__n')->willReturn([
      'last_run' => 1000,
      'run_count' => 9,
      'history' => [],
    ]);

    $executionState = $this->executionState($this->responseData($this->controller->history('wf__n')));
    $this->assertSame(0, $executionState['remaining_executions']);
  }

  /**
   * Advanced (cron-expression) mode computes a next_run via the cron library.
   */
  public function testHistoryAdvancedModeCronExpression(): void {
    $entity = $this->mockEntity([
      'id' => 'wf__n',
      'event_type' => 'cron.run',
      'conditions' => [
        'cron_schedule' => [
          'mode' => 'advanced',
          'cron_expression' => '0 0 * * *',
          'timezone' => 'UTC',
        ],
      ],
    ]);
    $this->storage->load('wf__n')->willReturn($entity->reveal());
    $this->cronStateService->getState('wf__n')->willReturn([
      'last_run' => 0,
      'run_count' => 0,
      'history' => [],
    ]);

    $executionState = $this->executionState($this->responseData($this->controller->history('wf__n')));
    $this->assertIsInt($executionState['next_run']);
    $this->assertIsString($executionState['next_run_formatted']);
  }

  /**
   * Advanced mode with an empty cron_expression is named, not left blank.
   *
   * This asserted next_run_problem was NULL, on the reading that nothing
   * entered is not an error. It is one: CronScheduleMatcher will never fire
   * the trigger, and a bare NULL next_run is indistinguishable from a healthy
   * schedule with nothing currently due, so an operator reading this endpoint
   * had no way to tell a working trigger from a dead one.
   *
   * spec-registry: CRON-2
   */
  public function testHistoryAdvancedModeEmptyExpressionReportsNoExpression(): void {
    $entity = $this->mockEntity([
      'id' => 'wf__n',
      'event_type' => 'cron.run',
      'conditions' => ['cron_schedule' => ['mode' => 'advanced', 'cron_expression' => '']],
    ]);
    $this->storage->load('wf__n')->willReturn($entity->reveal());
    $this->cronStateService->getState('wf__n')->willReturn([
      'last_run' => 0,
      'run_count' => 0,
      'history' => [],
    ]);

    $executionState = $this->executionState($this->responseData($this->controller->history('wf__n')));
    $this->assertNull($executionState['next_run']);
    $this->assertNull($executionState['next_run_formatted']);
    $this->assertIsArray($executionState['next_run_problem']);
    $this->assertSame('no_expression', $executionState['next_run_problem']['code']);
  }

  /**
   * A corrupt stored timezone is distinguishable from "no next run".
   *
   * `calculateNextRunTime()` used to wrap both the `CronExpression` and
   * `\DateTimeZone` construction in a blanket `catch (\Exception)` returning
   * NULL — but NULL is also the legitimate value for a trigger that simply
   * has nothing due. An unusable stored schedule was therefore reported
   * identically to a working one, and the editor was given nothing to act on.
   *
   * An unusable timezone does NOT stop the trigger: CronScheduleMatcher
   * substitutes UTC and keeps firing it. So the honest report is a next_run
   * that still exists, computed in the fallback zone, plus a problem saying
   * which zone was rejected. Reporting NULL here — "this will never fire" —
   * would contradict what the scheduler actually does.
   *
   * @see https://git.drupalcode.org/project/flowdrop/-/work_items/3592396
   */
  public function testHistoryAdvancedModeInvalidTimezoneStillComputesNextRun(): void {
    $entity = $this->mockEntity([
      'id' => 'wf__n',
      'event_type' => 'cron.run',
      'conditions' => [
        'cron_schedule' => [
          'mode' => 'advanced',
          'cron_expression' => '0 0 * * *',
          'timezone' => 'Not/ARealZone',
        ],
      ],
    ]);
    $this->storage->load('wf__n')->willReturn($entity->reveal());
    $this->cronStateService->getState('wf__n')->willReturn([
      'last_run' => 0,
      'run_count' => 0,
      'history' => [],
    ]);

    $response = $this->controller->history('wf__n');
    $this->assertSame(200, $response->getStatusCode());

    $executionState = $this->executionState($this->responseData($response));
    // The schedule still has a next run — that is the whole point.
    $this->assertIsInt($executionState['next_run']);
    $this->assertIsString($executionState['next_run_formatted']);

    $problem = $executionState['next_run_problem'];
    $this->assertIsArray($problem);
    $this->assertSame('invalid_timezone', $problem['code']);
    $message = $problem['message'];
    $this->assertIsString($message);
    $this->assertStringContainsString('Not/ARealZone', $message);
    $this->assertStringContainsString('UTC', $message);
  }

  /**
   * An empty stored timezone is the documented default, not a problem.
   *
   * This is the regression the mocked tests originally missed. The cron.run
   * parameter schema declares `timezone` with a default of "" and the help
   * text "Leave empty to use site default", and CronScheduleMatcher honours
   * that. An earlier version of this fix resolved the zone with
   * `$schedule["timezone"] ?? date_default_timezone_get()`, and `??` does not
   * catch "" — so every advanced-mode trigger saved with the documented
   * default reported itself broken while cron kept firing it perfectly.
   *
   * @see https://git.drupalcode.org/project/flowdrop/-/work_items/3592396
   */
  public function testHistoryAdvancedModeEmptyTimezoneReportsNoProblem(): void {
    $entity = $this->mockEntity([
      'id' => 'wf__n',
      'event_type' => 'cron.run',
      'conditions' => [
        'cron_schedule' => [
          'mode' => 'advanced',
          'cron_expression' => '0 0 * * *',
          'timezone' => '',
        ],
      ],
    ]);
    $this->storage->load('wf__n')->willReturn($entity->reveal());
    $this->cronStateService->getState('wf__n')->willReturn([
      'last_run' => 0,
      'run_count' => 0,
      'history' => [],
    ]);

    $executionState = $this->executionState($this->responseData($this->controller->history('wf__n')));
    $this->assertIsInt($executionState['next_run']);
    $this->assertNull($executionState['next_run_problem']);
  }

  /**
   * An absent timezone key behaves exactly like an empty one.
   *
   * The stored shape varies by write path — the form always writes the key,
   * the API may omit it — and neither is an error.
   */
  public function testHistoryAdvancedModeAbsentTimezoneReportsNoProblem(): void {
    $entity = $this->mockEntity([
      'id' => 'wf__n',
      'event_type' => 'cron.run',
      'conditions' => [
        'cron_schedule' => [
          'mode' => 'advanced',
          'cron_expression' => '0 0 * * *',
        ],
      ],
    ]);
    $this->storage->load('wf__n')->willReturn($entity->reveal());
    $this->cronStateService->getState('wf__n')->willReturn([
      'last_run' => 0,
      'run_count' => 0,
      'history' => [],
    ]);

    $executionState = $this->executionState($this->responseData($this->controller->history('wf__n')));
    $this->assertIsInt($executionState['next_run']);
    $this->assertNull($executionState['next_run_problem']);
  }

  /**
   * A malformed stored cron expression is reported, not silently swallowed.
   *
   * The other half of the blanket catch, and the case that genuinely has no
   * next run: an expression the cron library cannot parse at all, which
   * CronScheduleMatcher also refuses to fire. Unlike the timezone above,
   * NULL next_run is the truthful answer here — paired with a problem code so
   * it is still distinguishable from "nothing due".
   *
   * @see https://git.drupalcode.org/project/flowdrop/-/work_items/3592396
   */
  public function testHistoryAdvancedModeInvalidExpressionIsDistinguishable(): void {
    $entity = $this->mockEntity([
      'id' => 'wf__n',
      'event_type' => 'cron.run',
      'conditions' => [
        'cron_schedule' => [
          'mode' => 'advanced',
          'cron_expression' => 'not a cron expression',
          'timezone' => 'UTC',
        ],
      ],
    ]);
    $this->storage->load('wf__n')->willReturn($entity->reveal());
    $this->cronStateService->getState('wf__n')->willReturn([
      'last_run' => 0,
      'run_count' => 0,
      'history' => [],
    ]);

    $response = $this->controller->history('wf__n');
    $this->assertSame(200, $response->getStatusCode());

    $executionState = $this->executionState($this->responseData($response));
    $this->assertNull($executionState['next_run']);
    $this->assertNull($executionState['next_run_formatted']);

    $problem = $executionState['next_run_problem'];
    $this->assertIsArray($problem);
    $this->assertSame('invalid_expression', $problem['code']);
    $message = $problem['message'];
    $this->assertIsString($message);
    $this->assertStringContainsString('not a cron expression', $message);
  }

  /**
   * Every named simple interval maps to the documented number of seconds.
   *
   * @param string $interval
   *   The interval key stored in the schedule.
   * @param int $seconds
   *   The expected number of seconds the controller adds to last_run.
   */
  #[DataProvider('simpleIntervalProvider')]
  public function testHistorySimpleIntervalsMapToSeconds(string $interval, int $seconds): void {
    $entity = $this->mockEntity([
      'id' => 'wf__n',
      'event_type' => 'cron.run',
      'conditions' => ['cron_schedule' => ['mode' => 'simple', 'interval' => $interval]],
    ]);
    $this->storage->load('wf__n')->willReturn($entity->reveal());
    $this->cronStateService->getState('wf__n')->willReturn([
      'last_run' => 1000,
      'run_count' => 0,
      'history' => [],
    ]);

    $executionState = $this->executionState($this->responseData($this->controller->history('wf__n')));
    $this->assertSame(1000 + $seconds, $executionState['next_run']);
  }

  /**
   * Provides the named interval -> seconds mapping the controller declares.
   *
   * @return array<string, array{string, int}>
   *   Test cases keyed by interval name.
   */
  public static function simpleIntervalProvider(): array {
    return [
      'every_minute' => ['every_minute', 60],
      'every_5_minutes' => ['every_5_minutes', 300],
      'every_15_minutes' => ['every_15_minutes', 900],
      'every_30_minutes' => ['every_30_minutes', 1800],
      'every_hour' => ['every_hour', 3600],
      'every_2_hours' => ['every_2_hours', 7200],
      'every_6_hours' => ['every_6_hours', 21600],
      'every_12_hours' => ['every_12_hours', 43200],
      'daily' => ['daily', 86400],
      'weekly' => ['weekly', 604800],
    ];
  }

  /**
   * A "custom" interval reads its seconds from custom_interval.
   */
  public function testHistoryCustomIntervalUsesCustomIntervalValue(): void {
    $entity = $this->mockEntity([
      'id' => 'wf__n',
      'event_type' => 'cron.run',
      'conditions' => [
        'cron_schedule' => [
          'mode' => 'simple',
          'interval' => 'custom',
          'custom_interval' => 120,
        ],
      ],
    ]);
    $this->storage->load('wf__n')->willReturn($entity->reveal());
    $this->cronStateService->getState('wf__n')->willReturn([
      'last_run' => 1000,
      'run_count' => 0,
      'history' => [],
    ]);

    $executionState = $this->executionState($this->responseData($this->controller->history('wf__n')));
    $this->assertSame(1120, $executionState['next_run']);
  }

  /**
   * An unrecognized interval that is numeric is used directly as seconds.
   */
  public function testHistoryNumericUnknownIntervalUsedDirectly(): void {
    $entity = $this->mockEntity([
      'id' => 'wf__n',
      'event_type' => 'cron.run',
      'conditions' => ['cron_schedule' => ['mode' => 'simple', 'interval' => '99']],
    ]);
    $this->storage->load('wf__n')->willReturn($entity->reveal());
    $this->cronStateService->getState('wf__n')->willReturn([
      'last_run' => 1000,
      'run_count' => 0,
      'history' => [],
    ]);

    $executionState = $this->executionState($this->responseData($this->controller->history('wf__n')));
    $this->assertSame(1099, $executionState['next_run']);
  }

  /**
   * A non-numeric, unrecognized interval is no interval: every cron pass.
   *
   * This fell back to every_hour's 3600 and reported next_run 4600, while
   * CronScheduleMatcher reads the same key as no throttle and fires the
   * trigger on every pass (its testGetIntervalUnknownKeyMeansNoThrottle). The
   * endpoint now resolves the interval by the matcher's rule.
   *
   * spec-registry: CRON-2
   */
  public function testHistoryNonNumericUnknownIntervalIsNoInterval(): void {
    $executionState = $this->historyForSchedule(
      ['mode' => 'simple', 'interval' => 'not_a_real_interval'],
      1000,
    );

    $this->assertNull($executionState['next_run']);
    $this->assertNull($executionState['next_run_formatted']);
    $problem = $executionState['next_run_problem'];
    $this->assertIsArray($problem);
    $this->assertSame('no_interval', $problem['code']);
    $message = $problem['message'];
    $this->assertIsString($message);
    $this->assertStringContainsString('not_a_real_interval', $message);
  }

  /**
   * A schedule with no interval stored reports no_interval, not every_hour.
   *
   * The case the drift was found on: only max_executions stored. The matcher
   * reads the missing interval as 0 and fires on every pass; the endpoint
   * read it as "every_hour" and reported last_run + 3600. Asserted for a
   * never-run trigger too, which used to report "now".
   *
   * spec-registry: CRON-2
   */
  public function testHistoryScheduleWithoutIntervalReportsNoInterval(): void {
    foreach ([1000, 0] as $lastRun) {
      $executionState = $this->historyForSchedule(['max_executions' => 5], $lastRun);

      $this->assertNull($executionState['next_run'], "last_run $lastRun");
      $problem = $executionState['next_run_problem'];
      $this->assertIsArray($problem);
      $this->assertSame('no_interval', $problem['code']);
      $message = $problem['message'];
      $this->assertIsString($message);
      $this->assertStringContainsString('every Drupal cron pass', $message);
      $this->assertSame(5, $executionState['max_executions']);
    }
  }

  /**
   * Zero seconds, an empty string and a zero custom interval are no interval.
   *
   * Every value the matcher resolves to 0 must read the same on the endpoint,
   * including the "" the trigger form saves for "Every cron pass".
   *
   * @param array<string, mixed> $schedule
   *   The stored schedule.
   */
  #[DataProvider('zeroIntervalProvider')]
  public function testHistoryZeroIntervalReportsNoInterval(array $schedule): void {
    $executionState = $this->historyForSchedule($schedule, 1000);

    $this->assertNull($executionState['next_run']);
    $problem = $executionState['next_run_problem'];
    $this->assertIsArray($problem);
    $this->assertSame('no_interval', $problem['code']);
  }

  /**
   * Stored schedules whose interval resolves to no interval.
   *
   * @return array<string, array{array<string, mixed>}>
   *   Test cases keyed by description.
   */
  public static function zeroIntervalProvider(): array {
    return [
      'empty string' => [['mode' => 'simple', 'interval' => '']],
      'zero seconds' => [['mode' => 'simple', 'interval' => '0']],
      'custom zero' => [['mode' => 'simple', 'interval' => 'custom', 'custom_interval' => 0]],
    ];
  }

  /**
   * Runs history() for a cron trigger with the given schedule and last run.
   *
   * @param array<string, mixed> $schedule
   *   The stored cron_schedule.
   * @param int $lastRun
   *   The last run timestamp the state service reports.
   *
   * @return array<mixed, mixed>
   *   The execution_state payload.
   */
  private function historyForSchedule(array $schedule, int $lastRun): array {
    $entity = $this->mockEntity([
      'id' => 'wf__n',
      'event_type' => 'cron.run',
      'conditions' => ['cron_schedule' => $schedule],
    ]);
    $this->storage->load('wf__n')->willReturn($entity->reveal());
    $this->cronStateService->getState('wf__n')->willReturn([
      'last_run' => $lastRun,
      'run_count' => 0,
      'history' => [],
    ]);

    $response = $this->controller->history('wf__n');
    $this->assertSame(200, $response->getStatusCode());

    return $this->executionState($this->responseData($response));
  }

  /**
   * Unknown id on the history endpoint raises the documented 404.
   */
  public function testHistoryUnknownIdThrows404(): void {
    $this->storage->load('missing')->willReturn(NULL);

    $this->expectException(NotFoundHttpException::class);
    $this->controller->history('missing');
  }

  // -------------------------------------------------------------------
  // resetState().
  // -------------------------------------------------------------------

  /**
   * Resetting a non-cron trigger is a 400 error envelope.
   */
  public function testResetStateNonCronTriggerIs400(): void {
    $entity = $this->mockEntity(['id' => 'wf__n', 'event_type' => 'entity.insert']);
    $this->storage->load('wf__n')->willReturn($entity->reveal());

    $response = $this->controller->resetState('wf__n');

    $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    $data = $this->json($response);
    $this->assertSame('State reset is only available for cron triggers', $data['error']);
    $this->assertSame(TriggerErrorCode::NOT_A_CRON_TRIGGER, $data['error_code']);
  }

  /**
   * Resetting with no cron state service configured is a 503.
   */
  public function testResetStateNoCronStateServiceIs503(): void {
    $controller = new TriggerConfigApiController(
      $this->eventTypeManager->reveal(),
      $this->schemaBuilder->reveal(),
      NULL,
    );
    $entity = $this->mockEntity(['id' => 'wf__n', 'event_type' => 'cron.run']);
    $this->storage->load('wf__n')->willReturn($entity->reveal());

    $response = $controller->resetState('wf__n');

    $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
    $data = $this->json($response);
    $this->assertSame(TriggerErrorCode::CRON_STATE_UNAVAILABLE, $data['error_code']);
  }

  /**
   * A reset on an already-enabled trigger does not re-save the entity.
   */
  public function testResetStateEnabledTriggerDoesNotResave(): void {
    $entity = $this->mockEntity(['id' => 'wf__n', 'event_type' => 'cron.run', 'status' => TRUE]);
    $this->storage->load('wf__n')->willReturn($entity->reveal());
    $this->cronStateService->resetState('wf__n')->shouldBeCalledOnce();
    $entity->set(Argument::any(), Argument::any())->shouldNotBeCalled();
    $entity->save()->shouldNotBeCalled();

    $response = $this->controller->resetState('wf__n');

    $this->assertSame(200, $response->getStatusCode());
    $data = $this->json($response)['data'];
    $this->assertSame(['trigger_id' => 'wf__n', 'status' => 'enabled'], $data);
  }

  /**
   * A reset on a disabled trigger re-enables and saves it.
   */
  public function testResetStateDisabledTriggerIsReEnabledAndSaved(): void {
    $entity = $this->mockEntity(['id' => 'wf__n', 'event_type' => 'cron.run', 'status' => FALSE]);
    $this->storage->load('wf__n')->willReturn($entity->reveal());
    $this->cronStateService->resetState('wf__n')->shouldBeCalledOnce();
    $entity->set('status', TRUE)->willReturn($entity->reveal())->shouldBeCalledOnce();
    $entity->save()->shouldBeCalledOnce();

    $response = $this->controller->resetState('wf__n');

    $data = $this->json($response)['data'];
    $this->assertSame(['trigger_id' => 'wf__n', 'status' => 'enabled'], $data);
  }

  /**
   * Unknown id on the reset endpoint raises the documented 404.
   */
  public function testResetStateUnknownIdThrows404(): void {
    $this->storage->load('missing')->willReturn(NULL);

    $this->expectException(NotFoundHttpException::class);
    $this->controller->resetState('missing');
  }

}
