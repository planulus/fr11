<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Orchestrator;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop_runtime\Constants\ExecutionStatus;
use Drupal\flowdrop\DTO\Output;
use Drupal\flowdrop\Exception\WorkflowStopException;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop_runtime\Event\NodeSkippedEvent;
use Drupal\flowdrop_runtime\Exception\LoopbackWorkflowException;
use Drupal\flowdrop_runtime\Service\Logging\ExecutionLoggerInterface;
use Drupal\flowdrop_runtime\Service\WorkflowState\WorkflowStateManagerInterface;
use Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousOrchestrator;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeService;
use Drupal\flowdrop_runtime\Service\Runtime\ExecutionContext;
use Drupal\flowdrop_runtime\Service\RealTime\RealTimeManager;
use Drupal\flowdrop_runtime\Service\Compiler\WorkflowCompiler;
use Drupal\flowdrop_runtime\DTO\Compiler\CompiledWorkflow;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyNode;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyEdge;
use Drupal\flowdrop_runtime\DTO\Compiler\ExecutionGraph;
use Drupal\flowdrop_runtime\DTO\Compiler\ExecutionNode;
use Drupal\flowdrop_runtime\DTO\Compiler\NodeMapping;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionResult;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_workflow\DTO\WorkflowDTO;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Component\Uuid\Php as PhpUuid;
use Drupal\flowdrop_runtime\Service\Storage\InMemoryPipelineStorage;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests the SynchronousOrchestrator service.
 *
 * @group flowdrop_runtime
 *
 * @phpstan-type FixtureNode array{id: string, type: string, config?: array<string, mixed>}
 * @phpstan-type FixtureConnection array{source: string, target: string, type?: string}
 * @phpstan-type FixtureEdge array{id?: string, source: string, target: string, sourceHandle?: string, targetHandle?: string}
 * @phpstan-type FixtureWorkflow array{id: string, nodes: list<FixtureNode>, connections?: list<FixtureConnection>, edges?: list<FixtureEdge>}
 */
#[Group('flowdrop_runtime')]
#[CoversClass(SynchronousOrchestrator::class)]
class SynchronousOrchestratorTest extends UnitTestCase {

  use ProphecyTrait;
  use FlowDropArrayAssertionsTrait;

  /**
   * The orchestrator under test.
   *
   * @var \Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousOrchestrator
   */
  private SynchronousOrchestrator $orchestrator;

  /**
   * Mock services.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeService>
   */
  private $nodeRuntime;

  /**
   * Mock execution context service.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_runtime\Service\Runtime\ExecutionContext>
   */
  private $executionContext;

  /**
   * Mock real-time manager service.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_runtime\Service\RealTime\RealTimeManager>
   */
  private $realTimeManager;

  /**
   * Mock workflow compiler service.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_runtime\Service\Compiler\WorkflowCompiler>
   */
  private $workflowCompiler;

  /**
   * Mock logger factory service.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Logger\LoggerChannelFactoryInterface>
   */
  private $loggerFactory;

  /**
   * Mock logger service.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Logger\LoggerChannelInterface>
   */
  private $logger;

  /**
   * Mock event dispatcher service.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Symfony\Component\EventDispatcher\EventDispatcherInterface>
   */
  private $eventDispatcher;

  /**
   * Mock node processor plugin manager service.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager>
   */
  private $nodeProcessorManager;

  /**
   * Tracks the order in which nodes are executed.
   *
   * @var array<string>
   */
  private array $executedNodeOrder = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Reset execution order tracking.
    $this->executedNodeOrder = [];

    // Create mock services.
    $this->nodeRuntime = $this->prophesize(NodeRuntimeService::class);
    $this->executionContext = $this->prophesize(ExecutionContext::class);
    $this->realTimeManager = $this->prophesize(RealTimeManager::class);
    $this->workflowCompiler = $this->prophesize(WorkflowCompiler::class);
    $executionLogger = $this->prophesize(ExecutionLoggerInterface::class);
    $this->loggerFactory = $this->prophesize(LoggerChannelFactoryInterface::class);
    $this->logger = $this->prophesize(LoggerChannelInterface::class);
    $this->eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
    $this->nodeProcessorManager = $this->prophesize(FlowDropNodeProcessorPluginManager::class);

    // Setup logger factory.
    $this->loggerFactory->get("flowdrop_runtime")->willReturn($this->logger->reveal());

    // Create the orchestrator.
    $inMemoryStorage = new InMemoryPipelineStorage(new PhpUuid());
    $pipelineStorageRegistry = $this->createMock(PipelineStorageRegistryInterface::class);
    $pipelineStorageRegistry->method('getStorage')->willReturn($inMemoryStorage);

    $this->orchestrator = new SynchronousOrchestrator(
      $this->nodeRuntime->reveal(),
      $this->executionContext->reveal(),
      $this->realTimeManager->reveal(),
      $this->workflowCompiler->reveal(),
      $executionLogger->reveal(),
      $this->eventDispatcher->reveal(),
      $this->loggerFactory->reveal(),
      $pipelineStorageRegistry,
    );
  }

  /**
   * Tests getType().
   *
   * Covers spec-registry: ORC-1 (strategies carry namespaced type ids).
   */
  public function testGetType(): void {
    $this->assertEquals("flowdrop_runtime:synchronous", $this->orchestrator->getType());
  }

  /**
   * Tests linear workflow execution order: A → B → C.
   *
   * This test verifies that nodes in a simple linear chain are executed
   * in the correct topological order.
   *
   * Covers spec-registry: ORC-7 (direct sync = one pass in compiled order).
   */
  public function testLinearWorkflowExecutionOrder(): void {
    // Define a linear workflow: node_a → node_b → node_c.
    $workflow = $this->createLinearWorkflow();
    $expectedOrder = ["node_a", "node_b", "node_c"];

    // Setup mocks for successful execution.
    $this->setupMocksForWorkflow($workflow, $expectedOrder);

    // Create orchestration request.
    $request = new OrchestrationRequest(
      workflowId: "test_linear_workflow",
      pipelineId: "pipeline_linear_1",
      workflow: $workflow,
      initialData: ["initial_value" => "test"],
      options: [],
    );

    // Execute orchestration.
    $response = $this->orchestrator->orchestrate($request);

    // Assert execution was successful.
    $this->assertEquals("completed", $response->getStatus());
    $this->assertCount(3, $response->getResults());

    // Assert nodes were executed in correct order.
    $this->assertEquals(
      $expectedOrder,
      $this->executedNodeOrder,
      "Nodes should be executed in topological order: A → B → C"
    );
  }

  /**
   * Tests parallel branches workflow: A → (B, C) → D.
   *
   * This test verifies that when a node has multiple dependencies,
   * all dependencies are executed before the dependent node.
   */
  public function testParallelBranchesWorkflowExecutionOrder(): void {
    // Define workflow: node_a → node_b, node_a → node_c,
    // (node_b, node_c) → node_d.
    $workflow = $this->createParallelBranchesWorkflow();
    // Valid topological orders: [a, b, c, d] or [a, c, b, d].
    $expectedOrder = ["node_a", "node_b", "node_c", "node_d"];

    // Setup mocks.
    $this->setupMocksForWorkflow($workflow, $expectedOrder);

    // Create orchestration request.
    $request = new OrchestrationRequest(
      workflowId: "test_parallel_workflow",
      pipelineId: "pipeline_parallel_1",
      workflow: $workflow,
      initialData: [],
      options: [],
    );

    // Execute orchestration.
    $response = $this->orchestrator->orchestrate($request);

    // Assert execution was successful.
    $this->assertEquals("completed", $response->getStatus());
    $this->assertCount(4, $response->getResults());

    // Assert node_a is executed first.
    $this->assertEquals(
      "node_a",
      $this->executedNodeOrder[0],
      "Node A (root) should be executed first"
    );

    // Assert node_d is executed last (depends on both B and C).
    $this->assertEquals(
      "node_d",
      end($this->executedNodeOrder),
      "Node D should be executed last as it depends on B and C"
    );

    // Assert B and C are executed before D.
    $dIndex = array_search("node_d", $this->executedNodeOrder, TRUE);
    $bIndex = array_search("node_b", $this->executedNodeOrder, TRUE);
    $cIndex = array_search("node_c", $this->executedNodeOrder, TRUE);

    $this->assertLessThan(
      $dIndex,
      $bIndex,
      "Node B should be executed before Node D"
    );
    $this->assertLessThan(
      $dIndex,
      $cIndex,
      "Node C should be executed before Node D"
    );
  }

  /**
   * Tests diamond workflow: A → (B, C), B → D, C → D.
   *
   * This tests the classic diamond dependency pattern.
   */
  public function testDiamondWorkflowExecutionOrder(): void {
    // Diamond pattern: A splits to B and C, both merge to D.
    $workflow = $this->createDiamondWorkflow();
    $expectedOrder = ["node_a", "node_b", "node_c", "node_d"];

    // Setup mocks.
    $this->setupMocksForWorkflow($workflow, $expectedOrder);

    // Create orchestration request.
    $request = new OrchestrationRequest(
      workflowId: "test_diamond_workflow",
      pipelineId: "pipeline_diamond_1",
      workflow: $workflow,
      initialData: [],
      options: [],
    );

    // Execute orchestration.
    $response = $this->orchestrator->orchestrate($request);

    // Assert execution was successful.
    $this->assertEquals("completed", $response->getStatus());

    // Verify A is first and D is last.
    $this->assertEquals(
      "node_a",
      $this->executedNodeOrder[0],
      "Node A should be executed first"
    );
    $this->assertEquals(
      "node_d",
      end($this->executedNodeOrder),
      "Node D should be executed last"
    );

    // Verify B and C are both executed after A but before D.
    $aIndex = array_search("node_a", $this->executedNodeOrder, TRUE);
    $bIndex = array_search("node_b", $this->executedNodeOrder, TRUE);
    $cIndex = array_search("node_c", $this->executedNodeOrder, TRUE);
    $dIndex = array_search("node_d", $this->executedNodeOrder, TRUE);

    $this->assertGreaterThan($aIndex, $bIndex);
    $this->assertGreaterThan($aIndex, $cIndex);
    $this->assertLessThan($dIndex, $bIndex);
    $this->assertLessThan($dIndex, $cIndex);
  }

  /**
   * Tests single node workflow execution.
   */
  public function testSingleNodeWorkflowExecution(): void {
    $workflow = [
      "id" => "single_node_workflow",
      "nodes" => [
        ["id" => "node_a", "type" => "processor_a", "config" => []],
      ],
      "connections" => [],
    ];
    $expectedOrder = ["node_a"];

    $this->setupMocksForWorkflow($workflow, $expectedOrder);

    $request = new OrchestrationRequest(
      workflowId: "single_node_workflow",
      pipelineId: "pipeline_single_1",
      workflow: $workflow,
      initialData: [],
      options: [],
    );

    $response = $this->orchestrator->orchestrate($request);

    $this->assertEquals("completed", $response->getStatus());
    $this->assertCount(1, $this->executedNodeOrder);
    $this->assertEquals("node_a", $this->executedNodeOrder[0]);
  }

  /**
   * Tests workflow with multiple root nodes: (A, B) → C.
   */
  public function testMultipleRootNodesWorkflowExecutionOrder(): void {
    $workflow = [
      "id" => "multi_root_workflow",
      "nodes" => [
        ["id" => "node_a", "type" => "processor_a", "config" => []],
        ["id" => "node_b", "type" => "processor_b", "config" => []],
        ["id" => "node_c", "type" => "processor_c", "config" => []],
      ],
      "connections" => [
        ["source" => "node_a", "target" => "node_c"],
        ["source" => "node_b", "target" => "node_c"],
      ],
    ];
    // Both A and B are roots, order between them can vary.
    $expectedOrder = ["node_a", "node_b", "node_c"];

    $this->setupMocksForWorkflow($workflow, $expectedOrder);

    $request = new OrchestrationRequest(
      workflowId: "multi_root_workflow",
      pipelineId: "pipeline_multi_root_1",
      workflow: $workflow,
      initialData: [],
      options: [],
    );

    $response = $this->orchestrator->orchestrate($request);

    $this->assertEquals("completed", $response->getStatus());

    // Node C must be executed after both A and B.
    $cIndex = array_search("node_c", $this->executedNodeOrder, TRUE);
    $aIndex = array_search("node_a", $this->executedNodeOrder, TRUE);
    $bIndex = array_search("node_b", $this->executedNodeOrder, TRUE);

    $this->assertGreaterThan(
      $aIndex,
      $cIndex,
      "Node C should be executed after Node A"
    );
    $this->assertGreaterThan(
      $bIndex,
      $cIndex,
      "Node C should be executed after Node B"
    );
  }

  /**
   * A terminal node stops the run cleanly; downstream nodes are abandoned.
   *
   * Linear A → B → C where B throws WorkflowStopException. The run must finish
   * COMPLETED (not failed), B's downstream node C must never execute, and C
   * must not appear in the results.
   *
   * Covers spec-registry: ERR-5 (a stop completes the node, not a failure).
   */
  public function testTerminalNodeStopsRunAndAbandonsDownstream(): void {
    $workflow = $this->createLinearWorkflow();
    $expectedOrder = ["node_a", "node_b", "node_c"];
    $this->setupMocksForWorkflow($workflow, $expectedOrder);

    // Re-prime executeNode so node_b signals a clean stop instead of returning.
    $executedNodeOrder = &$this->executedNodeOrder;
    $this->nodeRuntime->executeNode(
      Argument::type("string"),
      Argument::type("string"),
      Argument::type("string"),
      Argument::type("array"),
      Argument::type("array"),
      Argument::type(NodeExecutionContext::class),
      Argument::any()
    )->will(function (array $args) use (&$executedNodeOrder) {
      $nodeId = $args[1];
      Assert::assertIsString($nodeId);
      $executedNodeOrder[] = $nodeId;
      if ($nodeId === "node_b") {
        throw new WorkflowStopException(["final" => "stopped_at_b"], "done");
      }
      $output = new Output([
        "status" => "success",
        "result" => "output_from_{$nodeId}",
      ]);
      return new NodeExecutionResult(
        nodeId: $nodeId,
        status: "success",
        output: $output,
        executionTime: 0.01,
        metadata: [],
      );
    });

    $request = new OrchestrationRequest(
      workflowId: "test_stop_workflow",
      pipelineId: "pipeline_stop_1",
      workflow: $workflow,
      initialData: [],
      options: [],
    );

    $response = $this->orchestrator->orchestrate($request);

    // Clean completion, not failure.
    $this->assertEquals("completed", $response->getStatus());
    // node_a and the terminal node_b ran; node_c (downstream) did not.
    $this->assertSame(["node_a", "node_b"], $this->executedNodeOrder);
    // Results keep the upstream node; the abandoned downstream node is absent.
    $results = $response->getResults();
    $this->assertArrayHasKey("node_a", $results);
    $this->assertArrayNotHasKey("node_c", $results);
  }

  /**
   * Tests that orchestration response contains correct metadata.
   */
  public function testOrchestrationResponseMetadata(): void {
    $workflow = $this->createLinearWorkflow();
    $expectedOrder = ["node_a", "node_b", "node_c"];

    $this->setupMocksForWorkflow($workflow, $expectedOrder);

    $request = new OrchestrationRequest(
      workflowId: "test_metadata_workflow",
      pipelineId: "pipeline_metadata_1",
      workflow: $workflow,
      initialData: [],
      options: [],
    );

    $response = $this->orchestrator->orchestrate($request);

    // Verify response structure.
    $this->assertNotEmpty($response->getExecutionId());
    $this->assertEquals("completed", $response->getStatus());
    $this->assertGreaterThan(0, $response->getExecutionTime());

    // Verify metadata.
    $metadata = $response->getMetadata();
    $this->assertEquals("flowdrop_runtime:synchronous", $metadata["orchestrator_type"]);
    $this->assertEquals(3, $metadata["nodes_executed"]);
  }

  /**
   * Tests gateway workflow where TRUE branch is taken.
   *
   * Workflow: Input → IfElse → (True: ProcessA, False: ProcessB) → Output
   * When IfElse outputs active_branches="true", only ProcessA should execute.
   *
   * Covers spec-registry: BR-7 (direct sync skips unsatisfied triggers).
   */
  public function testGatewayWorkflowTrueBranchExecuted(): void {
    $workflow = $this->createGatewayWorkflow();
    // Execution order includes all nodes, but gateway logic will skip inactive.
    $expectedOrder = ["input_node", "if_else_node", "true_branch_node", "false_branch_node", "output_node"];

    // Setup mocks with gateway output for TRUE branch.
    $this->setupMocksForGatewayWorkflow($workflow, $expectedOrder, "true");

    $request = new OrchestrationRequest(
      workflowId: "test_gateway_workflow",
      pipelineId: "pipeline_gateway_1",
      workflow: $workflow,
      initialData: ["test_value" => "hello"],
      options: [],
    );

    $response = $this->orchestrator->orchestrate($request);

    // Verify execution completed.
    $this->assertEquals("completed", $response->getStatus());

    // Verify metadata shows skipped nodes.
    $metadata = $response->getMetadata();
    $this->assertArrayHasKey("nodes_skipped", $metadata);
    $this->assertArrayHasKey("skipped_node_ids", $metadata);

    // Verify only the expected nodes were executed (not false_branch_node).
    $this->assertContains("input_node", $this->executedNodeOrder);
    $this->assertContains("if_else_node", $this->executedNodeOrder);
    $this->assertContains("true_branch_node", $this->executedNodeOrder);
    $this->assertNotContains("false_branch_node", $this->executedNodeOrder);

    // Output node should execute (it connects to the true branch via trigger).
    $this->assertContains("output_node", $this->executedNodeOrder);
  }

  /**
   * The skip is announced three ways, all carrying `branch_not_active`.
   *
   * The existing gateway tests only assert that `nodes_skipped` and
   * `skipped_node_ids` EXIST — an empty list would pass. Here the node id is
   * asserted to be IN the list, and the other two announcements are pinned
   * with their reason string: the `NodeSkippedEvent` and the snapshot's
   * skipped node record (`metadata.skip_reason`). The real-time update's
   * reason is asserted too, so all three observables carry the same fixed
   * token.
   *
   * The reason is fixed even when the real cause is an unexecuted non-gateway
   * source — only the debug log spells that out — so a consumer cannot use it
   * to tell the two apart.
   *
   * Covers spec-registry: BR-7 (skip reason `branch_not_active` on all three
   * announcements, plus the skipped-node metadata keys).
   */
  public function testSkipIsAnnouncedThreeWaysWithTheFixedReason(): void {
    // A state manager is required for snapshot generation; the default
    // orchestrator is built without one, so rebuild it here.
    $stateManager = $this->prophesize(WorkflowStateManagerInterface::class);
    $stateManager->computeWorkflowVersion(Argument::type("array"))
      ->willReturn(str_repeat("a", 16));
    $stateManager->save(Argument::any())
      ->will(static fn(array $args) => $args[0]);

    $pipelineStorageRegistry = $this->createMock(PipelineStorageRegistryInterface::class);
    $pipelineStorageRegistry->method('getStorage')
      ->willReturn(new InMemoryPipelineStorage(new PhpUuid()));

    $this->orchestrator = new SynchronousOrchestrator(
      $this->nodeRuntime->reveal(),
      $this->executionContext->reveal(),
      $this->realTimeManager->reveal(),
      $this->workflowCompiler->reveal(),
      $this->prophesize(ExecutionLoggerInterface::class)->reveal(),
      $this->eventDispatcher->reveal(),
      $this->loggerFactory->reveal(),
      $pipelineStorageRegistry,
      $stateManager->reveal(),
    );

    $workflow = $this->createGatewayWorkflow();
    $this->setupMocksForGatewayWorkflow(
      $workflow,
      ["input_node", "if_else_node", "true_branch_node", "false_branch_node", "output_node"],
      "true",
    );

    $response = $this->orchestrator->orchestrate(new OrchestrationRequest(
      workflowId: "test_gateway_skip_reason",
      pipelineId: "pipeline_gateway_skip_reason",
      workflow: $workflow,
      initialData: ["test_value" => "hello"],
      options: [],
    ));

    // (1) The metadata really names the skipped node — not just an empty list.
    $metadata = $response->getMetadata();
    $skippedIds = $metadata["skipped_node_ids"];
    $this->assertIsArray($skippedIds);
    $this->assertContains("false_branch_node", $skippedIds);
    $this->assertSame(1, $metadata["nodes_skipped"]);
    $this->assertSame(
      count($skippedIds),
      $metadata["nodes_skipped"],
      "nodes_skipped counts the ids it publishes.",
    );

    // (2) The snapshot carries the skipped record with the same reason.
    $falseBranchState = $this->assertArrayPathArray($metadata, "snapshot.nodeStates.false_branch_node");
    $this->assertSame("skipped", $falseBranchState["status"] ?? NULL);
    $this->assertSame(
      "branch_not_active",
      $this->assertArrayPath($falseBranchState, "metadata.skip_reason"),
    );

    // (3) The NodeSkippedEvent was dispatched for that node with that reason.
    $this->eventDispatcher->dispatch(
      Argument::that(static fn(object $event): bool =>
        $event instanceof NodeSkippedEvent
        && $event->reason === "branch_not_active"
        && ($event->nodeData["id"] ?? NULL) === "false_branch_node"
      ),
      NodeSkippedEvent::NAME
    )->shouldHaveBeenCalled();

    // And the real-time update carries the same token.
    $this->realTimeManager->updateNodeStatus(
      Argument::type("string"),
      "false_branch_node",
      ExecutionStatus::SKIPPED,
      Argument::that(static fn(array $data): bool =>
        ($data["reason"] ?? NULL) === "branch_not_active"
      )
    )->shouldHaveBeenCalled();
  }

  /**
   * Tests gateway workflow where FALSE branch is taken.
   *
   * Covers spec-registry: BR-7 (direct sync skips unsatisfied triggers).
   */
  public function testGatewayWorkflowFalseBranchExecuted(): void {
    $workflow = $this->createGatewayWorkflow();
    $expectedOrder = ["input_node", "if_else_node", "true_branch_node", "false_branch_node", "output_node"];

    // Setup mocks with gateway output for FALSE branch.
    $this->setupMocksForGatewayWorkflow($workflow, $expectedOrder, "false");

    $request = new OrchestrationRequest(
      workflowId: "test_gateway_workflow_false",
      pipelineId: "pipeline_gateway_2",
      workflow: $workflow,
      initialData: ["test_value" => "goodbye"],
      options: [],
    );

    $response = $this->orchestrator->orchestrate($request);

    $this->assertEquals("completed", $response->getStatus());

    // Verify false branch was executed, true branch was skipped.
    $this->assertContains("input_node", $this->executedNodeOrder);
    $this->assertContains("if_else_node", $this->executedNodeOrder);
    $this->assertContains("false_branch_node", $this->executedNodeOrder);
    $this->assertNotContains("true_branch_node", $this->executedNodeOrder);

    // The untaken branch must be reported as skipped on the real-time
    // channel — left on its initial IDLE status, the live canvas cannot tell
    // it apart from "not reached yet" and shows it as pending forever.
    // The payload names the node-type entity id `node_type_id`; the ambiguous
    // `node_type` spelling is not emitted.
    // Covers spec-registry: STORE-13 (one payload key per node-type concept).
    $this->realTimeManager->updateNodeStatus(
      Argument::type("string"),
      "true_branch_node",
      ExecutionStatus::SKIPPED,
      Argument::that(static fn(array $data): bool =>
        array_key_exists("node_type_id", $data)
        && !array_key_exists("node_type", $data)
      )
    )->shouldHaveBeenCalled();
  }

  /**
   * Tests that nodes without triggers always execute.
   *
   * A node connected only via data edges (no trigger) should execute
   * regardless of gateway state.
   *
   * Covers spec-registry: BR-7 (no trigger edges means always execute).
   */
  public function testNonTriggerNodesAlwaysExecute(): void {
    $workflow = [
      "id" => "non_trigger_workflow",
      "nodes" => [
        ["id" => "node_a", "type" => "processor_a", "config" => []],
        ["id" => "node_b", "type" => "processor_b", "config" => []],
      ],
      // Data edge, not trigger edge (no -input-trigger in handle).
      "edges" => [
        [
          "source" => "node_a",
          "target" => "node_b",
          "sourceHandle" => "node_a-output-data",
          "targetHandle" => "node_b-input-data",
        ],
      ],
    ];
    $expectedOrder = ["node_a", "node_b"];

    $this->setupMocksForWorkflow($workflow, $expectedOrder);

    $request = new OrchestrationRequest(
      workflowId: "non_trigger_workflow",
      pipelineId: "pipeline_non_trigger_1",
      workflow: $workflow,
      initialData: [],
      options: [],
    );

    $response = $this->orchestrator->orchestrate($request);

    $this->assertEquals("completed", $response->getStatus());
    $this->assertEquals(["node_a", "node_b"], $this->executedNodeOrder);
  }

  /**
   * No trigger node is dropped by name, even when the run names one.
   *
   * Which triggers run is no longer decided here: every trigger node is
   * handed to the runtime, and one that did not fire has nothing on its
   * `event` input and skips itself (CFG-21). `trigger_node_id` stays in the
   * initial data as provenance only. ORC-8 (drop triggers by name) was
   * withdrawn for exactly this; the real skip is pinned end to end by the
   * flowdrop_trigger kernel tests.
   *
   * Covers spec-registry: CFG-21
   * Covers spec-registry: ORC-8
   */
  public function testEveryTriggerNodeReachesTheRuntime(): void {
    $workflow = [
      "id" => "two_trigger_workflow",
      "nodes" => [
        ["id" => "cron_trigger", "type" => "trigger_processor", "config" => []],
        ["id" => "webhook_trigger", "type" => "trigger_processor", "config" => []],
        ["id" => "worker", "type" => "processor_worker", "config" => []],
      ],
      "connections" => [
        ["source" => "cron_trigger", "target" => "worker"],
      ],
    ];

    $this->setupMocksForWorkflow($workflow, ["cron_trigger", "webhook_trigger", "worker"]);
    $this->nodeProcessorManager
      ->definitionClassImplements(Argument::type("string"), Argument::type("string"))
      ->will(fn (array $args): bool => $args[0] === "trigger_processor");

    $request = new OrchestrationRequest(
      workflowId: "two_trigger_workflow",
      pipelineId: "pipeline_two_trigger_1",
      workflow: $workflow,
      initialData: ["trigger_node_id" => "cron_trigger"],
      options: [],
    );

    $response = $this->orchestrator->orchestrate($request);

    $this->assertEquals("completed", $response->getStatus());
    $this->assertEqualsCanonicalizing(["cron_trigger", "webhook_trigger", "worker"], $this->executedNodeOrder);
  }

  /**
   * A workflow whose compiled graph carries a loopback edge is refused.
   *
   * The promise behind ORC-7, stated as the thing an author actually feels: a
   * loop drawn on the canvas cannot silently become inert here. The engine
   * walks the compiled order once, top to bottom, carrying results in an
   * in-request context — there is no ready-job queue to re-enter, so it
   * cannot honour the loop. Per INT-15's refuse-don't-degrade principle
   * (spec-registry OPEN-13), it refuses the launch instead of running the
   * loop body once and reporting success. Loops need a pipeline engine
   * (ORC-9).
   *
   * A three-node chain cannot tell one pass from many, so this fixture closes
   * the loop: node_c feeds back into node_a.
   *
   * Covers spec-registry: ORC-7 (DECIDED/OPEN-13 — a loopback edge in the
   * compiled graph is refused at launch, typed exception, before any node
   * executes).
   */
  public function testLoopbackWorkflowIsRefusedAtLaunch(): void {
    $workflow = [
      "id" => "loopback_workflow",
      "nodes" => [
        ["id" => "node_a", "type" => "processor_a", "config" => []],
        ["id" => "node_b", "type" => "processor_b", "config" => []],
        ["id" => "node_c", "type" => "processor_c", "config" => []],
      ],
      "connections" => [
        ["source" => "node_a", "target" => "node_b"],
        ["source" => "node_b", "target" => "node_c"],
        // The loop: legal to draw, refused at launch on this engine.
        ["source" => "node_c", "target" => "node_a", "type" => DependencyEdge::TYPE_LOOPBACK],
      ],
    ];

    // A dedicated (not the shared setupMocksForWorkflow()) setup: the
    // refusal fires before real-time monitoring starts, so this must not
    // assert startMonitoring()/updateExecutionStatus(RUNNING) were called.
    $this->setupCompilerOnlyMock($workflow);

    // Zero side effects: no node may execute on the way to the refusal.
    $this->nodeRuntime->executeNode(
      Argument::any(), Argument::any(), Argument::any(),
      Argument::any(), Argument::any(), Argument::any(), Argument::any()
    )->shouldNotBeCalled();

    try {
      $this->orchestrator->orchestrate(new OrchestrationRequest(
        workflowId: "loopback_workflow",
        pipelineId: "pipeline_loopback_1",
        workflow: $workflow,
        initialData: [],
        options: [],
      ));
      $this->fail("Expected LoopbackWorkflowException was not thrown.");
    }
    catch (LoopbackWorkflowException $e) {
      // Names the workflow and the offending edge/node ids, and points at
      // the pipeline engines that do iterate (ORC-9 wording).
      $this->assertStringContainsString("loopback_workflow", $e->getMessage());
      $this->assertStringContainsString("node_c", $e->getMessage());
      $this->assertStringContainsString("node_a", $e->getMessage());
      $this->assertStringContainsString("flowdrop_runtime:synchronous_pipeline", $e->getMessage());
    }

    $this->assertSame([], $this->executedNodeOrder, "No node may execute: the run is refused before any node runs.");
  }

  /**
   * Creates a linear workflow: A → B → C.
   *
   * @return FixtureWorkflow
   *   The workflow definition array.
   */
  private function createLinearWorkflow(): array {
    return [
      "id" => "linear_workflow",
      "nodes" => [
        ["id" => "node_a", "type" => "processor_a", "config" => ["setting" => "value_a"]],
        ["id" => "node_b", "type" => "processor_b", "config" => ["setting" => "value_b"]],
        ["id" => "node_c", "type" => "processor_c", "config" => ["setting" => "value_c"]],
      ],
      "connections" => [
        ["source" => "node_a", "target" => "node_b"],
        ["source" => "node_b", "target" => "node_c"],
      ],
    ];
  }

  /**
   * Creates a parallel branches workflow: A → (B, C) → D.
   *
   * @return FixtureWorkflow
   *   The workflow definition array.
   */
  private function createParallelBranchesWorkflow(): array {
    return [
      "id" => "parallel_workflow",
      "nodes" => [
        ["id" => "node_a", "type" => "processor_a", "config" => []],
        ["id" => "node_b", "type" => "processor_b", "config" => []],
        ["id" => "node_c", "type" => "processor_c", "config" => []],
        ["id" => "node_d", "type" => "processor_d", "config" => []],
      ],
      "connections" => [
        ["source" => "node_a", "target" => "node_b"],
        ["source" => "node_a", "target" => "node_c"],
        ["source" => "node_b", "target" => "node_d"],
        ["source" => "node_c", "target" => "node_d"],
      ],
    ];
  }

  /**
   * Creates a diamond workflow: A → (B, C), B → D, C → D.
   *
   * @return FixtureWorkflow
   *   The workflow definition array.
   */
  private function createDiamondWorkflow(): array {
    return [
      "id" => "diamond_workflow",
      "nodes" => [
        ["id" => "node_a", "type" => "processor_a", "config" => []],
        ["id" => "node_b", "type" => "processor_b", "config" => []],
        ["id" => "node_c", "type" => "processor_c", "config" => []],
        ["id" => "node_d", "type" => "processor_d", "config" => []],
      ],
      "connections" => [
        ["source" => "node_a", "target" => "node_b"],
        ["source" => "node_a", "target" => "node_c"],
        ["source" => "node_b", "target" => "node_d"],
        ["source" => "node_c", "target" => "node_d"],
      ],
    ];
  }

  /**
   * Creates a gateway workflow: Input → IfElse → (True: A, False: B) → Output.
   *
   * This workflow tests gateway/conditional branching:
   * - input_node: Starting node
   * - if_else_node: Gateway that outputs active_branches
   * - true_branch_node: Executes only if active_branches="true"
   * - false_branch_node: Executes only if active_branches="false"
   * - output_node: Executes after the active branch.
   *
   * @return FixtureWorkflow
   *   The workflow definition array.
   */
  private function createGatewayWorkflow(): array {
    return [
      "id" => "gateway_workflow",
      "nodes" => [
        ["id" => "input_node", "type" => "input", "config" => []],
        ["id" => "if_else_node", "type" => "if_else", "config" => ["matchText" => "hello", "operator" => "equals"]],
        ["id" => "true_branch_node", "type" => "processor_a", "config" => []],
        ["id" => "false_branch_node", "type" => "processor_b", "config" => []],
        ["id" => "output_node", "type" => "output", "config" => []],
      ],
      "edges" => [
        // Input → IfElse (data edge).
        [
          "id" => "edge_1",
          "source" => "input_node",
          "target" => "if_else_node",
          "sourceHandle" => "input_node-output-data",
          "targetHandle" => "if_else_node-input-data",
        ],
        // IfElse → True branch (trigger edge with branch name "True").
        [
          "id" => "edge_2",
          "source" => "if_else_node",
          "target" => "true_branch_node",
          "sourceHandle" => "if_else_node-output-True",
          "targetHandle" => "true_branch_node-input-trigger",
        ],
        // IfElse → False branch (trigger edge with branch name "False").
        [
          "id" => "edge_3",
          "source" => "if_else_node",
          "target" => "false_branch_node",
          "sourceHandle" => "if_else_node-output-False",
          "targetHandle" => "false_branch_node-input-trigger",
        ],
        // True branch → Output (trigger edge).
        [
          "id" => "edge_4",
          "source" => "true_branch_node",
          "target" => "output_node",
          "sourceHandle" => "true_branch_node-output-data",
          "targetHandle" => "output_node-input-trigger",
        ],
        // False branch → Output (trigger edge).
        [
          "id" => "edge_5",
          "source" => "false_branch_node",
          "target" => "output_node",
          "sourceHandle" => "false_branch_node-output-data",
          "targetHandle" => "output_node-input-trigger",
        ],
      ],
    ];
  }

  /**
   * Sets up only the compiler mock, for a refusal expected before execution.
   *
   * Unlike {@see self::setupMocksForWorkflow()}, this sets no
   * `shouldBeCalled()` expectations on real-time monitoring or node
   * execution — the loopback refusal fires immediately after compilation,
   * before `startMonitoring()`/`updateExecutionStatus(RUNNING)` and before
   * any node runs, so asserting those were called would fail the very
   * "zero side effects" property the test is pinning.
   *
   * @param FixtureWorkflow $workflow
   *   The workflow definition, whose connections may include a
   *   `DependencyEdge::TYPE_LOOPBACK` edge.
   */
  private function setupCompilerOnlyMock(array $workflow): void {
    $nodeMappings = [];
    foreach ($workflow["nodes"] as $node) {
      $nodeMappings[$node["id"]] = new NodeMapping(
        nodeId: $node["id"],
        processorId: $node["type"],
        config: $node["config"] ?? [],
        metadata: ["label" => $node["id"]],
        nodeTypeId: $node["type"],
      );
    }

    $connections = $workflow["connections"] ?? [];
    $dependencyNodes = [];
    foreach ($workflow["nodes"] as $node) {
      $dependencyNodes[$node["id"]] = new DependencyNode(
        id: $node["id"],
        typeId: $node["type"],
        label: $node["id"],
        config: $node["config"] ?? [],
        inputs: [],
        outputs: [],
        metadata: [],
      );
    }

    $edges = [];
    $incomingEdgeIndex = [];
    $outgoingEdgeIndex = [];
    foreach (array_keys($dependencyNodes) as $nodeId) {
      $incomingEdgeIndex[$nodeId] = [];
      $outgoingEdgeIndex[$nodeId] = [];
    }
    foreach ($connections as $idx => $connection) {
      $edgeId = "edge_{$idx}";
      $edge = new DependencyEdge(
        id: $edgeId,
        source: $connection["source"],
        target: $connection["target"],
        sourceHandle: "",
        targetHandle: "",
        edgeType: $connection["type"] ?? DependencyEdge::TYPE_DATA,
        sourcePortName: "",
        targetPortName: "",
        metadata: [],
      );
      $edges[$edgeId] = $edge;
      $outgoingEdgeIndex[$connection["source"]][] = $edge;
      $incomingEdgeIndex[$connection["target"]][] = $edge;
    }

    $dependencyGraph = new DependencyGraph(
      nodes: $dependencyNodes,
      edges: $edges,
      incomingEdgeIndex: $incomingEdgeIndex,
      outgoingEdgeIndex: $outgoingEdgeIndex,
      metadata: ["nodeCount" => count($dependencyNodes)],
    );

    // The execution graph is never consulted before the refusal throws, but
    // CompiledWorkflow requires one.
    $executionGraph = new ExecutionGraph(
      nodes: [],
      executionOrder: [],
      excludedNodes: [],
      metadata: [],
    );

    $compiledWorkflow = new CompiledWorkflow(
      workflowId: $workflow["id"],
      dependencyGraph: $dependencyGraph,
      executionGraph: $executionGraph,
      nodeMappings: $nodeMappings,
      metadata: [],
    );

    $this->workflowCompiler->compile(Argument::type(WorkflowDTO::class), Argument::any(), Argument::any())
      ->willReturn($compiledWorkflow);

    // Pipeline creation (before the try-block, hence before the refusal)
    // dispatches events regardless of what happens later.
    $this->eventDispatcher->dispatch(
      Argument::any(),
      Argument::type("string")
    )->willReturn(Argument::any());

    // Real-time monitoring is never reached: the refusal fires between
    // compile() and startMonitoring(). Only the failure-path call is
    // plausible, and it is not asserted here — the exception message and
    // the empty executedNodeOrder are the pins for this test.
    $this->logger->info(Argument::any(), Argument::any());
    $this->logger->error(Argument::any(), Argument::any());
    $this->logger->debug(Argument::any(), Argument::any());
  }

  /**
   * Sets up all mocks needed for workflow execution.
   *
   * @param FixtureWorkflow $workflow
   *   The workflow definition.
   * @param array<string> $expectedExecutionOrder
   *   The expected node execution order.
   */
  private function setupMocksForWorkflow(array $workflow, array $expectedExecutionOrder): void {
    // Create node mappings for all nodes in the workflow.
    $nodeMappings = [];
    foreach ($workflow["nodes"] as $node) {
      $nodeMappings[$node["id"]] = new NodeMapping(
        nodeId: $node["id"],
        processorId: $node["type"],
        config: $node["config"] ?? [],
        metadata: ["label" => $node["id"]],
        // A real node always carries a node-type anchor; the orchestrator
        // passes this (not the processor ID) to the runtime. Use the same
        // value the mock keys its gateway/branch behaviour on.
        nodeTypeId: $node["type"],
      );
    }

    // Build dependency information.
    $connections = $workflow["connections"] ?? [];
    $dependencyMap = [];
    foreach ($workflow["nodes"] as $node) {
      $dependencyMap[$node["id"]] = [];
    }
    foreach ($connections as $connection) {
      // A loopback edge is not an execution dependency (the compiler excludes
      // it from ordering), so it contributes nothing to the map.
      if (($connection["type"] ?? DependencyEdge::TYPE_DATA) === DependencyEdge::TYPE_LOOPBACK) {
        continue;
      }
      $targetId = $connection["target"];
      $sourceId = $connection["source"];
      $dependencyMap[$targetId][] = $sourceId;
    }

    // Create ExecutionNode objects.
    $executionNodes = [];
    foreach ($expectedExecutionOrder as $nodeId) {
      $node = $nodeMappings[$nodeId];
      $dependencies = $dependencyMap[$nodeId] ?? [];
      $executionNodes[$nodeId] = new ExecutionNode(
        id: $nodeId,
        typeId: $node->getProcessorId(),
        config: $node->getConfig(),
        triggerDependencies: $dependencies,
        dataDependencies: $dependencies,
        isRoot: empty($dependencies),
        isLeaf: TRUE,
        specialType: NULL,
        metadata: [],
      );
    }

    // Create ExecutionGraph.
    $executionGraph = new ExecutionGraph(
      nodes: $executionNodes,
      executionOrder: $expectedExecutionOrder,
      excludedNodes: [],
      metadata: ["total_nodes" => count($expectedExecutionOrder)],
    );

    // Create real DependencyGraph using constructor directly.
    // Build DependencyNode and DependencyEdge objects.
    $dependencyNodes = [];
    foreach ($workflow["nodes"] as $node) {
      $dependencyNodes[$node["id"]] = new DependencyNode(
        id: $node["id"],
        typeId: $node["type"],
        label: $node["id"],
        config: $node["config"] ?? [],
        inputs: [],
        outputs: [],
        metadata: [],
      );
    }

    // Build edges from connections.
    $edges = [];
    $incomingEdgeIndex = [];
    $outgoingEdgeIndex = [];

    // Initialize indexes.
    foreach (array_keys($dependencyNodes) as $nodeId) {
      $incomingEdgeIndex[$nodeId] = [];
      $outgoingEdgeIndex[$nodeId] = [];
    }

    foreach ($connections as $idx => $connection) {
      $edgeId = "edge_{$idx}";
      $edge = new DependencyEdge(
        id: $edgeId,
        source: $connection["source"],
        target: $connection["target"],
        sourceHandle: "",
        targetHandle: "",
        edgeType: $connection["type"] ?? DependencyEdge::TYPE_DATA,
        sourcePortName: "",
        targetPortName: "",
        metadata: [],
      );
      $edges[$edgeId] = $edge;
      $outgoingEdgeIndex[$connection["source"]][] = $edge;
      $incomingEdgeIndex[$connection["target"]][] = $edge;
    }

    $dependencyGraph = new DependencyGraph(
      nodes: $dependencyNodes,
      edges: $edges,
      incomingEdgeIndex: $incomingEdgeIndex,
      outgoingEdgeIndex: $outgoingEdgeIndex,
      metadata: ["nodeCount" => count($dependencyNodes)],
    );

    // Create compiled workflow.
    $compiledWorkflow = new CompiledWorkflow(
      workflowId: $workflow["id"],
      dependencyGraph: $dependencyGraph,
      executionGraph: $executionGraph,
      nodeMappings: $nodeMappings,
      metadata: [],
    );

    // Setup workflow compiler mock.
    $this->workflowCompiler->compile(Argument::type(WorkflowDTO::class), Argument::any(), Argument::any())
      ->willReturn($compiledWorkflow);

    // Create mock execution context.
    $mockContext = new NodeExecutionContext(
      workflowId: $workflow["id"],
      pipelineId: "test_pipeline",
      initialData: []
    );

    // Setup execution context mock.
    $this->executionContext->createContext(
      Argument::type("string"),
      Argument::type("string"),
      Argument::type("array")
    )->willReturn($mockContext);

    $this->executionContext->updateContext(
      Argument::type(NodeExecutionContext::class),
      Argument::type("string"),
      Argument::any()
    )->will(function (array $args) {
      return $args[0];
    });

    // Setup node runtime mock to track execution order.
    // Now uses arrays instead of Input/Config DTOs.
    $executedNodeOrder = &$this->executedNodeOrder;
    $this->nodeRuntime->executeNode(
      Argument::type("string"),
      Argument::type("string"),
      Argument::type("string"),
      Argument::type("array"),
      Argument::type("array"),
      Argument::type(NodeExecutionContext::class),
      Argument::any()
    )->will(function (array $args) use (&$executedNodeOrder) {
      // Track the node ID that was executed.
      $nodeId = $args[1];
      Assert::assertIsString($nodeId);
      $executedNodeOrder[] = $nodeId;

      // Create mock output.
      $output = new Output([
        "status" => "success",
        "result" => "output_from_{$nodeId}",
      ]);

      // Return mock result.
      return new NodeExecutionResult(
        nodeId: $nodeId,
        status: "success",
        output: $output,
        executionTime: 0.01,
        metadata: [],
      );
    });

    // Setup real-time manager mock (these are side effects we don't verify).
    $this->realTimeManager->startMonitoring(
      Argument::type("string"),
      Argument::type("array")
    )->shouldBeCalled();

    $this->realTimeManager->updateExecutionStatus(
      Argument::type("string"),
      Argument::type("string"),
      Argument::type("array")
    )->shouldBeCalled();

    // Setup event dispatcher mock.
    $this->eventDispatcher->dispatch(
      Argument::any(),
      Argument::type("string")
    )->willReturn(Argument::any());

    // Setup logger mock (allow any logging).
    // Note: These methods return void, so we don't specify willReturn().
    $this->logger->info(Argument::any(), Argument::any());
    $this->logger->error(Argument::any(), Argument::any());
    $this->logger->debug(Argument::any(), Argument::any());
  }

  /**
   * Sets up mocks for gateway workflow execution.
   *
   * This is similar to setupMocksForWorkflow but specifically handles
   * the IfElse node to output the correct active_branches value.
   *
   * @param FixtureWorkflow $workflow
   *   The workflow definition.
   * @param array<string> $expectedExecutionOrder
   *   The expected node execution order (before gateway filtering).
   * @param string $activeBranch
   *   The branch to activate ("true" or "false").
   */
  private function setupMocksForGatewayWorkflow(
    array $workflow,
    array $expectedExecutionOrder,
    string $activeBranch,
  ): void {
    // Create node mappings for all nodes in the workflow.
    $nodeMappings = [];
    foreach ($workflow["nodes"] as $node) {
      $nodeMappings[$node["id"]] = new NodeMapping(
        nodeId: $node["id"],
        processorId: $node["type"],
        config: $node["config"] ?? [],
        metadata: ["label" => $node["id"]],
        // A real node always carries a node-type anchor; the orchestrator
        // passes this (not the processor ID) to the runtime. Use the same
        // value the mock keys its gateway/branch behaviour on.
        nodeTypeId: $node["type"],
      );
    }

    // Build dependency information from edges.
    $workflowEdges = $workflow["edges"] ?? [];
    $dependencyMap = [];
    foreach ($workflow["nodes"] as $node) {
      $dependencyMap[$node["id"]] = [];
    }
    foreach ($workflowEdges as $edge) {
      $targetId = $edge["target"];
      $sourceId = $edge["source"];
      $dependencyMap[$targetId][] = $sourceId;
    }

    // Create ExecutionNode objects.
    $executionNodes = [];
    foreach ($expectedExecutionOrder as $nodeId) {
      $node = $nodeMappings[$nodeId];
      $dependencies = $dependencyMap[$nodeId] ?? [];
      $executionNodes[$nodeId] = new ExecutionNode(
        id: $nodeId,
        typeId: $node->getProcessorId(),
        config: $node->getConfig(),
        triggerDependencies: $dependencies,
        dataDependencies: $dependencies,
        isRoot: empty($dependencies),
        isLeaf: TRUE,
        specialType: NULL,
        metadata: [],
      );
    }

    // Create ExecutionGraph.
    $executionGraph = new ExecutionGraph(
      nodes: $executionNodes,
      executionOrder: $expectedExecutionOrder,
      excludedNodes: [],
      metadata: ["total_nodes" => count($expectedExecutionOrder)],
    );

    // Create real DependencyGraph using constructor directly.
    // Build DependencyNode and DependencyEdge objects.
    $dependencyNodes = [];
    foreach ($workflow["nodes"] as $node) {
      $dependencyNodes[$node["id"]] = new DependencyNode(
        id: $node["id"],
        typeId: $node["type"],
        label: $node["id"],
        config: $node["config"] ?? [],
        inputs: [],
        outputs: [],
        metadata: [],
      );
    }

    // Build edges with trigger detection.
    $edges = [];
    $incomingEdgeIndex = [];
    $outgoingEdgeIndex = [];

    // Initialize indexes.
    foreach (array_keys($dependencyNodes) as $nodeId) {
      $incomingEdgeIndex[$nodeId] = [];
      $outgoingEdgeIndex[$nodeId] = [];
    }

    foreach ($workflowEdges as $edgeIndex => $edgeData) {
      $edgeId = $edgeData["id"] ?? "edge_{$edgeIndex}";
      $targetHandle = $edgeData["targetHandle"] ?? "";
      $sourceHandle = $edgeData["sourceHandle"] ?? "";
      $isTrigger = str_contains($targetHandle, "-input-trigger");

      // Extract branch name from source handle if present.
      $branchName = "";
      if (preg_match("/-output-(.+)$/", $sourceHandle, $matches)) {
        $branchName = $matches[1];
      }

      $edgeType = $isTrigger ? DependencyEdge::TYPE_TRIGGER : DependencyEdge::TYPE_DATA;
      $metadata = [];
      if (!empty($branchName)) {
        $metadata["branchName"] = $branchName;
      }

      $edge = new DependencyEdge(
        id: $edgeId,
        source: $edgeData["source"],
        target: $edgeData["target"],
        sourceHandle: $sourceHandle,
        targetHandle: $targetHandle,
        edgeType: $edgeType,
        sourcePortName: "",
        targetPortName: "",
        metadata: $metadata,
      );
      $edges[$edgeId] = $edge;
      $outgoingEdgeIndex[$edgeData["source"]][] = $edge;
      $incomingEdgeIndex[$edgeData["target"]][] = $edge;
    }

    $dependencyGraph = new DependencyGraph(
      nodes: $dependencyNodes,
      edges: $edges,
      incomingEdgeIndex: $incomingEdgeIndex,
      outgoingEdgeIndex: $outgoingEdgeIndex,
      metadata: ["nodeCount" => count($dependencyNodes)],
    );

    // Create compiled workflow.
    $compiledWorkflow = new CompiledWorkflow(
      workflowId: $workflow["id"],
      dependencyGraph: $dependencyGraph,
      executionGraph: $executionGraph,
      nodeMappings: $nodeMappings,
      metadata: [],
    );

    // Setup workflow compiler mock.
    $this->workflowCompiler->compile(Argument::type(WorkflowDTO::class), Argument::any(), Argument::any())
      ->willReturn($compiledWorkflow);

    // Create mock execution context.
    $mockContext = new NodeExecutionContext(
      workflowId: $workflow["id"],
      pipelineId: "test_pipeline",
      initialData: []
    );

    // Setup execution context mock.
    $this->executionContext->createContext(
      Argument::type("string"),
      Argument::type("string"),
      Argument::type("array")
    )->willReturn($mockContext);

    $this->executionContext->updateContext(
      Argument::type(NodeExecutionContext::class),
      Argument::type("string"),
      Argument::any()
    )->will(function (array $args) {
      return $args[0];
    });

    // Setup node runtime mock to track execution order and return gateway
    // output. Now uses arrays instead of Input/Config DTOs.
    $executedNodeOrder = &$this->executedNodeOrder;
    $this->nodeRuntime->executeNode(
      Argument::type("string"),
      Argument::type("string"),
      Argument::type("string"),
      Argument::type("array"),
      Argument::type("array"),
      Argument::type(NodeExecutionContext::class),
      Argument::any()
    )->will(function (array $args) use (&$executedNodeOrder, $activeBranch) {
      // Track the node ID that was executed.
      $nodeId = $args[1];
      Assert::assertIsString($nodeId);
      $nodeType = $args[2];
      $executedNodeOrder[] = $nodeId;

      // Create mock output.
      // For the if_else_node, include active_branches.
      $outputData = [
        "status" => "success",
        "result" => "output_from_{$nodeId}",
      ];

      // If this is the gateway node, add active_branches output.
      if ($nodeType === "if_else") {
        $outputData[ReservedName::ACTIVE_BRANCHES] = $activeBranch;
      }

      $output = new Output($outputData);

      // Return mock result.
      return new NodeExecutionResult(
        nodeId: $nodeId,
        status: "success",
        output: $output,
        executionTime: 0.01,
        metadata: [],
      );
    });

    // Setup real-time manager mock.
    $this->realTimeManager->startMonitoring(
      Argument::type("string"),
      Argument::type("array")
    )->shouldBeCalled();

    $this->realTimeManager->updateExecutionStatus(
      Argument::type("string"),
      Argument::type("string"),
      Argument::type("array")
    )->shouldBeCalled();

    // Skipped-branch nodes are reported here; asserted per test.
    $this->realTimeManager->updateNodeStatus(
      Argument::type("string"),
      Argument::type("string"),
      Argument::type("string"),
      Argument::type("array")
    );

    // Setup event dispatcher mock.
    $this->eventDispatcher->dispatch(
      Argument::any(),
      Argument::type("string")
    )->willReturn(Argument::any());

    // Setup logger mock.
    $this->logger->info(Argument::any(), Argument::any());
    $this->logger->error(Argument::any(), Argument::any());
    $this->logger->debug(Argument::any(), Argument::any());
  }

}
