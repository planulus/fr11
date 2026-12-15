<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Tool;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop\DTO\Tool\ToolPlan;
use Drupal\flowdrop\DTO\Tool\ToolRef;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyNode;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeServiceInterface;
use Drupal\flowdrop_runtime\Service\Tool\ToolCollectionFactory;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;

/**
 * Tests the ToolCollectionFactory: a plan entry becomes live bindings.
 *
 * Description/schema reading is exercised in depth by ToolProjectorTest (the
 * deprecated adapter delegates here); these cases pin what the factory adds —
 * hydration from a plan rather than a graph walk, and pinned inputs.
 */
#[CoversClass(ToolCollectionFactory::class)]
#[Group('flowdrop_runtime')]
class ToolCollectionFactoryTest extends UnitTestCase {

  use ProphecyTrait;
  use FlowDropArrayAssertionsTrait;

  /**
   * A graph with no edges at all: hydration reads the PLAN, not the wiring.
   */
  private function edgelessGraph(): DependencyGraph {
    return new DependencyGraph(
      nodes: [
        'agent_1' => new DependencyNode('agent_1', 'agent', 'Agent'),
        'fetch_1' => new DependencyNode('fetch_1', 'http_type', 'Fetch', [], [], [], ['node_type_id' => 'http_type']),
        'calc_1' => new DependencyNode('calc_1', 'calc_type', 'Calculator'),
      ],
      edges: [],
      incomingEdgeIndex: [],
      outgoingEdgeIndex: [],
    );
  }

  /**
   * A factory whose `http_type` describes a two-param tool.
   */
  private function factory(): ToolCollectionFactory {
    $nodeType = $this->prophesize(FlowDropNodeTypeInterface::class);
    $nodeType->getExecutorPlugin()->willReturn('http_plugin');
    $nodeType->getParameters()->willReturn([
      'url' => ['connectable' => TRUE],
      'query' => ['connectable' => TRUE],
    ]);
    $storage = $this->prophesize(EntityStorageInterface::class);
    $storage->load(Argument::any())->willReturn(NULL);
    $storage->load('http_type')->willReturn($nodeType->reveal());
    $etm = $this->prophesize(EntityTypeManagerInterface::class);
    $etm->getStorage('flowdrop_node_type')->willReturn($storage->reveal());

    $processor = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $processor->getDescription()->willReturn('Fetches a URL');
    $processor->getParameterSchema()->willReturn([
      'type' => 'object',
      'properties' => [
        'url' => ['type' => 'string'],
        'query' => ['type' => 'string'],
      ],
      'required' => ['url'],
    ]);
    $pm = $this->prophesize(FlowDropNodeProcessorPluginManager::class);
    $pm->createInstance('http_plugin')->willReturn($processor->reveal());

    return new ToolCollectionFactory(
      $pm->reveal(),
      $etm->reveal(),
      $this->prophesize(NodeRuntimeServiceInterface::class)->reveal(),
      $this->prophesize(LoggerInterface::class)->reveal(),
    );
  }

  /**
   * The plan entry — not the graph's edges — decides the consumer's tools.
   *
   * Covers spec-registry: RT-TOOL-12 (orchestrators hydrate from the plan).
   */
  public function testHydratesThePlanEntryNotTheWiring(): void {
    $plan = (new ToolPlan())->withConsumer('agent_1', [
      ToolRef::node('fetch_1'),
      ToolRef::node('calc_1'),
    ], [['bound_by' => ToolPlan::BOUND_BY_EDGES]]);

    $tools = $this->factory()->hydrate($plan, 'agent_1', $this->edgelessGraph(), new NodeExecutionContext('w', 'p', []), 'exec1');

    $this->assertCount(2, $tools);
    $fetch = $tools->get('fetch');
    $this->assertNotNull($fetch);
    $this->assertSame('fetch_1', $fetch->getNodeId());
    $this->assertSame('calc_1', $tools->get('calculator')?->getNodeId());
    $this->assertSame('Fetch — Fetches a URL', $fetch->getDescription());
    $properties = $this->assertArrayPathArray($fetch->getInputSchema(), 'properties');
    $this->assertSame(['url', 'query'], array_keys($properties));
  }

  /**
   * A node without a plan entry hydrates to an empty collection.
   */
  public function testNoEntryMeansNoTools(): void {
    $tools = $this->factory()->hydrate(new ToolPlan(), 'agent_1', $this->edgelessGraph(), new NodeExecutionContext('w', 'p', []), 'exec1');
    $this->assertCount(0, $tools);
  }

  /**
   * A caller-pinned input is withheld from the model's schema.
   *
   * The same standing a wired input has (DATA-11): the caller filled it, so
   * the model is neither offered it nor able to override it.
   *
   * Covers spec-registry: RT-TOOL-13 (pinned args withheld from the schema).
   */
  public function testPinnedArgsAreWithheldFromTheSchema(): void {
    $plan = (new ToolPlan())->withConsumer('agent_1', [
      ToolRef::node('fetch_1')->withPinnedArgs(['url' => 'https://pinned.example']),
    ], []);

    $tools = $this->factory()->hydrate($plan, 'agent_1', $this->edgelessGraph(), new NodeExecutionContext('w', 'p', []), 'exec1');
    $schema = $tools->get('fetch')?->getInputSchema() ?? [];

    $this->assertSame(['query'], array_keys($this->assertArrayPathArray($schema, 'properties')));
    $this->assertSame([], $schema['required']);
  }

  /**
   * A ref naming a node the graph does not have is skipped, not fatal.
   */
  public function testMissingNodeIsSkipped(): void {
    $plan = (new ToolPlan())->withConsumer('agent_1', [
      ToolRef::node('gone_1'),
      ToolRef::node('calc_1'),
    ], []);

    $tools = $this->factory()->hydrate($plan, 'agent_1', $this->edgelessGraph(), new NodeExecutionContext('w', 'p', []), 'exec1');
    $this->assertCount(1, $tools);
    $this->assertTrue($tools->has('calculator'));
  }

  /**
   * An external ref hydrates from the referenced workflow, qualified.
   *
   * The node is loaded from ANOTHER workflow's graph, described from its own
   * node type, and bound under its qualified invoker id so it can never
   * shadow a same-named node of this run — while its pinned input is
   * withheld from the model exactly like a wired one.
   *
   * Covers spec-registry: RT-TOOL-13 (external tools hydrate in this run).
   */
  public function testExternalRefHydratesFromTheReferencedWorkflow(): void {
    $parent = $this->prophesize(WorkflowDefinitionInterface::class);
    $parent->getChanged()->willReturn(1);
    $parent->getGraphData()->willReturn([
      'id' => 'parent_wf',
      'nodes' => [
        [
          'id' => 'fetch_1',
          'type' => 'universalNode',
          'data' => [
            'label' => 'Parent Fetch',
            'config' => [],
            'metadata' => ['node_type_id' => 'http_type', 'executor_plugin' => 'http_plugin'],
          ],
        ],
      ],
      'edges' => [],
    ]);
    $workflowStorage = $this->prophesize(EntityStorageInterface::class);
    $workflowStorage->load('parent_wf')->willReturn($parent->reveal());

    $nodeType = $this->prophesize(FlowDropNodeTypeInterface::class);
    $nodeType->getExecutorPlugin()->willReturn('http_plugin');
    $nodeType->getParameters()->willReturn([
      'url' => ['connectable' => TRUE],
      'query' => ['connectable' => TRUE],
    ]);
    $nodeTypeStorage = $this->prophesize(EntityStorageInterface::class);
    $nodeTypeStorage->load(Argument::any())->willReturn(NULL);
    $nodeTypeStorage->load('http_type')->willReturn($nodeType->reveal());
    $etm = $this->prophesize(EntityTypeManagerInterface::class);
    $etm->getStorage('flowdrop_node_type')->willReturn($nodeTypeStorage->reveal());
    $etm->getStorage('flowdrop_workflow')->willReturn($workflowStorage->reveal());

    $processor = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $processor->getDescription()->willReturn('Fetches a URL');
    $processor->getParameterSchema()->willReturn([
      'type' => 'object',
      'properties' => ['url' => ['type' => 'string'], 'query' => ['type' => 'string']],
    ]);
    $pm = $this->prophesize(FlowDropNodeProcessorPluginManager::class);
    $pm->createInstance('http_plugin')->willReturn($processor->reveal());

    $factory = new ToolCollectionFactory(
      $pm->reveal(),
      $etm->reveal(),
      $this->prophesize(NodeRuntimeServiceInterface::class)->reveal(),
      $this->prophesize(LoggerInterface::class)->reveal(),
    );
    $plan = (new ToolPlan())->withConsumer('agent_1', [
      ToolRef::externalNode('parent_wf', 'fetch_1', ['url' => 'https://pinned.example']),
    ], []);

    $tools = $factory->hydrate($plan, 'agent_1', $this->edgelessGraph(), new NodeExecutionContext('w', 'p', []), 'exec1');

    $binding = $tools->get('parent_fetch');
    $this->assertNotNull($binding, 'Named after the external node\'s label.');
    $this->assertSame('parent_wf::fetch_1', $binding->getNodeId());
    $this->assertSame(['query'], array_keys($this->assertArrayPathArray($binding->getInputSchema(), 'properties')));
  }

  /**
   * An external ref into a workflow that no longer exists is skipped.
   */
  public function testExternalRefIntoMissingWorkflowIsSkipped(): void {
    $workflowStorage = $this->prophesize(EntityStorageInterface::class);
    $workflowStorage->load('gone_wf')->willReturn(NULL);
    $nodeTypeStorage = $this->prophesize(EntityStorageInterface::class);
    $nodeTypeStorage->load(Argument::any())->willReturn(NULL);
    $etm = $this->prophesize(EntityTypeManagerInterface::class);
    $etm->getStorage('flowdrop_node_type')->willReturn($nodeTypeStorage->reveal());
    $etm->getStorage('flowdrop_workflow')->willReturn($workflowStorage->reveal());
    $factory = new ToolCollectionFactory(
      $this->prophesize(FlowDropNodeProcessorPluginManager::class)->reveal(),
      $etm->reveal(),
      $this->prophesize(NodeRuntimeServiceInterface::class)->reveal(),
      $this->prophesize(LoggerInterface::class)->reveal(),
    );
    $plan = (new ToolPlan())->withConsumer('agent_1', [
      ToolRef::externalNode('gone_wf', 'fetch_1'),
      ToolRef::node('calc_1'),
    ], []);

    $tools = $factory->hydrate($plan, 'agent_1', $this->edgelessGraph(), new NodeExecutionContext('w', 'p', []), 'exec1');

    $this->assertCount(1, $tools);
    $this->assertTrue($tools->has('calculator'));
  }

}
