<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_type\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop_node_type\Controller\Api\NodesController;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Pins the reserved `trigger` output port injected on node types.
 *
 * Every ordinary node type gets a `trigger` output port injected into its API
 * metadata so it can emit a flow-control signal downstream. Terminal nodes
 * (TerminalNodeProcessorInterface, e.g. Stop) end the run when reached — they
 * throw WorkflowStopException and abandon everything downstream — so the port
 * is meaningless there and must not be injected. This is the outbound dual of
 * suppressing the trigger input on start nodes (see TriggerInputInjectionTest).
 *
 * Covers spec-registry: SCH-12 (reserved trigger output injection).
 * Covers spec-registry: SCH-15 (divergent-only exposure flag emission).
 *
 * @group flowdrop_node_type
 */
#[CoversClass(\Drupal\flowdrop_node_type\Service\NodeMetadataResolver::class)]
class TriggerOutputInjectionTest extends KernelTestBase {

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
   * Creates a node type and returns its API metadata output ports.
   *
   * @param string $id
   *   The node type ID.
   * @param string $executorPlugin
   *   The executor plugin ID.
   * @param array<string, mixed> $values
   *   Extra node type entity values.
   *
   * @return array<int, array<string, mixed>>
   *   The output port arrays from the metadata response.
   */
  private function outputPortsFor(string $id, string $executorPlugin, array $values = []): array {
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create($values + [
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
   * Filters ports down to those with the reserved trigger id.
   *
   * @param array<int, array<string, mixed>> $ports
   *   The output port arrays.
   *
   * @return array<int, array<string, mixed>>
   *   The trigger ports.
   */
  private function triggerPorts(array $ports): array {
    return array_values(array_filter(
      $ports,
      static fn (array $port): bool => ($port['id'] ?? '') === ReservedName::PORT_TRIGGER,
    ));
  }

  /**
   * An ordinary (non-terminal) node type gets the reserved trigger output port.
   *
   * Covers spec-registry: SCH-12 (injected trigger output, order 100).
   * Covers spec-registry: SCH-15 (trigger_output defaults exposed, no flag).
   */
  public function testTriggerOutputInjectedForOrdinaryNode(): void {
    $ports = $this->outputPortsFor('proc', 'flowdrop_node_processor:nop');
    $triggerPorts = $this->triggerPorts($ports);

    $this->assertCount(1, $triggerPorts, (string) json_encode($ports));
    $this->assertSame('output', $triggerPorts[0]['type']);
    $this->assertSame('trigger', $triggerPorts[0]['dataType']);
    $this->assertSame(100, $triggerPorts[0]['displayOrder'],
      'The injected trigger output carries x-port-order 100 so it sorts last.');
    // The trigger output ships exposed by default (RESERVED_PORT_EXPOSURE_
    // DEFAULTS['trigger_output'] is TRUE), and exposed is the lean wire
    // default, so the key must be absent.
    $this->assertArrayNotHasKey('exposedByDefault', $triggerPorts[0]);
  }

  /**
   * A terminal node (TerminalNodeProcessorInterface) has no trigger output.
   *
   * Covers spec-registry: SCH-12 (no trigger output on Terminal processors).
   */
  public function testTriggerOutputNotInjectedForTerminalNode(): void {
    $ports = $this->outputPortsFor('terminalType', 'flowdrop_node_type_test:terminal_probe');

    $this->assertSame([], $this->triggerPorts($ports), (string) json_encode($ports));
  }

  /**
   * A stored hidden setting does not hide the trigger output.
   *
   * `reserved_port_exposure['trigger_output'] = FALSE` is ignored: the port
   * is always exposed, served locked and without the FALSE flag.
   *
   * Covers spec-registry: EXPO-20 (trigger ports always exposed).
   */
  public function testTriggerOutputIgnoresHiddenSetting(): void {
    $ports = $this->outputPortsFor(
      'procHiddenTrigOut',
      'flowdrop_node_processor:nop',
      ['reserved_port_exposure' => ['trigger_output' => FALSE]],
    );
    $triggerPorts = $this->triggerPorts($ports);

    $this->assertCount(1, $triggerPorts, (string) json_encode($ports));
    $this->assertArrayNotHasKey('exposedByDefault', $triggerPorts[0]);
    $this->assertTrue($triggerPorts[0]['exposureLocked']);
  }

}
