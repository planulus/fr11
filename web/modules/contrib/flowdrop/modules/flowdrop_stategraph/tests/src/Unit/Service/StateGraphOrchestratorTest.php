<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_stategraph\Unit\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop\DTO\LoopMap;
use Drupal\flowdrop\DTO\Output;
use Drupal\flowdrop\Utility\LoopExtent;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_orchestration\DTO\Snapshot\IteratorState;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineJobLookupInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_stategraph\DTO\GraphState;
use Drupal\flowdrop_pipeline\Service\JobGenerationService;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionResult;
use Drupal\flowdrop_runtime\Exception\OrchestrationException;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeService;
use Drupal\flowdrop_runtime\Service\Storage\JobStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface;
use Drupal\flowdrop_stategraph\Checkpointer\MemoryCheckpointer;
use Drupal\flowdrop_stategraph\Service\CheckpointerFactory;
use Drupal\flowdrop_stategraph\Service\StateGraphOrchestrator;
use Drupal\flowdrop_stategraph\Service\StateManager;
use Drupal\flowdrop_workflow\FlowDropWorkflowInterface;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Unit tests for the StateGraphOrchestrator.
 *
 * @group flowdrop_stategraph
 */
#[Group('flowdrop_stategraph')]
#[CoversClass(StateGraphOrchestrator::class)]
class StateGraphOrchestratorTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The orchestrator under test.
   *
   * @var \Drupal\flowdrop_stategraph\Service\StateGraphOrchestrator
   */
  private StateGraphOrchestrator $orchestrator;

  /**
   * Mock node runtime service.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeService>
   */
  private $nodeRuntime;

  /**
   * Mock pipeline storage.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_runtime\Service\Storage\PipelineStorageInterface>
   */
  private $pipelineStorage;

  /**
   * Mock job generation service.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_pipeline\Service\JobGenerationService>
   */
  private $jobGenerationService;

  /**
   * Mock event dispatcher.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Symfony\Component\EventDispatcher\EventDispatcherInterface>
   */
  private $eventDispatcher;

  /**
   * Memory checkpointer for testing.
   *
   * @var \Drupal\flowdrop_stategraph\Checkpointer\MemoryCheckpointer
   */
  private MemoryCheckpointer $memoryCheckpointer;

  /**
   * Tracks executed nodes.
   *
   * @var array<string>
   */
  private array $executedNodes = [];

  /**
   * The runtime input arrays handed to executeNode(), in call order.
   *
   * @var array<int, array<string, mixed>>
   */
  private array $runtimeInputs = [];

  /**
   * The input arrays persisted on jobs via setInputData(), in call order.
   *
   * @var array<int, array<string, mixed>>
   */
  private array $persistedInputs = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->executedNodes = [];
    $this->runtimeInputs = [];
    $this->persistedInputs = [];

    // Create logger mock.
    // Note: For void methods, just stub without willReturn().
    $logger = $this->prophesize(LoggerInterface::class);
    $logger->debug(Argument::cetera());
    $logger->info(Argument::cetera());
    $logger->error(Argument::cetera());
    $logger->warning(Argument::cetera());

    // Create config mock.
    $config = $this->prophesize(ImmutableConfig::class);
    $config->get("max_iterations")->willReturn(100);
    $configFactory = $this->prophesize(ConfigFactoryInterface::class);
    $configFactory->get("flowdrop_stategraph.settings")->willReturn($config->reveal());

    // Create real services.
    $stateManager = new StateManager($logger->reveal(), $configFactory->reveal());

    $this->memoryCheckpointer = new MemoryCheckpointer($logger->reveal());
    $this->memoryCheckpointer->clear();

    $checkpointerFactory = $this->prophesize(CheckpointerFactory::class);
    $checkpointerFactory->create(Argument::any())->willReturn($this->memoryCheckpointer);

    // Create mocks for Drupal services.
    $this->nodeRuntime = $this->prophesize(NodeRuntimeService::class);
    $this->jobGenerationService = $this->prophesize(JobGenerationService::class);
    // Clause 2 of the staleness barrier runs beside readiness in the same
    // pass; no fixture here models a loop, so it never reaches a verdict.
    $this->jobGenerationService->getUnsatisfiableJobs(Argument::any())->willReturn([]);
    $this->eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
    $this->eventDispatcher->dispatch(Argument::any(), Argument::any())->willReturn(Argument::any());

    // Create mocks for storage services.
    $this->pipelineStorage = $this->prophesize(PipelineStorageInterface::class);
    $this->pipelineStorage->save(Argument::any());
    $this->pipelineStorage->resetCache(Argument::any());
    $pipelineStorageRegistry = $this->prophesize(PipelineStorageRegistryInterface::class);
    $pipelineStorageRegistry->getStorage(Argument::any())->willReturn($this->pipelineStorage->reveal());
    $jobStorage = $this->prophesize(JobStorageInterface::class);
    $jobStorage->save(Argument::any());
    $jobStorage->resetCache(Argument::any());

    // Create orchestrator with new constructor signature.
    $this->orchestrator = new StateGraphOrchestrator(
      $pipelineStorageRegistry->reveal(),
      $jobStorage->reveal(),
      $this->nodeRuntime->reveal(),
      $this->jobGenerationService->reveal(),
      $this->eventDispatcher->reveal(),
      $logger->reveal(),
      $stateManager,
      $checkpointerFactory->reveal(),
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->memoryCheckpointer->clear();
    parent::tearDown();
  }

  /**
   * Tests getType returns "flowdrop_stategraph:stategraph".
   *
   * Covers spec-registry: ORC-1 (strategies carry namespaced type ids).
   */
  public function testGetType(): void {
    $this->assertEquals("flowdrop_stategraph:stategraph", $this->orchestrator->getType());
  }

  /**
   * Tests linear workflow execution A -> B -> C.
   */
  public function testLinearWorkflowExecution(): void {
    $workflow = [
      "id" => "linear_workflow",
      "label" => "Linear Test Workflow",
      "nodes" => [
        ["id" => "node_a", "type" => "processor_a", "config" => []],
        ["id" => "node_b", "type" => "processor_b", "config" => []],
        ["id" => "node_c", "type" => "processor_c", "config" => []],
      ],
      "edges" => [
        ["source" => "node_a", "target" => "node_b"],
        ["source" => "node_b", "target" => "node_c"],
      ],
    ];

    $this->setupMocksForLinearWorkflow($workflow);

    $request = new OrchestrationRequest(
      workflowId: "linear_workflow",
      pipelineId: "pipeline_1",
      workflow: $workflow,
      initialData: ["input" => "test_data"],
      options: [
        "stategraph" => [
          "checkpointer_type" => "memory",
          "create_checkpoints" => TRUE,
        ],
      ],
    );

    $response = $this->orchestrator->orchestrate($request);

    $this->assertEquals("completed", $response->getStatus());
    $this->assertNotEmpty($response->getExecutionId());
    $this->assertGreaterThan(0, $response->getExecutionTime());

    // Verify execution order.
    $this->assertEquals(["node_a", "node_b", "node_c"], $this->executedNodes);
  }

  /**
   * Tests orchestration response contains correct metadata.
   */
  public function testOrchestrationResponseMetadata(): void {
    $workflow = [
      "id" => "metadata_workflow",
      "label" => "Metadata Test",
      "nodes" => [
        ["id" => "node_1", "type" => "processor", "config" => []],
      ],
      "edges" => [],
    ];

    $this->setupMocksForSingleNodeWorkflow($workflow);

    $request = new OrchestrationRequest(
      workflowId: "metadata_workflow",
      pipelineId: "pipeline_metadata",
      workflow: $workflow,
      initialData: [],
      options: [
        "stategraph" => [
          "thread_id" => "test_thread_123",
        ],
      ],
    );

    $response = $this->orchestrator->orchestrate($request);

    $metadata = $response->getMetadata();

    $this->assertArrayHasKey("pipeline_id", $metadata);
    $this->assertArrayHasKey("executed_jobs", $metadata);
    $this->assertArrayHasKey("iterations", $metadata);
    $this->assertArrayHasKey("total_jobs", $metadata);
    $this->assertArrayHasKey("thread_id", $metadata);
    $this->assertArrayHasKey("final_state", $metadata);
  }

  /**
   * Tests max iterations exceeded returns correct status.
   */
  public function testMaxIterationsExceeded(): void {
    $workflow = [
      "id" => "loop_workflow",
      "label" => "Loop Test",
      "nodes" => [
        ["id" => "loop_node", "type" => "processor", "config" => []],
      ],
      "edges" => [],
    ];

    // Setup mocks that create an infinite loop scenario.
    $this->setupMocksForLoopingWorkflow($workflow);

    $request = new OrchestrationRequest(
      workflowId: "loop_workflow",
      pipelineId: "pipeline_loop",
      workflow: $workflow,
      initialData: [],
      options: [
        "stategraph" => [
          "max_iterations" => 3,
        ],
      ],
    );

    $response = $this->orchestrator->orchestrate($request);

    // Should complete normally since we limit iterations.
    // The status depends on whether jobs are exhausted or max reached.
    $this->assertContains($response->getStatus(), ["completed", "paused", "max_iterations_exceeded"]);
  }

  /**
   * Tests that a node reporting error status fails the job and the run.
   *
   * Node processor failures are swallowed by NodeRuntimeService into an
   * error-status Output rather than propagating. Before first-class failure
   * handling the orchestrator marked every such job COMPLETED, silently
   * losing the failure. The orchestrator must now mark the job FAILED and
   * surface a failed run.
   *
   * Covers spec-registry: ERR-8 (no error edge means the run fails).
   */
  public function testErroredNodeOutputFailsTheJobAndRun(): void {
    $workflow = [
      "id" => "failing_workflow",
      "label" => "Failing Node Test",
      "nodes" => [
        ["id" => "boom", "type" => "processor", "config" => []],
      ],
      "edges" => [],
    ];

    $tracker = new \stdClass();
    $tracker->completed = FALSE;
    $tracker->failed = FALSE;
    $tracker->failureMessage = NULL;

    $this->setupMocksForFailingSingleNode($workflow, $tracker, "upstream blew up");

    $request = new OrchestrationRequest(
      workflowId: "failing_workflow",
      pipelineId: "pipeline_failing",
      workflow: $workflow,
      initialData: [],
      options: ["stategraph" => ["checkpointer_type" => "memory"]],
    );

    // An escaping job failure surfaces as a failed orchestration (the same
    // contract as a genuinely thrown error), not a silently completed run.
    $threw = FALSE;
    try {
      $this->orchestrator->orchestrate($request);
    }
    catch (OrchestrationException $e) {
      $threw = TRUE;
      $this->assertStringContainsString("upstream blew up", $e->getMessage());
    }

    $this->assertTrue($threw, "Errored node must surface as a failed orchestration.");
    $this->assertTrue($tracker->failed, "Errored node must mark its job FAILED.");
    $this->assertFalse($tracker->completed, "Errored node must NOT mark its job COMPLETED.");
    $this->assertIsString($tracker->failureMessage);
    $this->assertStringContainsString("upstream blew up", $tracker->failureMessage);
  }

  /**
   * Tests that a node with an error edge routes its failure instead of failing.
   *
   * When the node has an outgoing error edge the orchestrator must NOT throw:
   * it marks the job FAILED + `error_routed`, emits the error payload on the
   * `error` output port, and lets the run complete (the handled failure is not
   * an unhandled run failure).
   *
   * Covers spec-registry: ERR-7 (error edge routes the failure onward).
   *
   * Covers spec-registry: ERR-9 (a routed failure never fails the run).
   */
  public function testErrorEdgeRoutesFailureWithoutFailingTheRun(): void {
    $workflow = [
      "id" => "routing_workflow",
      "label" => "Error Routing Test",
      "nodes" => [
        ["id" => "boom", "type" => "processor", "config" => []],
      ],
      "edges" => [],
    ];

    $tracker = new \stdClass();
    $tracker->completed = FALSE;
    $tracker->failed = FALSE;
    $tracker->routed = FALSE;
    $tracker->outputData = NULL;

    $this->setupMocksForRoutedFailingNode($workflow, $tracker, "boom blew up");

    $request = new OrchestrationRequest(
      workflowId: "routing_workflow",
      pipelineId: "pipeline_routing",
      workflow: $workflow,
      initialData: [],
      options: ["stategraph" => ["checkpointer_type" => "memory"]],
    );

    // A routed failure does not surface as a failed orchestration.
    $response = $this->orchestrator->orchestrate($request);

    $this->assertSame("completed", $response->getStatus(), "A routed failure must let the run complete.");
    $this->assertTrue($tracker->failed, "The failing node's job must be marked FAILED.");
    $this->assertTrue($tracker->routed, "The failing node's job must be stamped error_routed.");
    $this->assertFalse($tracker->completed, "A routed failure must NOT mark the job COMPLETED.");
    $this->assertIsArray($tracker->outputData);
    $this->assertArrayHasKey("error", $tracker->outputData);
    $error = $tracker->outputData["error"];
    $this->assertIsArray($error);
    $this->assertSame("boom blew up", $error["message"]);
    $this->assertSame("boom", $error["node_id"]);
  }

  /**
   * Repeat executions of one node get suffixed result keys.
   *
   * `results` is a flat map, so a node that runs three times inside a loop
   * would overwrite itself twice and the response would report only the last
   * pass. The suffix scheme is what keeps every iteration addressable: the
   * first execution keeps the bare node id (so a non-looping workflow reads
   * naturally) and each later one appends its zero-based prior-execution
   * count.
   *
   * Covers spec-registry: SG-8 (iteration results keyed nodeId then nodeId:n)
   */
  public function testRepeatExecutionsAreKeyedWithAnIterationSuffix(): void {
    $workflow = [
      "id" => "keying_workflow",
      "label" => "Result Keying",
      "nodes" => [
        ["id" => "loop_node", "type" => "processor", "config" => []],
      ],
      "edges" => [],
    ];

    // The looping mock serves the same job three times, so the node executes
    // three times; the cap is set high enough that the budget never fires.
    $this->setupMocksForLoopingWorkflow($workflow);

    $request = new OrchestrationRequest(
      workflowId: "keying_workflow",
      pipelineId: "pipeline_keying",
      workflow: $workflow,
      initialData: [],
      options: ["stategraph" => ["max_iterations" => 50]],
    );

    $response = $this->orchestrator->orchestrate($request);

    $this->assertSame(
      ["loop_node", "loop_node:1", "loop_node:2"],
      array_keys($response->getResults()),
      "Each re-execution must land under its own suffixed key, first pass bare.",
    );
  }

  /**
   * Blowing the iteration guard returns the terminal max-iterations verdict.
   *
   * ORC-10's budget pause and this verdict are different outcomes and must not
   * be confused: a budget pause is resumable with a fresh window, while
   * `max_iterations_exceeded` is terminal — no checkpoint handle is offered and
   * the status is never `paused`. The loop's own `$iteration` guard breaks into
   * the pause ladder first, so the guard inside StateManager is reached only
   * when the STATE's counter runs ahead of the loop's, which is what a node
   * writing `state_update.iterationCount` reproduces (a restored state does the
   * same in production).
   *
   * Covers spec-registry: SG-14 (max_iterations_exceeded response shape)
   */
  public function testMaxIterationsExceededResponseShape(): void {
    $workflow = [
      "id" => "overflow_workflow",
      "label" => "Iteration Overflow",
      "nodes" => [
        ["id" => "loop_node", "type" => "processor", "config" => []],
      ],
      "edges" => [],
    ];

    $this->setupMocksForLoopingWorkflow($workflow, [
      "result" => "loop_iteration",
      "state_update" => ["iterationCount" => 999],
    ]);

    $request = new OrchestrationRequest(
      workflowId: "overflow_workflow",
      pipelineId: "pipeline_overflow",
      workflow: $workflow,
      initialData: [],
      options: ["stategraph" => ["max_iterations" => 5]],
    );

    $response = $this->orchestrator->orchestrate($request);

    $this->assertSame("max_iterations_exceeded", $response->getStatus(),
      "The verdict is its own status, not a pause and not a failure.");
    $this->assertSame([], $response->getResults(),
      "The response carries no partial results.");
    $metadata = $response->getMetadata();
    $this->assertSame(5, $metadata["max_iterations"]);
    $this->assertSame(999, $metadata["current_iterations"]);
    $this->assertSame("loop_node", $metadata["node_id"],
      "The node whose update blew the budget is named.");
  }

  /**
   * An empty ready set is confirmed on a fresh load before the run ends.
   *
   * The first pass answers with nothing; the confirming read finds the job.
   * Before #3592444 the loop broke on the first answer and the post-loop check
   * found the job, which could only be reported as a pause "on unknown
   * budget" with no reason stamped — read downstream as a HITL hold. Now the
   * job is scheduled and the run completes.
   *
   * Covers spec-registry: ORC-9 (the empty return that ends a run is the
   * loop's own, confirmed verdict), ORC-11 (no reasonless ready-remaining
   * pause exists).
   */
  public function testEmptyReadySetIsConfirmedBeforeTheRunEnds(): void {
    $workflow = [
      "id" => "confirm_workflow",
      "label" => "Confirm Before Exit",
      "nodes" => [
        ["id" => "late_node", "type" => "processor", "config" => []],
      ],
      "edges" => [],
    ];

    $this->setupMocksForSingleNodeWorkflow($workflow, emptyPassesBeforeServing: 1);

    $request = new OrchestrationRequest(
      workflowId: "confirm_workflow",
      pipelineId: "pipeline_confirm",
      workflow: $workflow,
      initialData: [],
      options: [],
    );

    $response = $this->orchestrator->orchestrate($request);

    $this->assertSame("completed", $response->getStatus(),
      "A job the fresh load finds is run, not left behind under a reasonless pause.");
    $this->assertSame(["late_node"], $this->executedNodes);
  }

  /**
   * Reserved state keys reach the processor but are never persisted.
   *
   * Two guarantees that pull in opposite directions. The runtime input array
   * must carry `__state__`/`__messages__`/`__data__` so a state-reading
   * processor can declare them as internal parameters — and the array
   * PERSISTED on the job must not, or every job row would carry a copy of the
   * whole graph state (and, on a resume, the interrupt id) as if it were
   * node input.
   *
   * Covers spec-registry: SG-2 (reserved keys injected, `__*` filtered from
   * the persisted job input)
   */
  public function testReservedStateKeysAreInjectedButNeverPersisted(): void {
    $workflow = [
      "id" => "injection_workflow",
      "label" => "State Injection",
      "nodes" => [
        ["id" => "probe", "type" => "processor", "config" => []],
      ],
      "edges" => [],
    ];

    $this->setupMocksForSingleNodeWorkflow($workflow);

    $request = new OrchestrationRequest(
      workflowId: "injection_workflow",
      pipelineId: "pipeline_injection",
      workflow: $workflow,
      initialData: [],
      options: ["stategraph" => ["checkpointer_type" => "memory"]],
    );

    $this->orchestrator->orchestrate($request);

    $this->assertCount(1, $this->runtimeInputs);
    $injected = $this->runtimeInputs[0];
    $this->assertArrayHasKey("__state__", $injected);
    $this->assertArrayHasKey("__messages__", $injected);
    $this->assertArrayHasKey("__data__", $injected);
    $this->assertIsArray($injected["__state__"]);
    $this->assertArrayHasKey("threadId", $injected["__state__"],
      "__state__ is the full GraphState::toArray(), not a summary.");
    // No iterator on this run, so the iterator pair must be absent.
    $this->assertArrayNotHasKey("__iterator__", $injected);
    $this->assertArrayNotHasKey("__current_item__", $injected);

    $this->assertNotEmpty($this->persistedInputs);
    foreach ($this->persistedInputs as $persisted) {
      foreach (array_keys($persisted) as $key) {
        $this->assertStringStartsNotWith("__", (string) $key,
          "Engine internals must not be persisted as job input.");
      }
    }
  }

  /**
   * One unrouted failure fails the run even beside a routed one.
   *
   * The discriminator, stated as a negative: the verdict is NOT "did anything
   * fail" (`hasFailedJobs()`), it is "did anything fail WITHOUT being routed".
   * A pipeline holding both kinds is the only case that tells the two apart —
   * a routed-only run completing (asserted above) is also satisfied by a
   * verdict that ignores failures altogether.
   *
   * Covers spec-registry: ERR-9 (the verdict is unhandled failures only)
   */
  public function testUnroutedFailureBesideRoutedOneStillFailsTheRun(): void {
    $workflow = [
      "id" => "mixed_failure_workflow",
      "label" => "Mixed Failure Verdict",
      "nodes" => [],
      "edges" => [],
    ];

    $tracker = new \stdClass();
    $tracker->failureMessage = NULL;

    $this->setupMocksForMixedFailureVerdict($workflow, $tracker, TRUE);

    $request = new OrchestrationRequest(
      workflowId: "mixed_failure_workflow",
      pipelineId: "pipeline_mixed",
      workflow: $workflow,
      initialData: [],
      options: ["stategraph" => ["checkpointer_type" => "memory"]],
    );

    $response = $this->orchestrator->orchestrate($request);

    $this->assertSame("failed", $response->getStatus(),
      "A single unrouted failure must fail the run regardless of routed ones.");
    $this->assertNotNull($tracker->failureMessage,
      "The pipeline itself must be marked failed.");
  }

  /**
   * Routed failures alone leave the pipeline completed.
   *
   * The mirror of the case above, over the same fixture with the unrouted job
   * removed: both FAILED jobs carry `error_routed`, so the verdict is
   * `completed` even though `hasFailedJobs()` would be TRUE.
   *
   * Covers spec-registry: ERR-9 (routed failures do not fail the pipeline)
   */
  public function testOnlyRoutedFailuresLeaveTheRunCompleted(): void {
    $workflow = [
      "id" => "routed_only_workflow",
      "label" => "Routed Only Verdict",
      "nodes" => [],
      "edges" => [],
    ];

    $tracker = new \stdClass();
    $tracker->failureMessage = NULL;

    $this->setupMocksForMixedFailureVerdict($workflow, $tracker, FALSE);

    $request = new OrchestrationRequest(
      workflowId: "routed_only_workflow",
      pipelineId: "pipeline_routed_only",
      workflow: $workflow,
      initialData: [],
      options: ["stategraph" => ["checkpointer_type" => "memory"]],
    );

    $response = $this->orchestrator->orchestrate($request);

    $this->assertSame("completed", $response->getStatus());
    $this->assertNull($tracker->failureMessage,
      "A handled failure must not mark the pipeline failed.");
  }

  /**
   * Tests that loopback edges are followed for branch-driven (agent) loops.
   *
   * Loopback re-dispatch used to be gated solely on iterator state, so a loop
   * with no iterator (e.g. an agent reason/act loop whose continuation is
   * decided by an upstream gateway) was never re-dispatched. It must now be
   * followed up to the iteration cap, while ForEach (iterator-driven) semantics
   * are preserved exactly.
   *
   * Covers spec-registry: SG-7 (the branch-driven bound is per LOOP)
   */
  public function testShouldFollowLoopbackEdge(): void {
    $decide = new \ReflectionMethod($this->orchestrator, "shouldFollowLoopbackEdge");
    $loopMap = LoopExtent::fromClassified(
      [["source" => "reason", "target" => "act"]],
      [["source" => "act", "target" => "reason"]],
    );

    // Branch-driven loop (no iterator): follow while under the round cap.
    //
    // $loopRounds counts RE-ENTRIES, so it is still 0 while round 1 executes
    // and the gate compares rounds run — $loopRounds + 1 — against the cap.
    // The per-node count this replaced was incremented before the gate ran, so
    // it already included the round in progress; without the +1 every
    // branch-driven loop would silently gain a round over the old behaviour.
    $branchState = new GraphState();
    $this->assertTrue(
      $decide->invoke($this->orchestrator, $branchState, "reason", $loopMap, ["reason" => 0], [], 5),
      "Branch-driven loopback should be followed when under the cap.",
    );
    $this->assertTrue(
      $decide->invoke($this->orchestrator, $branchState, "reason", $loopMap, ["reason" => 3], [], 5),
      "Round 4 of 5 is under the cap, so the 5th round should be allowed.",
    );

    // Branch-driven loop at/over the cap: stop (runaway backstop).
    $this->assertFalse(
      $decide->invoke($this->orchestrator, $branchState, "reason", $loopMap, ["reason" => 4], [], 5),
      "The 5th round is the last one the cap of 5 allows, so re-entry stops.",
    );
    $this->assertFalse(
      $decide->invoke($this->orchestrator, $branchState, "reason", $loopMap, ["reason" => 5], [], 5),
      "Branch-driven loopback should stop once the round cap is reached.",
    );

    // The cap counts the same number of head executions it counted before the
    // bound became per-loop. maxIterations = 1 means one round, not two.
    $this->assertFalse(
      $decide->invoke($this->orchestrator, $branchState, "reason", $loopMap, [], [], 1),
      "A cap of 1 permits a single round, so the first re-entry is refused.",
    );

    // The bound is the LOOP's round count, not the target node's execution
    // count. On a body with a conditional arm the two diverge, and the loop's
    // budget must win — a lagging per-node count used to let the loop run on.
    $this->assertFalse(
      $decide->invoke($this->orchestrator, $branchState, "reason", $loopMap, ["reason" => 5], ["reason" => 0], 5),
      "A spent loop budget must stop re-entry even when the node's own count lags.",
    );

    // A pipeline whose jobs predate the extent snapshot has no loop for this
    // head, and falls back to the per-node bound this replaced.
    $noSnapshot = LoopMap::empty();
    $this->assertTrue(
      $decide->invoke($this->orchestrator, $branchState, "reason", $noSnapshot, [], ["reason" => 4], 5),
      "Without a snapshot the per-node fallback should still allow re-entry.",
    );
    $this->assertFalse(
      $decide->invoke($this->orchestrator, $branchState, "reason", $noSnapshot, [], ["reason" => 5], 5),
      "Without a snapshot the per-node fallback should still bound the loop.",
    );

    // Iterator-driven loop (ForEach): preserve hasMore semantics exactly.
    $hasMore = new GraphState(iterator: new IteratorState(hasMore: TRUE));
    $exhausted = new GraphState(iterator: new IteratorState(hasMore: FALSE));
    $this->assertTrue(
      $decide->invoke($this->orchestrator, $hasMore, "body", $loopMap, [], [], 5),
      "Iterator loop should be followed while the iterator has more items.",
    );
    $this->assertFalse(
      $decide->invoke($this->orchestrator, $exhausted, "body", $loopMap, [], [], 5),
      "Iterator loop should stop once the iterator is exhausted.",
    );
  }

  /**
   * Advancing an outer round resets the rounds of loops nested inside it.
   *
   * Without the reset an inner loop spends its budget once for the whole run
   * instead of once per outer round, and inner round numbers stop being
   * comparable across outer rounds.
   */
  public function testAdvancingAnOuterRoundResetsInnerRounds(): void {
    $loopMap = LoopExtent::fromClassified(
      [
        ["source" => "outer_head", "target" => "inner_head"],
        ["source" => "inner_head", "target" => "inner_tail"],
        ["source" => "inner_tail", "target" => "outer_tail"],
      ],
      [
        ["source" => "inner_tail", "target" => "inner_head"],
        ["source" => "outer_tail", "target" => "outer_head"],
      ],
    );

    $advance = new \ReflectionMethod($this->orchestrator, "advanceLoopRound");
    /** @var array<string, int> $rounds */
    $rounds = ["inner_head" => 3];

    $advance->invokeArgs($this->orchestrator, ["loopMap" => $loopMap, "head" => "inner_head", "loopRounds" => &$rounds]);
    $afterInner = $rounds;
    $this->assertSame(["inner_head" => 4], $afterInner,
      "Re-entering the inner head advances only the inner loop.");

    $advance->invokeArgs($this->orchestrator, ["loopMap" => $loopMap, "head" => "outer_head", "loopRounds" => &$rounds]);
    $afterOuter = $rounds;
    $this->assertSame(["inner_head" => 0, "outer_head" => 1], $afterOuter,
      "Re-entering the outer head advances the outer loop and restarts the inner one.");
  }

  /**
   * A resumed run recovers its round counters from the jobs on the pipeline.
   *
   * $loopRounds is a local, so a run that pauses mid-loop — a HITL interrupt or
   * ORC-10's budget pause — would otherwise resume with every counter at zero
   * and hand the loop its whole budget again. That is the runaway the bound
   * exists to stop, and a paused loop is the case most likely to be near its
   * cap. The rounds are already durable in each job's `loops` stamp (SG-17), so
   * they are recovered from storage rather than persisted a second time.
   *
   * Covers spec-registry: SG-7, SG-17
   */
  public function testLoopRoundsAreRestoredFromJobStampsOnResume(): void {
    $loopMap = LoopExtent::fromClassified(
      [["source" => "reason", "target" => "act"]],
      [["source" => "act", "target" => "reason"]],
    );

    // Round 0 originals plus the clones a partly-run loop left behind, in an
    // order the pipeline's job_id field might hold them in — insertion order
    // is not identity order, so the restore has to order them itself.
    $pipeline = $this->stampedPipeline([
      11 => ["reason" => 2],
      1 => ["reason" => 0],
      12 => ["reason" => 3],
      2 => ["reason" => 0],
      // A job from before the stamp existed must not reset anything.
      3 => NULL,
    ]);

    $restore = new \ReflectionMethod($this->orchestrator, "restoreLoopRounds");
    $this->assertSame(
      ["reason" => 3],
      $restore->invoke($this->orchestrator, $pipeline, $loopMap),
      "A resumed run must pick up the round each loop had reached.",
    );

    $this->assertSame(
      [],
      $restore->invoke($this->orchestrator, $pipeline, LoopMap::empty()),
      "A workflow with no loops has nothing to restore.",
    );
  }

  /**
   * A nested inner loop resumes on the current outer round, not its high water.
   *
   * This is the seam between the two tests above, and it is where taking the
   * MAXIMUM stamp rather than the NEWEST one goes wrong. SG-18 resets an inner
   * loop when its outer round advances, so an inner counter is not monotonic
   * and the jobs from an earlier outer round are still on the pipeline carrying
   * the high rounds that round reached.
   *
   * Restore by maximum and the inner loop comes back at 5 — the budget it spent
   * under outer round 0 — instead of the 1 it is actually on under outer round
   * 1. The loop then stops rounds early, and worse, inner round numbers stop
   * being comparable across outer rounds, which is the one property SG-18 is
   * there to provide and the one a staleness barrier (#3592390) would build on.
   *
   * Covers spec-registry: SG-17, SG-18
   */
  public function testNestedLoopResumesOnTheCurrentOuterRoundNotItsHighWater(): void {
    $loopMap = LoopExtent::fromClassified(
      [
        ["source" => "outer_head", "target" => "inner_head"],
        ["source" => "inner_head", "target" => "inner_tail"],
        ["source" => "inner_tail", "target" => "outer_tail"],
      ],
      [
        ["source" => "inner_tail", "target" => "inner_head"],
        ["source" => "outer_tail", "target" => "outer_head"],
      ],
    );

    // One run's history, in creation order: the inner loop spent five rounds
    // under outer round 0, the outer round then advanced and reset it, and the
    // inner loop is one round into outer round 1 when the run pauses.
    $pipeline = $this->stampedPipeline([
      1 => ["outer_head" => 0, "inner_head" => 0],
      2 => ["outer_head" => 0, "inner_head" => 4],
      3 => ["outer_head" => 0, "inner_head" => 5],
      // The outer tail is inside the outer loop only, so its stamp names one
      // loop and must leave the inner counter alone.
      4 => ["outer_head" => 1],
      5 => ["outer_head" => 1, "inner_head" => 0],
      6 => ["outer_head" => 1, "inner_head" => 1],
    ]);

    $restore = new \ReflectionMethod($this->orchestrator, "restoreLoopRounds");
    $this->assertSame(
      ["outer_head" => 1, "inner_head" => 1],
      $restore->invoke($this->orchestrator, $pipeline, $loopMap),
      "The inner loop must resume on the round it is on under the CURRENT outer "
      . "round. Restoring the maximum stamp returns 5 — the budget spent under "
      . "outer round 0 — and the inner loop stops rounds early forever after.",
    );
  }

  /**
   * Re-entering a loop retires the body jobs still waiting on the old round.
   *
   * A job's `loops` stamp is the round it executes in, and the barrier reads
   * it as such; a body job left IDLE or PENDING when its round ends can only
   * ever be filled by a later round's values, and left alive it is what the
   * next dispatch of its node would be absorbed into. So the round advance
   * skips it, says why on the job, and leaves alone: jobs already at the new
   * round, jobs of nodes outside the loop, and running jobs.
   *
   * Covers spec-registry: SG-21
   */
  public function testReEntryRetiresBodyJobsLeftOnTheRoundBefore(): void {
    $loopMap = LoopExtent::fromClassified(
      [
        ["source" => "entry", "target" => "head"],
        ["source" => "head", "target" => "arm"],
        ["source" => "arm", "target" => "tail"],
        ["source" => "head", "target" => "tail"],
        ["source" => "tail", "target" => "exit"],
      ],
      [["source" => "tail", "target" => "head"]],
    );
    $this->assertSame(["arm", "head", "tail"], $loopMap->bodyOf("head"));

    // Round 1 has just ended. The rounds are already advanced to 2.
    $rounds = ["head" => 2];
    $staleIdleArm = $this->retirableJob("arm", ["head" => 1]);
    $stalePendingTail = $this->retirableJob("tail", ["head" => 1]);
    $currentArm = $this->retirableJob("arm", ["head" => 2]);
    $outOfLoopExit = $this->retirableJob("exit", []);
    $unstamped = $this->retirableJob("arm", NULL);

    $pipeline = $this->prophesize(FlowDropPipelineInterface::class);
    // A run nothing ended elsewhere: the loop re-reads this before each job.
    $pipeline->getStatus()->willReturn('running');
    $pipeline->getJobsByStatus(JobStatus::Idle->value)->willReturn([
      $staleIdleArm->reveal(),
      $currentArm->reveal(),
      $outOfLoopExit->reveal(),
      $unstamped->reveal(),
    ]);
    $pipeline->getJobsByStatus(JobStatus::Pending->value)->willReturn([
      $stalePendingTail->reveal(),
    ]);

    $retire = new \ReflectionMethod($this->orchestrator, "retireSupersededBodyJobs");
    $retire->invoke($this->orchestrator, $pipeline->reveal(), $loopMap, "head", $rounds);

    $staleIdleArm->markAsSkipped()->shouldHaveBeenCalledOnce();
    $staleIdleArm->setMetadataValue(
      StateGraphOrchestrator::SKIP_REASON_KEY,
      StateGraphOrchestrator::SKIP_REASON_SUPERSEDED_ROUND,
    )->shouldHaveBeenCalledOnce();
    $stalePendingTail->markAsSkipped()->shouldHaveBeenCalledOnce();

    $currentArm->markAsSkipped()->shouldNotHaveBeenCalled();
    $outOfLoopExit->markAsSkipped()->shouldNotHaveBeenCalled();
    // An unreadable stamp is deliberately never "behind" (SG-19), so a job
    // from before the stamp existed keeps the behaviour it was launched with.
    $unstamped->markAsSkipped()->shouldNotHaveBeenCalled();
  }

  /**
   * A job prophecy the re-entry sweep can inspect and retire.
   *
   * @param string $nodeId
   *   The node id.
   * @param array<string, int>|null $stamp
   *   The `loops` stamp, or NULL for a job from before the stamp existed.
   *
   * @return \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_job\FlowDropJobInterface>
   *   The prophecy, so the test can assert on what was called.
   */
  private function retirableJob(string $nodeId, ?array $stamp) {
    $job = $this->prophesize(FlowDropJobInterface::class);
    $job->id()->willReturn($nodeId . "-" . spl_object_id($job));
    $job->getNodeId()->willReturn($nodeId);
    $job->getMetadata()->willReturn($stamp === NULL ? [] : [LoopMap::JOB_METADATA_KEY => $stamp]);
    $job->setMetadataValue(Argument::type("string"), Argument::any())->willReturn($job->reveal());
    $job->markAsSkipped()->willReturn($job->reveal());
    return $job;
  }

  /**
   * The round restore reads the newest stamps, not the whole job history.
   *
   * The counters are derived from the jobs rather than persisted a second
   * time (SG-17), and that is right — a second copy could drift from the
   * stamps, which are the durable record. What was wrong is how much of the
   * record the derivation read: every job on the pipeline, loaded and
   * JSON-decoded, on every execute and on every resume. The job set grows as
   * `rounds x body size`, so the scan got slower exactly in proportion to the
   * loops it exists to bound — a cost nobody on this side meets first, since
   * it arrives as "resuming a long run got slow" with no loop counter
   * anywhere in the report (#3592398).
   *
   * Counted in loads, not in wall time: the walk runs newest-first and stops
   * once every loop in the map has been answered, so on a 300-job history it
   * asks for one chunk and never comes back for the other five.
   *
   * Covers spec-registry: SG-17
   */
  public function testTheRoundRestoreStopsOnceEveryLoopHasBeenAnswered(): void {
    $loopMap = LoopExtent::fromClassified(
      [["source" => "reason", "target" => "act"]],
      [["source" => "act", "target" => "reason"]],
    );

    // 300 jobs: a five-node body that ran 60 rounds. Only the newest stamp
    // is load-bearing, and it is at the end of the history.
    $stamps = [];
    for ($i = 1; $i <= 300; $i++) {
      $stamps[$i] = ["reason" => intdiv($i - 1, 5)];
    }
    /** @var \ArrayObject<int, int> $loaded */
    $loaded = new \ArrayObject([]);
    $pipeline = $this->stampedPipeline($stamps, $loaded);

    $restore = new \ReflectionMethod($this->orchestrator, "restoreLoopRounds");
    $this->assertSame(
      ["reason" => 59],
      $restore->invoke($this->orchestrator, $pipeline, $loopMap),
      "The restore must still return the round the newest job was created for.",
    );

    $this->assertCount(1, $loaded,
      "One page answers the only loop in the map; reading further is reading "
      . "history that the newest stamp has already overwritten.");
    $this->assertLessThanOrEqual(50, $loaded[0],
      "The restore must page the history rather than pulling all of it in "
      . "one go.");
  }

  /**
   * The pages are asked for newest-first, and the walk stops after the first.
   *
   * The cost this rests on is not "fewer jobs decoded" — it is that each page
   * is a ranged, indexed query for its own window, so a page never asked for
   * is a page the database never reads. An implementation that read the
   * pipeline's whole id list, sorted it and sliced the front off would return
   * an identical answer here and every other assertion in this class would
   * stay green, which is why the accessor is pinned rather than the result:
   * stampedPipeline() makes getJobsById() throw, and this asserts the page
   * count directly.
   *
   * Covers spec-registry: SG-17
   */
  public function testTheRoundRestorePagesNewestFirstAndStopsEarly(): void {
    $loopMap = LoopExtent::fromClassified(
      [["source" => "reason", "target" => "act"]],
      [["source" => "act", "target" => "reason"]],
    );

    // 120 jobs, and the only loop in the map is answered by the newest of
    // them — so the second page must never be requested.
    $stamps = [];
    for ($i = 1; $i <= 120; $i++) {
      $stamps[$i] = ["reason" => intdiv($i - 1, 5)];
    }
    /** @var \ArrayObject<int, int> $loaded */
    $loaded = new \ArrayObject([]);
    $pipeline = $this->stampedPipeline($stamps, $loaded);

    $restore = new \ReflectionMethod($this->orchestrator, "restoreLoopRounds");
    $this->assertSame(
      ["reason" => 23],
      $restore->invoke($this->orchestrator, $pipeline, $loopMap),
      "The restore must return the round the newest job was created for.",
    );

    $this->assertCount(1, $loaded,
      "Every loop was answered inside the first page, so no further page may "
      . "be requested — that unread page is the saving.");
  }

  /**
   * A loop no stamp names is looked for through the whole history.
   *
   * The early stop is only sound because it waits for every loop in the map.
   * A stamp for an outer loop leaves the inner counters alone, so "seen a job"
   * is not "answered a loop" — the walk has to keep going until each loop id
   * has actually been named.
   *
   * Covers spec-registry: SG-17, SG-18
   */
  public function testUnnamedLoopIsSearchedToTheEndOfTheHistory(): void {
    $loopMap = LoopExtent::fromClassified(
      [
        ["source" => "outer_head", "target" => "inner_head"],
        ["source" => "inner_head", "target" => "inner_tail"],
        ["source" => "inner_tail", "target" => "outer_tail"],
      ],
      [
        ["source" => "inner_tail", "target" => "inner_head"],
        ["source" => "outer_tail", "target" => "outer_head"],
      ],
    );

    // The inner loop was entered once, at the very start of the run; every
    // job since is outer-only. Stopping at the first chunk would restore the
    // inner counter to zero and hand that loop its whole budget again.
    $stamps = [1 => ["outer_head" => 0, "inner_head" => 2]];
    for ($i = 2; $i <= 120; $i++) {
      $stamps[$i] = ["outer_head" => 0];
    }
    /** @var \ArrayObject<int, int> $loaded */
    $loaded = new \ArrayObject([]);
    $pipeline = $this->stampedPipeline($stamps, $loaded);

    $restore = new \ReflectionMethod($this->orchestrator, "restoreLoopRounds");
    $this->assertSame(
      ["outer_head" => 0, "inner_head" => 2],
      $restore->invoke($this->orchestrator, $pipeline, $loopMap),
      "An unanswered loop must be searched for until the history runs out.",
    );
    $this->assertGreaterThan(1, count($loaded),
      "The walk must not stop while a loop in the map is still unanswered.");
  }

  /**
   * A pipeline implementing only the runtime interface falls back, deprecated.
   *
   * Flowdrop:3.0.0 moves getJobIds()/getJobsById() onto
   * FlowDropPipelineRuntimeInterface itself; until then, a third-party
   * implementation of that interface that does not also implement
   * FlowDropPipelineJobLookupInterface has nothing cheaper than getJobs() to
   * offer. The restore must still recover the correct rounds for such a
   * pipeline — via the pre-#3592398 whole-history replay — while raising a
   * deprecation that names the interface to add.
   *
   * Covers spec-registry: SG-17
   */
  public function testMissingLookupInterfaceFallsBackAndDeprecates(): void {
    $loopMap = LoopExtent::fromClassified(
      [["source" => "reason", "target" => "act"]],
      [["source" => "act", "target" => "reason"]],
    );

    // Same history as testLoopRoundsAreRestoredFromJobStampsOnResume(): round
    // 0 originals plus the clones a partly-run loop left behind, and a job
    // from before the stamp existed that must not reset anything.
    $jobs = [
      $this->stampedJob(11, ["reason" => 2]),
      $this->stampedJob(1, ["reason" => 0]),
      $this->stampedJob(12, ["reason" => 3]),
      $this->stampedJob(2, ["reason" => 0]),
      $this->stampedJob(3, NULL),
    ];

    $pipeline = $this->prophesize(FlowDropPipelineRuntimeInterface::class);
    $pipeline->getJobs()->willReturn($jobs);

    $this->expectUserDeprecationMessage(
      'Not implementing \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineJobLookupInterface on a '
      . '\Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface implementation is deprecated '
      . 'in flowdrop:2.6.0 and will be required in flowdrop:3.0.0. '
      . 'See https://www.drupal.org/project/flowdrop/issues/3592398',
    );

    $restore = new \ReflectionMethod($this->orchestrator, "restoreLoopRounds");
    $this->assertSame(
      ["reason" => 3],
      $restore->invoke($this->orchestrator, $pipeline->reveal(), $loopMap),
      "The fallback must still return the round the newest job was created for.",
    );
  }

  /**
   * A pipeline whose job history is these stamps, keyed by job id.
   *
   * Descending-id pages come from getJobsNewestFirst(), as the stored
   * pipeline's indexed query serves them, and the size of each page requested
   * is recorded — which is what the cost tests assert on. getJobIds() is
   * still answered, in the map's own insertion order, so a restore that went
   * back to sorting ids by hand would be caught by getJobsById() throwing
   * rather than by a wrong answer.
   *
   * @param array<int, array<string, int>|null> $stampsById
   *   Loop stamp per job id, or NULL for a job created before the stamp.
   * @param \ArrayObject<int, int>|null $loaded
   *   Filled with the page size of each getJobsNewestFirst() call, in call
   *   order.
   */
  private function stampedPipeline(array $stampsById, ?\ArrayObject $loaded = NULL): FlowDropPipelineInterface {
    $jobs = [];
    foreach ($stampsById as $id => $stamp) {
      $jobs[(string) $id] = $this->stampedJob((int) $id, $stamp);
    }
    $record = $loaded ?? new \ArrayObject([]);

    $pipeline = $this->prophesize(FlowDropPipelineInterface::class);
    $pipeline->willImplement(FlowDropPipelineJobLookupInterface::class);
    $pipeline->getJobIds()->willReturn(array_map(
      static fn($id): string => (string) $id,
      array_keys($stampsById),
    ));
    $pipeline->getJobs()->willThrow(new \LogicException(
      "restoreLoopRounds() must not load and sort the whole job set."
    ));
    // Descending id: what the stored pipeline's indexed query returns, and
    // the order the walk depends on. The map's own key order is insertion
    // order, which is deliberately not it.
    // PHP canonicalizes the numeric-string keys back to ints, so these sort
    // numerically without a cast — which is the order that matters: string
    // order would put job 9 after job 10.
    $ordered = array_keys($jobs);
    usort($ordered, static fn(int $a, int $b): int => $b <=> $a);

    $pipeline->getJobsById(Argument::type("array"))->willThrow(new \LogicException(
      "restoreLoopRounds() pages through getJobsNewestFirst(); it must not "
      . "read the whole id list and slice it itself."
    ));
    $pipeline->getJobsNewestFirst(Argument::type("integer"), Argument::any())->will(
      static function (array $args) use ($jobs, $ordered, $record): array {
        $limit = is_int($args[0] ?? NULL) ? $args[0] : 0;
        $record->append($limit);
        $before = isset($args[1]) && is_string($args[1]) ? (int) $args[1] : NULL;
        $page = $before === NULL
          ? $ordered
          : array_values(array_filter($ordered, static fn(int $id): bool => $id < $before));
        $found = [];
        foreach (array_slice($page, 0, $limit) as $id) {
          $found[$id] = $jobs[$id];
        }
        return $found;
      }
    );
    return $pipeline->reveal();
  }

  /**
   * A job mock carrying (or lacking) a loop-round stamp.
   *
   * @param int $id
   *   The job's entity id. Load-bearing: entity ids are serial, so ascending id
   *   is creation order, and the restore replays stamps in that order.
   * @param array<string, int>|null $stamp
   *   The stamp to expose under the `loops` metadata key, or NULL for a job
   *   generated before the key existed.
   *
   * @return \Drupal\flowdrop_job\FlowDropJobInterface
   *   The mocked job.
   */
  private function stampedJob(int $id, ?array $stamp): FlowDropJobInterface {
    $job = $this->prophesize(FlowDropJobInterface::class);
    $job->id()->willReturn((string) $id);
    $job->getMetadata()->willReturn(
      $stamp === NULL ? [] : [LoopMap::JOB_METADATA_KEY => $stamp]
    );
    return $job->reveal();
  }

  /**
   * Sets up mocks for a linear workflow.
   *
   * @param array<string, mixed> $workflow
   *   The workflow definition.
   */
  private function setupMocksForLinearWorkflow(array $workflow): void {
    // Setup pipeline mock.
    $pipeline = $this->prophesize(FlowDropPipelineInterface::class);
    // A run nothing ended elsewhere: the loop re-reads this before each job.
    $pipeline->getStatus()->willReturn('running');
    $workflowEntity = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflowEntity->id()->willReturn($workflow["id"]);
    $workflowEntity->getGraphData()->willReturn($workflow);

    $pipeline->getWorkflow()->willReturn($workflowEntity->reveal());
    $pipeline->id()->willReturn("pipeline_123");
    $pipeline->getInputData()->willReturn(["input" => "test_data"]);
    $pipeline->isReadyToStart()->willReturn(TRUE);
    $pipeline->isPaused()->willReturn(FALSE);
    // Fluent methods returning 'static' need explicit return values.
    $pipeline->markAsStarted()->will(function () use ($pipeline) {
      return $pipeline->reveal();
    });
    $pipeline->markAsCompleted(Argument::any())->will(function () use ($pipeline) {
      return $pipeline->reveal();
    });
    $pipeline->hasFailedJobs()->willReturn(FALSE);
    $pipeline->pause()->will(function () use ($pipeline) {
      return $pipeline->reveal();
    });
    $pipeline->save()->will(function () use ($pipeline) {
      return $pipeline->reveal();
    });
    $pipeline->getExecutionContext()->willReturn([]);
    $pipeline->setExecutionContext(Argument::any())->will(function () use ($pipeline) {
      return $pipeline->reveal();
    });

    // Create jobs for each node.
    $jobs = [];
    $readyJobsCalls = [];

    $workflowNodes = $workflow["nodes"];
    self::assertIsArray($workflowNodes);
    foreach ($workflowNodes as $index => $node) {
      self::assertIsArray($node);
      $job = $this->prophesize(FlowDropJobInterface::class);
      $job->id()->willReturn("job_{$index}");
      $job->getNodeId()->willReturn($node["id"]);
      $job->getMetadata()->willReturn([
        "config" => $node["config"],
        "node_type_id" => $node["type"],
        "incoming_edges" => [],
      ]);
      // Fluent methods returning 'static' need explicit return values.
      $job->markAsStarted()->will(function () use ($job) {
        return $job->reveal();
      });
      $job->markAsCompleted(Argument::any())->will(function () use ($job) {
        return $job->reveal();
      });
      $job->setInputData(Argument::any())->will(function () use ($job) {
        return $job->reveal();
      });
      $job->setMetadata(Argument::any())->will(function () use ($job) {
        return $job->reveal();
      });
      $job->markAsSkipped()->will(function () use ($job) {
        return $job->reveal();
      });
      $job->save()->will(function () use ($job) {
        return $job->reveal();
      });

      $jobs[] = $job->reveal();
    }

    // Return one job at a time to simulate sequential execution.
    // After returning all jobs, subsequent calls return empty array.
    // Use stdClass to avoid reference issues with Prophecy closures.
    $pipeline->getJobs()->willReturn($jobs);
    $pipeline->getJobsByStatus(Argument::type("string"))->will(function (array $args) use ($jobs) {
      if ($args[0] === "idle") {
        return $jobs;
      }
      return [];
    });
    $pipeline->hasInterruptedJobs()->willReturn(FALSE);
    $pipeline->markAsFailed(Argument::any())->will(function () use ($pipeline) {
      return $pipeline->reveal();
    });

    // Setup pipeline storage.
    $this->pipelineStorage->create(Argument::any())->willReturn($pipeline->reveal());
    $this->pipelineStorage->load(Argument::any())->willReturn($pipeline->reveal());

    // Setup job generation.
    $this->jobGenerationService->generateJobs(Argument::any(), Argument::any())->shouldBeCalled();
    $jobTracker = new \stdClass();
    $jobTracker->queue = $jobs;
    $this->jobGenerationService->getReadyJobs(Argument::any())->will(function () use ($jobTracker) {
      if (!empty($jobTracker->queue)) {
        return [array_shift($jobTracker->queue)];
      }
      return [];
    });

    // Setup node runtime.
    $executedNodes = &$this->executedNodes;
    $this->nodeRuntime->executeNode(
      Argument::type("string"),
      Argument::type("string"),
      Argument::type("string"),
      Argument::type("array"),
      Argument::type("array"),
      Argument::type(NodeExecutionContext::class),
      Argument::cetera()
    )->will(function (array $args) use (&$executedNodes) {
      $nodeId = self::stringArg($args, 1);
      $executedNodes[] = $nodeId;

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
  }

  /**
   * Sets up mocks for a single node workflow.
   *
   * @param array<string, mixed> $workflow
   *   The workflow definition.
   * @param int $emptyPassesBeforeServing
   *   How many getReadyJobs() calls answer with nothing before the job is
   *   served. The default serves it on the first pass.
   */
  private function setupMocksForSingleNodeWorkflow(array $workflow, int $emptyPassesBeforeServing = 0): void {
    $workflowNodes = $workflow["nodes"];
    self::assertIsArray($workflowNodes);
    $node = $workflowNodes[0];
    self::assertIsArray($node);

    // Setup pipeline mock.
    $pipeline = $this->prophesize(FlowDropPipelineInterface::class);
    // A run nothing ended elsewhere: the loop re-reads this before each job.
    $pipeline->getStatus()->willReturn('running');
    $workflowEntity = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflowEntity->id()->willReturn($workflow["id"]);
    $workflowEntity->getGraphData()->willReturn($workflow);

    $pipeline->getWorkflow()->willReturn($workflowEntity->reveal());
    $pipeline->id()->willReturn("pipeline_single");
    $pipeline->getInputData()->willReturn([]);
    $pipeline->isReadyToStart()->willReturn(TRUE);
    $pipeline->isPaused()->willReturn(FALSE);
    // Fluent methods returning 'static' need explicit return values.
    $pipeline->markAsStarted()->will(function () use ($pipeline) {
      return $pipeline->reveal();
    });
    $pipeline->markAsCompleted(Argument::any())->will(function () use ($pipeline) {
      return $pipeline->reveal();
    });
    $pipeline->hasFailedJobs()->willReturn(FALSE);
    $pipeline->pause()->will(function () use ($pipeline) {
      return $pipeline->reveal();
    });
    $pipeline->save()->will(function () use ($pipeline) {
      return $pipeline->reveal();
    });
    $pipeline->getExecutionContext()->willReturn([]);
    $pipeline->setExecutionContext(Argument::any())->will(function () use ($pipeline) {
      return $pipeline->reveal();
    });

    // Create single job.
    $job = $this->prophesize(FlowDropJobInterface::class);
    $job->id()->willReturn("job_0");
    $job->getNodeId()->willReturn($node["id"]);
    $job->getMetadata()->willReturn([
      "config" => $node["config"],
      "node_type_id" => $node["type"],
      "incoming_edges" => [],
    ]);
    // Fluent methods returning 'static' need explicit return values.
    $job->markAsStarted()->will(function () use ($job) {
      return $job->reveal();
    });
    $job->markAsCompleted(Argument::any())->will(function () use ($job) {
      return $job->reveal();
    });
    $persistedInputs = &$this->persistedInputs;
    $job->setInputData(Argument::any())->will(function (array $args) use ($job, &$persistedInputs) {
      $persistedInputs[] = $args[0];
      return $job->reveal();
    });
    $job->setMetadata(Argument::any())->will(function () use ($job) {
      return $job->reveal();
    });
    $job->save()->will(function () use ($job) {
      return $job->reveal();
    });

    $jobs = [$job->reveal()];

    $pipeline->getJobs()->willReturn($jobs);
    $pipeline->getJobsByStatus(Argument::type("string"))->willReturn([]);
    $pipeline->hasInterruptedJobs()->willReturn(FALSE);
    $pipeline->markAsFailed(Argument::any())->will(function () use ($pipeline) {
      return $pipeline->reveal();
    });

    // Setup pipeline storage.
    $this->pipelineStorage->create(Argument::any())->willReturn($pipeline->reveal());
    $this->pipelineStorage->load(Argument::any())->willReturn($pipeline->reveal());

    $this->jobGenerationService->generateJobs(Argument::any(), Argument::any())->shouldBeCalled();
    // The drain flag lives on an object: a `use (&$scalar)` mutation does NOT
    // persist across Prophecy promise calls, so a by-reference bool would serve
    // the job forever and the run would loop to max_iterations.
    $drain = new \stdClass();
    $drain->served = FALSE;
    $drain->empty = $emptyPassesBeforeServing;
    $this->jobGenerationService->getReadyJobs(Argument::any())->will(function () use ($jobs, $drain) {
      if ($drain->empty > 0) {
        $drain->empty--;
        return [];
      }
      if (!$drain->served) {
        $drain->served = TRUE;
        return $jobs;
      }
      return [];
    });

    // Setup node runtime.
    $executedNodes = &$this->executedNodes;
    $runtimeInputs = &$this->runtimeInputs;
    $this->nodeRuntime->executeNode(
      Argument::type("string"),
      Argument::type("string"),
      Argument::type("string"),
      Argument::type("array"),
      Argument::type("array"),
      Argument::type(NodeExecutionContext::class),
      Argument::cetera()
    )->will(function (array $args) use (&$executedNodes, &$runtimeInputs) {
      $nodeId = self::stringArg($args, 1);
      $executedNodes[] = $nodeId;
      $runtimeInputs[] = $args[3];

      return new NodeExecutionResult(
        nodeId: $nodeId,
        status: "success",
        output: new Output(["result" => "done"]),
        executionTime: 0.01,
        metadata: [],
      );
    });
  }

  /**
   * Sets up mocks for a single node whose execution reports error status.
   *
   * Mirrors setupMocksForSingleNodeWorkflow() but the node runtime returns an
   * error-status Output, and the job's terminal-status calls are recorded on
   * the tracker so the test can assert FAILED (not COMPLETED).
   *
   * @param array<string, mixed> $workflow
   *   The workflow definition.
   * @param \stdClass $tracker
   *   Records ->completed, ->failed and ->failureMessage.
   * @param string $errorMessage
   *   The error message the node reports.
   */
  private function setupMocksForFailingSingleNode(array $workflow, \stdClass $tracker, string $errorMessage): void {
    $workflowNodes = $workflow["nodes"];
    self::assertIsArray($workflowNodes);
    $node = $workflowNodes[0];
    self::assertIsArray($node);

    $pipeline = $this->prophesize(FlowDropPipelineInterface::class);
    // A run nothing ended elsewhere: the loop re-reads this before each job.
    $pipeline->getStatus()->willReturn('running');
    $workflowEntity = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflowEntity->id()->willReturn($workflow["id"]);
    $workflowEntity->getGraphData()->willReturn($workflow);

    $pipeline->getWorkflow()->willReturn($workflowEntity->reveal());
    $pipeline->id()->willReturn("pipeline_failing");
    $pipeline->getInputData()->willReturn([]);
    $pipeline->isReadyToStart()->willReturn(TRUE);
    $pipeline->isPaused()->willReturn(FALSE);
    $pipeline->markAsStarted()->will(function () use ($pipeline) {
      return $pipeline->reveal();
    });
    $pipeline->markAsCompleted(Argument::any())->will(function () use ($pipeline) {
      return $pipeline->reveal();
    });
    $pipeline->hasFailedJobs()->willReturn(FALSE);
    $pipeline->pause()->will(function () use ($pipeline) {
      return $pipeline->reveal();
    });
    $pipeline->save()->will(function () use ($pipeline) {
      return $pipeline->reveal();
    });
    $pipeline->getExecutionContext()->willReturn([]);
    $pipeline->setExecutionContext(Argument::any())->will(function () use ($pipeline) {
      return $pipeline->reveal();
    });
    $pipeline->markAsFailed(Argument::any())->will(function () use ($pipeline) {
      return $pipeline->reveal();
    });

    $job = $this->prophesize(FlowDropJobInterface::class);
    $job->id()->willReturn("job_0");
    $job->getNodeId()->willReturn($node["id"]);
    $job->getMetadata()->willReturn([
      "config" => $node["config"],
      "node_type_id" => $node["type"],
      "incoming_edges" => [],
    ]);
    $job->markAsStarted()->will(function () use ($job) {
      return $job->reveal();
    });
    $job->setInputData(Argument::any())->will(function () use ($job) {
      return $job->reveal();
    });
    $job->setMetadata(Argument::any())->will(function () use ($job) {
      return $job->reveal();
    });
    $job->save()->will(function () use ($job) {
      return $job->reveal();
    });
    $job->markAsCompleted(Argument::any())->will(function () use ($job, $tracker) {
      $tracker->completed = TRUE;
      return $job->reveal();
    });
    $job->markAsFailed(Argument::any())->will(function (array $args) use ($job, $tracker) {
      $tracker->failed = TRUE;
      $tracker->failureMessage = $args[0];
      return $job->reveal();
    });

    $jobs = [$job->reveal()];
    $pipeline->getJobs()->willReturn($jobs);
    $pipeline->getJobsByStatus(Argument::type("string"))->willReturn([]);
    $pipeline->hasInterruptedJobs()->willReturn(FALSE);

    $this->pipelineStorage->create(Argument::any())->willReturn($pipeline->reveal());
    $this->pipelineStorage->load(Argument::any())->willReturn($pipeline->reveal());

    $this->jobGenerationService->generateJobs(Argument::any(), Argument::any())->shouldBeCalled();
    // The drain flag lives on an object: a `use (&$scalar)` mutation does NOT
    // persist across Prophecy promise calls, so a by-reference bool would serve
    // the job forever and the run would loop to max_iterations.
    $drain = new \stdClass();
    $drain->served = FALSE;
    $this->jobGenerationService->getReadyJobs(Argument::any())->will(function () use ($jobs, $drain) {
      if (!$drain->served) {
        $drain->served = TRUE;
        return $jobs;
      }
      return [];
    });

    $this->nodeRuntime->executeNode(
      Argument::type("string"),
      Argument::type("string"),
      Argument::type("string"),
      Argument::type("array"),
      Argument::type("array"),
      Argument::type(NodeExecutionContext::class),
      Argument::cetera()
    )->will(function (array $args) use ($errorMessage) {
      $nodeId = self::stringArg($args, 1);
      $output = new Output();
      $output->setError($errorMessage);

      return new NodeExecutionResult(
        nodeId: $nodeId,
        status: "error",
        output: $output,
        executionTime: 0.01,
        metadata: [],
      );
    });
  }

  /**
   * Sets up a single failing node that has an outgoing error edge.
   *
   * Mirrors setupMocksForFailingSingleNode() but the job carries an outgoing
   * error edge in its metadata, so the orchestrator routes the failure
   * (FAILED + error_routed, error payload on output) instead of failing the
   * run. getReadyJobs is drained via the tracker object — a `use (&$scalar)`
   * closure does NOT persist its mutation across Prophecy promise calls, so it
   * would loop to max-iterations and the run would PAUSE, not complete.
   *
   * @param array<string, mixed> $workflow
   *   The workflow definition.
   * @param \stdClass $tracker
   *   Records ->completed, ->failed, ->routed, ->outputData, and (internal)
   *   ->served drain flag.
   * @param string $errorMessage
   *   The error message the node reports.
   */
  private function setupMocksForRoutedFailingNode(array $workflow, \stdClass $tracker, string $errorMessage): void {
    $workflowNodes = $workflow["nodes"];
    self::assertIsArray($workflowNodes);
    $node = $workflowNodes[0];
    self::assertIsArray($node);
    $tracker->served = FALSE;

    $pipeline = $this->prophesize(FlowDropPipelineInterface::class);
    // A run nothing ended elsewhere: the loop re-reads this before each job.
    $pipeline->getStatus()->willReturn('running');
    $workflowEntity = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflowEntity->id()->willReturn($workflow["id"]);
    $workflowEntity->getGraphData()->willReturn($workflow);

    $pipeline->getWorkflow()->willReturn($workflowEntity->reveal());
    $pipeline->id()->willReturn("pipeline_routing");
    $pipeline->getInputData()->willReturn([]);
    $pipeline->isReadyToStart()->willReturn(TRUE);
    $pipeline->isPaused()->willReturn(FALSE);
    $pipeline->markAsStarted()->will(fn() => $pipeline->reveal());
    $pipeline->markAsCompleted(Argument::any())->will(fn() => $pipeline->reveal());
    $pipeline->markAsFailed(Argument::any())->will(fn() => $pipeline->reveal());
    $pipeline->hasFailedJobs()->willReturn(FALSE);
    $pipeline->hasInterruptedJobs()->willReturn(FALSE);
    $pipeline->pause()->will(fn() => $pipeline->reveal());
    $pipeline->save()->will(fn() => $pipeline->reveal());
    $pipeline->getExecutionContext()->willReturn([]);
    $pipeline->setExecutionContext(Argument::any())->will(fn() => $pipeline->reveal());

    // The error edge lives on the job's outgoing edges; nodeHasErrorEdge reads
    // it from here. The workflow graph stays edge-free so the real edge
    // evaluator schedules nothing else.
    $nodeId = $node["id"];
    self::assertIsString($nodeId);
    $job = $this->prophesize(FlowDropJobInterface::class);
    $job->id()->willReturn("job_0");
    $job->getNodeId()->willReturn($nodeId);
    $job->getMetadata()->willReturn([
      "config" => $node["config"],
      "node_type_id" => $node["type"],
      "incoming_edges" => [],
      "outgoing_edges" => [
        [
          "source" => $node["id"],
          "source_handle" => $nodeId . "-output-error",
          "target" => "handler",
          "target_handle" => "handler-input-input",
        ],
      ],
    ]);
    $job->markAsStarted()->will(fn() => $job->reveal());
    $job->setInputData(Argument::any())->will(fn() => $job->reveal());
    $job->setOutputData(Argument::any())->will(function (array $args) use ($job, $tracker) {
      $tracker->outputData = $args[0];
      return $job->reveal();
    });
    $job->setMetadata(Argument::any())->will(function (array $args) use ($job, $tracker) {
      $metadata = $args[0];
      if (is_array($metadata) && ($metadata["error_routed"] ?? FALSE) === TRUE) {
        $tracker->routed = TRUE;
      }
      return $job->reveal();
    });
    $job->save()->will(fn() => $job->reveal());
    $job->markAsCompleted(Argument::any())->will(function () use ($job, $tracker) {
      $tracker->completed = TRUE;
      return $job->reveal();
    });
    $job->markAsFailed(Argument::any())->will(function () use ($job, $tracker) {
      $tracker->failed = TRUE;
      return $job->reveal();
    });

    $jobs = [$job->reveal()];
    $pipeline->getJobs()->willReturn($jobs);
    $pipeline->getJobsByStatus(Argument::type("string"))->willReturn([]);

    $this->pipelineStorage->create(Argument::any())->willReturn($pipeline->reveal());
    $this->pipelineStorage->load(Argument::any())->willReturn($pipeline->reveal());

    $this->jobGenerationService->generateJobs(Argument::any(), Argument::any())->shouldBeCalled();
    $this->jobGenerationService->getReadyJobs(Argument::any())->will(function () use ($jobs, $tracker) {
      if (!$tracker->served) {
        $tracker->served = TRUE;
        return $jobs;
      }
      return [];
    });

    $this->nodeRuntime->executeNode(
      Argument::type("string"),
      Argument::type("string"),
      Argument::type("string"),
      Argument::type("array"),
      Argument::type("array"),
      Argument::type(NodeExecutionContext::class),
      Argument::cetera()
    )->will(function (array $args) use ($errorMessage) {
      $output = new Output();
      $output->setError($errorMessage);

      return new NodeExecutionResult(
        nodeId: self::stringArg($args, 1),
        status: "error",
        output: $output,
        executionTime: 0.01,
        metadata: [],
      );
    });
  }

  /**
   * Sets up a pipeline that already holds FAILED jobs and nothing to run.
   *
   * The loop is drained immediately (no ready jobs), so the run goes straight
   * to the terminal-status ladder and the verdict is decided purely by the
   * FAILED jobs already on the pipeline — which is what isolates the
   * unhandled-vs-routed discriminator.
   *
   * @param array<string, mixed> $workflow
   *   The workflow definition (node-free; nothing executes).
   * @param \stdClass $tracker
   *   Records ->failureMessage when the pipeline is marked failed.
   * @param bool $withUnrouted
   *   Whether to include a FAILED job that lacks `error_routed`.
   */
  private function setupMocksForMixedFailureVerdict(array $workflow, \stdClass $tracker, bool $withUnrouted): void {
    $pipeline = $this->prophesize(FlowDropPipelineInterface::class);
    // A run nothing ended elsewhere: the loop re-reads this before each job.
    $pipeline->getStatus()->willReturn('running');
    $workflowEntity = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflowEntity->id()->willReturn($workflow["id"]);
    $workflowEntity->getGraphData()->willReturn($workflow);

    $pipeline->getWorkflow()->willReturn($workflowEntity->reveal());
    $pipeline->id()->willReturn("pipeline_verdict");
    $pipeline->getInputData()->willReturn([]);
    $pipeline->isReadyToStart()->willReturn(TRUE);
    $pipeline->isPaused()->willReturn(FALSE);
    $pipeline->markAsStarted()->will(fn() => $pipeline->reveal());
    $pipeline->markAsCompleted(Argument::any())->will(fn() => $pipeline->reveal());
    $pipeline->markAsFailed(Argument::any())->will(function (array $args) use ($pipeline, $tracker) {
      $tracker->failureMessage = $args[0];
      return $pipeline->reveal();
    });
    $pipeline->hasFailedJobs()->willReturn(TRUE);
    $pipeline->hasInterruptedJobs()->willReturn(FALSE);
    $pipeline->pause()->will(fn() => $pipeline->reveal());
    $pipeline->save()->will(fn() => $pipeline->reveal());
    $pipeline->getExecutionContext()->willReturn([]);
    $pipeline->setExecutionContext(Argument::any())->will(fn() => $pipeline->reveal());

    $failed = [$this->verdictJob("routed", TRUE)];
    if ($withUnrouted) {
      $failed[] = $this->verdictJob("unrouted", FALSE);
    }

    $pipeline->getJobs()->willReturn($failed);
    $pipeline->getJobsByStatus(Argument::type("string"))->will(
      function (array $args) use ($failed): array {
        return $args[0] === JobStatus::Failed->value ? $failed : [];
      }
    );

    $this->pipelineStorage->create(Argument::any())->willReturn($pipeline->reveal());
    $this->pipelineStorage->load(Argument::any())->willReturn($pipeline->reveal());

    $this->jobGenerationService->generateJobs(Argument::any(), Argument::any())->shouldBeCalled();
    $this->jobGenerationService->getReadyJobs(Argument::any())->willReturn([]);
  }

  /**
   * Builds a FAILED job for the verdict fixture.
   *
   * @param string $nodeId
   *   The node id.
   * @param bool $routed
   *   Whether the job carries the `error_routed` marker.
   *
   * @return \Drupal\flowdrop_job\FlowDropJobInterface
   *   The job.
   */
  private function verdictJob(string $nodeId, bool $routed): FlowDropJobInterface {
    $job = $this->prophesize(FlowDropJobInterface::class);
    $job->id()->willReturn("job_" . $nodeId);
    $job->getNodeId()->willReturn($nodeId);
    $job->getStatus()->willReturn(JobStatus::Failed->value);
    $job->getOutputData()->willReturn([]);
    $job->getMetadata()->willReturn($routed ? ["error_routed" => TRUE] : []);
    return $job->reveal();
  }

  /**
   * Sets up a single node whose runtime can fail, retry, and/or succeed.
   *
   * @param array<string, mixed> $workflow
   *   The workflow definition.
   * @param \stdClass $t
   *   Tracker: ->exec (executeNode calls), ->retries, ->completed, ->failed.
   * @param int $maxRetries
   *   The job's retry budget.
   * @param int $succeedOnAttempt
   *   The 1-based attempt on which the node succeeds; use a large number to
   *   never succeed.
   * @param bool $retryable
   *   Whether the error output carries the error_retryable marker.
   */
  private function setupMocksForRetryNode(array $workflow, \stdClass $t, int $maxRetries, int $succeedOnAttempt, bool $retryable): void {
    $workflowNodes = $workflow["nodes"];
    self::assertIsArray($workflowNodes);
    $node = $workflowNodes[0];
    self::assertIsArray($node);

    $pipeline = $this->prophesize(FlowDropPipelineInterface::class);
    // A run nothing ended elsewhere: the loop re-reads this before each job.
    $pipeline->getStatus()->willReturn('running');
    $workflowEntity = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflowEntity->id()->willReturn($workflow["id"]);
    $workflowEntity->getGraphData()->willReturn($workflow);

    $pipeline->getWorkflow()->willReturn($workflowEntity->reveal());
    $pipeline->id()->willReturn("pipeline_retry");
    $pipeline->getInputData()->willReturn([]);
    $pipeline->isReadyToStart()->willReturn(TRUE);
    $pipeline->isPaused()->willReturn(FALSE);
    $pipeline->markAsStarted()->will(fn() => $pipeline->reveal());
    $pipeline->markAsCompleted(Argument::any())->will(fn() => $pipeline->reveal());
    $pipeline->markAsFailed(Argument::any())->will(fn() => $pipeline->reveal());
    $pipeline->hasFailedJobs()->willReturn(FALSE);
    $pipeline->pause()->will(fn() => $pipeline->reveal());
    $pipeline->save()->will(fn() => $pipeline->reveal());
    $pipeline->getExecutionContext()->willReturn([]);
    $pipeline->setExecutionContext(Argument::any())->will(fn() => $pipeline->reveal());

    $job = $this->prophesize(FlowDropJobInterface::class);
    $job->id()->willReturn("job_0");
    $job->getNodeId()->willReturn($node["id"]);
    $job->getMetadata()->willReturn([
      "config" => $node["config"],
      "node_type_id" => $node["type"],
      "incoming_edges" => [],
    ]);
    $job->markAsStarted()->will(fn() => $job->reveal());
    $job->setInputData(Argument::any())->will(fn() => $job->reveal());
    $job->setMetadata(Argument::any())->will(fn() => $job->reveal());
    $job->save()->will(fn() => $job->reveal());
    $job->getMaxRetries()->willReturn($maxRetries);
    $job->getRetryCount()->will(fn() => $t->retries);
    $job->canRetry()->will(fn() => $t->retries < $maxRetries);
    $job->incrementRetryCount()->will(function () use ($job, $t) {
      $t->retries = is_int($t->retries) ? $t->retries + 1 : 1;
      return $job->reveal();
    });
    $job->markAsCompleted(Argument::any())->will(function () use ($job, $t) {
      $t->completed = TRUE;
      return $job->reveal();
    });
    $job->markAsFailed(Argument::any())->will(function () use ($job, $t) {
      $t->failed = TRUE;
      return $job->reveal();
    });

    $jobs = [$job->reveal()];
    $pipeline->getJobs()->willReturn($jobs);
    $pipeline->getJobsByStatus(Argument::type("string"))->willReturn([]);
    $pipeline->hasInterruptedJobs()->willReturn(FALSE);

    $this->pipelineStorage->create(Argument::any())->willReturn($pipeline->reveal());
    $this->pipelineStorage->load(Argument::any())->willReturn($pipeline->reveal());

    $this->jobGenerationService->generateJobs(Argument::any(), Argument::any())->shouldBeCalled();
    // Drain via object state ($t), not a by-ref scalar: Prophecy promise
    // closures do not preserve `use (&$scalar)` mutations across calls, so a
    // by-ref flag would re-dispatch the job every iteration up to the
    // iteration cap. Object properties (captured by handle) do persist.
    $this->jobGenerationService->getReadyJobs(Argument::any())->will(function () use ($jobs, $t) {
      if (empty($t->dispatched)) {
        $t->dispatched = TRUE;
        return $jobs;
      }
      return [];
    });

    $this->nodeRuntime->executeNode(
      Argument::type("string"),
      Argument::type("string"),
      Argument::type("string"),
      Argument::type("array"),
      Argument::type("array"),
      Argument::type(NodeExecutionContext::class),
      Argument::cetera()
    )->will(function (array $args) use ($t, $succeedOnAttempt, $retryable) {
      $t->exec = is_int($t->exec) ? $t->exec + 1 : 1;
      $nodeId = self::stringArg($args, 1);
      if ($t->exec >= $succeedOnAttempt) {
        return new NodeExecutionResult(
          nodeId: $nodeId,
          status: "success",
          output: new Output(["status" => "success", "result" => "ok"]),
          executionTime: 0.01,
          metadata: [],
        );
      }
      $output = new Output();
      $output->setError("transient failure");
      if ($retryable) {
        $output->addMetadata("error_retryable", TRUE);
      }
      return new NodeExecutionResult(
        nodeId: $nodeId,
        status: "error",
        output: $output,
        executionTime: 0.01,
        metadata: [],
      );
    });
  }

  /**
   * A retryable failure that clears on a later attempt completes the job.
   *
   * Covers spec-registry: ERR-11 (retry is in-place and immediate).
   */
  public function testRetryableNodeSucceedsOnRetry(): void {
    $workflow = [
      "id" => "retry_ok_workflow",
      "label" => "Retry Then Succeed",
      "nodes" => [["id" => "flaky", "type" => "processor", "config" => []]],
      "edges" => [],
    ];
    $t = (object) ["exec" => 0, "retries" => 0, "completed" => FALSE, "failed" => FALSE];
    // Budget 3 retries; succeed on the 2nd attempt (one failure, one retry).
    $this->setupMocksForRetryNode($workflow, $t, 3, 2, TRUE);

    $request = new OrchestrationRequest(
      workflowId: "retry_ok_workflow",
      pipelineId: "pipeline_retry",
      workflow: $workflow,
      initialData: [],
      options: ["stategraph" => ["checkpointer_type" => "memory"]],
    );

    $response = $this->orchestrator->orchestrate($request);

    $this->assertEquals(2, $t->exec, "Node should run twice: one failure + one retry.");
    $this->assertEquals(1, $t->retries, "Retry counter should reflect one retry.");
    $this->assertTrue($t->completed, "A successful retry must complete the job.");
    $this->assertFalse($t->failed, "Job must not be marked failed when a retry succeeds.");
    $this->assertEquals("completed", $response->getStatus());
  }

  /**
   * A retryable failure that never clears fails once the budget is exhausted.
   *
   * Covers spec-registry: ERR-11 (retry budget is bounded by max_retries).
   */
  public function testRetryableNodeFailsAfterExhaustingBudget(): void {
    $workflow = [
      "id" => "retry_exhaust_workflow",
      "label" => "Retry Then Exhaust",
      "nodes" => [["id" => "doomed", "type" => "processor", "config" => []]],
      "edges" => [],
    ];
    $t = (object) ["exec" => 0, "retries" => 0, "completed" => FALSE, "failed" => FALSE];
    // Budget 2 retries; never succeeds → 1 initial + 2 retries = 3 runs.
    $this->setupMocksForRetryNode($workflow, $t, 2, 999, TRUE);

    $request = new OrchestrationRequest(
      workflowId: "retry_exhaust_workflow",
      pipelineId: "pipeline_retry",
      workflow: $workflow,
      initialData: [],
      options: ["stategraph" => ["checkpointer_type" => "memory"]],
    );

    $threw = FALSE;
    try {
      $this->orchestrator->orchestrate($request);
    }
    catch (OrchestrationException) {
      $threw = TRUE;
    }

    $this->assertEquals(3, $t->exec, "Node should run 1 + maxRetries(2) = 3 times.");
    $this->assertEquals(2, $t->retries, "Retry counter should reach the budget.");
    $this->assertTrue($t->failed, "Exhausted retries must fail the job.");
    $this->assertFalse($t->completed);
    $this->assertTrue($threw, "Exhausted retries must surface as a failed orchestration.");
  }

  /**
   * A non-retryable failure is never retried, even with budget available.
   *
   * Covers spec-registry: ERR-11 (only error_retryable failures retry).
   */
  public function testNonRetryableErrorIsNotRetried(): void {
    $workflow = [
      "id" => "no_retry_workflow",
      "label" => "Non-Retryable",
      "nodes" => [["id" => "hard_fail", "type" => "processor", "config" => []]],
      "edges" => [],
    ];
    $t = (object) ["exec" => 0, "retries" => 0, "completed" => FALSE, "failed" => FALSE];
    // Generous budget, but the error is NOT marked retryable.
    $this->setupMocksForRetryNode($workflow, $t, 5, 999, FALSE);

    $request = new OrchestrationRequest(
      workflowId: "no_retry_workflow",
      pipelineId: "pipeline_retry",
      workflow: $workflow,
      initialData: [],
      options: ["stategraph" => ["checkpointer_type" => "memory"]],
    );

    $threw = FALSE;
    try {
      $this->orchestrator->orchestrate($request);
    }
    catch (OrchestrationException) {
      $threw = TRUE;
    }

    $this->assertEquals(1, $t->exec, "A non-retryable error must run the node exactly once.");
    $this->assertEquals(0, $t->retries);
    $this->assertTrue($t->failed);
    $this->assertTrue($threw);
  }

  /**
   * Sets up mocks for a looping workflow.
   *
   * @param array<string, mixed> $workflow
   *   The workflow definition.
   * @param array<string, mixed> $nodeOutput
   *   The output the node returns on every pass. A `state_update` key here is
   *   applied through the real StateManager, which is how a test can drive the
   *   iteration guard.
   */
  private function setupMocksForLoopingWorkflow(array $workflow, array $nodeOutput = ["result" => "loop_iteration"]): void {
    $workflowNodes = $workflow["nodes"];
    self::assertIsArray($workflowNodes);
    $node = $workflowNodes[0];
    self::assertIsArray($node);

    // Setup pipeline mock.
    $pipeline = $this->prophesize(FlowDropPipelineInterface::class);
    // A run nothing ended elsewhere: the loop re-reads this before each job.
    $pipeline->getStatus()->willReturn('running');
    $workflowEntity = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflowEntity->id()->willReturn($workflow["id"]);
    $workflowEntity->getGraphData()->willReturn($workflow);

    $pipeline->getWorkflow()->willReturn($workflowEntity->reveal());
    $pipeline->id()->willReturn("pipeline_loop");
    $pipeline->getInputData()->willReturn([]);
    $pipeline->isReadyToStart()->willReturn(TRUE);
    $pipeline->isPaused()->willReturn(FALSE);
    // Fluent methods returning 'static' need explicit return values.
    $pipeline->markAsStarted()->will(function () use ($pipeline) {
      return $pipeline->reveal();
    });
    $pipeline->markAsCompleted(Argument::any())->will(function () use ($pipeline) {
      return $pipeline->reveal();
    });
    $pipeline->hasFailedJobs()->willReturn(FALSE);
    $pipeline->pause()->will(function () use ($pipeline) {
      return $pipeline->reveal();
    });
    $pipeline->save()->will(function () use ($pipeline) {
      return $pipeline->reveal();
    });
    $pipeline->getExecutionContext()->willReturn([]);
    $pipeline->setExecutionContext(Argument::any())->will(function () use ($pipeline) {
      return $pipeline->reveal();
    });

    // Create job that keeps returning as ready.
    $job = $this->prophesize(FlowDropJobInterface::class);
    $job->id()->willReturn("job_loop");
    $job->getNodeId()->willReturn($node["id"]);
    $job->getMetadata()->willReturn([
      "config" => $node["config"],
      "node_type_id" => $node["type"],
      "incoming_edges" => [],
    ]);
    // Fluent methods returning 'static' need explicit return values.
    $job->markAsStarted()->will(function () use ($job) {
      return $job->reveal();
    });
    $job->markAsCompleted(Argument::any())->will(function () use ($job) {
      return $job->reveal();
    });
    $job->setInputData(Argument::any())->will(function () use ($job) {
      return $job->reveal();
    });
    $job->setMetadata(Argument::any())->will(function () use ($job) {
      return $job->reveal();
    });
    $job->save()->will(function () use ($job) {
      return $job->reveal();
    });

    $jobs = [$job->reveal()];

    $pipeline->getJobs()->willReturn($jobs);
    $pipeline->getJobsByStatus(Argument::type("string"))->willReturn([]);
    $pipeline->hasInterruptedJobs()->willReturn(FALSE);
    $pipeline->markAsFailed(Argument::any())->will(function () use ($pipeline) {
      return $pipeline->reveal();
    });

    // Setup pipeline storage.
    $this->pipelineStorage->create(Argument::any())->willReturn($pipeline->reveal());
    $this->pipelineStorage->load(Argument::any())->willReturn($pipeline->reveal());

    $this->jobGenerationService->generateJobs(Argument::any(), Argument::any())->shouldBeCalled();
    // Serve the job for three passes, then drain. The counter lives on an
    // object because a `use (&$scalar)` mutation does not persist across
    // Prophecy promise calls (it would serve the job forever).
    $passes = new \stdClass();
    $passes->n = 0;
    $this->jobGenerationService->getReadyJobs(Argument::any())->will(function () use ($jobs, $passes) {
      if ($passes->n < 3) {
        $passes->n++;
        return $jobs;
      }
      return [];
    });

    // Setup node runtime.
    $this->nodeRuntime->executeNode(
      Argument::type("string"),
      Argument::type("string"),
      Argument::type("string"),
      Argument::type("array"),
      Argument::type("array"),
      Argument::type(NodeExecutionContext::class),
      Argument::cetera()
    )->will(function (array $args) use ($nodeOutput) {
      return new NodeExecutionResult(
        nodeId: self::stringArg($args, 1),
        status: "success",
        output: new Output($nodeOutput),
        executionTime: 0.01,
        metadata: [],
      );
    });
  }

  /**
   * Narrows a positional prophecy promise argument to a string.
   *
   * Prophecy hands will() callbacks an untyped argument list; the matching
   * Argument::type("string") token already guarantees the value at runtime.
   *
   * @param array<mixed> $args
   *   The promise callback's argument list.
   * @param int $index
   *   The positional index to read.
   *
   * @return string
   *   The string argument.
   */
  private static function stringArg(array $args, int $index): string {
    $value = $args[$index];
    if (!is_string($value)) {
      throw new \RuntimeException("Argument {$index} is not a string.");
    }
    return $value;
  }

}
