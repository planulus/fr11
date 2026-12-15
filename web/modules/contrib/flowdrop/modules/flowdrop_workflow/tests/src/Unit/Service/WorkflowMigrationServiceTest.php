<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Unit\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\DTO\NodeMetadata\NodeMetadata;
use Drupal\flowdrop\DTO\ValidationResult;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Drupal\flowdrop_workflow\Migration\MigrationOutcome;
use Drupal\flowdrop_workflow\Service\WorkflowMigrationService;
use Drupal\flowdrop_workflow\Service\WorkflowMigrationServiceInterface;
use Drupal\flowdrop_workflow\Service\WorkflowMutatorInterface;
use Drupal\flowdrop_workflow\Service\WorkflowValidatorInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\Tests\UnitTestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\AbstractLogger;

/**
 * Tests WorkflowMigrationService's preflight-refusal logic.
 *
 * All-mocked: asserts that a refused (or noop) operation never reaches the
 * mutator, never calls save(), and returns the expected refusal code(s).
 * Happy-path/idempotency/validation-failure behaviour against real storage
 * is covered by the kernel test.
 *
 * @group flowdrop_workflow
 */
#[Group('flowdrop_workflow')]
#[CoversClass(WorkflowMigrationService::class)]
class WorkflowMigrationServiceTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * Builds a minimal raw-shape node.
   *
   * @param string $id
   *   The node id.
   * @param string $typeId
   *   The node-type anchor.
   *
   * @return array<string, mixed>
   *   The node.
   */
  private function node(string $id, string $typeId = 'old_type'): array {
    return ['id' => $id, 'data' => ['metadata' => ['node_type_id' => $typeId]]];
  }

  /**
   * Builds a minimal raw-shape edge with explicit handles.
   *
   * @param string $id
   *   The edge id.
   * @param string $source
   *   The source node id.
   * @param string $sourceHandle
   *   The source handle.
   * @param string $target
   *   The target node id.
   * @param string $targetHandle
   *   The target handle.
   *
   * @return array<string, mixed>
   *   The edge.
   */
  private function edge(string $id, string $source, string $sourceHandle, string $target, string $targetHandle): array {
    return [
      'id' => $id,
      'source' => $source,
      'sourceHandle' => $sourceHandle,
      'target' => $target,
      'targetHandle' => $targetHandle,
    ];
  }

  /**
   * A workflow prophecy whose mutating calls must never run.
   *
   * Graph getters are stubbed; setters and save() are asserted never called.
   *
   * @param array<int, array<string, mixed>> $nodes
   *   The nodes.
   * @param array<int, array<string, mixed>> $edges
   *   The edges.
   * @param array<int, array<string, mixed>> $inputPorts
   *   The input exposure map.
   * @param array<int, array<string, mixed>> $outputPorts
   *   The output exposure map.
   *
   * @return \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_workflow\WorkflowDefinitionInterface>
   *   The prophecy.
   */
  private function untouchableWorkflow(array $nodes, array $edges = [], array $inputPorts = [], array $outputPorts = []) {
    $workflow = $this->prophesize(WorkflowDefinitionInterface::class);
    $workflow->id()->willReturn('wf1');
    $workflow->getNodes()->willReturn($nodes);
    $workflow->getEdges()->willReturn($edges);
    $workflow->getInputPorts()->willReturn($inputPorts);
    $workflow->getOutputPorts()->willReturn($outputPorts);
    $workflow->setNodes(Argument::any())->shouldNotBeCalled();
    $workflow->setEdges(Argument::any())->shouldNotBeCalled();
    $workflow->setInputPorts(Argument::any())->shouldNotBeCalled();
    $workflow->setOutputPorts(Argument::any())->shouldNotBeCalled();
    $workflow->save()->shouldNotBeCalled();
    return $workflow;
  }

  /**
   * Builds the service with mutator/validator prophecies that must not run.
   *
   * @param \Drupal\flowdrop_node_type\Service\NodeMetadataResolver|null $metadataResolver
   *   An optional pre-configured resolver double; a fresh untouched one when
   *   omitted.
   *
   * @return \Drupal\flowdrop_workflow\Service\WorkflowMigrationService
   *   The service.
   */
  private function serviceWithUntouchedDeps(?NodeMetadataResolver $metadataResolver = NULL): WorkflowMigrationService {
    $mutator = $this->prophesize(WorkflowMutatorInterface::class);
    $mutator->apply(Argument::cetera())->shouldNotBeCalled();
    $validator = $this->prophesize(WorkflowValidatorInterface::class);
    $validator->validate(Argument::cetera())->shouldNotBeCalled();

    $resolver = $metadataResolver ?? $this->prophesize(NodeMetadataResolver::class)->reveal();

    return new WorkflowMigrationService(
      $mutator->reveal(),
      $validator->reveal(),
      $resolver,
      new NullLogger(),
    );
  }

  /**
   * Builds a NodeMetadata double declaring the given input/output port ids.
   *
   * @param list<string> $inputs
   *   The input port ids.
   * @param list<string> $outputs
   *   The output port ids.
   *
   * @return \Drupal\flowdrop\DTO\NodeMetadata\NodeMetadata
   *   The metadata.
   */
  private function metadataWithPorts(array $inputs, array $outputs): NodeMetadata {
    return NodeMetadata::fromArray([
      'inputs' => array_map(static fn (string $id): array => self::portArray($id, 'input'), $inputs),
      'outputs' => array_map(static fn (string $id): array => self::portArray($id, 'output'), $outputs),
    ]);
  }

  /**
   * Builds a single raw NodePort array for {@see self::metadataWithPorts()}.
   *
   * @param string $id
   *   The port id.
   * @param string $type
   *   The port direction, 'input' or 'output'.
   *
   * @return array<string, mixed>
   *   The raw port array.
   */
  private static function portArray(string $id, string $type): array {
    return ['id' => $id, 'name' => $id, 'type' => $type, 'dataType' => 'string'];
  }

  /**
   * ReplaceNodeType refuses when the node does not exist.
   */
  public function testReplaceNodeTypeRefusesUnknownNode(): void {
    // A valid new type, so only the missing-node refusal fires.
    $resolver = $this->prophesize(NodeMetadataResolver::class);
    $resolver->buildForNodeTypeId('new_type')->willReturn($this->metadataWithPorts([], []));
    $service = $this->serviceWithUntouchedDeps($resolver->reveal());
    $workflow = $this->untouchableWorkflow([$this->node('other')]);

    $report = $service->replaceNodeType($workflow->reveal(), 'missing', 'new_type', []);

    $this->assertTrue($report->isRefused());
    $this->assertSame([WorkflowMigrationServiceInterface::UNKNOWN_NODE], $report->refusalCodes());
  }

  /**
   * ReplaceNodeType refuses when the new node type does not exist.
   */
  public function testReplaceNodeTypeRefusesUnknownNodeType(): void {
    $resolver = $this->prophesize(NodeMetadataResolver::class);
    $resolver->buildForNodeTypeId('missing_type')->willReturn(NULL);
    $service = $this->serviceWithUntouchedDeps($resolver->reveal());
    $workflow = $this->untouchableWorkflow([$this->node('a')]);

    $report = $service->replaceNodeType($workflow->reveal(), 'a', 'missing_type', []);

    $this->assertTrue($report->isRefused());
    $this->assertSame([WorkflowMigrationServiceInterface::UNKNOWN_NODE_TYPE], $report->refusalCodes());
  }

  /**
   * ReplaceNodeType refuses when a wired port is neither mapped nor present.
   *
   * Covers spec-registry: MIG-4 (unmapped wired port, preflight).
   */
  public function testReplaceNodeTypeRefusesUnmappedWiredPort(): void {
    $resolver = $this->prophesize(NodeMetadataResolver::class);
    // The new type declares only "data" as an input; "values" is neither
    // mapped nor present.
    $resolver->buildForNodeTypeId('new_type')->willReturn($this->metadataWithPorts(['data'], ['result']));
    $service = $this->serviceWithUntouchedDeps($resolver->reveal());

    $workflow = $this->untouchableWorkflow(
      [$this->node('a'), $this->node('b')],
      [$this->edge('e1', 'b', 'b-output-x', 'a', 'a-input-values')],
    );

    $report = $service->replaceNodeType($workflow->reveal(), 'a', 'new_type', []);

    $this->assertTrue($report->isRefused());
    $this->assertSame([WorkflowMigrationServiceInterface::UNMAPPED_WIRED_PORT], $report->refusalCodes());
  }

  /**
   * ReplaceNodeType refuses when an exposed port is neither mapped nor present.
   *
   * Covers spec-registry: MIG-4 (unmapped exposed port, preflight).
   */
  public function testReplaceNodeTypeRefusesUnmappedExposedPort(): void {
    $resolver = $this->prophesize(NodeMetadataResolver::class);
    $resolver->buildForNodeTypeId('new_type')->willReturn($this->metadataWithPorts(['data'], ['data']));
    $service = $this->serviceWithUntouchedDeps($resolver->reveal());

    $workflow = $this->untouchableWorkflow(
      [$this->node('a')],
      [],
      [['name' => 'wf_in', 'node_id' => 'a', 'port' => 'values']],
    );

    $report = $service->replaceNodeType($workflow->reveal(), 'a', 'new_type', []);

    $this->assertTrue($report->isRefused());
    $this->assertSame([WorkflowMigrationServiceInterface::UNMAPPED_EXPOSED_PORT], $report->refusalCodes());
  }

  /**
   * ReplaceNodeType is a noop when already anchored and nothing old remains.
   *
   * Covers spec-registry: MIG-3 (already-migrated is a Noop).
   */
  public function testReplaceNodeTypeNoopWhenAlreadyMigrated(): void {
    $resolver = $this->prophesize(NodeMetadataResolver::class);
    $resolver->buildForNodeTypeId('new_type')->willReturn($this->metadataWithPorts(['data'], ['data']));
    $service = $this->serviceWithUntouchedDeps($resolver->reveal());

    // Already anchored to new_type, and the wired/exposed port already uses
    // the mapped (new) name, not the old one.
    $workflow = $this->untouchableWorkflow(
      [$this->node('a', 'new_type')],
      [$this->edge('e1', 'x', 'x-output-y', 'a', 'a-input-data')],
    );

    $report = $service->replaceNodeType($workflow->reveal(), 'a', 'new_type', ['inputs' => ['values' => 'data']]);

    $this->assertTrue($report->isNoop());
  }

  /**
   * InsertNodeBetween refuses when the new node carries no id.
   *
   * Covers spec-registry: MIG-5 (missing caller-supplied id).
   */
  public function testInsertNodeBetweenRefusesMissingNodeId(): void {
    $service = $this->serviceWithUntouchedDeps();
    $workflow = $this->untouchableWorkflow([$this->node('a')]);

    $report = $service->insertNodeBetween($workflow->reveal(), 'e1', ['data' => []], 'in', 'out');

    $this->assertTrue($report->isRefused());
    $this->assertSame([WorkflowMigrationServiceInterface::MISSING_NODE_ID], $report->refusalCodes());
  }

  /**
   * InsertNodeBetween refuses when the edge does not exist.
   */
  public function testInsertNodeBetweenRefusesUnknownEdge(): void {
    $service = $this->serviceWithUntouchedDeps();
    $workflow = $this->untouchableWorkflow([$this->node('a')], []);

    $report = $service->insertNodeBetween($workflow->reveal(), 'missing_edge', ['id' => 'new'], 'in', 'out');

    $this->assertTrue($report->isRefused());
    $this->assertSame([WorkflowMigrationServiceInterface::UNKNOWN_EDGE], $report->refusalCodes());
  }

  /**
   * InsertNodeBetween refuses when the new id exists with a different type.
   *
   * Covers spec-registry: MIG-5 (node id conflict, different type).
   */
  public function testInsertNodeBetweenRefusesNodeIdConflict(): void {
    $service = $this->serviceWithUntouchedDeps();
    $workflow = $this->untouchableWorkflow(
      [$this->node('a'), $this->node('existing', 'type_a')],
      [$this->edge('e1', 'a', 'a-output-x', 'b', 'b-input-y')],
    );

    $newNode = ['id' => 'existing', 'data' => ['metadata' => ['node_type_id' => 'type_b']]];
    $report = $service->insertNodeBetween($workflow->reveal(), 'e1', $newNode, 'in', 'out');

    $this->assertTrue($report->isRefused());
    $this->assertSame([WorkflowMigrationServiceInterface::NODE_ID_CONFLICT], $report->refusalCodes());
  }

  /**
   * InsertNodeBetween is a noop when the new id exists with the same type.
   *
   * Covers spec-registry: MIG-3 (same id, same type, is a Noop).
   */
  public function testInsertNodeBetweenNoopWhenAlreadyPresent(): void {
    $service = $this->serviceWithUntouchedDeps();
    $workflow = $this->untouchableWorkflow(
      [$this->node('a'), $this->node('existing', 'type_a')],
      [$this->edge('e1', 'a', 'a-output-x', 'b', 'b-input-y')],
    );

    $newNode = ['id' => 'existing', 'data' => ['metadata' => ['node_type_id' => 'type_a']]];
    $report = $service->insertNodeBetween($workflow->reveal(), 'e1', $newNode, 'in', 'out');

    $this->assertTrue($report->isNoop());
  }

  /**
   * RenamePort refuses when the node does not exist.
   */
  public function testRenamePortRefusesUnknownNode(): void {
    $service = $this->serviceWithUntouchedDeps();
    $workflow = $this->untouchableWorkflow([$this->node('a')]);

    $report = $service->renamePort($workflow->reveal(), 'missing', 'input', 'from', 'to');

    $this->assertTrue($report->isRefused());
    $this->assertSame([WorkflowMigrationServiceInterface::UNKNOWN_NODE], $report->refusalCodes());
  }

  /**
   * RenamePort refuses when the side is neither "input" nor "output".
   */
  public function testRenamePortRefusesInvalidSide(): void {
    $service = $this->serviceWithUntouchedDeps();
    $workflow = $this->untouchableWorkflow([$this->node('a')]);

    $report = $service->renamePort($workflow->reveal(), 'a', 'sideways', 'from', 'to');

    $this->assertTrue($report->isRefused());
    $this->assertSame([WorkflowMigrationServiceInterface::INVALID_SIDE], $report->refusalCodes());
  }

  /**
   * RenamePort refuses when the target name collides with an existing port.
   */
  public function testRenamePortRefusesCollision(): void {
    $service = $this->serviceWithUntouchedDeps();
    $workflow = $this->untouchableWorkflow(
      [$this->node('a'), $this->node('b')],
      [
        $this->edge('e1', 'x', 'x-output-y', 'a', 'a-input-from'),
        $this->edge('e2', 'x', 'x-output-y', 'a', 'a-input-to'),
      ],
    );

    $report = $service->renamePort($workflow->reveal(), 'a', 'input', 'from', 'to');

    $this->assertTrue($report->isRefused());
    $this->assertSame([WorkflowMigrationServiceInterface::PORT_COLLISION], $report->refusalCodes());
  }

  /**
   * RenamePort is a noop when nothing references the "from" port.
   */
  public function testRenamePortNoopWhenNotReferenced(): void {
    $service = $this->serviceWithUntouchedDeps();
    $workflow = $this->untouchableWorkflow([$this->node('a')]);

    $report = $service->renamePort($workflow->reveal(), 'a', 'input', 'from', 'to');

    $this->assertTrue($report->isNoop());
  }

  /**
   * RenamePort is a noop when \$from and \$to are identical.
   *
   * Covers spec-registry: MIG-3 (nothing referenced is a Noop).
   */
  public function testRenamePortNoopWhenFromEqualsTo(): void {
    $service = $this->serviceWithUntouchedDeps();
    $workflow = $this->untouchableWorkflow(
      [$this->node('a')],
      [$this->edge('e1', 'x', 'x-output-y', 'a', 'a-input-same')],
    );

    $report = $service->renamePort($workflow->reveal(), 'a', 'input', 'same', 'same');

    $this->assertTrue($report->isNoop());
  }

  /**
   * RewireEdge refuses when the edge does not exist.
   */
  public function testRewireEdgeRefusesUnknownEdge(): void {
    $service = $this->serviceWithUntouchedDeps();
    $workflow = $this->untouchableWorkflow([$this->node('a')], []);

    $report = $service->rewireEdge($workflow->reveal(), 'missing', newTarget: 'a');

    $this->assertTrue($report->isRefused());
    $this->assertSame([WorkflowMigrationServiceInterface::UNKNOWN_EDGE], $report->refusalCodes());
  }

  /**
   * RewireEdge refuses when a referenced node does not exist.
   */
  public function testRewireEdgeRefusesUnknownNode(): void {
    $service = $this->serviceWithUntouchedDeps();
    $workflow = $this->untouchableWorkflow(
      [$this->node('a'), $this->node('b')],
      [$this->edge('e1', 'a', 'a-output-x', 'b', 'b-input-y')],
    );

    $report = $service->rewireEdge($workflow->reveal(), 'e1', newTarget: 'missing');

    $this->assertTrue($report->isRefused());
    $this->assertSame([WorkflowMigrationServiceInterface::UNKNOWN_NODE], $report->refusalCodes());
  }

  /**
   * RewireEdge is a noop when every requested value already matches.
   *
   * Covers spec-registry: MIG-3 (every value already matches is a Noop).
   */
  public function testRewireEdgeNoopWhenUnchanged(): void {
    $service = $this->serviceWithUntouchedDeps();
    $workflow = $this->untouchableWorkflow(
      [$this->node('a'), $this->node('b')],
      [$this->edge('e1', 'a', 'a-output-x', 'b', 'b-input-y')],
    );

    $report = $service->rewireEdge($workflow->reveal(), 'e1', newSource: 'a', newTarget: 'b');

    $this->assertTrue($report->isNoop());
  }

  /**
   * RemoveNodeReconnect is a noop when the node is already absent.
   *
   * Covers spec-registry: MIG-3 (node already absent is a Noop).
   */
  public function testRemoveNodeReconnectNoopWhenNodeAbsent(): void {
    $service = $this->serviceWithUntouchedDeps();
    $workflow = $this->untouchableWorkflow([$this->node('other')]);

    $report = $service->removeNodeReconnect($workflow->reveal(), 'missing', []);

    $this->assertTrue($report->isNoop());
  }

  /**
   * RemoveNodeReconnect refuses when a wired incoming port is unmapped.
   */
  public function testRemoveNodeReconnectRefusesUnmappedIncomingPort(): void {
    $service = $this->serviceWithUntouchedDeps();
    $workflow = $this->untouchableWorkflow(
      [$this->node('a'), $this->node('b')],
      [$this->edge('e1', 'a', 'a-output-x', 'b', 'b-input-unmapped')],
    );

    $report = $service->removeNodeReconnect($workflow->reveal(), 'b', []);

    $this->assertTrue($report->isRefused());
    $this->assertSame([WorkflowMigrationServiceInterface::UNMAPPED_INCOMING_PORT], $report->refusalCodes());
  }

  /**
   * RemoveNodeReconnect refuses when a wired outgoing port is unmapped.
   *
   * Symmetric with the incoming-port check: a wired outgoing port (parsed
   * bare from an outgoing edge's sourceHandle) must be among $throughMap's
   * VALUES, or the removal is refused before mutating anything.
   */
  public function testRemoveNodeReconnectRefusesUnmappedOutgoingPort(): void {
    $service = $this->serviceWithUntouchedDeps();
    $workflow = $this->untouchableWorkflow(
      [$this->node('a'), $this->node('b')],
      [$this->edge('e1', 'b', 'b-output-unmapped', 'a', 'a-input-x')],
    );

    $report = $service->removeNodeReconnect($workflow->reveal(), 'b', []);

    $this->assertTrue($report->isRefused());
    $this->assertSame([WorkflowMigrationServiceInterface::UNMAPPED_OUTGOING_PORT], $report->refusalCodes());
  }

  /**
   * Migrate() aborts the whole batch when a later op refuses.
   *
   * The mutator still ran for the earlier op (in-memory), but the pre-batch
   * snapshot is restored and nothing is saved.
   *
   * Covers spec-registry: MIG-6 (batch abort restores snapshot).
   */
  public function testMigrateAbortsBatchAndRestoresSnapshot(): void {
    $originalNodes = [$this->node('a'), $this->node('b')];
    $originalEdges = [$this->edge('e1', 'a', 'a-output-x', 'b', 'b-input-unmapped')];
    $originalInputPorts = [];
    $originalOutputPorts = [];

    $mutator = $this->prophesize(WorkflowMutatorInterface::class);
    // The first op (rewireEdge, a genuine change) is expected to reach the
    // mutator exactly once before the second op aborts the batch.
    $mutator->apply(Argument::cetera())->shouldBeCalledTimes(1);
    $validator = $this->prophesize(WorkflowValidatorInterface::class);
    $validator->validate(Argument::cetera())->shouldNotBeCalled();

    $double = NULL;
    $workflow = $this->prophesize(WorkflowDefinitionInterface::class);
    $workflow->id()->willReturn('wf1');
    $workflow->getNodes()->willReturn($originalNodes);
    $workflow->getEdges()->willReturn($originalEdges);
    $workflow->getInputPorts()->willReturn($originalInputPorts);
    $workflow->getOutputPorts()->willReturn($originalOutputPorts);
    $workflow->setNodes($originalNodes)->will(function () use (&$double) {
      return $double;
    })->shouldBeCalled();
    $workflow->setEdges($originalEdges)->will(function () use (&$double) {
      return $double;
    })->shouldBeCalled();
    $workflow->setInputPorts($originalInputPorts)->will(function () use (&$double) {
      return $double;
    })->shouldBeCalled();
    $workflow->setOutputPorts($originalOutputPorts)->will(function () use (&$double) {
      return $double;
    })->shouldBeCalled();
    $workflow->save()->shouldNotBeCalled();
    $double = $workflow->reveal();

    $service = new WorkflowMigrationService(
      $mutator->reveal(),
      $validator->reveal(),
      $this->prophesize(NodeMetadataResolver::class)->reveal(),
      new NullLogger(),
    );

    $report = $service->migrate($double, function (WorkflowMigrationServiceInterface $svc, WorkflowDefinitionInterface $wf): void {
      // A genuine change: rewires the edge's source.
      $svc->rewireEdge($wf, 'e1', newSource: 'b');
      // Refuses: unknown edge aborts the batch.
      $svc->rewireEdge($wf, 'unknown_edge_id', newSource: 'a');
    });

    $this->assertTrue($report->isRefused());
    $this->assertSame([WorkflowMigrationServiceInterface::UNKNOWN_EDGE], $report->refusalCodes());
  }

  /**
   * An unexpected exception from the batch callable does not leak batch state.
   *
   * A callable throwing something other than MigrationAbortException (a
   * genuine bug in the caller's `$ops`, not a refused op) must still restore
   * the pre-batch snapshot and exit batch mode before propagating — proven
   * here by a subsequent single-op call on the same service instance
   * validating and saving normally, which only happens outside batch mode.
   */
  public function testMigrateRestoresSnapshotAndResetsBatchModeOnUnexpectedException(): void {
    $originalNodes = [$this->node('a'), $this->node('b')];
    $originalEdges = [$this->edge('e1', 'a', 'a-output-x', 'b', 'b-input-y')];
    $originalInputPorts = [];
    $originalOutputPorts = [];

    $mutator = $this->prophesize(WorkflowMutatorInterface::class);
    // Once for the genuine op inside the aborted batch, once for the
    // recovery single-op call below.
    $mutator->apply(Argument::cetera())->shouldBeCalledTimes(2);
    $validator = $this->prophesize(WorkflowValidatorInterface::class);
    // Validation must run exactly once: only the single-op recovery call
    // reaches it, never the aborted batch.
    $validator->validate(Argument::cetera())->shouldBeCalledTimes(1)->willReturn(ValidationResult::success());

    $double = NULL;
    $workflow = $this->prophesize(WorkflowDefinitionInterface::class);
    $workflow->id()->willReturn('wf1');
    $workflow->getNodes()->willReturn($originalNodes);
    $workflow->getEdges()->willReturn($originalEdges);
    $workflow->getInputPorts()->willReturn($originalInputPorts);
    $workflow->getOutputPorts()->willReturn($originalOutputPorts);
    $workflow->setNodes(Argument::any())->will(function () use (&$double) {
      return $double;
    });
    $workflow->setEdges(Argument::any())->will(function () use (&$double) {
      return $double;
    });
    $workflow->setInputPorts(Argument::any())->will(function () use (&$double) {
      return $double;
    });
    $workflow->setOutputPorts(Argument::any())->will(function () use (&$double) {
      return $double;
    });
    // Save must run exactly once: only the single-op recovery call saves.
    $workflow->save()->shouldBeCalledTimes(1);
    $double = $workflow->reveal();

    $service = new WorkflowMigrationService(
      $mutator->reveal(),
      $validator->reveal(),
      $this->prophesize(NodeMetadataResolver::class)->reveal(),
      new NullLogger(),
    );

    $caught = NULL;
    try {
      $service->migrate($double, function (WorkflowMigrationServiceInterface $svc, WorkflowDefinitionInterface $wf): void {
        // A genuine change, applied in-memory immediately (batch mode).
        $svc->rewireEdge($wf, 'e1', newSource: 'b');
        // Something else goes wrong — not a refusal, a real bug.
        throw new \RuntimeException('boom');
      });
    }
    catch (\RuntimeException $e) {
      $caught = $e;
    }

    $this->assertNotNull($caught, 'The unexpected exception must propagate out of migrate().');
    $this->assertSame('boom', $caught->getMessage());

    // Batch mode must have been exited: a subsequent single-op call behaves
    // normally (validates and saves), proving the service is not stuck.
    $again = $service->rewireEdge($double, 'e1', newSource: 'b');
    $this->assertTrue($again->isApplied(), implode(', ', $again->refusalCodes()));
  }

  /**
   * A nested migrate() call is rejected, and the outer batch is restored.
   *
   * Nesting is unsupported: calling migrate() again from inside the outer
   * batch's callable throws \LogicException. That exception is not a
   * MigrationAbortException, so it takes the same generic-exception path as
   * the unexpected-exception test above — the outer pre-batch snapshot is
   * restored before the LogicException propagates.
   */
  public function testMigrateThrowsOnNestedCallAndRestoresOuterSnapshot(): void {
    $originalNodes = [$this->node('a'), $this->node('b')];
    $originalEdges = [$this->edge('e1', 'a', 'a-output-x', 'b', 'b-input-y')];
    $originalInputPorts = [];
    $originalOutputPorts = [];

    $mutator = $this->prophesize(WorkflowMutatorInterface::class);
    // Only the outer op reaches the mutator; the nested migrate() call is
    // rejected before doing anything.
    $mutator->apply(Argument::cetera())->shouldBeCalledTimes(1);
    $validator = $this->prophesize(WorkflowValidatorInterface::class);
    $validator->validate(Argument::cetera())->shouldNotBeCalled();

    $double = NULL;
    $workflow = $this->prophesize(WorkflowDefinitionInterface::class);
    $workflow->id()->willReturn('wf1');
    $workflow->getNodes()->willReturn($originalNodes);
    $workflow->getEdges()->willReturn($originalEdges);
    $workflow->getInputPorts()->willReturn($originalInputPorts);
    $workflow->getOutputPorts()->willReturn($originalOutputPorts);
    $workflow->setNodes($originalNodes)->will(function () use (&$double) {
      return $double;
    })->shouldBeCalled();
    $workflow->setEdges($originalEdges)->will(function () use (&$double) {
      return $double;
    })->shouldBeCalled();
    $workflow->setInputPorts($originalInputPorts)->will(function () use (&$double) {
      return $double;
    })->shouldBeCalled();
    $workflow->setOutputPorts($originalOutputPorts)->will(function () use (&$double) {
      return $double;
    })->shouldBeCalled();
    $workflow->save()->shouldNotBeCalled();
    $double = $workflow->reveal();

    $service = new WorkflowMigrationService(
      $mutator->reveal(),
      $validator->reveal(),
      $this->prophesize(NodeMetadataResolver::class)->reveal(),
      new NullLogger(),
    );

    $this->expectException(\LogicException::class);
    $this->expectExceptionMessage('Nested migrate() calls are not supported.');

    $service->migrate($double, function (WorkflowMigrationServiceInterface $svc, WorkflowDefinitionInterface $wf): void {
      // A genuine change, applied in-memory before the nested call.
      $svc->rewireEdge($wf, 'e1', newSource: 'b');
      // Nested migrate() must be rejected outright.
      $svc->migrate($wf, function (): void {});
    });
  }

  /**
   * Migrate() is a noop when every op in the batch is individually a noop.
   *
   * Covers spec-registry: MIG-3 (an all-noop batch is a Noop).
   */
  public function testMigrateNoopWhenAllOpsNoop(): void {
    $service = $this->serviceWithUntouchedDeps();
    $workflow = $this->untouchableWorkflow(
      [$this->node('a'), $this->node('b')],
      [$this->edge('e1', 'a', 'a-output-x', 'b', 'b-input-y')],
    );

    $report = $service->migrate($workflow->reveal(), function (WorkflowMigrationServiceInterface $svc, WorkflowDefinitionInterface $wf): void {
      $svc->rewireEdge($wf, 'e1', newSource: 'a', newTarget: 'b');
    });

    $this->assertSame(MigrationOutcome::Noop, $report->outcome);
  }

}

/**
 * A minimal null PSR-3 logger for tests that don't assert on log calls.
 */
final class NullLogger extends AbstractLogger {

  /**
   * {@inheritdoc}
   */
  public function log($level, string|\Stringable $message, array $context = []): void {}

}
