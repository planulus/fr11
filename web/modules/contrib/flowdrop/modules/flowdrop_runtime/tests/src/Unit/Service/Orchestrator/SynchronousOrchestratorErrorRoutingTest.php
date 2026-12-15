<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Orchestrator;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\Component\Uuid\Php as PhpUuid;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\flowdrop\DTO\Output;
use Drupal\flowdrop\DTO\OutputInterface;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_runtime\DTO\Compiler\CompiledWorkflow;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyEdge;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyNode;
use Drupal\flowdrop_runtime\DTO\Compiler\ExecutionGraph;
use Drupal\flowdrop_runtime\DTO\Compiler\ExecutionNode;
use Drupal\flowdrop_runtime\DTO\Compiler\NodeMapping;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionResult;
use Drupal\flowdrop_runtime\Exception\OrchestrationException;
use Drupal\flowdrop_runtime\Service\Compiler\WorkflowCompiler;
use Drupal\flowdrop_runtime\Service\Logging\ExecutionLoggerInterface;
use Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousOrchestrator;
use Drupal\flowdrop_runtime\Service\RealTime\RealTimeManager;
use Drupal\flowdrop_runtime\Service\Runtime\ExecutionContext;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeService;
use Drupal\flowdrop_runtime\Service\Storage\InMemoryPipelineStorage;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface;
use Drupal\flowdrop_workflow\DTO\WorkflowDTO;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Tests error-Output routing on the direct synchronous path.
 *
 * Every orchestrator strategy routes error Outputs identically: an error
 * edge routes the failure onward and the run continues; no error edge fails
 * the run. The direct sync path previously recorded errors and continued
 * (the deleted ERR-12 divergence) — these tests pin the unified contract.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(SynchronousOrchestrator::class)]
class SynchronousOrchestratorErrorRoutingTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The orchestrator under test.
   */
  private SynchronousOrchestrator $orchestrator;

  /**
   * Mock node runtime.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeService>
   */
  private $nodeRuntime;

  /**
   * Mock real-time manager.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_runtime\Service\RealTime\RealTimeManager>
   */
  private $realTimeManager;

  /**
   * Mock workflow compiler, primed per test.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_runtime\Service\Compiler\WorkflowCompiler>
   */
  private $workflowCompiler;

  /**
   * Node IDs executed, in order.
   *
   * @var array<string>
   */
  private array $executedNodeOrder = [];

  /**
   * Inputs each executed node received, keyed by node ID.
   *
   * @var array<string, array<string, mixed>>
   */
  private array $receivedInputs = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->executedNodeOrder = [];
    $this->receivedInputs = [];

    $this->nodeRuntime = $this->prophesize(NodeRuntimeService::class);
    $this->realTimeManager = $this->prophesize(RealTimeManager::class);
    $workflowCompiler = $this->prophesize(WorkflowCompiler::class);
    $executionLogger = $this->prophesize(ExecutionLoggerInterface::class);
    $eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
    $nodeProcessorManager = $this->prophesize(FlowDropNodeProcessorPluginManager::class);

    $logger = $this->prophesize(LoggerChannelInterface::class);
    $loggerFactory = $this->prophesize(LoggerChannelFactoryInterface::class);
    $loggerFactory->get("flowdrop_runtime")->willReturn($logger->reveal());

    // A real, pass-through execution context service wrapper: outputs are
    // actually stored on the NodeExecutionContext so downstream input
    // resolution runs for real and the routed payload delivery can be
    // asserted at the handler's executeNode call.
    $executionContext = $this->prophesize(ExecutionContext::class);
    $executionContext->createContext(
      Argument::type("string"),
      Argument::type("string"),
      Argument::type("array")
    )->will(function (array $args): NodeExecutionContext {
      [$workflowId, $pipelineId, $initialData] = $args;
      Assert::assertIsString($workflowId);
      Assert::assertIsString($pipelineId);
      Assert::assertIsArray($initialData);
      $data = [];
      foreach ($initialData as $key => $value) {
        $data[(string) $key] = $value;
      }
      return new NodeExecutionContext($workflowId, $pipelineId, $data);
    });
    $executionContext->updateContext(
      Argument::type(NodeExecutionContext::class),
      Argument::type("string"),
      Argument::any()
    )->will(function (array $args): NodeExecutionContext {
      [$context, $nodeId, $output] = $args;
      Assert::assertInstanceOf(NodeExecutionContext::class, $context);
      Assert::assertIsString($nodeId);
      Assert::assertInstanceOf(OutputInterface::class, $output);
      $context->addNodeOutput($nodeId, $output);
      $metadata = $context->getMetadata();
      $counter = (is_numeric($metadata["execution_counter"] ?? NULL) ? (int) $metadata["execution_counter"] : 0) + 1;
      $metadata["execution_counter"] = $counter;
      $order = is_array($metadata["node_execution_order"] ?? NULL) ? $metadata["node_execution_order"] : [];
      $order[$nodeId] = $counter;
      $metadata["node_execution_order"] = $order;
      $context->setMetadata($metadata);
      return $context;
    });

    $eventDispatcher->dispatch(Argument::any(), Argument::type("string"))
      ->willReturnArgument(0);
    $this->realTimeManager->startMonitoring(Argument::cetera());
    $this->realTimeManager->updateExecutionStatus(Argument::cetera());
    $this->realTimeManager->updateNodeStatus(Argument::cetera());

    $inMemoryStorage = new InMemoryPipelineStorage(new PhpUuid());
    $pipelineStorageRegistry = $this->createMock(PipelineStorageRegistryInterface::class);
    $pipelineStorageRegistry->method('getStorage')->willReturn($inMemoryStorage);

    $this->orchestrator = new SynchronousOrchestrator(
      $this->nodeRuntime->reveal(),
      $executionContext->reveal(),
      $this->realTimeManager->reveal(),
      $workflowCompiler->reveal(),
      $executionLogger->reveal(),
      $eventDispatcher->reveal(),
      $loggerFactory->reveal(),
      $pipelineStorageRegistry,
    );

    $this->workflowCompiler = $workflowCompiler;
  }

  /**
   * A failing node WITH an error edge routes; the run continues.
   *
   * The handler downstream of the error edge receives the shared
   * {message, code, node_id, retryable} payload on its input port, and the
   * errored node's normal outputs do NOT deliver — its recorded output is
   * exactly the {error: {...}} envelope.
   *
   * Covers spec-registry: ERR-13 (direct sync routes error Outputs; error
   * edge present routes the failure onward and the run continues).
   */
  public function testErrorOutputWithErrorEdgeRoutesAndRunContinues(): void {
    $this->primeCompiledWorkflow(withErrorEdge: TRUE);
    $this->stubNodeRuntime(failingNodeId: "boom");

    $response = $this->orchestrator->orchestrate($this->buildRequest());

    $this->assertSame("completed", $response->getStatus());
    $this->assertSame(["boom", "handler"], $this->executedNodeOrder);

    // The handler received the shared error payload on its input port.
    $payload = $this->receivedInputs["handler"]["input"] ?? NULL;
    $this->assertIsArray($payload);
    $this->assertSame("boom blew up", $payload["message"]);
    $this->assertSame("E42", $payload["code"]);
    $this->assertSame("boom", $payload["node_id"]);
    $this->assertFalse($payload["retryable"]);
    $this->assertSame(
      ["message", "code", "node_id", "retryable"],
      array_keys($payload),
      "The routed payload shape must match the pipeline-path contract exactly."
    );

    // The errored node's normal outputs are discarded: only the error
    // envelope is recorded, so a success-port consumer receives nothing.
    $results = $response->getResults();
    $this->assertArrayHasKey("boom", $results);
    $boomResult = $results["boom"];
    $this->assertInstanceOf(NodeExecutionResult::class, $boomResult);
    $routedOutput = $boomResult->getOutput()->toArray();
    $this->assertSame(["error"], array_keys($routedOutput));
    $this->assertArrayNotHasKey("result", $routedOutput);
  }

  /**
   * A failing node WITHOUT an error edge fails the whole run.
   *
   * The previously documented record-and-continue divergence is gone: the
   * downstream node never executes and the run surfaces as FAILED.
   *
   * Covers spec-registry: ERR-13 (no error edge means the run fails, on the
   * direct sync path like everywhere else).
   */
  public function testErrorOutputWithoutErrorEdgeFailsRun(): void {
    $this->primeCompiledWorkflow(withErrorEdge: FALSE);
    $this->stubNodeRuntime(failingNodeId: "boom");

    try {
      $this->orchestrator->orchestrate($this->buildRequest());
      $this->fail("An unrouted node error must fail the run.");
    }
    catch (OrchestrationException $e) {
      $this->assertStringContainsString("boom blew up", $e->getMessage());
    }

    // The run stopped at the failing node — no record-and-continue.
    $this->assertSame(["boom"], $this->executedNodeOrder);
    $this->realTimeManager->updateExecutionStatus(
      Argument::type("string"),
      WorkflowSnapshot::STATUS_FAILED,
      Argument::type("array")
    )->shouldHaveBeenCalled();
  }

  /**
   * Builds the orchestration request for the two-node workflow.
   */
  private function buildRequest(): OrchestrationRequest {
    return new OrchestrationRequest(
      workflowId: "error_routing_workflow",
      pipelineId: "pipeline_error_routing",
      workflow: [
        "id" => "error_routing_workflow",
        "nodes" => [
          ["id" => "boom", "type" => "processor_boom", "config" => []],
          ["id" => "handler", "type" => "processor_handler", "config" => []],
        ],
        "edges" => [],
      ],
      initialData: [],
      options: [],
    );
  }

  /**
   * Primes the compiler mock with a boom → handler graph.
   *
   * @param bool $withErrorEdge
   *   TRUE wires boom's error output port to the handler
   *   ("boom-output-error" → "handler-input-input"); FALSE wires a plain
   *   data edge from boom's result port instead.
   */
  private function primeCompiledWorkflow(bool $withErrorEdge): void {
    $sourceHandle = $withErrorEdge ? "boom-output-error" : "boom-output-result";
    $sourcePortName = $withErrorEdge ? "error" : "result";

    $edge = new DependencyEdge(
      id: "edge_1",
      source: "boom",
      target: "handler",
      sourceHandle: $sourceHandle,
      targetHandle: "handler-input-input",
      edgeType: DependencyEdge::TYPE_DATA,
      sourcePortName: $sourcePortName,
      targetPortName: "input",
      metadata: [],
    );

    $dependencyGraph = new DependencyGraph(
      nodes: [
        "boom" => new DependencyNode("boom", "processor_boom", "boom", [], [], [], []),
        "handler" => new DependencyNode("handler", "processor_handler", "handler", [], [], [], []),
      ],
      edges: ["edge_1" => $edge],
      incomingEdgeIndex: ["boom" => [], "handler" => [$edge]],
      outgoingEdgeIndex: ["boom" => [$edge], "handler" => []],
      metadata: [],
    );

    $executionGraph = new ExecutionGraph(
      nodes: [
        "boom" => new ExecutionNode("boom", "processor_boom", [], [], [], TRUE, FALSE, NULL, []),
        "handler" => new ExecutionNode("handler", "processor_handler", [], [], ["boom"], FALSE, TRUE, NULL, []),
      ],
      executionOrder: ["boom", "handler"],
      excludedNodes: [],
      metadata: [],
    );

    $nodeMappings = [
      "boom" => new NodeMapping("boom", "processor_boom", [], [], "processor_boom"),
      "handler" => new NodeMapping("handler", "processor_handler", [], [], "processor_handler"),
    ];

    $this->workflowCompiler->compile(Argument::type(WorkflowDTO::class), Argument::any(), Argument::any())
      ->willReturn(new CompiledWorkflow(
        workflowId: "error_routing_workflow",
        dependencyGraph: $dependencyGraph,
        executionGraph: $executionGraph,
        nodeMappings: $nodeMappings,
        metadata: [],
      ));
  }

  /**
   * Stubs the node runtime: the failing node returns an error-status Output.
   *
   * The error Output also carries a normal "result" value, so the tests can
   * prove normal outputs are discarded when the error is routed. Every other
   * node succeeds; received inputs are recorded per node.
   *
   * @param string $failingNodeId
   *   The node that reports an error.
   */
  private function stubNodeRuntime(string $failingNodeId): void {
    $executedNodeOrder = &$this->executedNodeOrder;
    $receivedInputs = &$this->receivedInputs;

    $this->nodeRuntime->executeNode(Argument::cetera())->will(
      function (array $args) use (&$executedNodeOrder, &$receivedInputs, $failingNodeId) {
        $nodeId = $args[1];
        Assert::assertIsString($nodeId);
        $inputs = $args[3];
        Assert::assertIsArray($inputs);
        $executedNodeOrder[] = $nodeId;
        $receivedInputs[$nodeId] = $inputs;

        if ($nodeId === $failingNodeId) {
          $output = new Output(["result" => "partial_value"]);
          $output->setError("boom blew up", "E42");
        }
        else {
          $output = new Output(["status" => "success", "result" => "output_from_{$nodeId}"]);
        }

        return new NodeExecutionResult(
          nodeId: $nodeId,
          output: $output,
          status: $nodeId === $failingNodeId ? "error" : "success",
          executionTime: 0.01,
        );
      }
    );
  }

}
