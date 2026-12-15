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
 * Pins the reserved `error` output port injected on executable node types.
 *
 * Every executable node type gets an `error` output port injected into its API
 * metadata, so an author can reveal it and wire an error path. It ships NOT
 * exposed (`exposedByDefault: false`) — hidden on the canvas until opted into.
 * Non-executable node types (NonExecutableNodeProcessorInterface, e.g. Note)
 * never fail, so they must not get it.
 *
 * Covers spec-registry: SCH-14 (reserved error output injection).
 * Covers spec-registry: SCH-15 (divergent-only exposure flag emission).
 *
 * @group flowdrop_node_type
 */
#[Group('flowdrop_node_type')]
#[RunTestsInSeparateProcesses]
#[CoversClass(\Drupal\flowdrop_node_type\Service\NodeMetadataResolver::class)]
class ErrorPortInjectionTest extends KernelTestBase {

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
   * @param string $executorPlugin
   *   The executor plugin ID.
   *
   * @return list<array<string, mixed>>
   *   The output port arrays from the metadata response.
   */
  private function outputPortsFor(string $id, string $executorPlugin): array {
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create([
        'id' => $id,
        'label' => ucfirst($id),
        'enabled' => TRUE,
        'executor_plugin' => $executorPlugin,
      ])->save();

    $controller = NodesController::create($this->container);
    $response = $controller->getNodeMetadata($id);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

    $payload = $this->getJsonArray($response);
    return $this->assertArrayPathList($payload, 'data.metadata.outputs');
  }

  /**
   * Filters ports down to those with the reserved error id.
   *
   * @param list<array<string, mixed>> $ports
   *   The output port arrays.
   *
   * @return list<array<string, mixed>>
   *   The error ports.
   */
  private function errorPorts(array $ports): array {
    return array_values(array_filter(
      $ports,
      static fn (array $port): bool => ($port['id'] ?? '') === ReservedName::PORT_ERROR,
    ));
  }

  /**
   * An executable node type gets the error output port, shipped not-exposed.
   *
   * Covers spec-registry: SCH-14 (injected error output, order 120, hidden).
   * Covers spec-registry: SCH-15 (error defaults hidden, flag emitted).
   */
  public function testErrorPortInjectedForExecutableNode(): void {
    $ports = $this->outputPortsFor('proc', 'flowdrop_node_processor:nop');
    $errorPorts = $this->errorPorts($ports);

    $this->assertCount(1, $errorPorts, (string) json_encode($ports));
    $this->assertSame('output', $errorPorts[0]['type']);
    $this->assertSame('error', $errorPorts[0]['dataType'],
      'The port declares the `error` lane, whose shape declares the payload '
      . 'fields — see self::testErrorPortWearsTheErrorLane().');
    $this->assertSame(120, $errorPorts[0]['displayOrder'],
      'The injected error output carries x-port-order 120, after the trigger and tool ports.');
    $this->assertFalse($errorPorts[0]['exposedByDefault'],
      'The error port must ship hidden until the author opts in.');
  }

  /**
   * The port declares the `error` lane, and stays wireable where it was.
   *
   * The declaration is `x-data-type: error` alongside `type: object`: the JSON
   * Schema type still says what the value IS (and is what the launch boundary
   * reads), while the lane says which named payload it is. Two things follow,
   * and both are the point of the shape:
   *
   * - the editor can badge and colour a failure path as a failure path;
   * - the four fields are declared by the shape rather than by the port's
   *   description sentence.
   *
   * And nothing an author could draw stops working: the derived widening means
   * an `error` output still wires into the `json` and `mixed` inputs it always
   * could, which is the property that let this ship without a deprecation.
   *
   * Covers spec-registry: SCH-42 (a shipped non-primitive lane has a shape).
   * Covers spec-registry: SCH-43 (derived one-way widening preserves wiring).
   */
  public function testErrorPortWearsTheErrorLane(): void {
    $ports = $this->outputPortsFor('shaped', 'flowdrop_node_processor:nop');
    $errorPorts = $this->errorPorts($ports);

    $this->assertCount(1, $errorPorts, (string) json_encode($ports));
    $this->assertSame('error', $errorPorts[0]['dataType']);
    $description = $errorPorts[0]['description'] ?? '';
    $this->assertIsString($description);
    $this->assertStringNotContainsString(
      'retryable',
      $description,
      'The payload fields moved into the shape; the description keeps a '
      . 'sentence for humans and stops being the only place the fields exist.',
    );
  }

  /**
   * A node type can flip the error port to exposed by default.
   *
   * The default is hidden, but `reserved_port_exposure['error'] = TRUE`
   * overrides it — at which point the port serializes without the
   * exposedByDefault key (exposed is the lean default). Also exercises the
   * reserved_port_exposure config schema under strict kernel validation.
   *
   * Covers spec-registry: SCH-15 (no flag when override matches exposed).
   * Covers spec-registry: SCH-16 (node type overrides the defaults table).
   */
  public function testErrorPortExposureOverridable(): void {
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create([
        'id' => 'procErrExposed',
        'label' => 'Proc',
        'enabled' => TRUE,
        'executor_plugin' => 'flowdrop_node_processor:nop',
        'reserved_port_exposure' => ['error' => TRUE],
      ])->save();

    $controller = NodesController::create($this->container);
    $response = $controller->getNodeMetadata('procErrExposed');
    $payload = $this->getJsonArray($response);
    $errorPorts = $this->errorPorts($this->assertArrayPathList($payload, 'data.metadata.outputs'));

    $this->assertCount(1, $errorPorts);
    $this->assertArrayNotHasKey('exposedByDefault', $errorPorts[0],
      'When the node type exposes the error port by default, the key is omitted.');
  }

  /**
   * A non-executable node type (Note) does not get the error port.
   *
   * Covers spec-registry: SCH-14 (no error output on NonExecutable nodes).
   */
  public function testErrorPortNotInjectedForNonExecutableNode(): void {
    $ports = $this->outputPortsFor('noteType', 'flowdrop_node_processor:note');

    $this->assertSame([], $this->errorPorts($ports), (string) json_encode($ports));
  }

  /**
   * Ordinary exposed ports omit exposedByDefault (lean payload, default TRUE).
   *
   * The trigger output ships exposed by default, so it too omits the key; only
   * the error port (and the opt-in tool/combined ports, absent here) ship
   * hidden. See FlowDropNodeType::RESERVED_PORT_EXPOSURE_DEFAULTS.
   *
   * Covers spec-registry: SCH-15 (default-exposed ports omit the flag).
   */
  public function testExposedPortsOmitTheExposedByDefaultKey(): void {
    $ports = $this->outputPortsFor('proc2', 'flowdrop_node_processor:nop');

    foreach ($ports as $port) {
      if (($port['id'] ?? '') === ReservedName::PORT_ERROR) {
        continue;
      }
      $this->assertArrayNotHasKey('exposedByDefault', $port,
        'A default-exposed port must not serialize the key: ' . json_encode($port));
    }
  }

}
