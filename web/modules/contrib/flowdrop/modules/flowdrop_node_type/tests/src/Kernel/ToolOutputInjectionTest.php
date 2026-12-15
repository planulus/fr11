<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_type\Kernel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop_node_type\Controller\Api\NodesController;

/**
 * Pins the reserved `tool` output port injected on tool-exposed node types.
 *
 * A node type opts into being callable as a tool via its `tool_exposed`
 * boolean; only then does the resolver inject a reserved `tool` output port
 * into its API metadata, letting the node be wired to tool-aware consumers
 * (directly or through a ToolBox). Node types that are not tool-exposed must
 * not get the port. Like the other opt-in reserved ports, it ships hidden by
 * default (RESERVED_PORT_EXPOSURE_DEFAULTS['tool'] is FALSE) unless the node
 * type overrides that.
 *
 * Covers spec-registry: SCH-13 (reserved tool output injection).
 * Covers spec-registry: SCH-15 (divergent-only exposure flag emission).
 *
 * @group flowdrop_node_type
 */
#[Group('flowdrop_node_type')]
#[RunTestsInSeparateProcesses]
#[CoversClass(\Drupal\flowdrop_node_type\Service\NodeMetadataResolver::class)]
class ToolOutputInjectionTest extends KernelTestBase {

  use FlowDropArrayAssertionsTrait;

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
    $this->installEntitySchema('flowdrop_node_category');
    $this->installEntitySchema('flowdrop_node_type');
  }

  /**
   * Creates a node type and returns its API metadata output ports.
   *
   * @param string $id
   *   The node type ID.
   * @param array<string, mixed> $values
   *   Extra node type entity values.
   *
   * @return array<int, array<string, mixed>>
   *   The output port arrays from the metadata response.
   */
  private function outputPortsFor(string $id, array $values = []): array {
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create($values + [
        'id' => $id,
        'label' => ucfirst($id),
        'enabled' => TRUE,
        'executor_plugin' => 'flowdrop_node_processor:nop',
      ])->save();

    $controller = NodesController::create($this->container);
    $response = $controller->getNodeMetadata($id);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

    $payload = $this->getJsonArray($response);
    return $this->assertArrayPathList($payload, 'data.metadata.outputs');
  }

  /**
   * Filters ports down to those with the reserved tool id.
   *
   * @param array<int, array<string, mixed>> $ports
   *   The output port arrays.
   *
   * @return array<int, array<string, mixed>>
   *   The tool ports.
   */
  private function toolPorts(array $ports): array {
    return array_values(array_filter(
      $ports,
      static fn (array $port): bool => ($port['id'] ?? '') === ReservedName::PORT_TOOL,
    ));
  }

  /**
   * A tool-exposed node type gets the tool output port, shipped not-exposed.
   *
   * Covers spec-registry: SCH-13 (injected tool output, order 110).
   * Covers spec-registry: SCH-15 (tool defaults hidden, flag emitted).
   */
  public function testToolPortInjectedForToolExposedNode(): void {
    $ports = $this->outputPortsFor('procTool', ['tool_exposed' => TRUE]);
    $toolPorts = $this->toolPorts($ports);

    $this->assertCount(1, $toolPorts, (string) json_encode($ports));
    $this->assertSame('output', $toolPorts[0]['type']);
    $this->assertSame('tool', $toolPorts[0]['dataType']);
    $this->assertSame(110, $toolPorts[0]['displayOrder'],
      'The injected tool output carries x-port-order 110, between trigger (100) and error (120).');
    $this->assertFalse($toolPorts[0]['exposedByDefault'],
      'The tool port must ship hidden until the author opts in.');
  }

  /**
   * A node type that is not tool-exposed does not get the tool port.
   *
   * Covers spec-registry: SCH-13 (injected iff isToolExposed()).
   */
  public function testToolPortNotInjectedWhenNotToolExposed(): void {
    $ports = $this->outputPortsFor('procNoTool');

    $this->assertSame([], $this->toolPorts($ports), (string) json_encode($ports));
  }

  /**
   * A node type can flip the tool port to exposed by default.
   *
   * The default is hidden, but `reserved_port_exposure['tool'] = TRUE`
   * overrides it — at which point the port serializes without the
   * exposedByDefault key (exposed is the lean default).
   *
   * Covers spec-registry: SCH-15 (no flag when override matches exposed).
   * Covers spec-registry: SCH-16 (node type overrides the defaults table).
   */
  public function testToolPortExposureOverridable(): void {
    $ports = $this->outputPortsFor('procToolExposed', [
      'tool_exposed' => TRUE,
      'reserved_port_exposure' => ['tool' => TRUE],
    ]);
    $toolPorts = $this->toolPorts($ports);

    $this->assertCount(1, $toolPorts);
    $this->assertArrayNotHasKey('exposedByDefault', $toolPorts[0],
      'When the node type exposes the tool port by default, the key is omitted.');
  }

}
