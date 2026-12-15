<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Compiler;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop_runtime\Exception\CompilationException;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\flowdrop_runtime\Service\Compiler\WorkflowCompiler;
use Drupal\flowdrop_workflow\DTO\WorkflowDTO;
use Drupal\flowdrop_workflow\DTO\WorkflowEdgeDTO;
use Drupal\flowdrop_workflow\DTO\WorkflowNodeDTO;
use PHPUnit\Framework\TestCase;

/**
 * Tests for WorkflowCompiler special edge handling.
 *
 * Tests that special edges (loopback, tool_availability, agent_result)
 * are properly excluded from DAG cycle detection.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(WorkflowCompiler::class)]
class WorkflowCompilerSpecialEdgeTest extends TestCase {

  /**
   * The mock logger factory.
   *
   * @var \Drupal\Core\Logger\LoggerChannelFactoryInterface|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $loggerFactory;

  /**
   * The mock logger.
   *
   * @var \Drupal\Core\Logger\LoggerChannelInterface|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $logger;

  /**
   * The compiler under test.
   *
   * @var \Drupal\flowdrop_runtime\Service\Compiler\WorkflowCompiler
   */
  protected WorkflowCompiler $compiler;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->logger = $this->createMock(LoggerChannelInterface::class);
    $this->loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $this->loggerFactory->method("get")->willReturn($this->logger);

    $this->compiler = new WorkflowCompiler($this->loggerFactory);
  }

  /**
   * Test that loopback edges don't cause cycle detection failure.
   *
   * Creates a workflow with an iterator pattern:
   * A -> Iterator -> B -> A (loopback)
   *
   * Without special edge handling, this would fail cycle detection.
   *
   * Covers spec-registry: CMP-5 (loopback cycles are legal).
   */
  public function testLoopbackEdgeExcludedFromCycleDetection(): void {
    $workflow = $this->createWorkflowWithLoopback();

    // Should not throw CompilationException.
    $compiled = $this->compiler->compile($workflow);

    $this->assertNotNull($compiled);
    $this->assertSame("test_workflow", $compiled->getWorkflowId());

    // Verify execution graph was created.
    $executionGraph = $compiled->getExecutionGraph();
    $this->assertNotNull($executionGraph);

    // Execution order should include all nodes.
    $executionOrder = $executionGraph->getExecutionOrder();
    $this->assertContains("node_a", $executionOrder);
    $this->assertContains("iterator_1", $executionOrder);
    $this->assertContains("node_b", $executionOrder);
  }

  /**
   * Test that regular cycles still cause failure.
   *
   * Creates a workflow with a regular cycle:
   * A -> B -> A (normal data edge, not loopback)
   *
   * Covers spec-registry: CMP-5 (any non-special cycle is a hard error).
   */
  public function testRegularCycleStillDetected(): void {
    $workflow = $this->createWorkflowWithRegularCycle();

    $this->expectException(CompilationException::class);
    $this->expectExceptionMessage("Circular dependency");

    $this->compiler->compile($workflow);
  }

  /**
   * Test that loopback edges identified by target handle are excluded.
   *
   * Tests edge detection via handle naming pattern (-input-loop_back).
   *
   * Covers spec-registry: EDGE-4 (loopback handle is -input-loop_back).
   *
   * Covers spec-registry: CMP-5 (handle-detected loopback cycles are legal).
   */
  public function testLoopbackEdgeDetectedByHandle(): void {
    $workflow = $this->createWorkflowWithLoopbackHandle();

    // Should not throw - loopback detected by handle pattern.
    $compiled = $this->compiler->compile($workflow);

    $this->assertNotNull($compiled);
  }

  /**
   * Test tool_availability edges are excluded.
   *
   * Covers spec-registry: CMP-5 (tool edges are excluded from cycles).
   *
   * Covers spec-registry: CMP-6 (tool-only nodes are excluded).
   *
   * Covers spec-registry: EDGE-7 (all-tool outgoing edges = tool-only node).
   */
  public function testToolAvailabilityEdgeExcluded(): void {
    $workflow = $this->createWorkflowWithToolEdge();

    // Should not throw.
    $compiled = $this->compiler->compile($workflow);

    $this->assertNotNull($compiled);

    // Tool nodes should be excluded from execution graph.
    $executionGraph = $compiled->getExecutionGraph();
    $this->assertTrue($executionGraph->isExcluded("tool_1"));
  }

  /**
   * Two tools on one node whose labels slug to the same name fail compilation.
   *
   * Covers spec-registry: CMP-9 (tool-name collision fails compile).
   */
  public function testCollidingToolNamesThrow(): void {
    $workflow = $this->createWorkflowMock([
      "id" => "collide_workflow",
      "nodes" => [
        "agent_1" => $this->createNode("agent_1", "agent"),
        // Distinct labels that both slug to "web_search".
        "tool_a" => $this->createNode("tool_a", "http_request", "Web Search"),
        "tool_b" => $this->createNode("tool_b", "http_request", "web-search"),
      ],
      "edges" => [
        $this->createEdge("e1", "tool_a", "agent_1", "", "", "tool_availability"),
        $this->createEdge("e2", "tool_b", "agent_1", "", "", "tool_availability"),
      ],
    ]);

    $this->expectException(CompilationException::class);
    $this->expectExceptionMessage('resolve to "web_search"');
    $this->compiler->compile($workflow);
  }

  /**
   * Distinct tool names on one node compile cleanly.
   *
   * Covers spec-registry: CMP-9 (distinct tool names compile).
   */
  public function testDistinctToolNamesCompile(): void {
    $workflow = $this->createWorkflowMock([
      "id" => "distinct_workflow",
      "nodes" => [
        "agent_1" => $this->createNode("agent_1", "agent"),
        "tool_a" => $this->createNode("tool_a", "http_request", "Web Search"),
        "tool_b" => $this->createNode("tool_b", "calculator", "Calculator"),
      ],
      "edges" => [
        $this->createEdge("e1", "tool_a", "agent_1", "", "", "tool_availability"),
        $this->createEdge("e2", "tool_b", "agent_1", "", "", "tool_availability"),
      ],
    ]);

    $this->assertNotNull($this->compiler->compile($workflow));
  }

  /**
   * Instance titles that slug alike collide, even when the labels differ.
   *
   * The check has to read the same text the projector hands the model — the
   * author's `instanceTitle` — or a collision it is meant to catch reaches the
   * provider as two tools sharing a name.
   *
   * Covers spec-registry: CMP-9 (tool-name collision fails compile).
   */
  public function testCollidingInstanceTitlesThrow(): void {
    $workflow = $this->createWorkflowMock([
      "id" => "collide_instance_workflow",
      "nodes" => [
        "agent_1" => $this->createNode("agent_1", "agent"),
        "tool_a" => $this->createNode("tool_a", "http_request", "Fetch A", [
          ReservedName::INSTANCE_TITLE => "Web Search",
        ]),
        "tool_b" => $this->createNode("tool_b", "http_request", "Fetch B", [
          ReservedName::INSTANCE_TITLE => "web-search",
        ]),
      ],
      "edges" => [
        $this->createEdge("e1", "tool_a", "agent_1", "", "", "tool_availability"),
        $this->createEdge("e2", "tool_b", "agent_1", "", "", "tool_availability"),
      ],
    ]);

    $this->expectException(CompilationException::class);
    $this->expectExceptionMessage('resolve to "web_search"');
    $this->compiler->compile($workflow);
  }

  /**
   * Two instances of one node type compile once the author renames them.
   *
   * The mirror of the case above: sharing a type label is the normal state of
   * two HTTP Request nodes, and renaming them is exactly how an author tells
   * them apart. Reading the label would reject a workflow that has no
   * collision left.
   *
   * Covers spec-registry: CMP-9 (distinct tool names compile).
   */
  public function testInstanceTitlesResolveTypeLabelCollision(): void {
    $workflow = $this->createWorkflowMock([
      "id" => "renamed_instances_workflow",
      "nodes" => [
        "agent_1" => $this->createNode("agent_1", "agent"),
        "tool_a" => $this->createNode("tool_a", "http_request", "HTTP Request", [
          ReservedName::INSTANCE_TITLE => "Customer Lookup",
        ]),
        "tool_b" => $this->createNode("tool_b", "http_request", "HTTP Request", [
          ReservedName::INSTANCE_TITLE => "Search Index",
        ]),
      ],
      "edges" => [
        $this->createEdge("e1", "tool_a", "agent_1", "", "", "tool_availability"),
        $this->createEdge("e2", "tool_b", "agent_1", "", "", "tool_availability"),
      ],
    ]);

    $this->assertNotNull($this->compiler->compile($workflow));
  }

  /**
   * The same tool name under two different consumers does not collide.
   *
   * Covers spec-registry: CMP-9 (uniqueness is scoped per consumer).
   */
  public function testSameToolNameAcrossConsumersIsAllowed(): void {
    $workflow = $this->createWorkflowMock([
      "id" => "two_consumers_workflow",
      "nodes" => [
        "agent_1" => $this->createNode("agent_1", "agent"),
        "agent_2" => $this->createNode("agent_2", "agent"),
        "tool_a" => $this->createNode("tool_a", "http_request", "Search"),
        "tool_b" => $this->createNode("tool_b", "http_request", "Search"),
      ],
      "edges" => [
        $this->createEdge("e1", "tool_a", "agent_1", "", "", "tool_availability"),
        $this->createEdge("e2", "tool_b", "agent_2", "", "", "tool_availability"),
      ],
    ]);

    $this->assertNotNull($this->compiler->compile($workflow));
  }

  /**
   * Test agent_result edges are excluded.
   *
   * Covers spec-registry: CMP-5 (agent_result edges are excluded).
   */
  public function testAgentResultEdgeExcluded(): void {
    $workflow = $this->createWorkflowWithAgentResultEdge();

    // Should not throw.
    $compiled = $this->compiler->compile($workflow);

    $this->assertNotNull($compiled);
  }

  /**
   * Test mixed workflow with special and regular edges.
   *
   * Covers spec-registry: CMP-5 (special edges never poison a valid DAG).
   */
  public function testMixedWorkflowCompiles(): void {
    $workflow = $this->createMixedWorkflow();

    $compiled = $this->compiler->compile($workflow);

    $this->assertNotNull($compiled);

    // All non-excluded nodes should be in execution order.
    $executionOrder = $compiled->getExecutionGraph()->getExecutionOrder();
    $this->assertContains("start", $executionOrder);
    $this->assertContains("iterator_1", $executionOrder);
    $this->assertContains("process", $executionOrder);
    $this->assertContains("end", $executionOrder);
  }

  /**
   * A tool consumer waits for the node feeding one of its tools' inputs.
   *
   * Graph: feeder -> tool_1.message (data), tool_1 -> agent_1 (tool). No
   * authored edge links feeder and agent_1, yet the agent must not start
   * before the feeder: its tool is not ready until then.
   *
   * Covers spec-registry: RT-TOOL-13 (tool readiness orders the consumer
   * after every node feeding its tools' wired inputs).
   */
  public function testConsumerWaitsForItsToolsWiredInputs(): void {
    $workflow = $this->createWorkflowMock([
      "id" => "readiness_workflow",
      "nodes" => [
        "feeder" => $this->createNode("feeder", "text_input"),
        "tool_1" => $this->createNode("tool_1", "logger"),
        "agent_1" => $this->createNode("agent_1", "agent"),
      ],
      "edges" => [
        $this->createEdge("e1", "feeder", "tool_1", "feeder-output-text", "tool_1-input-message", "data"),
        $this->createEdge("e2", "tool_1", "agent_1", "tool_1-output-logged", "agent_1-input-tool", "tool_availability"),
      ],
    ]);

    $compiled = $this->compiler->compile($workflow);
    $graph = $compiled->getExecutionGraph();

    $this->assertTrue($graph->isExcluded("tool_1"));
    $agent = $graph->getNode("agent_1");
    $this->assertNotNull($agent);
    $executionDeps = $agent->getMetadata()["executionDependencies"] ?? [];
    $this->assertIsArray($executionDeps);
    $this->assertContains("feeder", $executionDeps);
    $order = $graph->getExecutionOrder();
    $this->assertLessThan(array_search("agent_1", $order, TRUE), array_search("feeder", $order, TRUE));
  }

  /**
   * A feeder downstream of the consumer (a loop body) is not waited for.
   *
   * Graph: agent_1 -> step (data), step -> tool_1.message (data), step ->
   * agent_1 (loopback), tool_1 -> agent_1 (tool). Waiting for step would be
   * a cycle; the rule skips it and the graph still compiles.
   *
   * Covers spec-registry: RT-TOOL-13 (a loop-body feeder is exempt from the
   * readiness dependency).
   */
  public function testLoopBodyFeederIsNoReadinessDependency(): void {
    $workflow = $this->createWorkflowMock([
      "id" => "readiness_loop",
      "nodes" => [
        "agent_1" => $this->createNode("agent_1", "agent"),
        "step" => $this->createNode("step", "processor"),
        "tool_1" => $this->createNode("tool_1", "logger"),
      ],
      "edges" => [
        $this->createEdge("e1", "agent_1", "step", "agent_1-output-result", "step-input-data", "data"),
        $this->createEdge("e2", "step", "tool_1", "step-output-out", "tool_1-input-message", "data"),
        $this->createEdge("e3", "step", "agent_1", "step-output-out", "agent_1-input-loop_back", "loopback"),
        $this->createEdge("e4", "tool_1", "agent_1", "tool_1-output-logged", "agent_1-input-tool", "tool_availability"),
      ],
    ]);

    $compiled = $this->compiler->compile($workflow);
    $agent = $compiled->getExecutionGraph()->getNode("agent_1");
    $this->assertNotNull($agent);
    $executionDeps = $agent->getMetadata()["executionDependencies"] ?? [];
    $this->assertIsArray($executionDeps);
    $this->assertNotContains("step", $executionDeps);
  }

  /**
   * Create workflow with loopback edge via metadata.
   *
   * @return \Drupal\flowdrop_workflow\DTO\WorkflowDTO
   *   The workflow DTO.
   */
  protected function createWorkflowWithLoopback(): WorkflowDTO {
    return $this->createWorkflowMock([
      "id" => "test_workflow",
      "nodes" => [
        "node_a" => $this->createNode("node_a", "text_input"),
        "iterator_1" => $this->createNode("iterator_1", "iterator"),
        "node_b" => $this->createNode("node_b", "processor"),
      ],
      "edges" => [
        $this->createEdge("e1", "node_a", "iterator_1", "", "", "data"),
        $this->createEdge("e2", "iterator_1", "node_b", "iterator_1-output-item", "", "data"),
        // Loopback edge - creates cycle but should be excluded.
        $this->createEdge("e3", "node_b", "iterator_1", "", "iterator_1-input-loop_back", "loopback"),
      ],
    ]);
  }

  /**
   * Create workflow with regular cycle (should fail).
   *
   * @return \Drupal\flowdrop_workflow\DTO\WorkflowDTO
   *   The workflow DTO.
   */
  protected function createWorkflowWithRegularCycle(): WorkflowDTO {
    return $this->createWorkflowMock([
      "id" => "cycle_workflow",
      "nodes" => [
        "node_a" => $this->createNode("node_a", "processor"),
        "node_b" => $this->createNode("node_b", "processor"),
      ],
      "edges" => [
        $this->createEdge("e1", "node_a", "node_b", "", "", "data"),
        // Regular data edge creating cycle - should fail.
        $this->createEdge("e2", "node_b", "node_a", "", "", "data"),
      ],
    ]);
  }

  /**
   * Create workflow with loopback detected by handle pattern.
   *
   * @return \Drupal\flowdrop_workflow\DTO\WorkflowDTO
   *   The workflow DTO.
   */
  protected function createWorkflowWithLoopbackHandle(): WorkflowDTO {
    return $this->createWorkflowMock([
      "id" => "handle_workflow",
      "nodes" => [
        "iterator_1" => $this->createNode("iterator_1", "iterator"),
        "node_a" => $this->createNode("node_a", "processor"),
      ],
      "edges" => [
        // Regular data edge.
        $this->createEdge("e1", "iterator_1", "node_a", "iterator_1-output-item", "", "data"),
        // Loopback detected by handle pattern, not metadata.
        // Pass NULL for edgeType so handle-based detection is used.
        $this->createEdge("e2", "node_a", "iterator_1", "", "iterator_1-input-loop_back", NULL),
      ],
    ]);
  }

  /**
   * Create workflow with tool_availability edge.
   *
   * @return \Drupal\flowdrop_workflow\DTO\WorkflowDTO
   *   The workflow DTO.
   */
  protected function createWorkflowWithToolEdge(): WorkflowDTO {
    return $this->createWorkflowMock([
      "id" => "tool_workflow",
      "nodes" => [
        "agent_1" => $this->createNode("agent_1", "agent"),
        "tool_1" => $this->createNode("tool_1", "http_request"),
      ],
      "edges" => [
        // Tool edge is drawn tool -> consumer; tool_1 only supplies a tool, so
        // it is excluded from the execution DAG.
        $this->createEdge("e1", "tool_1", "agent_1", "", "", "tool_availability"),
      ],
    ]);
  }

  /**
   * Create workflow with agent_result edge.
   *
   * @return \Drupal\flowdrop_workflow\DTO\WorkflowDTO
   *   The workflow DTO.
   */
  protected function createWorkflowWithAgentResultEdge(): WorkflowDTO {
    return $this->createWorkflowMock([
      "id" => "agent_workflow",
      "nodes" => [
        "start" => $this->createNode("start", "text_input"),
        "agent_1" => $this->createNode("agent_1", "agent"),
        "tool_1" => $this->createNode("tool_1", "calculator"),
      ],
      "edges" => [
        $this->createEdge("e1", "start", "agent_1", "", "", "data"),
        $this->createEdge("e2", "tool_1", "agent_1", "", "", "tool_availability"),
        // Agent result edge - creates cycle but excluded.
        $this->createEdge("e3", "tool_1", "agent_1", "", "", "agent_result"),
      ],
    ]);
  }

  /**
   * Create mixed workflow with various edge types.
   *
   * @return \Drupal\flowdrop_workflow\DTO\WorkflowDTO
   *   The workflow DTO.
   */
  protected function createMixedWorkflow(): WorkflowDTO {
    return $this->createWorkflowMock([
      "id" => "mixed_workflow",
      "nodes" => [
        "start" => $this->createNode("start", "text_input"),
        "iterator_1" => $this->createNode("iterator_1", "iterator"),
        "process" => $this->createNode("process", "processor"),
        "end" => $this->createNode("end", "text_output"),
      ],
      "edges" => [
        // Normal flow.
        $this->createEdge("e1", "start", "iterator_1", "", "", "data"),
        $this->createEdge("e2", "iterator_1", "process", "iterator_1-output-item", "", "data"),
        // Loopback (special).
        $this->createEdge("e3", "process", "iterator_1", "", "iterator_1-input-loop_back", "loopback"),
        // Continue to end.
        $this->createEdge("e4", "iterator_1", "end", "iterator_1-output-done", "", "data"),
      ],
    ]);
  }

  /**
   * Create a mock WorkflowDTO.
   *
   * @param array{id: string, nodes: array<string, \Drupal\flowdrop_workflow\DTO\WorkflowNodeDTO>, edges: list<\Drupal\flowdrop_workflow\DTO\WorkflowEdgeDTO>} $data
   *   Workflow data.
   *
   * @return \Drupal\flowdrop_workflow\DTO\WorkflowDTO|\PHPUnit\Framework\MockObject\MockObject
   *   The mock workflow.
   */
  protected function createWorkflowMock(array $data) {
    $workflow = $this->createMock(WorkflowDTO::class);

    $workflow->method("getId")->willReturn($data["id"]);
    $workflow->method("getNodes")->willReturn($data["nodes"]);
    $workflow->method("getNodeCount")->willReturn(count($data["nodes"]));
    $workflow->method("getEdgeCount")->willReturn(count($data["edges"]));

    $workflow->method("getNode")->willReturnCallback(
      fn(string $id) => $data["nodes"][$id] ?? NULL
    );

    $workflow->method("getEdges")->willReturn($data["edges"]);

    // Set up edge retrieval.
    $workflow->method("getOutgoingEdges")->willReturnCallback(
      function ($nodeId) use ($data) {
        return array_filter($data["edges"], fn($e) => $e->getSource() === $nodeId);
      }
    );

    $workflow->method("getIncomingEdges")->willReturnCallback(
      function ($nodeId) use ($data) {
        return array_filter($data["edges"], fn($e) => $e->getTarget() === $nodeId);
      }
    );

    return $workflow;
  }

  /**
   * Create a real node DTO for the compiler under test.
   *
   * @param string $id
   *   Node ID.
   * @param string $typeId
   *   Node type ID.
   * @param string|null $label
   *   Node label (defaults to "Node {id}").
   * @param array<string, mixed> $config
   *   Instance config (e.g. a reserved `instanceTitle` override).
   *
   * @return \Drupal\flowdrop_workflow\DTO\WorkflowNodeDTO
   *   The node DTO.
   */
  protected function createNode(string $id, string $typeId, ?string $label = NULL, array $config = []): WorkflowNodeDTO {
    return WorkflowNodeDTO::fromArray([
      "id" => $id,
      "type" => $typeId,
      "data" => [
        "label" => $label ?? "Node {$id}",
        "config" => $config,
      ],
    ]);
  }

  /**
   * Create a real edge DTO for the compiler under test.
   *
   * @param string $id
   *   Edge ID.
   * @param string $source
   *   Source node ID.
   * @param string $target
   *   Target node ID.
   * @param string $sourceHandle
   *   Source handle.
   * @param string $targetHandle
   *   Target handle.
   * @param string|null $edgeType
   *   Edge type. Pass NULL to let handle-based detection work.
   *
   * @return \Drupal\flowdrop_workflow\DTO\WorkflowEdgeDTO
   *   The edge DTO.
   */
  protected function createEdge(
    string $id,
    string $source,
    string $target,
    string $sourceHandle = "",
    string $targetHandle = "",
    ?string $edgeType = "data",
  ): WorkflowEdgeDTO {
    return WorkflowEdgeDTO::fromArray([
      "id" => $id,
      "source" => $source,
      "target" => $target,
      "sourceHandle" => $sourceHandle,
      "targetHandle" => $targetHandle,
      // Only include edgeType in data when explicitly provided, so handle-based
      // detection is exercised when edgeType is NULL. The DTO derives trigger
      // flag and port/branch names from the handles itself.
      "data" => $edgeType !== NULL ? ["edgeType" => $edgeType] : [],
    ]);
  }

}
