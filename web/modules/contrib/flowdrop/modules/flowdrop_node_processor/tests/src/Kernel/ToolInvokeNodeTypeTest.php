<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the `tool_invoke` node type against its processor schema.
 *
 * The node type had no conformance test at all while its shipped config was
 * hand-edited port by port, and it drifted: `skipped` shipped in 2.3.0-alpha2
 * with no `outputs` entry and nobody noticed. That one was harmless by luck —
 * a missing entry resolves to exposed, which is what `skipped` wanted — but
 * the same silence covers the cases that are not harmless. An output the node
 * type omits cannot be wired downstream, and an exposure flag that disagrees
 * with the plugin's form-time suggestion regenerates as the wrong default.
 *
 * Both halves are checked here so the next hand-edit fails a test instead of
 * a canvas.
 *
 * Covers spec-registry: RT-TOOL-10
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
class ToolInvokeNodeTypeTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_node_processor',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('flowdrop_node_type');
    $this->installConfig(['flowdrop_node_processor']);
  }

  /**
   * Installing the module makes the node placeable.
   */
  public function testNodeTypeIsInstalledAndEnabled(): void {
    $nodeType = $this->nodeType();

    $this->assertTrue($nodeType->status(), 'A disabled node type is not offered in the editor.');
    $this->assertSame(
      'flowdrop_node_processor:tool_invoke',
      $nodeType->getExecutorPlugin(),
      'The node type must point at the processor that implements it.',
    );
  }

  /**
   * The declared outputs match the processor's output schema.
   *
   * The check `skipped` needed and did not have: an output the plugin emits
   * but the node type omits cannot be connected to anything downstream.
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
   * `x-exposed-by-default` is what `NodeTypeGenerator` and the node type form
   * seed a freshly generated entity from — so a port the shipped config hides
   * while the plugin stays silent regenerates as exposed. That is the drift
   * the `tool_artifacts` and `executed` post_update hooks exist to repair on
   * upgraded sites; this keeps a new port from opening it again.
   */
  public function testHiddenOutputsAgreeAcrossSchemaAndConfig(): void {
    $outputs = $this->nodeType()->getOutputs();

    foreach ($this->outputProperties() as $name => $definition) {
      $this->assertArrayHasKey($name, $outputs);
      // Absent on either side means exposed — that IS the default both
      // `filterOutputSchema()` and the form seeder resolve to.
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
   * The loop-control port is exposed, its diagnostic companion is not.
   *
   * Pins the split RT-TOOL-10 rests on: `executed_any` is the port a Boolean
   * Gateway wires, so it must be on the canvas without the author hunting for
   * it, while the `executed` id list is diagnostic and stays hidden like
   * `skipped`'s neighbours.
   */
  public function testExecutedPortsShipWithTheirIntendedExposure(): void {
    $outputs = $this->nodeType()->getOutputs();

    $this->assertTrue($outputs['executed_any']['exposed'] ?? FALSE);
    $this->assertTrue($outputs['executed_any']['exposed_by_default'] ?? TRUE,
      'Loop control wires executed_any, so it must be visible by default.');

    $this->assertTrue($outputs['executed']['exposed'] ?? FALSE,
      'The id list must stay connectable once an author reveals it.');
    $this->assertFalse($outputs['executed']['exposed_by_default'] ?? TRUE,
      'The id list is diagnostic and ships hidden.');
  }

  /**
   * The processor's declared output properties.
   *
   * @return array<string, array<mixed, mixed>>
   *   The output schema properties, keyed by port name.
   */
  private function outputProperties(): array {
    $processor = $this->container->get('flowdrop.node_processor_plugin_manager')
      ->createInstance('flowdrop_node_processor:tool_invoke');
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
   *   The tool_invoke node type.
   */
  private function nodeType(): FlowDropNodeTypeInterface {
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')->load('tool_invoke');
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $entity,
      'The tool_invoke node type must ship in config/install.');
    return $entity;
  }

}
