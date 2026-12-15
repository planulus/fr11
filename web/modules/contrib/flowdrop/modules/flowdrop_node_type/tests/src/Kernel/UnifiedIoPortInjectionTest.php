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
 * Pins the reserved unified `input`/`output` ports on node types.
 *
 * A node type can opt in to a unified I/O surface: one json `input` port
 * accepting all inputs as a single object, and one json `output` port
 * emitting all outputs as one. Each is prepended to the port list iff the
 * entity flag (`unified_input_exposed` / `unified_output_exposed`) is set,
 * and its description enumerates the keys addressable through it —
 * connectable parameter keys for the input, exposed output keys for the
 * output — so the editor can show authors what the object carries.
 *
 * Covers spec-registry: SCH-17 (unified input port, connectable keys).
 * Covers spec-registry: SCH-18 (unified output port, exposed keys).
 *
 * @group flowdrop_node_type
 */
#[Group('flowdrop_node_type')]
#[RunTestsInSeparateProcesses]
#[CoversClass(\Drupal\flowdrop_node_type\Service\NodeMetadataResolver::class)]
class UnifiedIoPortInjectionTest extends KernelTestBase {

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
    'flowdrop_node_type_test',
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
   * Creates a node type on the exposure probe and returns its API metadata.
   *
   * The probe declares two parameters (visible_in, hidden_in) and two outputs
   * (visible_out, hidden_out), so entity config can vary which keys enumerate.
   *
   * @param string $id
   *   The node type ID.
   * @param array<string, mixed> $values
   *   Extra node type entity values.
   *
   * @return array<string, mixed>
   *   The metadata array from the API response.
   */
  private function metadataFor(string $id, array $values = []): array {
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create($values + [
        'id' => $id,
        'label' => ucfirst($id),
        'enabled' => TRUE,
        'executor_plugin' => 'flowdrop_node_type_test:exposure_probe',
      ])->save();

    $controller = NodesController::create($this->container);
    $response = $controller->getNodeMetadata($id);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

    $payload = $this->getJsonArray($response);
    return $this->assertArrayPathArray($payload, 'data.metadata');
  }

  /**
   * Filters ports down to those with the given reserved id.
   *
   * @param array<int, array<string, mixed>> $ports
   *   The port arrays.
   * @param string $portId
   *   The reserved port id to keep.
   *
   * @return array<int, array<string, mixed>>
   *   The matching ports.
   */
  private function portsWithId(array $ports, string $portId): array {
    return array_values(array_filter(
      $ports,
      static fn (array $port): bool => ($port['id'] ?? '') === $portId,
    ));
  }

  /**
   * Without the entity opt-in, no unified port exists on either side.
   *
   * Covers spec-registry: SCH-17 (input port iff isUnifiedInputExposed).
   * Covers spec-registry: SCH-18 (output port iff isUnifiedOutputExposed).
   */
  public function testNoUnifiedPortsWithoutOptIn(): void {
    $metadata = $this->metadataFor('plain', [
      'parameters' => ['visible_in' => ['connectable' => TRUE]],
    ]);

    $this->assertSame(
      [],
      $this->portsWithId($this->assertArrayPathList($metadata, 'inputs'), ReservedName::PORT_INPUT),
    );
    $this->assertSame(
      [],
      $this->portsWithId($this->assertArrayPathList($metadata, 'outputs'), ReservedName::PORT_OUTPUT),
    );
  }

  /**
   * The unified input port is prepended, json, listing connectable keys only.
   *
   * The hidden_in param is declared by the plugin but not entity-connectable,
   * so it must not enumerate. The port lands FIRST even though ordinary
   * ports and the injected trigger input exist, and it ships hidden by default
   * (RESERVED_PORT_EXPOSURE_DEFAULTS['input'] is FALSE), so the divergent
   * exposedByDefault: false is on the wire.
   *
   * Covers spec-registry: SCH-17 (prepended json port, connectable keys only).
   * Covers spec-registry: SCH-16 (reserved `input` defaults to hidden).
   * Covers spec-registry: SCH-8 (the unified ports bypass
   * transformSchemaToPorts: always dataType json, always displayOrder 0).
   */
  public function testUnifiedInputPortPrependedWithConnectableKeys(): void {
    $metadata = $this->metadataFor('unifiedIn', [
      'unified_input_exposed' => TRUE,
      'parameters' => [
        'visible_in' => ['connectable' => TRUE],
        'hidden_in' => ['connectable' => FALSE, 'configurable' => TRUE],
      ],
    ]);
    $inputs = $this->assertArrayPathList($metadata, 'inputs');

    $this->assertNotSame([], $inputs, (string) json_encode($metadata));
    $port = $inputs[0] ?? NULL;
    $this->assertIsArray($port);
    $this->assertSame(ReservedName::PORT_INPUT, $port['id'],
      'The unified input port is prepended before all other input ports.');
    $this->assertSame('input', $port['type']);
    $this->assertSame('json', $port['dataType']);
    $this->assertSame(
      'All inputs as JSON object. Available keys: visible_in',
      $port['description'],
    );
    $this->assertFalse($port['exposedByDefault']);
    // Constructed directly, not through transformSchemaToPorts: it carries no
    // x-port-order, so displayOrder is 0 and stays off the wire (SCH-27).
    $this->assertArrayNotHasKey('displayOrder', $port);
    // Exactly one unified port; never a duplicate.
    $this->assertCount(1, $this->portsWithId($inputs, ReservedName::PORT_INPUT));
  }

  /**
   * With no connectable parameters the description says so.
   *
   * Covers spec-registry: SCH-17 (fallback description when nothing
   * connectable).
   */
  public function testUnifiedInputPortFallbackDescription(): void {
    $metadata = $this->metadataFor('unifiedInEmpty', [
      'unified_input_exposed' => TRUE,
      'parameters' => ['visible_in' => ['configurable' => TRUE]],
    ]);
    $ports = $this->portsWithId($this->assertArrayPathList($metadata, 'inputs'), ReservedName::PORT_INPUT);

    $this->assertCount(1, $ports, (string) json_encode($metadata));
    $this->assertSame(
      'All inputs as JSON object. No connectable parameters available',
      $ports[0]['description'],
    );
  }

  /**
   * The unified output port is prepended, json, listing exposed keys only.
   *
   * The hidden_out output is unexposed by entity config, so it must not
   * enumerate; visible_out is unconfigured and fails open to exposed. The port
   * lands
   * FIRST despite the injected trigger/error outputs, and ships hidden by
   * default (RESERVED_PORT_EXPOSURE_DEFAULTS['output'] is FALSE).
   *
   * Covers spec-registry: SCH-18 (prepended json port, exposed keys only).
   * Covers spec-registry: SCH-16 (reserved `output` defaults to hidden).
   */
  public function testUnifiedOutputPortPrependedWithExposedKeys(): void {
    $metadata = $this->metadataFor('unifiedOut', [
      'unified_output_exposed' => TRUE,
      'outputs' => ['hidden_out' => ['exposed' => FALSE]],
    ]);
    $outputs = $this->assertArrayPathList($metadata, 'outputs');

    $this->assertNotSame([], $outputs, (string) json_encode($metadata));
    $port = $outputs[0] ?? NULL;
    $this->assertIsArray($port);
    $this->assertSame(ReservedName::PORT_OUTPUT, $port['id'],
      'The unified output port is prepended before all other output ports.');
    $this->assertSame('output', $port['type']);
    $this->assertSame('json', $port['dataType']);
    $this->assertSame(
      'All outputs as JSON object. Available keys: visible_out',
      $port['description'],
    );
    $this->assertFalse($port['exposedByDefault']);
    $this->assertCount(1, $this->portsWithId($outputs, ReservedName::PORT_OUTPUT));
  }

  /**
   * A node type exposing the reserved `input` port by default omits the flag.
   *
   * `reserved_port_exposure['input'] = TRUE` diverges from the hidden default
   * back to the lean wire default, so no exposedByDefault key is emitted.
   *
   * Covers spec-registry: SCH-17 (exposure from the reserved-port table).
   * Covers spec-registry: SCH-16 (node type overrides the defaults table).
   */
  public function testUnifiedInputExposedOverrideOmitsFlag(): void {
    $metadata = $this->metadataFor('unifiedInExposed', [
      'unified_input_exposed' => TRUE,
      'reserved_port_exposure' => ['input' => TRUE],
    ]);
    $ports = $this->portsWithId($this->assertArrayPathList($metadata, 'inputs'), ReservedName::PORT_INPUT);

    $this->assertCount(1, $ports, (string) json_encode($metadata));
    $this->assertArrayNotHasKey('exposedByDefault', $ports[0]);
  }

}
