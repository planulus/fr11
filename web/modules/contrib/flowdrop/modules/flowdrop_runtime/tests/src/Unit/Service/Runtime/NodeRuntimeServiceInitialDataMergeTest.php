<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Runtime;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext;
use Drupal\flowdrop_runtime\Service\Logging\ExecutionLoggerInterface;
use Drupal\flowdrop_runtime\Service\ParameterResolverInterface;
use Drupal\flowdrop_runtime\Service\RealTime\RealTimeManagerInterface;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeService;
use Drupal\Tests\UnitTestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Pins how per-node initial data merges into the runtime inputs.
 *
 * A launch may carry `initialData` keyed by node id — a seed value for a
 * node's input port that no edge feeds. It is a FALLBACK: it fills ports the
 * wires left empty and never displaces a value an edge delivered, because the
 * wire is the live value and the seed is only the launch-time starting point.
 * The direction is the whole rule, so every case below sets up both keys and
 * asserts which one reached the parameter resolver.
 *
 * The merge happens in NodeRuntimeService::executeNode() just before parameter
 * resolution, so what the resolver receives as its runtime-input array is the
 * observable form of the rule.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(NodeRuntimeService::class)]
class NodeRuntimeServiceInitialDataMergeTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The node type id used throughout.
   */
  private const NODE_TYPE = 'probe_type';

  /**
   * The node id under execution.
   */
  private const NODE_ID = 'probe_node';

  /**
   * An edge-delivered value beats the same key in initial data.
   *
   * Covers spec-registry: DATA-6 (edge-delivered input wins over initialData).
   */
  public function testEdgeDeliveredValueWinsOverInitialData(): void {
    $resolved = $this->resolveRuntimeInputs(
      runtimeInputs: ['message' => 'from_edge'],
      initialData: [self::NODE_ID => ['message' => 'from_initial_data']],
    );

    $this->assertSame(['message' => 'from_edge'], $resolved);
  }

  /**
   * Initial data fills only the ports no edge delivered.
   *
   * Covers spec-registry: DATA-6 (initialData merges as a fallback under the
   * edge-delivered inputs).
   */
  public function testInitialDataFillsPortsNoEdgeDelivered(): void {
    $resolved = $this->resolveRuntimeInputs(
      runtimeInputs: ['message' => 'from_edge'],
      initialData: [
        self::NODE_ID => [
          'message' => 'from_initial_data',
          'seed' => 'only_in_initial_data',
        ],
      ],
    );

    $this->assertSame(
      ['message' => 'from_edge', 'seed' => 'only_in_initial_data'],
      $resolved,
      'The unwired port takes the seed; the wired one keeps the edge value.',
    );
  }

  /**
   * An explicit NULL delivered by an edge still beats the seed.
   *
   * The merge is array_merge, whose overwrite is key-based, so a NULL on the
   * wire is a delivered value like any other (CFG-7). An isset()-shaped merge
   * would silently let the seed win here.
   *
   * Covers spec-registry: DATA-6 (an edge-delivered NULL is still a delivered
   * value).
   */
  public function testEdgeDeliveredNullStillWins(): void {
    $resolved = $this->resolveRuntimeInputs(
      runtimeInputs: ['message' => NULL],
      initialData: [self::NODE_ID => ['message' => 'from_initial_data']],
    );

    $this->assertSame(['message' => NULL], $resolved);
  }

  /**
   * Only the entry keyed by THIS node's id is merged.
   *
   * Covers spec-registry: DATA-6 (initialData is addressed per node id).
   */
  public function testInitialDataForAnotherNodeIsIgnored(): void {
    $resolved = $this->resolveRuntimeInputs(
      runtimeInputs: [],
      initialData: ['some_other_node' => ['message' => 'not_mine']],
    );

    $this->assertSame([], $resolved);
  }

  /**
   * A non-array entry for this node is ignored rather than merged.
   *
   * Launch payloads are author data; a scalar under a node id has no port to
   * land on, so it is dropped instead of corrupting the input array.
   *
   * Covers spec-registry: DATA-6 (a non-array initialData entry is skipped).
   */
  public function testNonArrayInitialDataEntryIsIgnored(): void {
    $resolved = $this->resolveRuntimeInputs(
      runtimeInputs: ['message' => 'from_edge'],
      initialData: [self::NODE_ID => 'scalar'],
    );

    $this->assertSame(['message' => 'from_edge'], $resolved);
  }

  // --- helpers --------------------------------------------------------------

  /**
   * Runs executeNode() and returns the runtime inputs the resolver received.
   *
   * @param array<string, mixed> $runtimeInputs
   *   The edge-delivered inputs handed to executeNode().
   * @param array<string, mixed> $initialData
   *   The launch initial data carried by the execution context.
   *
   * @return array<string, mixed>
   *   The runtime-input array the parameter resolver was called with.
   */
  private function resolveRuntimeInputs(array $runtimeInputs, array $initialData): array {
    $emptySchema = ['type' => 'object', 'properties' => []];

    $processor = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $processor->getOutputSchema()->willReturn($emptySchema);
    $processor->getParameterSchema()->willReturn($emptySchema);
    $processor->process(Argument::any())->willReturn(['result' => 'ok']);

    $nodeType = $this->prophesize(FlowDropNodeTypeInterface::class);
    $nodeType->getExecutorPlugin()->willReturn('probe_plugin');
    $nodeType->getParameters()->willReturn([]);
    $nodeType->getOutputs()->willReturn(['result' => ['exposed' => TRUE]]);
    $nodeType->isUnifiedOutputExposed()->willReturn(FALSE);

    $storage = $this->prophesize(EntityStorageInterface::class);
    $storage->load(self::NODE_TYPE)->willReturn($nodeType->reveal());
    $entityTypeManager = $this->prophesize(EntityTypeManagerInterface::class);
    $entityTypeManager->getStorage('flowdrop_node_type')->willReturn($storage->reveal());

    $pluginManager = $this->prophesize(FlowDropNodeProcessorPluginManager::class);
    $pluginManager->createInstance('probe_plugin')->willReturn($processor->reveal());

    // The resolver is the observation point: its fourth argument is the
    // merged runtime-input array.
    /** @var \ArrayObject<string, mixed> $seen */
    $seen = new \ArrayObject();
    $parameterResolver = $this->prophesize(ParameterResolverInterface::class);
    $parameterResolver->resolve(Argument::cetera())->will(
      static function (array $arguments) use ($seen): ParameterBag {
        $seen['inputs'] = $arguments[3];
        return new ParameterBag();
      }
    );

    $dispatcher = $this->prophesize(EventDispatcherInterface::class);
    $dispatcher->dispatch(Argument::any(), Argument::any())
      ->will(static function (array $arguments): object {
        $event = $arguments[0];
        Assert::assertIsObject($event);
        return $event;
      });

    $service = new NodeRuntimeService(
      $this->prophesize(ExecutionLoggerInterface::class)->reveal(),
      $dispatcher->reveal(),
      $pluginManager->reveal(),
      $this->prophesize(RealTimeManagerInterface::class)->reveal(),
      $parameterResolver->reveal(),
      $entityTypeManager->reveal(),
    );

    $service->executeNode(
      'execution-1',
      self::NODE_ID,
      self::NODE_TYPE,
      $runtimeInputs,
      [],
      new NodeExecutionContext('workflow-1', 'pipeline-1', $initialData),
    );

    $this->assertArrayHasKey('inputs', $seen, 'The parameter resolver must have been called.');
    $inputs = $seen['inputs'];
    $this->assertIsArray($inputs);

    // The resolver receives the merged runtime-input array keyed by port name.
    $byPort = [];
    foreach ($inputs as $port => $value) {
      $this->assertIsString($port);
      $byPort[$port] = $value;
    }

    return $byPort;
  }

}
