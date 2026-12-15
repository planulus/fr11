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
 * Pins the reserved `loop_back` input port injected on node types.
 *
 * The loop machinery was always node-agnostic — the edge classifier matches the
 * handle suffix, the compiler and job generator bucket loopback edges out of
 * dependency and cycle checks, and the orchestrator's branch-driven arm caps
 * re-entry on the per-node iteration count — so only the port *declaration*
 * confined loops to the three node types that hand-declared it. Every
 * re-enterable node type now gets the port injected: not start nodes (nothing
 * upstream can re-enter an entry point), not terminal nodes (reaching one ends
 * the run), not non-executable ones (nothing to re-run). It ships hidden, so a
 * canvas gains no handle until an author exposes it. A plugin that declares its
 * own `loop_back` keeps it — ForEach's declaration carries live semantics (the
 * value doubles as `item_result`, SG-5).
 *
 * Covers spec-registry: SCH-32 (reserved loopback input injection).
 * Covers spec-registry: SCH-15 (divergent-only exposure flag emission).
 *
 * @group flowdrop_node_type
 */
#[Group('flowdrop_node_type')]
#[RunTestsInSeparateProcesses]
#[CoversClass(\Drupal\flowdrop_node_type\Service\NodeMetadataResolver::class)]
class LoopBackInputInjectionTest extends KernelTestBase {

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
   * Filters ports down to those with the reserved loopback id.
   *
   * @param array<int, array<string, mixed>> $ports
   *   The input port arrays.
   *
   * @return array<int, array<string, mixed>>
   *   The loopback ports.
   */
  private function loopBackPorts(array $ports): array {
    return array_values(array_filter(
      $ports,
      static fn (array $port): bool => ($port['id'] ?? '') === ReservedName::PORT_LOOPBACK,
    ));
  }

  /**
   * An ordinary node type gets the reserved loopback input, shipped hidden.
   *
   * Covers spec-registry: SCH-32 (injected loopback input, order 95, hidden).
   */
  public function testLoopBackInputInjectedForOrdinaryNode(): void {
    $ports = $this->inputPortsFor('proc', 'flowdrop_node_processor:nop');
    $loopBackPorts = $this->loopBackPorts($ports);

    $this->assertCount(1, $loopBackPorts, (string) json_encode($ports));
    $this->assertSame('input', $loopBackPorts[0]['type']);
    $this->assertSame(95, $loopBackPorts[0]['displayOrder'],
      'The injected loopback input sorts just above the trigger (100).');
    // Hidden is the divergence from the lean wire default, so unlike the
    // trigger input this port always carries the explicit FALSE flag.
    $this->assertFalse($loopBackPorts[0]['exposedByDefault'],
      'The loopback input ships hidden: no re-entry handle appears on a canvas '
      . 'until an author exposes it per instance.');
  }

  /**
   * A start node (StartNodeProcessorInterface) gets no loopback input.
   *
   * Covers spec-registry: SCH-32 (no loopback input on Start processors).
   */
  public function testLoopBackInputNotInjectedForStartNode(): void {
    $ports = $this->inputPortsFor('startType', 'flowdrop_node_type_test:start_probe');

    $this->assertSame([], $this->loopBackPorts($ports), (string) json_encode($ports));
  }

  /**
   * A terminal node gets no loopback input.
   *
   * Reaching a terminal node ends the run (it throws WorkflowStopException and
   * abandons everything downstream), so re-entering one is meaningless.
   *
   * Covers spec-registry: SCH-32 (no loopback input on Terminal processors).
   */
  public function testLoopBackInputNotInjectedForTerminalNode(): void {
    $ports = $this->inputPortsFor('terminalType', 'flowdrop_node_type_test:terminal_probe');

    $this->assertSame([], $this->loopBackPorts($ports), (string) json_encode($ports));
  }

  /**
   * A non-executable node (e.g. Note) gets no loopback input.
   *
   * Covers spec-registry: SCH-32 (no loopback input on NonExecutable nodes).
   */
  public function testLoopBackInputNotInjectedForNonExecutableNode(): void {
    $ports = $this->inputPortsFor('noteType', 'flowdrop_node_processor:note');

    $this->assertSame([], $this->loopBackPorts($ports), (string) json_encode($ports));
  }

  /**
   * A node type exposing the loopback input by default omits the flag.
   *
   * `reserved_port_exposure['loop_back_input'] = TRUE` diverges from the hidden
   * default, and exposed is the lean wire default, so the key drops out.
   *
   * Covers spec-registry: SCH-15 (flag emitted only when divergent).
   * Covers spec-registry: SCH-16 (node type overrides the defaults table).
   */
  public function testLoopBackInputExposedOverrideOmitsFlag(): void {
    $ports = $this->inputPortsFor(
      'procLoopExposed',
      'flowdrop_node_processor:nop',
      ['reserved_port_exposure' => ['loop_back_input' => TRUE]],
    );
    $loopBackPorts = $this->loopBackPorts($ports);

    $this->assertCount(1, $loopBackPorts, (string) json_encode($ports));
    $this->assertArrayNotHasKey('exposedByDefault', $loopBackPorts[0]);
  }

  /**
   * A plugin-declared `loop_back` parameter suppresses the injection.
   *
   * ForEach is the shape this probe stands in for: its declared port is the one
   * the processor reads as `item_result` (SG-5), so the injection must never
   * displace it. One loopback port, the plugin's, never a duplicate. (The probe
   * substitutes for ForEach itself because flowdrop_stategraph sits above
   * flowdrop_node_type in the module layering.)
   *
   * Covers spec-registry: SCH-32 (injection skipped when already declared).
   */
  public function testLoopBackInputNotInjectedWhenPluginDeclaresIt(): void {
    $ports = $this->inputPortsFor(
      'declaredLoopType',
      'flowdrop_node_type_test:declared_loop_back_probe',
      ['parameters' => [ReservedName::PORT_LOOPBACK => ['connectable' => TRUE]]],
    );
    $loopBackPorts = $this->loopBackPorts($ports);

    $this->assertCount(1, $loopBackPorts, (string) json_encode($ports));
    $this->assertSame('Custom Loop Back', $loopBackPorts[0]['name'],
      'The declared loopback port survives; the reserved one is not injected.');
    $this->assertArrayNotHasKey('displayOrder', $loopBackPorts[0],
      'The declared port keeps its own order (0, omitted on the wire).');
  }

}
