<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Compiler;

use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\NonExecutableNodeProcessorInterface;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop_runtime\DTO\Compiler\ExcludedNode;
use Drupal\flowdrop_runtime\Service\Compiler\WorkflowCompiler;
use Drupal\flowdrop_runtime\Exception\CompilationException;
use Drupal\Tests\UnitTestCase;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;

/**
 * Tests the WorkflowCompiler service.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
class WorkflowCompilerTest extends UnitTestCase {

  /**
   * Test successful workflow compilation.
   *
   * Covers spec-registry: CMP-1 (compile yields graphs plus mappings).
   */
  public function testSuccessfulCompilation(): void {
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);
    $loggerFactory->method("get")->willReturn($logger);

    $compiler = new WorkflowCompiler($loggerFactory);

    $workflow = [
      "id" => "test_workflow",
      "nodes" => [
        [
          "id" => "node1",
          "type" => "text_input",
          "config" => ["text" => "Hello"],
        ],
        [
          "id" => "node2",
          "type" => "text_processor",
          "config" => ["operation" => "uppercase"],
        ],
      ],
      "connections" => [
        [
          "source" => "node1",
          "target" => "node2",
        ],
      ],
    ];

    $compiledWorkflow = $compiler->compile($workflow);

    $this->assertEquals("test_workflow", $compiledWorkflow->getWorkflowId());
    $this->assertCount(2, $compiledWorkflow->getNodeMappings());
    $this->assertCount(2, $compiledWorkflow->getExecutionGraph()->getExecutionOrder());
  }

  /**
   * Test compilation with missing workflow ID.
   *
   * Covers spec-registry: CMP-3 (missing workflow id fails compile).
   */
  public function testCompilationWithMissingWorkflowId(): void {
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);
    $loggerFactory->method("get")->willReturn($logger);

    $compiler = new WorkflowCompiler($loggerFactory);

    $workflow = [
      "nodes" => [
        [
          "id" => "node1",
          "type" => "text_input",
        ],
      ],
    ];

    $this->expectException(CompilationException::class);
    $this->expectExceptionMessage("Workflow must have an ID");
    $compiler->compile($workflow);
  }

  /**
   * Test compilation with missing nodes.
   *
   * Covers spec-registry: CMP-3 (a workflow needs at least one node).
   */
  public function testCompilationWithMissingNodes(): void {
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);
    $loggerFactory->method("get")->willReturn($logger);

    $compiler = new WorkflowCompiler($loggerFactory);

    $workflow = [
      "id" => "test_workflow",
    ];

    $this->expectException(CompilationException::class);
    $this->expectExceptionMessage("Workflow must have at least one node");
    $compiler->compile($workflow);
  }

  /**
   * Test compilation with node missing ID.
   *
   * Covers spec-registry: CMP-3 (every node must carry an id).
   */
  public function testCompilationWithNodeMissingId(): void {
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);
    $loggerFactory->method("get")->willReturn($logger);

    $compiler = new WorkflowCompiler($loggerFactory);

    $workflow = [
      "id" => "test_workflow",
      "nodes" => [
        [
          "type" => "text_input",
        ],
      ],
    ];

    $this->expectException(CompilationException::class);
    $this->expectExceptionMessage("All nodes must have an ID");
    $compiler->compile($workflow);
  }

  /**
   * Test compilation with node missing type.
   *
   * Covers spec-registry: CMP-3 (every node must carry a type).
   */
  public function testCompilationWithNodeMissingType(): void {
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);
    $loggerFactory->method("get")->willReturn($logger);

    $compiler = new WorkflowCompiler($loggerFactory);

    $workflow = [
      "id" => "test_workflow",
      "nodes" => [
        [
          "id" => "node1",
        ],
      ],
    ];

    $this->expectException(CompilationException::class);
    $this->expectExceptionMessage("Node node1 must have a type");
    $compiler->compile($workflow);
  }

  /**
   * The re-wrap preserves the inner exception and prefixes its message once.
   *
   * Every stage runs inside one try-block, so a caller never sees the inner
   * failure type — it always receives a CompilationException whose message is
   * `Workflow compilation failed: <inner>` and whose getPrevious() is the
   * original. That is the whole observable contract: the cause is not lost
   * (it stays reachable and logged) and the prefix appears exactly once, even
   * when the inner exception is itself a CompilationException.
   *
   * Covers spec-registry: CMP-1 (inner throws are re-wrapped, cause kept).
   */
  public function testInnerFailureIsRewrappedWithTheCausePreserved(): void {
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);
    $loggerFactory->method("get")->willReturn($logger);

    $compiler = new WorkflowCompiler($loggerFactory);

    try {
      // A precondition failure (CMP-3): the inner throw is a
      // CompilationException, so this also pins that the prefix is not
      // doubled for the nested-same-type case.
      $compiler->compile([
        "id" => "wrap_probe",
        "nodes" => [["id" => "node1"]],
      ]);
      $this->fail('Expected the compilation to fail.');
    }
    catch (CompilationException $e) {
      $this->assertSame('Workflow compilation failed: Node node1 must have a type', $e->getMessage());
      $this->assertSame(0, $e->getCode());
      $previous = $e->getPrevious();
      $this->assertInstanceOf(CompilationException::class, $previous);
      $this->assertSame('Node node1 must have a type', $previous->getMessage());
      $this->assertNull($previous->getPrevious());
    }
  }

  /**
   * Test compilation with circular dependencies.
   *
   * Covers spec-registry: CMP-5 (a plain data cycle is a hard error).
   */
  public function testCompilationWithCircularDependencies(): void {
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);
    $loggerFactory->method("get")->willReturn($logger);

    $compiler = new WorkflowCompiler($loggerFactory);

    $workflow = [
      "id" => "test_workflow",
      "nodes" => [
        [
          "id" => "node1",
          "type" => "text_input",
        ],
        [
          "id" => "node2",
          "type" => "text_processor",
        ],
      ],
      "connections" => [
        [
          "source" => "node1",
          "target" => "node2",
        ],
        [
          "source" => "node2",
          "target" => "node1",
        ],
      ],
    ];

    $this->expectException(CompilationException::class);
    $this->expectExceptionMessage("Circular dependency detected in workflow");
    $compiler->compile($workflow);
  }

  /**
   * Test execution graph generation.
   *
   * Covers spec-registry: CMP-1 (execution graph is a compile artifact).
   */
  public function testExecutionGraphGeneration(): void {
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);
    $loggerFactory->method("get")->willReturn($logger);

    $compiler = new WorkflowCompiler($loggerFactory);

    $workflow = [
      "id" => "test_workflow",
      "nodes" => [
        [
          "id" => "node1",
          "type" => "text_input",
        ],
        [
          "id" => "node2",
          "type" => "text_processor",
        ],
        [
          "id" => "node3",
          "type" => "text_output",
        ],
      ],
      "connections" => [
        [
          "source" => "node1",
          "target" => "node2",
        ],
        [
          "source" => "node2",
          "target" => "node3",
        ],
      ],
    ];

    $compiledWorkflow = $compiler->compile($workflow);
    $executionGraph = $compiledWorkflow->getExecutionGraph();

    // Check execution order.
    $this->assertEquals(["node1", "node2", "node3"], $executionGraph->getExecutionOrder());

    // Check root nodes.
    $rootNodes = $executionGraph->getRootNodes();
    $this->assertContains("node1", $rootNodes);

    // Check leaf nodes.
    $leafNodes = $executionGraph->getLeafNodes();
    $this->assertContains("node3", $leafNodes);

    // Check node properties via ExecutionNode.
    $node1 = $executionGraph->getNode("node1");
    $this->assertNotNull($node1);
    $this->assertTrue($node1->isRoot());

    $node3 = $executionGraph->getNode("node3");
    $this->assertNotNull($node3);
    $this->assertTrue($node3->isLeaf());
  }

  /**
   * Kahn ties are broken by definition order — an artifact, not a guarantee.
   *
   * The topological sort seeds its queue by iterating the in-degree map and
   * appends newly-freed nodes in the order they appear in the node data, so
   * nodes that are mutually independent come out in the order the workflow
   * happens to list them. Both cases below are built so id-sorting would give
   * a different, alphabetical answer — proving the order tracks definition
   * order and nothing else.
   *
   * This is an ARTIFACT of the implementation, not a contract authors may
   * lean on: independent nodes have no defined relative order, and the only
   * ordering promise is that a node never runs before its dependencies. The
   * test exists to make a change here visible, not to freeze it.
   *
   * Covers spec-registry: CMP-8 (Kahn order; ties follow definition order,
   * not node id)
   */
  public function testTopologicalOrderBreaksTiesByDefinitionOrder(): void {
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);
    $loggerFactory->method("get")->willReturn($logger);

    $compiler = new WorkflowCompiler($loggerFactory);

    // Three independent roots, listed in reverse-alphabetical order.
    $roots = $compiler->compile([
      "id" => "tie_roots",
      "nodes" => [
        ["id" => "zulu", "type" => "probe"],
        ["id" => "mike", "type" => "probe"],
        ["id" => "alpha", "type" => "probe"],
      ],
      "connections" => [],
    ]);

    $this->assertSame(
      ["zulu", "mike", "alpha"],
      $roots->getExecutionGraph()->getExecutionOrder(),
      "Independent nodes come out in definition order, not sorted by id.",
    );

    // A fan-out: both branches are freed by the same predecessor, so they tie.
    $fanOut = $compiler->compile([
      "id" => "tie_fan_out",
      "nodes" => [
        ["id" => "root", "type" => "probe"],
        ["id" => "zulu", "type" => "probe"],
        ["id" => "alpha", "type" => "probe"],
      ],
      "connections" => [
        ["source" => "root", "target" => "zulu"],
        ["source" => "root", "target" => "alpha"],
      ],
    ]);

    $this->assertSame(
      ["root", "zulu", "alpha"],
      $fanOut->getExecutionGraph()->getExecutionOrder(),
      "Siblings freed together keep their definition order; the dependency "
      . "itself still comes first.",
    );
  }

  /**
   * Test dependency graph generation.
   *
   * Covers spec-registry: CMP-1 (dependency graph is a compile artifact).
   */
  public function testDependencyGraphGeneration(): void {
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);
    $loggerFactory->method("get")->willReturn($logger);

    $compiler = new WorkflowCompiler($loggerFactory);

    $workflow = [
      "id" => "test_workflow",
      "nodes" => [
        [
          "id" => "node1",
          "type" => "text_input",
        ],
        [
          "id" => "node2",
          "type" => "text_processor",
        ],
        [
          "id" => "node3",
          "type" => "text_output",
        ],
      ],
      "connections" => [
        [
          "source" => "node1",
          "target" => "node2",
        ],
        [
          "source" => "node2",
          "target" => "node3",
        ],
      ],
    ];

    $compiledWorkflow = $compiler->compile($workflow);
    $dependencyGraph = $compiledWorkflow->getDependencyGraph();

    // Check all nodes exist.
    $this->assertTrue($dependencyGraph->hasNode("node1"));
    $this->assertTrue($dependencyGraph->hasNode("node2"));
    $this->assertTrue($dependencyGraph->hasNode("node3"));

    // Check parent/child relationships.
    $node2Parents = $dependencyGraph->getParentIds("node2");
    $this->assertContains("node1", $node2Parents);

    $node2Children = $dependencyGraph->getChildIds("node2");
    $this->assertContains("node3", $node2Children);

    // Check root and leaf nodes.
    $rootNodeIds = $dependencyGraph->getRootNodeIds();
    $this->assertContains("node1", $rootNodeIds);

    $leafNodeIds = $dependencyGraph->getLeafNodeIds();
    $this->assertContains("node3", $leafNodeIds);
  }

  /**
   * Test node mapping generation.
   *
   * This test uses the frontend JSON format where:
   * - node.data.config contains the configuration
   * - node.data.label contains the display label
   * - node.data.metadata.executor_plugin contains the actual processor ID
   * - node.data.metadata.description contains the description.
   *
   * Covers spec-registry: CMP-1 (node mappings are a compile artifact).
   */
  public function testNodeMappingGeneration(): void {
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);
    $loggerFactory->method("get")->willReturn($logger);

    $compiler = new WorkflowCompiler($loggerFactory);

    // Use the frontend JSON format that WorkflowNodeDTO expects.
    $workflow = [
      "id" => "test_workflow",
      "nodes" => [
        [
          "id" => "node1",
          "type" => "universalNode",
          "data" => [
            "label" => "Input Node",
            "config" => ["text" => "Hello"],
            "metadata" => [
              "node_type_id" => "text_input",
              "executor_plugin" => "text_input",
              "description" => "Input text node",
            ],
          ],
        ],
      ],
    ];

    $compiledWorkflow = $compiler->compile($workflow);
    $nodeMapping = $compiledWorkflow->getNodeMapping("node1");

    $this->assertNotNull($nodeMapping);
    $this->assertEquals("node1", $nodeMapping->getNodeId());
    $this->assertEquals("text_input", $nodeMapping->getProcessorId());
    $this->assertEquals(["text" => "Hello"], $nodeMapping->getConfig());
    $this->assertEquals("Input Node", $nodeMapping->getLabel());
    $this->assertEquals("Input text node", $nodeMapping->getDescription());
  }

  /**
   * Test compiled workflow validation.
   */
  public function testCompiledWorkflowValidation(): void {
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);
    $loggerFactory->method("get")->willReturn($logger);

    $compiler = new WorkflowCompiler($loggerFactory);

    $workflow = [
      "id" => "test_workflow",
      "nodes" => [
        [
          "id" => "node1",
          "type" => "text_input",
        ],
        [
          "id" => "node2",
          "type" => "text_processor",
        ],
      ],
      "connections" => [
        [
          "source" => "node1",
          "target" => "node2",
        ],
      ],
    ];

    $compiledWorkflow = $compiler->compile($workflow);
    $this->assertTrue($compiler->validateCompiledWorkflow($compiledWorkflow));
  }

  /**
   * Test that a non-executable processor (e.g. Note) is excluded.
   *
   * The Note node is wired to a real upstream node, yet must still be
   * excluded — intent declared on the processor beats graph topology.
   *
   * Covers spec-registry: CMP-6 (NonExecutable nodes are always excluded).
   */
  public function testNonExecutableNodeIsExcluded(): void {
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);
    $loggerFactory->method("get")->willReturn($logger);

    $pluginManager = $this->createMock(FlowDropNodeProcessorPluginManager::class);
    $pluginManager->method("definitionClassImplements")->willReturnCallback(
      fn(string $id, string $interface) => $id === "note"
        && is_a(TestNonExecutableProcessor::class, $interface, TRUE)
    );

    $compiler = new WorkflowCompiler($loggerFactory, NULL, NULL, $pluginManager);

    $workflow = [
      "id" => "test_workflow",
      "nodes" => [
        ["id" => "input", "type" => "text_input"],
        ["id" => "mynote", "type" => "note"],
      ],
      "connections" => [
        ["source" => "input", "target" => "mynote"],
      ],
    ];

    $executionGraph = $compiler->compile($workflow)->getExecutionGraph();

    $excluded = $executionGraph->getExcludedNode("mynote");
    $this->assertNotNull($excluded);
    $this->assertSame(ExcludedNode::REASON_NON_EXECUTABLE, $excluded->getReason());
    $this->assertNotContains("mynote", $executionGraph->getExecutionOrder());
    // The ordinary upstream node is unaffected.
    $this->assertContains("input", $executionGraph->getExecutionOrder());
  }

  /**
   * Test that a lone edge-free executable node is included as a lone root.
   *
   * A single-node workflow (or a node not yet wired to anything) has no edges
   * at all. It must still compile into an executable root — an edge-free
   * executable node is not an "orphan" to be dropped.
   *
   * Covers spec-registry: CMP-6 (an edge-free node is executed).
   */
  public function testLoneEdgeFreeNodeIsIncluded(): void {
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);
    $loggerFactory->method("get")->willReturn($logger);

    $compiler = new WorkflowCompiler($loggerFactory);

    $workflow = [
      "id" => "test_workflow",
      "nodes" => [
        ["id" => "solo", "type" => "text_input"],
      ],
    ];

    $executionGraph = $compiler->compile($workflow)->getExecutionGraph();

    // The node executes and is not excluded.
    $this->assertContains("solo", $executionGraph->getExecutionOrder());
    $this->assertNull($executionGraph->getExcludedNode("solo"));

    // With no edges it is both a root and a leaf.
    $node = $executionGraph->getNode("solo");
    $this->assertNotNull($node);
    $this->assertTrue($node->isRoot());
    $this->assertTrue($node->isLeaf());
  }

  /**
   * Test an edge-free node alongside a wired pair: none are dropped.
   *
   * The edge-free node must survive even when other nodes in the same
   * workflow are connected — its inclusion does not depend on the topology
   * of unrelated nodes.
   *
   * Covers spec-registry: CMP-6 (an edge-free node is executed).
   */
  public function testEdgeFreeNodeSurvivesAlongsideWiredNodes(): void {
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);
    $loggerFactory->method("get")->willReturn($logger);

    $compiler = new WorkflowCompiler($loggerFactory);

    $workflow = [
      "id" => "test_workflow",
      "nodes" => [
        ["id" => "node1", "type" => "text_input"],
        ["id" => "node2", "type" => "text_processor"],
        ["id" => "solo", "type" => "text_input"],
      ],
      "connections" => [
        ["source" => "node1", "target" => "node2"],
      ],
    ];

    $executionGraph = $compiler->compile($workflow)->getExecutionGraph();

    $order = $executionGraph->getExecutionOrder();
    $this->assertContains("node1", $order);
    $this->assertContains("node2", $order);
    $this->assertContains("solo", $order);
    $this->assertNull($executionGraph->getExcludedNode("solo"));

    $solo = $executionGraph->getNode("solo");
    $this->assertNotNull($solo);
    $this->assertTrue($solo->isRoot());
    $this->assertTrue($solo->isLeaf());
  }

}

/**
 * Stub processor implementing the non-executable marker for tests.
 */
class TestNonExecutableProcessor implements NonExecutableNodeProcessorInterface {
}
