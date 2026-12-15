<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Tool;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\flowdrop_runtime\Unit\Service\Compiler\Fixtures\ToolPassthroughStub;
use Drupal\flowdrop\DTO\Tool\ToolPlan;
use Drupal\flowdrop\DTO\Tool\ToolPlanBinding;
use Drupal\flowdrop\DTO\Tool\ToolRef;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ToolForwardingConsumerInterface;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyEdge;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyNode;
use Drupal\flowdrop_runtime\Exception\ToolWiringException;
use Drupal\flowdrop_runtime\Service\Compiler\ToolConsumerValidatorInterface;
use Drupal\flowdrop_runtime\Service\Tool\ToolGraphFlattener;
use Drupal\flowdrop_runtime\Service\Tool\ToolPlanBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;

/**
 * Tests the ToolPlanBuilder: tool wiring resolved once, validated once.
 *
 * These are the wiring rules that used to live only in the synchronous
 * compiler's validateToolWiring(); the builder carries them for both doors.
 */
#[CoversClass(ToolPlanBuilder::class)]
#[Group('flowdrop_runtime')]
class ToolPlanBuilderTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * Builds a graph from nodes and edge tuples.
   *
   * Each edge is (source, target, type[, sourcePort, targetPort]).
   *
   * @param array<string, \Drupal\flowdrop_runtime\DTO\Compiler\DependencyNode> $nodes
   *   The nodes keyed by id.
   * @param list<array{0: string, 1: string, 2: string, 3?: string, 4?: string}> $edges
   *   The edges.
   */
  private function graph(array $nodes, array $edges): DependencyGraph {
    $built = [];
    $incoming = [];
    $outgoing = [];
    foreach (array_keys($nodes) as $id) {
      $incoming[$id] = [];
      $outgoing[$id] = [];
    }
    foreach ($edges as $i => [$source, $target, $type]) {
      $sourcePort = $edges[$i][3] ?? 'tool';
      $targetPort = $edges[$i][4] ?? 'tool';
      $edge = new DependencyEdge(
        "e{$i}", $source, $target,
        "{$source}-output-{$sourcePort}", "{$target}-input-{$targetPort}", $type, $sourcePort, $targetPort,
      );
      $built["e{$i}"] = $edge;
      $incoming[$target][] = $edge;
      $outgoing[$source][] = $edge;
    }
    return new DependencyGraph($nodes, $built, $incoming, $outgoing);
  }

  /**
   * A flattener whose only passthrough type is `toolbox`.
   */
  private function flattener(): ToolGraphFlattener {
    $nodeType = $this->prophesize(FlowDropNodeTypeInterface::class);
    $nodeType->getExecutorPlugin()->willReturn('toolbox_plugin');
    $storage = $this->prophesize(EntityStorageInterface::class);
    $storage->load(Argument::any())->willReturn(NULL);
    $storage->load('toolbox')->willReturn($nodeType->reveal());
    $etm = $this->prophesize(EntityTypeManagerInterface::class);
    $etm->getStorage('flowdrop_node_type')->willReturn($storage->reveal());
    $pm = $this->prophesize(FlowDropNodeProcessorPluginManager::class);
    $pm->getDefinition('toolbox_plugin', FALSE)->willReturn(['class' => ToolPassthroughStub::class]);
    return new ToolGraphFlattener($pm->reveal(), $etm->reveal(), $this->prophesize(LoggerInterface::class)->reveal());
  }

  /**
   * Every consumer gets its flattened leaf set, with `edges` provenance.
   *
   * Graph: search_1 -> box_1, fetch_1 -> box_1, box_1 -> agent_1, and
   * calc_1 -> agent_2 directly. The box is flattened away and has no entry
   * of its own; each consumer's refs are `node` refs in traversal order.
   *
   * Covers spec-registry: RT-TOOL-12 (one plan per run, built from edges).
   */
  public function testConsumersGetFlattenedLeavesWithEdgeProvenance(): void {
    $graph = $this->graph([
      'agent_1' => new DependencyNode('agent_1', 'agent', 'Agent'),
      'agent_2' => new DependencyNode('agent_2', 'agent', 'Agent 2'),
      'box_1' => new DependencyNode('box_1', 'toolbox', 'Box', [], [], [], ['node_type_id' => 'toolbox']),
      'search_1' => new DependencyNode('search_1', 'http_request', 'Search'),
      'fetch_1' => new DependencyNode('fetch_1', 'http_request', 'Fetch'),
      'calc_1' => new DependencyNode('calc_1', 'calculator', 'Calc'),
    ], [
      ['search_1', 'box_1', DependencyEdge::TYPE_TOOL_AVAILABILITY],
      ['fetch_1', 'box_1', DependencyEdge::TYPE_TOOL_AVAILABILITY],
      ['box_1', 'agent_1', DependencyEdge::TYPE_TOOL_AVAILABILITY],
      ['calc_1', 'agent_2', DependencyEdge::TYPE_TOOL_AVAILABILITY],
    ]);

    $plan = (new ToolPlanBuilder($this->flattener()))->build($graph);

    $this->assertSame(['agent_1', 'agent_2'], $plan->consumerIds());
    $this->assertFalse($plan->hasConsumer('box_1'), 'A passthrough gets no entry of its own.');
    $this->assertSame(
      ['search_1', 'fetch_1'],
      array_map(static fn ($ref): string => $ref->invokerId(), $plan->getRefs('agent_1')),
    );
    $this->assertSame(['calc_1'], array_map(static fn ($ref): string => $ref->invokerId(), $plan->getRefs('agent_2')));
    $this->assertSame([['bound_by' => ToolPlan::BOUND_BY_EDGES]], $plan->getProvenance('agent_1'));
  }

  /**
   * A graph without tool edges yields an empty plan.
   */
  public function testNoToolEdgesMeansEmptyPlan(): void {
    $graph = $this->graph([
      'a' => new DependencyNode('a', 'x', 'A'),
      'b' => new DependencyNode('b', 'x', 'B'),
    ], [['a', 'b', DependencyEdge::TYPE_DATA, 'out', 'in']]);

    $this->assertTrue((new ToolPlanBuilder($this->flattener()))->build($graph)->isEmpty());
  }

  /**
   * Two leaves in one consumer's set that slug to the same name are refused.
   *
   * The collision is detected on the FLATTENED set: the two tools sit in
   * different boxes and only meet at the consumer.
   *
   * Covers spec-registry: CMP-9 (tool-name collision fails the plan).
   */
  public function testCollisionThroughToolboxIsRefused(): void {
    $graph = $this->graph([
      'agent_1' => new DependencyNode('agent_1', 'agent', 'Agent'),
      'box_1' => new DependencyNode('box_1', 'toolbox', 'Box 1', [], [], [], ['node_type_id' => 'toolbox']),
      'box_2' => new DependencyNode('box_2', 'toolbox', 'Box 2', [], [], [], ['node_type_id' => 'toolbox']),
      'tool_a' => new DependencyNode('tool_a', 'http_request', 'Web Search'),
      'tool_b' => new DependencyNode('tool_b', 'http_request', 'web-search'),
    ], [
      ['tool_a', 'box_1', DependencyEdge::TYPE_TOOL_AVAILABILITY],
      ['tool_b', 'box_2', DependencyEdge::TYPE_TOOL_AVAILABILITY],
      ['box_1', 'agent_1', DependencyEdge::TYPE_TOOL_AVAILABILITY],
      ['box_2', 'agent_1', DependencyEdge::TYPE_TOOL_AVAILABILITY],
    ]);

    $this->expectException(ToolWiringException::class);
    $this->expectExceptionMessage('resolve to "web_search"');
    (new ToolPlanBuilder($this->flattener()))->build($graph);
  }

  /**
   * The same tool reached through two boxes is one tool, not a collision.
   */
  public function testSameToolViaTwoBoxesIsOneRef(): void {
    $graph = $this->graph([
      'agent_1' => new DependencyNode('agent_1', 'agent', 'Agent'),
      'box_1' => new DependencyNode('box_1', 'toolbox', 'Box 1', [], [], [], ['node_type_id' => 'toolbox']),
      'box_2' => new DependencyNode('box_2', 'toolbox', 'Box 2', [], [], [], ['node_type_id' => 'toolbox']),
      'tool_a' => new DependencyNode('tool_a', 'http_request', 'Web Search'),
    ], [
      ['tool_a', 'box_1', DependencyEdge::TYPE_TOOL_AVAILABILITY],
      ['tool_a', 'box_2', DependencyEdge::TYPE_TOOL_AVAILABILITY],
      ['box_1', 'agent_1', DependencyEdge::TYPE_TOOL_AVAILABILITY],
      ['box_2', 'agent_1', DependencyEdge::TYPE_TOOL_AVAILABILITY],
    ]);

    $plan = (new ToolPlanBuilder($this->flattener()))->build($graph);
    $this->assertSame(['tool_a'], array_map(static fn ($ref): string => $ref->invokerId(), $plan->getRefs('agent_1')));
  }

  /**
   * A passthrough cycle surfaces as a wiring error from the flattener.
   *
   * Covers spec-registry: CMP-9 (passthrough cycles fail the plan).
   */
  public function testPassthroughCycleIsRefused(): void {
    $graph = $this->graph([
      'agent_1' => new DependencyNode('agent_1', 'agent', 'Agent'),
      'box_1' => new DependencyNode('box_1', 'toolbox', 'Box 1', [], [], [], ['node_type_id' => 'toolbox']),
      'box_2' => new DependencyNode('box_2', 'toolbox', 'Box 2', [], [], [], ['node_type_id' => 'toolbox']),
    ], [
      ['box_1', 'box_2', DependencyEdge::TYPE_TOOL_AVAILABILITY],
      ['box_2', 'box_1', DependencyEdge::TYPE_TOOL_AVAILABILITY],
      ['box_2', 'agent_1', DependencyEdge::TYPE_TOOL_AVAILABILITY],
    ]);

    $this->expectException(ToolWiringException::class);
    $this->expectExceptionMessageMatches('/cycle/i');
    (new ToolPlanBuilder($this->flattener()))->build($graph);
  }

  /**
   * A consumer-validator finding is a wiring error too.
   *
   * This is the check the Job-mode path never ran: a tool edge into a node
   * that neither consumes nor forwards tools used to run with the tools
   * silently ignored.
   *
   * Covers spec-registry: RT-TOOL-12 (non-consumer target refused at plan).
   */
  public function testNonConsumerTargetIsRefused(): void {
    $graph = $this->graph([
      'logger_1' => new DependencyNode('logger_1', 'logger', 'Logger'),
      'tool_a' => new DependencyNode('tool_a', 'http_request', 'Web Search'),
    ], [['tool_a', 'logger_1', DependencyEdge::TYPE_TOOL_AVAILABILITY]]);

    $validator = $this->prophesize(ToolConsumerValidatorInterface::class);
    $validator->validate($graph)->willReturn([
      'Node "logger_1" has tools wired to it, but its processor neither consumes nor forwards them.',
    ]);

    $this->expectException(ToolWiringException::class);
    $this->expectExceptionMessage('logger_1');
    (new ToolPlanBuilder($this->flattener(), $validator->reveal()))->build($graph);
  }

  /**
   * A tool's data-fed inputs are recorded on its ref, with their sources.
   *
   * Graph: brand_1 -> fetch_1 (data, into `url`), fetch_1 -> agent_1 (tool).
   * The ref carries `url` fed by brand_1.value, in authored order — the
   * groundwork a forwarding consumer needs to snapshot the value.
   *
   * Covers spec-registry: RT-TOOL-12 (connected inputs recorded per ref).
   */
  public function testConnectedInputsAreRecordedOnTheRef(): void {
    $graph = $this->graph([
      'agent_1' => new DependencyNode('agent_1', 'agent', 'Agent'),
      'fetch_1' => new DependencyNode('fetch_1', 'http_request', 'Fetch'),
      'brand_1' => new DependencyNode('brand_1', 'text', 'Brand'),
      'cfg_1' => new DependencyNode('cfg_1', 'text', 'Config'),
    ], [
      ['brand_1', 'fetch_1', DependencyEdge::TYPE_DATA, 'value', 'url'],
      ['cfg_1', 'fetch_1', DependencyEdge::TYPE_DATA, 'text', 'url'],
      ['fetch_1', 'agent_1', DependencyEdge::TYPE_TOOL_AVAILABILITY],
    ]);

    $plan = (new ToolPlanBuilder($this->flattener()))->build($graph);
    $ref = $plan->getRefs('agent_1')[0];

    $this->assertSame([
      'url' => [
        ['node_id' => 'brand_1', 'port' => 'value'],
        ['node_id' => 'cfg_1', 'port' => 'text'],
      ],
    ], $ref->connected);
  }

  /**
   * A consumer waits for the nodes feeding its tools' wired inputs.
   *
   * Graph: brand_1 -> fetch_1.url (data), fetch_1 -> agent_1 (tool). No
   * authored edge ties brand_1 to agent_1, yet the plan records that agent_1
   * waits for brand_1: its tool is not ready before then.
   *
   * Covers spec-registry: RT-TOOL-13 (tool readiness is decided once, on the
   * plan, for every consumer).
   */
  public function testConsumerWaitsForItsToolsFeeders(): void {
    $graph = $this->graph([
      'agent_1' => new DependencyNode('agent_1', 'agent', 'Agent'),
      'fetch_1' => new DependencyNode('fetch_1', 'http_request', 'Fetch'),
      'brand_1' => new DependencyNode('brand_1', 'text', 'Brand'),
    ], [
      ['brand_1', 'fetch_1', DependencyEdge::TYPE_DATA, 'value', 'url'],
      ['fetch_1', 'agent_1', DependencyEdge::TYPE_TOOL_AVAILABILITY],
    ]);

    $plan = (new ToolPlanBuilder($this->flattener()))->build($graph);

    $this->assertSame(['brand_1'], $plan->getWaitsFor('agent_1'));
  }

  /**
   * A feeder downstream of the consumer (a loop body) is not waited for.
   *
   * Graph: agent_1 -> step_1 (data), step_1 -> fetch_1.url (data), step_1 ->
   * agent_1 (loopback), fetch_1 -> agent_1 (tool). Waiting for step_1 would
   * be a cycle; it is left out and the call-time lookup covers it.
   *
   * Covers spec-registry: RT-TOOL-13 (a loop-body feeder is exempt).
   */
  public function testLoopBodyFeederIsNotWaitedFor(): void {
    $graph = $this->graph([
      'agent_1' => new DependencyNode('agent_1', 'agent', 'Agent'),
      'step_1' => new DependencyNode('step_1', 'processor', 'Step'),
      'fetch_1' => new DependencyNode('fetch_1', 'http_request', 'Fetch'),
    ], [
      ['agent_1', 'step_1', DependencyEdge::TYPE_DATA, 'result', 'data'],
      ['step_1', 'fetch_1', DependencyEdge::TYPE_DATA, 'out', 'url'],
      ['step_1', 'agent_1', DependencyEdge::TYPE_LOOPBACK, 'out', 'loop_back'],
      ['fetch_1', 'agent_1', DependencyEdge::TYPE_TOOL_AVAILABILITY],
    ]);

    $plan = (new ToolPlanBuilder($this->flattener()))->build($graph);

    $this->assertSame([], $plan->getWaitsFor('agent_1'));
    $this->assertSame(['url' => [['node_id' => 'step_1', 'port' => 'out']]], $plan->getRefs('agent_1')[0]->connected);
  }

  /**
   * A workflow exposing two tool ports is refused, not silently collapsed.
   *
   * A caller binds to ONE port and a Run Workflow node publishes ONE reserved
   * tool input, so a second exposure could only be dropped.
   *
   * Covers spec-registry: RT-TOOL-14 (one tool port per component).
   */
  public function testTwoExposedToolPortsAreRefused(): void {
    $graph = $this->graph([
      'agent_1' => new DependencyNode('agent_1', 'agent', 'Agent'),
      'agent_2' => new DependencyNode('agent_2', 'agent', 'Agent 2'),
    ], []);

    $this->expectException(ToolWiringException::class);
    $this->expectExceptionMessage('at most one tool port');
    (new ToolPlanBuilder($this->flattener()))->build($graph, [
      ['name' => 'tools', 'node_id' => 'agent_1', 'port' => 'tool'],
      ['name' => 'more_tools', 'node_id' => 'agent_2', 'port' => 'tool'],
    ]);
  }

  /**
   * Without a flattener, direct edge sources are the leaf set.
   *
   * Dependency-light compiler tests rely on this; the collision rule still
   * applies to the direct set.
   */
  public function testDependencyLightFallbackUsesDirectSources(): void {
    $graph = $this->graph([
      'agent_1' => new DependencyNode('agent_1', 'agent', 'Agent'),
      'tool_a' => new DependencyNode('tool_a', 'http_request', 'Web Search'),
      'tool_b' => new DependencyNode('tool_b', 'calculator', 'Calculator'),
    ], [
      ['tool_a', 'agent_1', DependencyEdge::TYPE_TOOL_AVAILABILITY],
      ['tool_b', 'agent_1', DependencyEdge::TYPE_TOOL_AVAILABILITY],
    ]);

    $plan = (new ToolPlanBuilder())->build($graph);
    $this->assertSame(['tool_a', 'tool_b'], array_map(static fn ($ref): string => $ref->invokerId(), $plan->getRefs('agent_1')));
  }

  /**
   * Tools bound to an exposed tool port on a ToolBox reach its consumers.
   *
   * Graph: search_1 -> box_1 -> agent_1. The workflow exposes box_1.tool as
   * `tools`; the caller binds an external ref to it. agent_1's set is the
   * wired leaf PLUS the bound ref, with both provenances recorded.
   *
   * Covers spec-registry: RT-TOOL-13 (a bound port is a leaf source).
   */
  public function testBoundPortOnBoxForwardsToItsConsumers(): void {
    $graph = $this->graph([
      'agent_1' => new DependencyNode('agent_1', 'agent', 'Agent'),
      'box_1' => new DependencyNode('box_1', 'toolbox', 'Box', [], [], [], ['node_type_id' => 'toolbox']),
      'search_1' => new DependencyNode('search_1', 'http_request', 'Search'),
    ], [
      ['search_1', 'box_1', DependencyEdge::TYPE_TOOL_AVAILABILITY],
      ['box_1', 'agent_1', DependencyEdge::TYPE_TOOL_AVAILABILITY],
    ]);
    $inputPorts = [['name' => 'tools', 'node_id' => 'box_1', 'port' => 'tool']];
    $binding = new ToolPlanBinding('tools', [ToolRef::externalNode('parent_wf', 'http_1')], [
      'bound_by' => ToolPlan::BOUND_BY_PARENT,
      'workflow_id' => 'parent_wf',
      'node_id' => 'sub_1',
      'execution_id' => '7',
    ]);

    $plan = (new ToolPlanBuilder($this->flattener()))->build($graph, $inputPorts, $binding);

    $this->assertSame(['agent_1'], $plan->consumerIds());
    $this->assertSame(
      ['search_1', 'parent_wf::http_1'],
      array_map(static fn ($ref): string => $ref->invokerId(), $plan->getRefs('agent_1')),
    );
    $this->assertSame([
      ['bound_by' => ToolPlan::BOUND_BY_EDGES],
      [
        'port' => 'tools',
        'bound_by' => ToolPlan::BOUND_BY_PARENT,
        'workflow_id' => 'parent_wf',
        'node_id' => 'sub_1',
        'execution_id' => '7',
      ],
    ], $plan->getProvenance('agent_1'));
  }

  /**
   * Tools bound directly to a consumer's exposed tool port are its tools.
   *
   * The consumer has NO tool edges of its own, so without the binding it
   * would have no entry at all.
   */
  public function testBoundPortOnConsumerGivesItTheTools(): void {
    $graph = $this->graph([
      'agent_1' => new DependencyNode('agent_1', 'agent', 'Agent'),
    ], []);
    $binding = new ToolPlanBinding('tools', [ToolRef::externalNode('parent_wf', 'http_1')], [
      'bound_by' => ToolPlan::BOUND_BY_API,
      'uid' => 3,
    ]);

    $plan = (new ToolPlanBuilder($this->flattener()))->build(
      $graph,
      [['name' => 'tools', 'node_id' => 'agent_1', 'port' => 'tool']],
      $binding,
    );

    $this->assertSame(['parent_wf::http_1'], array_map(static fn ($ref): string => $ref->invokerId(), $plan->getRefs('agent_1')));
    $this->assertSame([['port' => 'tools', 'bound_by' => ToolPlan::BOUND_BY_API, 'uid' => 3]], $plan->getProvenance('agent_1'));
  }

  /**
   * An exposed tool port nobody bound runs empty and says so.
   *
   * DF9 D3: a component stays runnable; the consumer's entry records
   * `bound_by: none` for the port instead of failing.
   *
   * Covers spec-registry: RT-TOOL-14 (unbound tool port runs empty).
   */
  public function testUnboundToolPortRunsEmptyWithNoneProvenance(): void {
    $graph = $this->graph([
      'agent_1' => new DependencyNode('agent_1', 'agent', 'Agent'),
      'box_1' => new DependencyNode('box_1', 'toolbox', 'Box', [], [], [], ['node_type_id' => 'toolbox']),
    ], [
      ['box_1', 'agent_1', DependencyEdge::TYPE_TOOL_AVAILABILITY],
    ]);

    $plan = (new ToolPlanBuilder($this->flattener()))->build(
      $graph,
      [['name' => 'tools', 'node_id' => 'box_1', 'port' => 'tool']],
    );

    $this->assertSame(['agent_1'], $plan->consumerIds());
    $this->assertSame([], $plan->getRefs('agent_1'));
    $this->assertSame([['bound_by' => ToolPlan::BOUND_BY_NONE, 'port' => 'tools']], $plan->getProvenance('agent_1'));
  }

  /**
   * A binding naming a port the workflow does not expose as a tool port fails.
   *
   * Covers spec-registry: RT-TOOL-13 (binding to a non-tool port refused).
   */
  public function testBindingToNonToolPortIsRefused(): void {
    $graph = $this->graph([
      'agent_1' => new DependencyNode('agent_1', 'agent', 'Agent'),
    ], []);
    $binding = new ToolPlanBinding('prompt', [ToolRef::externalNode('parent_wf', 'http_1')], ['bound_by' => ToolPlan::BOUND_BY_API]);

    $this->expectException(ToolWiringException::class);
    $this->expectExceptionMessage('exposes no tool port of that name');
    (new ToolPlanBuilder($this->flattener()))->build(
      $graph,
      [['name' => 'prompt', 'node_id' => 'agent_1', 'port' => 'systemPrompt']],
      $binding,
    );
  }

  /**
   * A binding naming a port that is not exposed at all fails the same way.
   */
  public function testBindingToAnUnexposedPortIsRefused(): void {
    $graph = $this->graph(['agent_1' => new DependencyNode('agent_1', 'agent', 'Agent')], []);
    $binding = new ToolPlanBinding('tools', [], ['bound_by' => ToolPlan::BOUND_BY_API]);

    $this->expectException(ToolWiringException::class);
    (new ToolPlanBuilder($this->flattener()))->build($graph, [], $binding);
  }

  /**
   * A bound `node` ref must name a node of this workflow.
   */
  public function testBoundNodeRefMustResolve(): void {
    $graph = $this->graph(['agent_1' => new DependencyNode('agent_1', 'agent', 'Agent')], []);
    $binding = new ToolPlanBinding('tools', [ToolRef::node('ghost')], ['bound_by' => ToolPlan::BOUND_BY_API]);

    $this->expectException(ToolWiringException::class);
    $this->expectExceptionMessage('not a node of this workflow');
    (new ToolPlanBuilder($this->flattener()))->build(
      $graph,
      [['name' => 'tools', 'node_id' => 'agent_1', 'port' => 'tool']],
      $binding,
    );
  }

  /**
   * A bound external ref into a workflow that does not exist is refused.
   *
   * Only when the builder can look workflows up (entity access wired).
   */
  public function testBoundExternalRefIntoMissingWorkflowIsRefused(): void {
    $graph = $this->graph(['agent_1' => new DependencyNode('agent_1', 'agent', 'Agent')], []);
    $workflowStorage = $this->prophesize(EntityStorageInterface::class);
    $workflowStorage->load('gone_wf')->willReturn(NULL);
    $nodeTypeStorage = $this->prophesize(EntityStorageInterface::class);
    $nodeTypeStorage->load(Argument::any())->willReturn(NULL);
    $etm = $this->prophesize(EntityTypeManagerInterface::class);
    $etm->getStorage('flowdrop_workflow')->willReturn($workflowStorage->reveal());
    $etm->getStorage('flowdrop_node_type')->willReturn($nodeTypeStorage->reveal());
    $pm = $this->prophesize(FlowDropNodeProcessorPluginManager::class);
    $builder = new ToolPlanBuilder(NULL, NULL, $pm->reveal(), $etm->reveal());
    $binding = new ToolPlanBinding('tools', [ToolRef::externalNode('gone_wf', 'http_1')], ['bound_by' => ToolPlan::BOUND_BY_API]);

    $this->expectException(ToolWiringException::class);
    $this->expectExceptionMessage('does not exist');
    $builder->build($graph, [['name' => 'tools', 'node_id' => 'agent_1', 'port' => 'tool']], $binding);
  }

  /**
   * A binding whose target cannot take tools is refused.
   */
  public function testBindingToNonConsumerTargetIsRefused(): void {
    $graph = $this->graph(['logger_1' => new DependencyNode('logger_1', 'logger', 'Logger')], []);
    $validator = $this->prophesize(ToolConsumerValidatorInterface::class);
    $validator->validate($graph)->willReturn([]);
    $validator->acceptsTools('logger_1', $graph)->willReturn(FALSE);
    $binding = new ToolPlanBinding('tools', [], ['bound_by' => ToolPlan::BOUND_BY_API]);

    $this->expectException(ToolWiringException::class);
    $this->expectExceptionMessage('neither consumes tools nor forwards them');
    (new ToolPlanBuilder($this->flattener(), $validator->reveal()))->build(
      $graph,
      [['name' => 'tools', 'node_id' => 'logger_1', 'port' => 'tool']],
      $binding,
    );
  }

  /**
   * Tools wired into a forwarding consumer whose target cannot take them fail.
   *
   * The consumer check passes (a Run Workflow node IS a consumer), so this is
   * its own refusal: otherwise the tools would reach a child with no tool
   * port and be dropped silently.
   *
   * Covers spec-registry: RT-TOOL-13 (forwarding into a portless child is
   * refused).
   */
  public function testToolsIntoForwardingConsumerWithoutTargetPortAreRefused(): void {
    $graph = $this->graph([
      'sub_1' => new DependencyNode('sub_1', 'flowdrop_workflow_executor:flowdrop_workflow:child', 'Run child', [], [], [], ['node_type_id' => 'workflow_child']),
      'tool_a' => new DependencyNode('tool_a', 'http_request', 'Web Search'),
    ], [['tool_a', 'sub_1', DependencyEdge::TYPE_TOOL_AVAILABILITY]]);

    $nodeType = $this->prophesize(FlowDropNodeTypeInterface::class);
    $nodeType->getExecutorPlugin()->willReturn('child_plugin');
    $storage = $this->prophesize(EntityStorageInterface::class);
    $storage->load(Argument::any())->willReturn(NULL);
    $storage->load('workflow_child')->willReturn($nodeType->reveal());
    $etm = $this->prophesize(EntityTypeManagerInterface::class);
    $etm->getStorage('flowdrop_node_type')->willReturn($storage->reveal());
    $pm = $this->prophesize(FlowDropNodeProcessorPluginManager::class);
    $pm->getDefinition(Argument::any(), FALSE)->willReturn(NULL);
    $pm->definitionClassImplements('child_plugin', ToolForwardingConsumerInterface::class)->willReturn(TRUE);
    $forwarding = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $forwarding->willImplement(ToolForwardingConsumerInterface::class);
    $forwarding->acceptsForwardedTools()->willReturn(FALSE);
    $pm->createInstance('child_plugin')->willReturn($forwarding->reveal());

    $this->expectException(ToolWiringException::class);
    $this->expectExceptionMessage('exposes no tool port');
    (new ToolPlanBuilder(NULL, NULL, $pm->reveal(), $etm->reveal()))->build($graph);
  }

  /**
   * The same wiring into a forwarding consumer whose target takes tools plans.
   */
  public function testToolsIntoForwardingConsumerWithTargetPortPlan(): void {
    $graph = $this->graph([
      'sub_1' => new DependencyNode('sub_1', 'flowdrop_workflow_executor:flowdrop_workflow:child', 'Run child', [], [], [], ['node_type_id' => 'workflow_child']),
      'tool_a' => new DependencyNode('tool_a', 'http_request', 'Web Search'),
    ], [['tool_a', 'sub_1', DependencyEdge::TYPE_TOOL_AVAILABILITY]]);

    $nodeType = $this->prophesize(FlowDropNodeTypeInterface::class);
    $nodeType->getExecutorPlugin()->willReturn('child_plugin');
    $storage = $this->prophesize(EntityStorageInterface::class);
    $storage->load(Argument::any())->willReturn(NULL);
    $storage->load('workflow_child')->willReturn($nodeType->reveal());
    $etm = $this->prophesize(EntityTypeManagerInterface::class);
    $etm->getStorage('flowdrop_node_type')->willReturn($storage->reveal());
    $pm = $this->prophesize(FlowDropNodeProcessorPluginManager::class);
    $pm->getDefinition(Argument::any(), FALSE)->willReturn(NULL);
    $pm->definitionClassImplements('child_plugin', ToolForwardingConsumerInterface::class)->willReturn(TRUE);
    $forwarding = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $forwarding->willImplement(ToolForwardingConsumerInterface::class);
    $forwarding->acceptsForwardedTools()->willReturn(TRUE);
    $pm->createInstance('child_plugin')->willReturn($forwarding->reveal());

    $plan = (new ToolPlanBuilder(NULL, NULL, $pm->reveal(), $etm->reveal()))->build($graph);
    $this->assertSame(['tool_a'], array_map(static fn ($ref): string => $ref->invokerId(), $plan->getRefs('sub_1')));
  }

}
