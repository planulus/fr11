<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_trigger\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\Constants\WhenMissing;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface;
use Drupal\flowdrop_workflow\Service\WorkflowValidatorInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\flowdrop_workflow_executor\Exception\InvalidLaunchInputException;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A trigger that did not fire skips itself; its event arrives on `event`.
 *
 * A workflow with an insert trigger and an update trigger, each leading to a
 * logger by a trigger edge, and one logger standing alone. Firing the update
 * delivers its event on the update trigger's `event` input only; the insert
 * trigger has nothing to resolve there and skips itself with its branch,
 * with no filter naming the trigger that fired.
 *
 * Covers spec-registry: SCH-47
 * Covers spec-registry: CFG-21
 *
 * @group flowdrop_trigger
 */
#[Group('flowdrop_trigger')]
#[RunTestsInSeparateProcesses]
class TriggerEventInputTest extends WorkflowExecutionTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_trigger'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('flowdrop_trigger_config');
    $this->installConfig(['flowdrop_trigger']);
  }

  /**
   * Builds a trigger node definition.
   *
   * @param string $id
   *   The node id.
   * @param array<string, mixed> $config
   *   Extra instance config.
   *
   * @return array<string, mixed>
   *   The node definition.
   */
  private function triggerNode(string $id, array $config = []): array {
    return $this->node($id, 'trigger', $config + ['variant' => 'start'], [
      'name' => 'Trigger',
      'category' => 'inputs',
      'type' => 'terminal',
    ]);
  }

  /**
   * The two-trigger workflow, saved.
   *
   * @param array<string, mixed> $updateTriggerConfig
   *   Extra instance config for the update trigger.
   *
   * @return \Drupal\flowdrop_workflow\WorkflowDefinitionInterface
   *   The workflow.
   */
  private function twoTriggerWorkflow(array $updateTriggerConfig = []): WorkflowDefinitionInterface {
    return $this->createWorkflow('two_triggers', [
      $this->triggerNode('on_insert'),
      $this->triggerNode('on_update', $updateTriggerConfig),
      $this->loggerNode('after_insert', 'inserted'),
      $this->loggerNode('after_update', 'updated'),
      $this->loggerNode('standalone', 'always'),
    ], [
      $this->edge('on_insert', ReservedName::PORT_TRIGGER, 'after_insert', ReservedName::PORT_TRIGGER),
      $this->edge('on_update', ReservedName::PORT_TRIGGER, 'after_update', ReservedName::PORT_TRIGGER),
    ], ['type' => OrchestratorHelperInterface::SYNCHRONOUS_PIPELINE]);
  }

  /**
   * The trigger config of the update trigger.
   */
  private function updateTriggerConfig(): FlowDropTriggerConfigInterface {
    /** @var \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface $config */
    $config = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_trigger_config')
      ->create([
        'id' => 'two_triggers__on_update',
        'label' => 'On update',
        'workflow_id' => 'two_triggers',
        'node_id' => 'on_update',
        'event_type' => 'entity.update',
        'orchestrator_settings' => [
          'type' => OrchestratorHelperInterface::SYNCHRONOUS_PIPELINE,
          'pipeline_mode' => 'new',
        ],
      ]);
    $config->save();
    return $config;
  }

  /**
   * Runs an orchestration request and returns its pipeline.
   */
  private function orchestrate(OrchestrationRequest $request): FlowDropPipelineRuntimeInterface {
    $response = $this->container->get('flowdrop_runtime.synchronous_pipeline_orchestrator')->orchestrate($request);
    $pipelineId = $response->getMetadata()['pipeline_id'] ?? NULL;
    $this->assertIsScalar($pipelineId);
    return $this->loadPipeline((string) $pipelineId);
  }

  /**
   * Fires the update trigger for a user and returns the run's pipeline.
   */
  private function fireUpdate(WorkflowDefinitionInterface $workflow): FlowDropPipelineRuntimeInterface {
    $user = User::create(['name' => 'ada']);
    $user->save();
    $builder = $this->container->get('flowdrop_trigger.request_builder');
    return $this->orchestrate($builder->buildEntityRequest(
      $this->updateTriggerConfig(),
      $workflow,
      'entity.update',
      $user,
      ['uid' => $user->id(), 'name' => 'ada'],
      NULL,
    ));
  }

  /**
   * Firing one trigger skips the other and its branch; nothing filters.
   */
  public function testFiringOneTriggerSkipsTheOther(): void {
    $pipeline = $this->fireUpdate($this->twoTriggerWorkflow());
    $trail = $this->jobTrail($pipeline);

    $this->assertSame('completed', $pipeline->getStatus(), $trail);
    $this->assertSame('completed', $this->jobStatusForNode($pipeline, 'on_update'), $trail);
    $this->assertSame('completed', $this->jobStatusForNode($pipeline, 'after_update'), $trail);
    $this->assertSame('completed', $this->jobStatusForNode($pipeline, 'standalone'), $trail);
    $this->assertSame('skipped', $this->jobStatusForNode($pipeline, 'on_insert'), $trail);
    $this->assertSame('skipped', $this->jobStatusForNode($pipeline, 'after_insert'), $trail);

    $data = $this->jobOutputForNode($pipeline, 'on_update')['data'] ?? NULL;
    $this->assertIsArray($data);
    $this->assertSame('entity.update', $data['event_type'] ?? NULL);
    $entity = $data['entity'] ?? NULL;
    $this->assertIsArray($entity);
    $this->assertSame('ada', $entity['name'] ?? NULL);

    foreach ($pipeline->getJobs() as $job) {
      if ($job->getNodeId() === 'on_insert') {
        $this->assertSame('input_missing', $job->getMetadataValue('skip_reason'));
        $this->assertSame(ReservedName::PORT_EVENT, $job->getMetadataValue('skip_parameter'));
      }
    }
  }

  /**
   * A run by hand, with no event, skips every trigger and runs the rest.
   */
  public function testRunWithoutEventSkipsEveryTrigger(): void {
    $workflow = $this->twoTriggerWorkflow();
    $result = $this->launchAndWait($workflow);
    $pipeline = $this->loadPipeline($result->pipelineId);
    $trail = $this->jobTrail($pipeline);

    $this->assertSame('completed', $result->status, $trail);
    foreach (['on_insert', 'on_update', 'after_insert', 'after_update'] as $nodeId) {
      $this->assertSame('skipped', $this->jobStatusForNode($pipeline, $nodeId), "{$nodeId}: {$trail}");
    }
    $this->assertSame('completed', $this->jobStatusForNode($pipeline, 'standalone'), $trail);
  }

  /**
   * A run queued before the upgrade (flat bag, nothing keyed) still fires.
   */
  public function testPreUpgradeFlatBagStillFiresItsTrigger(): void {
    $workflow = $this->twoTriggerWorkflow();
    $builder = $this->container->get('flowdrop_trigger.request_builder');
    $pipeline = $this->orchestrate(new OrchestrationRequest(
      workflowId: 'two_triggers',
      pipelineId: 'legacy_flat_bag',
      workflow: $builder->workflowToArray($workflow),
      initialData: [
        'event_type' => 'entity.update',
        'entity' => ['name' => 'ada'],
        'trigger_config_id' => 'two_triggers__on_update',
        'trigger_node_id' => 'on_update',
      ],
      options: [],
    ));
    $trail = $this->jobTrail($pipeline);

    $this->assertSame('completed', $this->jobStatusForNode($pipeline, 'on_update'), $trail);
    $this->assertSame('skipped', $this->jobStatusForNode($pipeline, 'on_insert'), $trail);
    $data = $this->jobOutputForNode($pipeline, 'on_update')['data'] ?? NULL;
    $this->assertIsArray($data);
    $this->assertSame(['name' => 'ada'], $data['entity'] ?? NULL);
  }

  /**
   * An instance setting cannot hide the event port (SCH-47).
   */
  public function testInstanceCannotHideTheEventPort(): void {
    $workflow = $this->twoTriggerWorkflow([
      ReservedName::PORTS => ['inputs' => [['id' => ReservedName::PORT_EVENT, 'exposed' => FALSE]]],
    ]);
    $pipeline = $this->fireUpdate($workflow);

    $this->assertSame('completed', $this->jobStatusForNode($pipeline, 'on_update'), $this->jobTrail($pipeline));
  }

  /**
   * An edge into a trigger's event input is refused (R16).
   *
   * Covers spec-registry: R16
   */
  public function testEdgeIntoEventInputIsRefused(): void {
    $nodes = [
      $this->loggerNode('source', 'x'),
      $this->triggerNode('on_update'),
    ];
    $edges = [$this->edge('source', 'message', 'on_update', ReservedName::PORT_EVENT)];

    $result = $this->container->get('flowdrop_workflow.validator')->validate($nodes, $edges, [], []);
    $codes = array_map(static fn($error): string => (string) $error->getCode(), $result->getErrors());
    $this->assertContains(WorkflowValidatorInterface::CODE_EDGE_EVENT_INPUT, $codes);
    foreach ($result->getErrors() as $error) {
      if ($error->getCode() === WorkflowValidatorInterface::CODE_EDGE_EVENT_INPUT) {
        $this->assertSame('edge.0', $error->getParameter());
      }
    }
  }

  /**
   * A caller cannot supply a reserved input through the launch door (MAN-27).
   *
   * Covers spec-registry: MAN-27
   */
  public function testLaunchRefusesReservedInput(): void {
    $workflow = $this->twoTriggerWorkflow();
    $this->expectException(InvalidLaunchInputException::class);
    $this->launchAndWait($workflow, [ReservedName::RESERVED_INPUT_EVENT_PREFIX . 'on_update' => ['ref' => 'user/1']]);
  }

  /**
   * The installed trigger node type declares the event input as SCH-47 says.
   */
  public function testTriggerNodeTypeDeclaresTheEventInput(): void {
    $nodeType = $this->container->get('entity_type.manager')->getStorage('flowdrop_node_type')->load('trigger');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $nodeType);
    $this->assertSame([
      'configurable' => FALSE,
      'connectable' => TRUE,
      'exposed_by_default' => TRUE,
      'required' => TRUE,
      WhenMissing::KEY => WhenMissing::SKIP,
    ], $nodeType->getParameters()[ReservedName::PORT_EVENT] ?? NULL);
  }

  /**
   * The update hook gives an existing trigger node type its event input.
   */
  public function testUpdateHookAddsTheEventInput(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_node_type');
    $nodeType = $storage->load('trigger');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $nodeType);
    $parameters = $nodeType->getParameters();
    unset($parameters[ReservedName::PORT_EVENT]);
    $nodeType->setParameters($parameters)->save();

    require_once dirname(__DIR__, 3) . '/flowdrop_trigger.post_update.php';
    flowdrop_trigger_post_update_trigger_event_input();

    $reloaded = $storage->loadUnchanged('trigger');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $reloaded);
    $event = $reloaded->getParameters()[ReservedName::PORT_EVENT] ?? NULL;
    $this->assertIsArray($event);
    $this->assertTrue($event['required']);
    $this->assertSame(WhenMissing::SKIP, $event[WhenMissing::KEY]);
    $this->assertSame($parameters['variant'] ?? NULL, $reloaded->getParameters()['variant'] ?? NULL, 'Other parameters are kept.');
  }

  /**
   * The update hook declares the payload ports hidden on a trigger type.
   */
  public function testUpdateHookDeclaresThePayloadPorts(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_node_type');
    $nodeType = $storage->load('trigger');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $nodeType);
    $outputs = $nodeType->getOutputs();
    unset($outputs['ref'], $outputs['actor']);
    $nodeType->setOutputs($outputs)->save();

    require_once dirname(__DIR__, 3) . '/flowdrop_trigger.post_update.php';
    flowdrop_trigger_post_update_trigger_payload_ports();

    $reloaded = $storage->loadUnchanged('trigger');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $reloaded);
    foreach (['ref', 'actor'] as $port) {
      $this->assertSame(['exposed' => TRUE, 'exposed_by_default' => FALSE], $reloaded->getOutputs()[$port] ?? NULL);
    }
    $this->assertArrayHasKey('data', $reloaded->getOutputs());
  }

  /**
   * A firing goes through the launcher's fire door (E2).
   *
   * The trigger executor starts the run, so the pipeline records that a
   * firing started it; the update trigger's `entity` port (revealed on this
   * instance) carries the serialized entity, and the insert trigger skips.
   *
   * Covers spec-registry: MAN-28
   */
  public function testFiredRunGoesThroughTheFireDoor(): void {
    $workflow = $this->twoTriggerWorkflow([
      ReservedName::PORTS => ['outputs' => [['id' => 'entity', 'exposed' => TRUE]]],
    ]);
    $config = $this->updateTriggerConfig();
    $user = User::create(['name' => 'ada']);
    $user->save();
    $entityData = $this->container->get('flowdrop.entity_serializer')->serialize($user);

    $this->container->get('flowdrop_trigger.executor')
      ->executeTrigger($config, 'entity.update', $user, $entityData, NULL);

    $pipelines = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline')
      ->loadByProperties(['workflow_id' => 'two_triggers']);
    $this->assertCount(1, $pipelines);
    $pipeline = reset($pipelines);
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    $trail = $this->jobTrail($pipeline);

    $this->assertSame('completed', $pipeline->getStatus(), $trail);
    $startedBy = $pipeline->getStartedBy();
    $this->assertSame('trigger', $startedBy['kind'] ?? NULL);
    $this->assertSame('two_triggers__on_update', $startedBy['trigger_config_id'] ?? NULL);
    $this->assertSame('on_update', $startedBy['trigger_node_id'] ?? NULL);
    $this->assertSame('entity.update', $startedBy['event'] ?? NULL);

    $this->assertSame('skipped', $this->jobStatusForNode($pipeline, 'on_insert'), $trail);
    $this->assertSame('completed', $this->jobStatusForNode($pipeline, 'after_update'), $trail);
    $this->assertSame($entityData, $this->jobOutputForNode($pipeline, 'on_update')['entity'] ?? NULL);
  }

  /**
   * A call records itself as the run's provenance.
   *
   * Covers spec-registry: MAN-28
   */
  public function testCallRecordsItsProvenance(): void {
    $result = $this->launchAndWait($this->twoTriggerWorkflow());
    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    $this->assertSame('call', $pipeline->getStartedBy()['kind'] ?? NULL);
  }

}
