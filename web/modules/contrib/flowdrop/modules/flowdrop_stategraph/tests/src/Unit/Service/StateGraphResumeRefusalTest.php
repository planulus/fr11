<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_stategraph\Unit\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_pipeline\Service\JobGenerationService;
use Drupal\flowdrop_runtime\Exception\OrchestrationException;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeService;
use Drupal\flowdrop_runtime\Service\Storage\JobStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface;
use Drupal\flowdrop_stategraph\Checkpointer\MemoryCheckpointer;
use Drupal\flowdrop_stategraph\DTO\GraphState;
use Drupal\flowdrop_stategraph\Service\CheckpointerFactory;
use Drupal\flowdrop_stategraph\Service\StateGraphOrchestrator;
use Drupal\flowdrop_stategraph\Service\StateManager;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Terminal snapshots and terminal checkpoints refuse to resume.
 *
 * A finished run (completed, failed, cancelled) is never re-entered:
 * resuming it would re-fire side-effecting nodes. Thread continuity is
 * distinct and stays open — restoring a thread's latest state seeds a NEW
 * turn (sessions depend on this), it does not re-enter the finished run.
 *
 * The same entry point owns the restore-precedence ladder, so it is pinned
 * here too: an attached snapshot outranks an explicit checkpoint, which
 * outranks the thread's latest state, which outranks a fresh start — with a
 * missing checkpoint id degrading to a warning rather than a failure.
 *
 * @group flowdrop_stategraph
 */
#[Group('flowdrop_stategraph')]
#[CoversClass(StateGraphOrchestrator::class)]
class StateGraphResumeRefusalTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The orchestrator under test.
   */
  private StateGraphOrchestrator $orchestrator;

  /**
   * The state manager (real service).
   */
  private StateManager $stateManager;

  /**
   * Memory checkpointer for seeding checkpoints.
   */
  private MemoryCheckpointer $memoryCheckpointer;

  /**
   * Mock pipeline storage.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_runtime\Service\Storage\PipelineStorageInterface>
   */
  private $pipelineStorage;

  /**
   * Mock logger, kept so tests can assert on warnings.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Psr\Log\LoggerInterface>
   */
  private $logger;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $logger = $this->logger = $this->prophesize(LoggerInterface::class);
    $logger->debug(Argument::cetera());
    $logger->info(Argument::cetera());
    $logger->error(Argument::cetera());
    $logger->warning(Argument::cetera());

    $config = $this->prophesize(ImmutableConfig::class);
    $config->get("max_iterations")->willReturn(100);
    $configFactory = $this->prophesize(ConfigFactoryInterface::class);
    $configFactory->get("flowdrop_stategraph.settings")->willReturn($config->reveal());

    $this->stateManager = new StateManager($logger->reveal(), $configFactory->reveal());

    $this->memoryCheckpointer = new MemoryCheckpointer($logger->reveal());
    $this->memoryCheckpointer->clear();

    $checkpointerFactory = $this->prophesize(CheckpointerFactory::class);
    $checkpointerFactory->create(Argument::any())->willReturn($this->memoryCheckpointer);

    $this->pipelineStorage = $this->prophesize(PipelineStorageInterface::class);
    $pipelineStorageRegistry = $this->prophesize(PipelineStorageRegistryInterface::class);
    $pipelineStorageRegistry->getStorage(Argument::any())->willReturn($this->pipelineStorage->reveal());

    $eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
    $eventDispatcher->dispatch(Argument::any(), Argument::any())->willReturnArgument(0);

    $this->orchestrator = new StateGraphOrchestrator(
      $pipelineStorageRegistry->reveal(),
      $this->prophesize(JobStorageInterface::class)->reveal(),
      $this->prophesize(NodeRuntimeService::class)->reveal(),
      $this->prophesize(JobGenerationService::class)->reveal(),
      $eventDispatcher->reveal(),
      $logger->reveal(),
      $this->stateManager,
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
   * Builds a minimal workflow array.
   *
   * @return array<string, mixed>
   *   The workflow definition.
   */
  private static function workflow(): array {
    return [
      "id" => "wf_side_effects",
      "nodes" => [],
      "edges" => [],
    ];
  }

  /**
   * Makes any run fail at pipeline creation, past the resume gates.
   *
   * Lets tests assert a request got THROUGH the refusal guards without
   * executing a whole pipeline: the resulting failure is the ordinary
   * creation failure, never a resume refusal.
   */
  private function failAtPipelineCreation(): void {
    $this->pipelineStorage->create(Argument::any())
      ->willThrow(new \RuntimeException("storage unavailable"));
  }

  /**
   * The three terminal snapshot statuses.
   *
   * @return array<string, array{string}>
   *   Terminal status cases.
   */
  public static function terminalStatusProvider(): array {
    return [
      'completed' => [WorkflowSnapshot::STATUS_COMPLETED],
      'failed' => [WorkflowSnapshot::STATUS_FAILED],
      'cancelled' => [WorkflowSnapshot::STATUS_CANCELLED],
    ];
  }

  /**
   * A terminal WorkflowSnapshot is refused before any state is rebuilt.
   *
   * Covers spec-registry: INT-14 (a terminal snapshot is non-resumable;
   * the refusal names the snapshot and its status).
   */
  #[DataProvider('terminalStatusProvider')]
  public function testTerminalSnapshotIsRefused(string $status): void {
    $snapshot = WorkflowSnapshot::create("wf_side_effects", "abcd1234abcd1234")
      ->withStatus($status);
    $request = OrchestrationRequest::fromSnapshot($snapshot, self::workflow());

    $this->pipelineStorage->create(Argument::any())->shouldNotBeCalled();
    $this->pipelineStorage->save(Argument::any())->shouldNotBeCalled();

    $this->expectException(OrchestrationException::class);
    $this->expectExceptionMessage('its status "' . $status . '" is terminal');

    $this->orchestrator->orchestrate($request);
  }

  /**
   * A paused WorkflowSnapshot passes the terminal gate and is consumed.
   *
   * Covers spec-registry: INT-14 (only a terminal snapshot is refused;
   * a resumable one keeps flowing into state restoration).
   */
  public function testPausedSnapshotPassesTheTerminalGate(): void {
    $this->failAtPipelineCreation();

    $snapshot = WorkflowSnapshot::create("wf_side_effects", "abcd1234abcd1234")
      ->withStatus(WorkflowSnapshot::STATUS_PAUSED);
    $request = OrchestrationRequest::fromSnapshot($snapshot, self::workflow());

    try {
      $this->orchestrator->orchestrate($request);
      $this->fail("Expected the provoked pipeline-creation failure.");
    }
    catch (OrchestrationException $e) {
      $this->assertStringContainsString("Failed to create pipeline from workflow", $e->getMessage());
      $this->assertStringNotContainsString("terminal", $e->getMessage());
    }
  }

  /**
   * Explicitly resuming a checkpoint of a finished run is refused.
   *
   * The workflow_end checkpoint of a completed run captures a terminal
   * state; `resume_from_checkpoint` pointing at it must throw, naming the
   * checkpoint, instead of re-entering (or silently restarting) the run.
   *
   * Covers spec-registry: INT-14 (SG-12's explicit checkpoint-resume arm
   * gains the terminal gate) and SG-12 (the terminal-checkpoint arm of the
   * restore precedence throws).
   */
  public function testExplicitResumeFromTerminalCheckpointIsRefused(): void {
    $terminalState = $this->stateManager
      ->createInitialState("thread_done", ["k" => "v"])
      ->withComplete();
    $checkpoint = $this->stateManager->createCheckpoint($terminalState, "workflow_end");
    $this->memoryCheckpointer->put($checkpoint);

    $request = new OrchestrationRequest(
      workflowId: "wf_side_effects",
      pipelineId: "pipeline_test",
      workflow: self::workflow(),
      initialData: [],
      options: [
        "stategraph" => [
          "checkpointer_type" => "memory",
          "resume_from_checkpoint" => $checkpoint->id,
        ],
      ],
    );

    $this->pipelineStorage->create(Argument::any())->shouldNotBeCalled();

    try {
      $this->orchestrator->orchestrate($request);
      $this->fail("Expected the terminal-checkpoint refusal.");
    }
    catch (OrchestrationException $e) {
      $this->assertStringContainsString('Cannot resume from checkpoint "' . $checkpoint->id . '"', $e->getMessage());
    }
  }

  /**
   * Explicitly resuming a mid-run (non-terminal) checkpoint still works.
   *
   * Covers spec-registry: INT-14 (the gate refuses only terminal state;
   * a mid-run checkpoint keeps its resume semantics).
   */
  public function testExplicitResumeFromMidRunCheckpointPassesTheGate(): void {
    $this->failAtPipelineCreation();

    $midRunState = $this->stateManager->createInitialState("thread_live", ["k" => "v"]);
    $checkpoint = $this->stateManager->createCheckpoint($midRunState, "some_node");
    $this->memoryCheckpointer->put($checkpoint);

    $request = new OrchestrationRequest(
      workflowId: "wf_side_effects",
      pipelineId: "pipeline_test",
      workflow: self::workflow(),
      initialData: [],
      options: [
        "stategraph" => [
          "checkpointer_type" => "memory",
          "resume_from_checkpoint" => $checkpoint->id,
        ],
      ],
    );

    try {
      $this->orchestrator->orchestrate($request);
      $this->fail("Expected the provoked pipeline-creation failure.");
    }
    catch (OrchestrationException $e) {
      $this->assertStringContainsString("Failed to create pipeline from workflow", $e->getMessage());
      $this->assertStringNotContainsString("Cannot resume", $e->getMessage());
    }
  }

  /**
   * Thread continuity keeps restoring a completed thread's latest state.
   *
   * Restoring the latest checkpoint for a thread id — typically the
   * workflow_end state of the previous turn — seeds a NEW turn with the
   * accumulated conversation state. It is not a resume of the finished run
   * and must never trip the terminal gate: sessions depend on it.
   *
   * Covers spec-registry: INT-14 (the terminal gate binds to run resume,
   * not to thread continuity) and SG-12 (latest-for-threadId restore).
   */
  public function testThreadContinuityFromCompletedTurnIsNotRefused(): void {
    $this->failAtPipelineCreation();

    $finishedTurn = $this->stateManager
      ->createInitialState("playground_session_7", ["k" => "v"])
      ->withComplete();
    $checkpoint = $this->stateManager->createCheckpoint($finishedTurn, "workflow_end");
    $this->memoryCheckpointer->put($checkpoint);

    $request = new OrchestrationRequest(
      workflowId: "wf_side_effects",
      pipelineId: "pipeline_test",
      workflow: self::workflow(),
      initialData: [],
      options: [
        "stategraph" => [
          "checkpointer_type" => "memory",
          "thread_id" => "playground_session_7",
        ],
      ],
    );

    try {
      $this->orchestrator->orchestrate($request);
      $this->fail("Expected the provoked pipeline-creation failure.");
    }
    catch (OrchestrationException $e) {
      $this->assertStringContainsString("Failed to create pipeline from workflow", $e->getMessage());
      $this->assertStringNotContainsString("Cannot resume", $e->getMessage());
    }
  }

  /**
   * Explicitly resuming a CANCELLED checkpoint is refused, naming cancelled.
   *
   * A cancelled run is finished; its persisted status is what proves it, and
   * the refusal reports that status rather than the completion it used to be
   * mistaken for.
   *
   * Covers spec-registry: INT-13 (the persisted cancellation is what the
   * resume gate reads) and INT-14 (a terminal checkpoint never resumes).
   */
  public function testExplicitResumeFromCancelledCheckpointIsRefused(): void {
    $cancelledState = $this->stateManager
      ->markCancelled($this->stateManager->createInitialState("thread_cancelled", ["k" => "v"]));
    $checkpoint = $this->stateManager->createCheckpoint($cancelledState, "workflow_end");
    $this->memoryCheckpointer->put($checkpoint);

    $request = new OrchestrationRequest(
      workflowId: "wf_side_effects",
      pipelineId: "pipeline_test",
      workflow: self::workflow(),
      initialData: [],
      options: [
        "stategraph" => [
          "checkpointer_type" => "memory",
          "resume_from_checkpoint" => $checkpoint->id,
        ],
      ],
    );

    $this->pipelineStorage->create(Argument::any())->shouldNotBeCalled();

    try {
      $this->orchestrator->orchestrate($request);
      $this->fail("Expected the cancelled-checkpoint refusal.");
    }
    catch (OrchestrationException $e) {
      $this->assertStringContainsString('Cannot resume from checkpoint "' . $checkpoint->id . '"', $e->getMessage());
      $this->assertStringContainsString('status "' . WorkflowSnapshot::STATUS_CANCELLED . '"', $e->getMessage());
    }
  }

  /**
   * Thread continuity from a CANCELLED turn still opens a new turn.
   *
   * Persisting cancellation must not close the thread: the next turn is a new
   * run seeded with the accumulated conversation state, exactly as after a
   * completed turn.
   *
   * Covers spec-registry: INT-13 (a persisted CANCELLED status does not gate
   * thread continuity) and INT-14 / SG-12 (the gate binds to run resume only).
   */
  public function testThreadContinuityFromCancelledTurnIsNotRefused(): void {
    $this->failAtPipelineCreation();

    $cancelledTurn = $this->stateManager
      ->markCancelled($this->stateManager->createInitialState("playground_session_9", ["k" => "v"]));
    $checkpoint = $this->stateManager->createCheckpoint($cancelledTurn, "workflow_end");
    $this->memoryCheckpointer->put($checkpoint);

    $request = new OrchestrationRequest(
      workflowId: "wf_side_effects",
      pipelineId: "pipeline_test",
      workflow: self::workflow(),
      initialData: [],
      options: [
        "stategraph" => [
          "checkpointer_type" => "memory",
          "thread_id" => "playground_session_9",
        ],
      ],
    );

    try {
      $this->orchestrator->orchestrate($request);
      $this->fail("Expected the provoked pipeline-creation failure.");
    }
    catch (OrchestrationException $e) {
      $this->assertStringContainsString("Failed to create pipeline from workflow", $e->getMessage());
      $this->assertStringNotContainsString("Cannot resume", $e->getMessage());
    }
  }

  /**
   * The snapshot a state converts to reports the state's own outcome.
   *
   * A cancelled state yields a CANCELLED snapshot; a state carrying no status
   * (every state read from a payload written before the field existed) keeps
   * the legacy error/isComplete derivation.
   *
   * Covers spec-registry: INT-13 (persisted status wins; absent status falls
   * back to the legacy derivation) and INT-6 (snapshot status content).
   */
  public function testSnapshotConversionReportsThePersistedOutcome(): void {
    $base = $this->stateManager->createInitialState("thread_convert", ["k" => "v"]);

    $cases = [
      WorkflowSnapshot::STATUS_CANCELLED => $base->withCancelled(),
      WorkflowSnapshot::STATUS_COMPLETED => $base->withComplete(),
      WorkflowSnapshot::STATUS_FAILED => $base->withError("boom"),
      WorkflowSnapshot::STATUS_RUNNING => $base,
      // Legacy payloads: no status key at all.
      'legacy-completed' => GraphState::fromArray(self::stripStatus($base->withComplete())),
      'legacy-live' => GraphState::fromArray(self::stripStatus($base)),
    ];
    $expected = [
      WorkflowSnapshot::STATUS_CANCELLED => WorkflowSnapshot::STATUS_CANCELLED,
      WorkflowSnapshot::STATUS_COMPLETED => WorkflowSnapshot::STATUS_COMPLETED,
      WorkflowSnapshot::STATUS_FAILED => WorkflowSnapshot::STATUS_FAILED,
      WorkflowSnapshot::STATUS_RUNNING => WorkflowSnapshot::STATUS_RUNNING,
      'legacy-completed' => WorkflowSnapshot::STATUS_COMPLETED,
      'legacy-live' => WorkflowSnapshot::STATUS_RUNNING,
    ];

    foreach ($cases as $key => $state) {
      $snapshot = $this->orchestrator->convertToWorkflowSnapshot(
        $state,
        "wf_side_effects",
        self::workflow(),
      );
      $this->assertSame($expected[$key], $snapshot->status, "case: {$key}");
    }
  }

  /**
   * Serializes a state and drops the status key, as legacy payloads had it.
   *
   * @param \Drupal\flowdrop_stategraph\DTO\GraphState $state
   *   The state to serialize.
   *
   * @return array<string, mixed>
   *   The state payload without a status key.
   */
  private static function stripStatus(GraphState $state): array {
    $data = $state->toArray();
    unset($data["status"]);
    return $data;
  }

  /**
   * An attached snapshot outranks `resume_from_checkpoint`.
   *
   * Precedence is not cosmetic: a handover snapshot describes the state the
   * caller wants, so the checkpoint arm must not be consulted at all. Pointing
   * `resume_from_checkpoint` at a TERMINAL checkpoint makes that observable —
   * the checkpoint arm would throw, so reaching pipeline creation instead
   * proves it never ran.
   *
   * Covers spec-registry: SG-12 (initialSnapshot precedes
   * resumeFromCheckpoint).
   */
  public function testInitialSnapshotOutranksResumeFromCheckpoint(): void {
    $this->failAtPipelineCreation();

    $terminalState = $this->stateManager
      ->createInitialState("thread_done", ["k" => "v"])
      ->withComplete();
    $checkpoint = $this->stateManager->createCheckpoint($terminalState, "workflow_end");
    $this->memoryCheckpointer->put($checkpoint);

    $snapshot = WorkflowSnapshot::create("wf_side_effects", "abcd1234abcd1234")
      ->withStatus(WorkflowSnapshot::STATUS_PAUSED);
    $request = OrchestrationRequest::fromSnapshot($snapshot, self::workflow(), [
      "stategraph" => [
        "checkpointer_type" => "memory",
        "resume_from_checkpoint" => $checkpoint->id,
      ],
    ]);

    try {
      $this->orchestrator->orchestrate($request);
      $this->fail("Expected the provoked pipeline-creation failure.");
    }
    catch (OrchestrationException $e) {
      $this->assertStringContainsString("Failed to create pipeline from workflow", $e->getMessage());
      $this->assertStringNotContainsString(
        "Cannot resume from checkpoint",
        $e->getMessage(),
        "The checkpoint arm must not run when a snapshot is attached.",
      );
    }
  }

  /**
   * A `resume_from_checkpoint` id that does not exist warns and starts fresh.
   *
   * The middle arm degrades rather than failing: an unknown checkpoint id is a
   * warning plus a fresh state, never an exception — a stale id in a saved
   * request must not make the workflow unrunnable.
   *
   * Covers spec-registry: SG-12 (a missing checkpoint id warns and starts
   * fresh).
   */
  public function testMissingCheckpointIdWarnsAndStartsFresh(): void {
    $this->failAtPipelineCreation();

    $request = new OrchestrationRequest(
      workflowId: "wf_side_effects",
      pipelineId: "pipeline_test",
      workflow: self::workflow(),
      initialData: ["k" => "v"],
      options: [
        "stategraph" => [
          "checkpointer_type" => "memory",
          "resume_from_checkpoint" => "checkpoint_that_never_existed",
        ],
      ],
    );

    $this->logger
      ->warning("Checkpoint @id not found, creating new state", [
        "@id" => "checkpoint_that_never_existed",
      ])
      ->shouldBeCalled();

    try {
      $this->orchestrator->orchestrate($request);
      $this->fail("Expected the provoked pipeline-creation failure.");
    }
    catch (OrchestrationException $e) {
      // Execution continued past state initialization: the missing id was a
      // warning, not a refusal.
      $this->assertStringContainsString("Failed to create pipeline from workflow", $e->getMessage());
      $this->assertStringNotContainsString("checkpoint_that_never_existed", $e->getMessage());
    }
  }

  /**
   * A fresh start with no snapshot and no checkpoint stays clean.
   *
   * Covers spec-registry: INT-15 (absence of a snapshot is a plain fresh
   * start — no gate applies) and SG-12 (the last arm of the restore
   * precedence: nothing to restore from means a fresh state).
   */
  public function testFreshStartPassesAllGates(): void {
    $this->failAtPipelineCreation();

    $request = new OrchestrationRequest(
      workflowId: "wf_side_effects",
      pipelineId: "pipeline_test",
      workflow: self::workflow(),
      initialData: [],
      options: [],
    );

    try {
      $this->orchestrator->orchestrate($request);
      $this->fail("Expected the provoked pipeline-creation failure.");
    }
    catch (OrchestrationException $e) {
      $this->assertStringContainsString("Failed to create pipeline from workflow", $e->getMessage());
      $this->assertStringNotContainsString("Cannot resume", $e->getMessage());
    }
  }

}
