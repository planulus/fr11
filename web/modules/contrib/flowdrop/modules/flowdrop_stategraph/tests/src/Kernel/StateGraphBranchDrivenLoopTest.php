<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_stategraph\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;

/**
 * Pins loop termination for a cycle that no iterator drives.
 *
 * `shouldFollowLoopbackEdge()` forks on whether the run carries iterator
 * state. A ForEach-driven loop takes the first path, where the iterator's
 * own exhaustion ends the run — which masks branch gating completely, since
 * the loop was going to stop anyway. Every loop fixture in
 * StateGraphBranchSemanticsTest is that shape.
 *
 * This one takes the second path. With no ForEach in the graph there is no
 * iterator, so the only backstop is the loop's round cap of `max_iterations`,
 * and the gateway's branch is the sole thing that can end the loop before it.
 * That is the shape of an agent loop: something re-enters until a decision
 * node says stop.
 *
 * Three node types carry a `loop_back` port — `foreach`, `reason` and
 * `memory_read`. ForEach brings the iterator this test needs to avoid and
 * `reason` needs a live LLM provider, which leaves `memory_read`: reading a
 * key nothing ever wrote yields `found = FALSE` on every pass, a constant
 * the gateway can decide on without any state having to change.
 *
 * @group flowdrop_stategraph
 */
class StateGraphBranchDrivenLoopTest extends WorkflowExecutionTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_memory'];

  /**
   * The per-loop round cap for these fixtures.
   *
   * Deliberately small. It is the backstop the branch decision must beat,
   * and a run that reaches it is the failure this test detects — so it
   * should cost four extra passes, not nineteen.
   */
  private const MAX_ITERATIONS = 5;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('flowdrop_memory_record');
    $this->installConfig(['flowdrop_memory']);
  }

  /**
   * An inactive gateway branch stops a loop no iterator would have stopped.
   *
   * The loopback leaves the gateway's True port while the gateway resolves
   * FALSE on every pass, so the branch reaching `loop_back` is never active
   * and the loop must not re-enter even once.
   *
   * This is the fixture that has teeth for the loop-re-entry gate: neuter
   * `StateGraphOrchestrator::isLoopbackBranchActive()` to `return TRUE` and
   * the reader runs MAX_ITERATIONS times instead of one, because the only
   * remaining backstop is the round cap.
   *
   * Covers spec-registry: SG-7 (re-entry needs an active branch).
   */
  public function testInactiveBranchStopsLoopWithNoIterator(): void {
    $workflow = $this->createStateGraphWorkflow('sg_branch_loop', [
      $this->textInputNode('key_src', 'never_written'),
      $this->memoryReadNode('reader'),
      $this->gatewayNode('gateway'),
      $this->loggerNode('exit', 'done'),
    ], [
      [
        'id' => 'e0',
        'source' => 'key_src',
        'target' => 'reader',
        'sourceHandle' => 'key_src-output-text',
        'targetHandle' => 'reader-input-key',
      ],
      // Nothing ever writes this key, so `found` is FALSE on every pass —
      // a constant decision that needs no state to change between passes.
      [
        'id' => 'e1',
        'source' => 'reader',
        'target' => 'gateway',
        'sourceHandle' => 'reader-output-found',
        'targetHandle' => 'gateway-input-value',
      ],
      // THE edge under test: a loopback leaving the branch that never fires.
      [
        'id' => 'e2',
        'source' => 'gateway',
        'target' => 'reader',
        'sourceHandle' => 'gateway-output-True',
        'targetHandle' => 'reader-input-loop_back',
      ],
      [
        'id' => 'e3',
        'source' => 'gateway',
        'target' => 'exit',
        'sourceHandle' => 'gateway-output-False',
        'targetHandle' => 'exit-input-trigger',
      ],
    ], [
      'stategraph' => [
        'checkpointer_type' => 'memory',
        'create_checkpoints' => TRUE,
        'max_iterations' => self::MAX_ITERATIONS,
      ],
    ]);

    $result = $this->launchAndWait($workflow);
    $pipeline = $this->loadPipeline($result->pipelineId);

    $this->assertSame(1, $this->completedRunsOf($pipeline, 'reader'),
      'The reader must run exactly once. More than one means the inactive '
      . 'True loopback was followed and only the round cap stopped it: '
      . $this->jobTrail($pipeline));
    $this->assertSame(1, $this->completedRunsOf($pipeline, 'exit'),
      'The active False branch must still reach its target.');
    $this->assertSame(PipelineStatus::Completed->value, $result->status,
      'The run must complete rather than exhaust its iteration budget.');
  }

  /**
   * An active gateway branch re-enters a loop no iterator drives.
   *
   * The mirror of the fixture above, and the reason the gate cannot simply
   * refuse every loopback that leaves a gateway: with the loopback on the
   * branch the gateway actually takes, re-entry must happen. Nothing here
   * changes between passes, so the loop runs until the round cap — which
   * is the correct outcome for a graph whose author wrote no exit
   * condition, and confirms re-entry is live rather than gated off.
   *
   * Covers spec-registry: SG-7 (branch-driven loops honor the iteration
   * cap).
   */
  public function testActiveBranchReentersLoopWithNoIterator(): void {
    $workflow = $this->createStateGraphWorkflow('sg_branch_loop_active', [
      $this->textInputNode('key_src', 'never_written'),
      $this->memoryReadNode('reader'),
      $this->gatewayNode('gateway'),
      $this->loggerNode('exit', 'done'),
    ], [
      [
        'id' => 'e0',
        'source' => 'key_src',
        'target' => 'reader',
        'sourceHandle' => 'key_src-output-text',
        'targetHandle' => 'reader-input-key',
      ],
      [
        'id' => 'e1',
        'source' => 'reader',
        'target' => 'gateway',
        'sourceHandle' => 'reader-output-found',
        'targetHandle' => 'gateway-input-value',
      ],
      // Loopback on the FALSE branch this time — the one that fires.
      [
        'id' => 'e2',
        'source' => 'gateway',
        'target' => 'reader',
        'sourceHandle' => 'gateway-output-False',
        'targetHandle' => 'reader-input-loop_back',
      ],
      [
        'id' => 'e3',
        'source' => 'gateway',
        'target' => 'exit',
        'sourceHandle' => 'gateway-output-True',
        'targetHandle' => 'exit-input-trigger',
      ],
    ], [
      'stategraph' => [
        'checkpointer_type' => 'memory',
        'create_checkpoints' => TRUE,
        'max_iterations' => self::MAX_ITERATIONS,
      ],
    ]);

    $result = $this->launchAndWait($workflow);
    $pipeline = $this->loadPipeline($result->pipelineId);

    $rounds = $this->completedRunsOf($pipeline, 'reader');
    $this->assertGreaterThan(1, $rounds,
      'An active branch on loop_back must re-enter the loop: '
      . $this->jobTrail($pipeline));

    // The cap counts ROUNDS, and the head runs once per round, so a cap of N
    // permits at most N runs of the head. Asserted as an upper bound rather
    // than an equality because two other counters can stop this run sooner —
    // ORC-10's scheduler-pass budget reads the same `max_iterations`, and SG-14
    // guards the state's own iterationCount.
    //
    // This is the assertion the per-loop bound has to earn. $loopRounds counts
    // re-entries and is still 0 during the first round, whereas the per-node
    // count it replaced was incremented before the gate ran. Comparing the raw
    // re-entry count against the cap reads as one extra round here, and no
    // unit test of the predicate can see it: it only shows up once something
    // counts what actually ran.
    $this->assertLessThanOrEqual(self::MAX_ITERATIONS, $rounds,
      sprintf(
        'A cap of %d must permit at most %d rounds of the loop head, got %d: %s',
        self::MAX_ITERATIONS,
        self::MAX_ITERATIONS,
        $rounds,
        $this->jobTrail($pipeline),
      ));

    $this->assertSame(0, $this->completedRunsOf($pipeline, 'exit'),
      'The untaken True branch must never reach its target.');
  }

  /**
   * The round cap holds across resumes, and it is the only counter that does.
   *
   * Within a single request the round cap is unreachable: a round needs at
   * least two scheduler passes (head, then gateway), so ORC-10's pass budget —
   * which reads the same `max_iterations` — always breaks the loop first. What
   * makes the round cap load-bearing is precisely what makes ORC-10's budget
   * not: a paused run resumes with a FRESH pass budget, by design, so nothing
   * else stops an exit-less loop from being resumed forever.
   *
   * The rounds survive because SG-17 stamps them on every job and the
   * orchestrator rebuilds its counters from those stamps on entry. Drop that
   * restore and each resume hands the loop a fresh budget too, so the head runs
   * without bound and this test never terminates its assertion — which is the
   * runaway the cap exists to stop.
   *
   * It is also the only place the round arithmetic is observable end-to-end.
   * $loopRounds counts re-entries and is 0 during the first round, whereas the
   * per-node count it replaced already included the round in progress; without
   * the compensating `+ 1` the head runs MAX_ITERATIONS + 1 times here.
   *
   * Covers spec-registry: SG-7, SG-17, ORC-10 (the three counters are
   * distinct, and only this one accumulates across a resume).
   */
  public function testTheRoundCapSurvivesResumeAndBoundsAnExitlessLoop(): void {
    $workflow = $this->createStateGraphWorkflow('sg_branch_loop_resume', [
      $this->textInputNode('key_src', 'never_written'),
      $this->memoryReadNode('reader'),
      $this->gatewayNode('gateway'),
      $this->loggerNode('exit', 'done'),
    ], [
      [
        'id' => 'e0',
        'source' => 'key_src',
        'target' => 'reader',
        'sourceHandle' => 'key_src-output-text',
        'targetHandle' => 'reader-input-key',
      ],
      [
        'id' => 'e1',
        'source' => 'reader',
        'target' => 'gateway',
        'sourceHandle' => 'reader-output-found',
        'targetHandle' => 'gateway-input-value',
      ],
      // The branch that always fires, so nothing but a budget ends this loop.
      [
        'id' => 'e2',
        'source' => 'gateway',
        'target' => 'reader',
        'sourceHandle' => 'gateway-output-False',
        'targetHandle' => 'reader-input-loop_back',
      ],
      [
        'id' => 'e3',
        'source' => 'gateway',
        'target' => 'exit',
        'sourceHandle' => 'gateway-output-True',
        'targetHandle' => 'exit-input-trigger',
      ],
    ], [
      'stategraph' => [
        'checkpointer_type' => 'memory',
        'create_checkpoints' => TRUE,
        'max_iterations' => self::MAX_ITERATIONS,
      ],
    ]);

    $result = $this->launchAndWait($workflow);
    $pipelineId = $result->pipelineId;

    // Resume as an operator would, as often as it takes. The bound must come
    // from the loop's own counter, so the ceiling here is generous: enough
    // resumes that a reset counter would sail past MAX_ITERATIONS.
    $manager = $this->container->get('flowdrop_interrupt.manager');
    for ($resume = 0; $resume < self::MAX_ITERATIONS * 3; $resume++) {
      $signal = $manager->findPendingInwardSignal($pipelineId);
      if ($signal === NULL) {
        break;
      }
      $manager->resolveInterrupt((string) $signal->uuid(), ['resumed_at' => 1]);
    }

    $pipeline = $this->loadPipeline($pipelineId);
    $this->assertLessThanOrEqual(
      self::MAX_ITERATIONS,
      $this->completedRunsOf($pipeline, 'reader'),
      sprintf(
        'A cap of %d rounds must bound the head across resumes too, got %d: %s',
        self::MAX_ITERATIONS,
        $this->completedRunsOf($pipeline, 'reader'),
        $this->jobTrail($pipeline),
      ));
    $this->assertGreaterThan(
      1,
      $this->completedRunsOf($pipeline, 'reader'),
      'The loop must actually have re-entered, or this bounds nothing.',
    );
  }

  /**
   * Counts the COMPLETED jobs a node produced across a run.
   *
   * A looping node produces one job per iteration, so the count is the
   * iteration count.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The finished pipeline.
   * @param string $nodeId
   *   The node id to count.
   *
   * @return int
   *   The number of completed jobs for that node.
   */
  private function completedRunsOf(FlowDropPipelineRuntimeInterface $pipeline, string $nodeId): int {
    $runs = 0;
    foreach ($pipeline->getJobsByStatus(JobStatus::Completed->value) as $job) {
      if ($job->getNodeId() === $nodeId) {
        $runs++;
      }
    }
    return $runs;
  }

  /**
   * Builds a text_input node emitting a fixed string.
   *
   * @param string $id
   *   The node id.
   * @param string $text
   *   The value its `text` output carries.
   *
   * @return array<string, mixed>
   *   The node definition.
   */
  private function textInputNode(string $id, string $text): array {
    return $this->node($id, 'text_input', ['defaultValue' => $text], [
      'name' => 'Text Input',
      'category' => 'inputs',
    ]);
  }

  /**
   * Builds a memory_read node (its key arrives over an edge).
   *
   * The `found` output ships hidden — it is a diagnostic, not the node's
   * payload — so reveal it explicitly, exactly the exposure override the
   * editor writes when an author wires a hidden port. Validator rule R7
   * rejects an edge leaving an unexposed port.
   *
   * @param string $id
   *   The node id.
   *
   * @return array<string, mixed>
   *   The node definition.
   */
  private function memoryReadNode(string $id): array {
    return $this->node($id, 'memory_read', [
      'default_value' => NULL,
      'ports' => ['outputs' => [['id' => 'found', 'exposed' => TRUE]]],
    ], [
      'name' => 'Memory Read',
      'category' => 'memory',
    ]);
  }

}
