<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_stategraph\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the `state_storage` node type against its processor schema.
 *
 * `state_storage` shipped as a processor plugin from the start, with a config
 * table in the node guide and a billing in the module README, and no node type
 * entity in any release. The runtime half was live the whole time —
 * StateGraphOrchestrator injects `__data__` from GraphState unconditionally and
 * folds `state_update` back — but node config resolves from the node type plus
 * the plugin schema, so with no entity there was nothing to place and nothing
 * to configure. The documentation described a node nobody could add.
 *
 * Both halves are checked here: the entity exists and is enabled, and its
 * declared surface matches the plugin's, so the next hand-edit fails a test
 * rather than a canvas.
 *
 * Covers spec-registry: SG-3, EXPO-12
 *
 * @group flowdrop_stategraph
 */
#[Group('flowdrop_stategraph')]
class StateStorageNodeTypeTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'options',
    'text',
    'flowdrop_ui_components',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_job',
    'flowdrop_workflow',
    'flowdrop_pipeline',
    'flowdrop_orchestration',
    'flowdrop_runtime',
    'flowdrop_stategraph',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('flowdrop_node_type');
    $this->installConfig(['flowdrop_stategraph']);
  }

  /**
   * Installing the module makes the documented node placeable.
   */
  public function testNodeTypeIsInstalledAndEnabled(): void {
    $nodeType = $this->nodeType();

    $this->assertTrue($nodeType->status(), 'A disabled node type is not offered in the editor.');
    $this->assertSame(
      'flowdrop_stategraph:state_storage',
      $nodeType->getExecutorPlugin(),
      'The node type must point at the processor that implements it.',
    );
  }

  /**
   * The declared outputs match the processor's output schema.
   *
   * An output the plugin emits but the node type omits cannot be connected to
   * anything downstream, and an output the node type invents has nothing
   * producing it.
   */
  public function testOutputsMatchTheProcessorSchema(): void {
    $fromCode = array_keys($this->outputProperties());
    $fromConfig = array_keys($this->nodeType()->getOutputs());
    sort($fromCode);
    sort($fromConfig);

    $this->assertSame($fromCode, $fromConfig,
      'An output missing from the node type cannot be connected to anything downstream.');
  }

  /**
   * A hidden-by-default output says so on BOTH sides.
   *
   * Exposure resolves from config only, but the plugin schema's
   * `x-exposed-by-default` is what the node type form and generator seed a
   * freshly generated entity from — so a port the shipped config hides while
   * the plugin stays silent regenerates as exposed.
   */
  public function testHiddenOutputsAgreeAcrossSchemaAndConfig(): void {
    $outputs = $this->nodeType()->getOutputs();

    foreach ($this->outputProperties() as $name => $definition) {
      $this->assertArrayHasKey($name, $outputs);
      // Absent on either side means exposed — that IS the default both
      // filterOutputSchema() and the form seeder resolve to.
      $suggested = $definition['x-exposed-by-default'] ?? TRUE;
      $shipped = $outputs[$name]['exposed_by_default'] ?? TRUE;
      $this->assertSame($suggested, $shipped, sprintf(
        'The `%s` output is %s in the plugin schema but %s in shipped config.',
        $name,
        $suggested ? 'exposed by default' : 'hidden by default',
        $shipped ? 'exposed by default' : 'hidden by default',
      ));
    }
  }

  /**
   * The four documented ports are on the canvas; the engine channel is not.
   *
   * `value`/`key`/`operation`/`exists` are the Output Ports table in the node
   * guide, so they have to be visible without the author hunting for them.
   * `state_update` is read straight off the raw output by the orchestrator
   * (ReservedName::CONTROL_OUTPUTS), so hiding it costs nothing and keeps an
   * engine channel off the canvas — the same split ForEach ships.
   */
  public function testDocumentedPortsShipVisibleAndTheEngineChannelDoesNot(): void {
    $outputs = $this->nodeType()->getOutputs();

    foreach (['value', 'key', 'operation', 'exists'] as $port) {
      $this->assertTrue($outputs[$port]['exposed'] ?? FALSE, "`$port` must be connectable.");
      $this->assertTrue($outputs[$port]['exposed_by_default'] ?? TRUE,
        "`$port` is documented as an output port and must be visible by default.");
    }

    $this->assertTrue($outputs['state_update']['exposed'] ?? FALSE,
      'The channel must stay connectable once an author reveals it.');
    $this->assertFalse($outputs['state_update']['exposed_by_default'] ?? TRUE,
      'The engine channel ships hidden.');
  }

  /**
   * The injected state parameter is neither configurable nor connectable.
   *
   * `__data__` is filled by the orchestrator from GraphState (SG-2). Offering
   * it as a form field or a port would invite an author to override the state
   * the node is supposed to be reading.
   */
  public function testInjectedStateParameterIsNotAuthorFacing(): void {
    $parameters = $this->nodeType()->getParameters();

    $this->assertArrayHasKey('__data__', $parameters);
    $this->assertFalse($parameters['__data__']['configurable'] ?? TRUE);
    $this->assertFalse($parameters['__data__']['connectable'] ?? TRUE);
  }

  /**
   * The operation parameter ships required, with a read-only default.
   *
   * The processor's match falls through to `get` for anything unrecognized, so
   * the shipped default has to be the harmless one: a node dropped on a canvas
   * and left unconfigured reads state, it does not write it.
   */
  public function testOperationShipsRequiredAndDefaultsToRead(): void {
    $operation = $this->nodeType()->getParameters()['operation'] ?? [];

    $this->assertIsArray($operation);
    $this->assertTrue($operation['required'] ?? FALSE);
    $this->assertTrue($operation['configurable'] ?? FALSE);
    $this->assertSame('get', $operation['default'] ?? NULL);
  }

  /**
   * The processor's declared output properties.
   *
   * @return array<string, array<mixed, mixed>>
   *   The output schema properties, keyed by port name.
   */
  private function outputProperties(): array {
    $processor = $this->container->get('flowdrop.node_processor_plugin_manager')
      ->createInstance('flowdrop_stategraph:state_storage');
    $properties = $processor->getOutputSchema()['properties'] ?? [];
    $this->assertIsArray($properties);

    $typed = [];
    foreach ($properties as $name => $definition) {
      $this->assertIsString($name);
      $this->assertIsArray($definition);
      $typed[$name] = $definition;
    }
    return $typed;
  }

  /**
   * Loads the installed node type.
   *
   * @return \Drupal\flowdrop_node_type\FlowDropNodeTypeInterface
   *   The state_storage node type.
   */
  private function nodeType(): FlowDropNodeTypeInterface {
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')->load('state_storage');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $entity,
      'The state_storage node type must ship in config/install.');
    return $entity;
  }

}
