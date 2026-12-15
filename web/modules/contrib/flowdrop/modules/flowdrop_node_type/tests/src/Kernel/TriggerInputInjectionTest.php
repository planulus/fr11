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
 * Pins the reserved `trigger` input port injected on node types.
 *
 * Every ordinary node type gets a `trigger` input port injected into its API
 * metadata so it can be wired downstream of another node. Start nodes
 * (StartNodeProcessorInterface, e.g. any trigger) are workflow entry points —
 * nothing upstream fires them — so the port is meaningless there and must not
 * be injected. A plugin that declares its own `trigger` parameter keeps it:
 * the injection never overwrites a declared port.
 *
 * Covers spec-registry: SCH-11 (reserved trigger input injection).
 * Covers spec-registry: SCH-15 (divergent-only exposure flag emission).
 *
 * @group flowdrop_node_type
 */
#[Group('flowdrop_node_type')]
#[RunTestsInSeparateProcesses]
#[CoversClass(\Drupal\flowdrop_node_type\Service\NodeMetadataResolver::class)]
class TriggerInputInjectionTest extends KernelTestBase {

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
   * Creates a node type and returns its API metadata input ports.
   *
   * @param string $id
   *   The node type ID.
   * @param string $executorPlugin
   *   The executor plugin ID.
   * @param array<string, mixed> $values
   *   Extra node type entity values.
   *
   * @return array<int, array<string, mixed>>
   *   The input port arrays from the metadata response.
   */
  private function inputPortsFor(string $id, string $executorPlugin, array $values = []): array {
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
    return $this->assertArrayPathList($payload, 'data.metadata.inputs');
  }

  /**
   * Filters ports down to those with the reserved trigger id.
   *
   * @param array<int, array<string, mixed>> $ports
   *   The input port arrays.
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
   * An ordinary (non-start) node type gets the reserved trigger input port.
   *
   * Covers spec-registry: SCH-11 (injected trigger input, order 100).
   * Covers spec-registry: SCH-15 (trigger_input defaults exposed, no flag).
   */
  public function testTriggerInputInjectedForOrdinaryNode(): void {
    $ports = $this->inputPortsFor('proc', 'flowdrop_node_processor:nop');
    $triggerPorts = $this->triggerPorts($ports);

    $this->assertCount(1, $triggerPorts, (string) json_encode($ports));
    $this->assertSame('input', $triggerPorts[0]['type']);
    $this->assertSame('trigger', $triggerPorts[0]['dataType']);
    $this->assertSame(100, $triggerPorts[0]['displayOrder'],
      'The injected trigger input carries x-port-order 100 so it sorts last.');
    // The trigger input ships exposed by default (RESERVED_PORT_EXPOSURE_
    // DEFAULTS['trigger_input'] is TRUE), and exposed is the lean wire default,
    // so the key must be absent.
    $this->assertArrayNotHasKey('exposedByDefault', $triggerPorts[0]);
  }

  /**
   * A start node (StartNodeProcessorInterface) does not get the trigger input.
   *
   * Covers spec-registry: SCH-11 (no trigger input on Start processors).
   */
  public function testTriggerInputNotInjectedForStartNode(): void {
    $ports = $this->inputPortsFor('startType', 'flowdrop_node_type_test:start_probe');

    $this->assertSame([], $this->triggerPorts($ports), (string) json_encode($ports));
  }

  /**
   * A plugin-declared `trigger` parameter suppresses the injection.
   *
   * The declared port survives with its own title and no injected port order —
   * one trigger port, the plugin's, never a duplicate.
   *
   * Covers spec-registry: SCH-11 (injection skipped when already declared).
   */
  public function testTriggerInputNotInjectedWhenPluginDeclaresIt(): void {
    $ports = $this->inputPortsFor(
      'declaredType',
      'flowdrop_node_type_test:declared_trigger_probe',
      ['parameters' => ['trigger' => ['connectable' => TRUE]]],
    );
    $triggerPorts = $this->triggerPorts($ports);

    $this->assertCount(1, $triggerPorts, (string) json_encode($ports));
    $this->assertSame('Custom Trigger', $triggerPorts[0]['name'],
      'The declared trigger port survives; the reserved one is not injected.');
    $this->assertArrayNotHasKey('displayOrder', $triggerPorts[0],
      'The declared port keeps its own order (0, omitted on the wire).');
  }

  /**
   * A stored hidden setting does not hide the trigger input.
   *
   * `reserved_port_exposure['trigger_input'] = FALSE` is ignored: the port
   * is always exposed, served locked and without the FALSE flag.
   *
   * Covers spec-registry: EXPO-20 (trigger ports always exposed).
   */
  public function testTriggerInputIgnoresHiddenSetting(): void {
    $ports = $this->inputPortsFor(
      'procHiddenTrig',
      'flowdrop_node_processor:nop',
      ['reserved_port_exposure' => ['trigger_input' => FALSE]],
    );
    $triggerPorts = $this->triggerPorts($ports);

    $this->assertCount(1, $triggerPorts, (string) json_encode($ports));
    $this->assertArrayNotHasKey('exposedByDefault', $triggerPorts[0]);
    $this->assertTrue($triggerPorts[0]['exposureLocked']);
  }

}
