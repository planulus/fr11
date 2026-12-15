<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_stategraph\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;

/**
 * Pins the execution semantics of branches, tool wiring, and loop bodies.
 *
 * Reproduces the agent-loop field report: the ready-loop used to execute the
 * whole pre-generated job set — tool-only nodes ran once as ordinary jobs
 * with empty args, gateway branch outputs wired to plain data ports gated
 * nothing (both branches executed), and completed nodes were re-cloned over
 * plain data edges so runs never terminated on the taken branch.
 *
 * Five fixtures, no LLM required:
 * - a tool-only node (only outgoing edge lands on a `-input-tool` port)
 *   must never become a job;
 * - a boolean_gateway's untaken branch must not execute even when its
 *   branch outputs feed plain data ports;
 * - a ForEach loop body must run exactly once per item (regression guard:
 *   loop-iteration re-dispatch must keep working);
 * - a loop clone's trigger edge is satisfied only by ITS OWN iteration's
 *   gateway job, never by the previous iteration's (field report #6b);
 * - the same iteration scoping applies to branch gating on plain data
 *   ports.
 *
 * @group flowdrop_stategraph
 */
#[Group('flowdrop_stategraph')]
#[RunTestsInSeparateProcesses]
class StateGraphBranchSemanticsTest extends WorkflowExecutionTestBase {

  /**
   * A node wired only through a tool port never becomes a job.
   *
   * Tool nodes execute inline via ScopedToolInvoker when their consumer
   * invokes them; running them as ordinary jobs executes them once with
   * empty args.
   *
   * Covers spec-registry: CMP-6 (tool-only nodes are excluded).
   */
  public function testToolOnlyNodeIsNeverJobbed(): void {
    // The consumer must be a genuine tool consumer: since the tool plan is
    // decided at launch, a tool edge into a node that cannot take tools is
    // refused there (RT-TOOL-12) instead of running with the tool ignored.
    // The ToolCaller reference processor ships without a node type entity.
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create([
        'id' => 'tool_caller',
        'label' => 'Tool Caller',
        'category' => 'tools',
        'enabled' => TRUE,
        'parameters' => [
          'tool' => ['configurable' => FALSE, 'connectable' => TRUE, 'required' => FALSE],
          'tool_name' => ['configurable' => TRUE, 'connectable' => TRUE, 'required' => FALSE],
          'arguments' => ['configurable' => TRUE, 'connectable' => TRUE, 'required' => FALSE],
        ],
        'outputs' => [
          'available_tools' => ['exposed' => TRUE],
          'called' => ['exposed' => TRUE],
          'result' => ['exposed' => TRUE],
        ],
        'executor_plugin' => 'flowdrop_node_processor:tool_caller',
      ])->save();
    $workflow = $this->createStateGraphWorkflow('sg_tool_only', [
      // No tool_name: the caller only lists its tools (discovery) and never
      // invokes one, so the tool node must not run at all.
      $this->node('consumer', 'tool_caller', [], ['name' => 'Tool Caller']),
      $this->loggerNode('tool_node', 'tool ran'),
    ], [
      [
        'id' => 'e1',
        'source' => 'tool_node',
        'target' => 'consumer',
        'sourceHandle' => 'tool_node-output-result',
        'targetHandle' => 'consumer-input-tool',
      ],
    ]);

    $result = $this->launchAndWait($workflow);
    $this->assertSame(PipelineStatus::Completed->value, $result->status);

    $pipeline = $this->loadPipeline($result->pipelineId);
    $nodeIds = array_map(
      static fn ($job) => $job->getNodeId(),
      $pipeline->getJobs(),
    );
    $this->assertNotContains('tool_node', $nodeIds,
      'A tool-only node must not be scheduled as an ordinary job.');
    $this->assertContains('consumer', $nodeIds);
    $completedJobs = $pipeline->getJobsByStatus(JobStatus::Completed->value);
    $this->assertCount(1, $completedJobs);

    // Field report #5: NodeRuntimeService used to stamp the success status
    // BEFORE Output::fromArray(), which replaces the DTO's data wholesale —
    // every successful node reported status "unknown" / isSuccess() FALSE
    // (and ScopedToolInvoker reported every successful tool invocation as a
    // failure). The stamp must survive into the stored output.
    $consumerJob = reset($completedJobs);
    $this->assertSame('success', $consumerJob->getOutputData()['status'] ?? NULL,
      'A successfully executed node must report status=success in its output.');
  }

  /**
   * An untaken gateway branch does not execute, even on plain data ports.
   *
   * Branch gating used to apply only to `-input-trigger` targets; branch
   * outputs wired to ordinary data ports executed both branches.
   *
   * Covers spec-registry: BR-5 (branch gating applies to data ports too).
   */
  public function testUntakenBranchDoesNotExecuteThroughDataPorts(): void {
    // The gateway's `value` param is connectable-only and boolean-typed, so
    // the decision input must arrive over an edge — the logger's boolean
    // `logged` output (TRUE) routes the gateway to the True branch.
    $workflow = $this->createStateGraphWorkflow('sg_branch_gate', [
      $this->loggerNode('entry', 'go'),
      $this->gatewayNode('gateway'),
      $this->loggerNode('logger_true', 'took true'),
      $this->loggerNode('logger_false', 'took false'),
    ], [
      [
        'id' => 'e0',
        'source' => 'entry',
        'target' => 'gateway',
        'sourceHandle' => 'entry-output-logged',
        'targetHandle' => 'gateway-input-value',
      ],
      [
        'id' => 'e1',
        'source' => 'gateway',
        'target' => 'logger_true',
        'sourceHandle' => 'gateway-output-True',
        'targetHandle' => 'logger_true-input-message',
      ],
      [
        'id' => 'e2',
        'source' => 'gateway',
        'target' => 'logger_false',
        'sourceHandle' => 'gateway-output-False',
        'targetHandle' => 'logger_false-input-message',
      ],
    ]);

    $result = $this->launchAndWait($workflow);

    $pipeline = $this->loadPipeline($result->pipelineId);
    $trail = [];
    foreach ($pipeline->getJobs() as $job) {
      $trail[] = $job->getNodeId() . '=' . $job->getStatus()
        . ' err:' . $job->getErrorMessage()
        . ' out:' . json_encode($job->getOutputData());
    }
    $this->assertSame(PipelineStatus::Completed->value, $result->status, implode(' | ', $trail));

    $this->assertSame(JobStatus::Completed->value, $this->jobStatusForNode($pipeline, 'logger_true'));
    $this->assertSame(JobStatus::Skipped->value, $this->jobStatusForNode($pipeline, 'logger_false'),
      'The untaken branch must end SKIPPED, not executed.');
  }

  /**
   * A ForEach loop body runs exactly once per item, then the run completes.
   *
   * Regression guard for the re-dispatch restriction: loop-iteration
   * propagation through the loop body must keep working.
   *
   * Covers spec-registry: SG-7 (iterator exhaustion ends loop re-entry).
   */
  public function testIteratorLoopBodyRunsOncePerItem(): void {
    // ForEach's `items` param is connectable-only (configurable: false), so
    // the list must arrive over an edge — `repeat` produces a 2-item array.
    $workflow = $this->createStateGraphWorkflow('sg_loop_body', [
      $this->repeatNode('seed', 'item', 2),
      $this->forEachNode('fe'),
      $this->loggerNode('body', 'iteration'),
    ], [
      [
        'id' => 'e0',
        'source' => 'seed',
        'target' => 'fe',
        'sourceHandle' => 'seed-output-items',
        'targetHandle' => 'fe-input-items',
      ],
      [
        'id' => 'e1',
        'source' => 'fe',
        'target' => 'body',
        'sourceHandle' => 'fe-output-current_item',
        'targetHandle' => 'body-input-message',
      ],
      [
        'id' => 'e2',
        'source' => 'body',
        'target' => 'fe',
        'sourceHandle' => 'body-output-message',
        'targetHandle' => 'fe-input-loop_back',
      ],
    ]);

    $result = $this->launchAndWait($workflow);
    $this->assertSame(PipelineStatus::Completed->value, $result->status);

    $pipeline = $this->loadPipeline($result->pipelineId);
    $bodyRuns = 0;
    foreach ($pipeline->getJobsByStatus(JobStatus::Completed->value) as $job) {
      if ($job->getNodeId() === 'body') {
        $bodyRuns++;
      }
    }
    $this->assertSame(2, $bodyRuns, 'The loop body must run exactly once per item.');

    // Exactly seed + fe#1 + fe#2 + body#1 + body#2 — and nothing else:
    // loop iterations must not leave garbage clones behind.
    $this->assertCount(5, $pipeline->getJobs());
  }

  /**
   * A loop clone's trigger is gated by ITS OWN iteration's gateway.
   *
   * Field report #6b: `completed_jobs_map` held one job per node, so when
   * iteration N's gateway clone had not completed yet, a consumer clone's
   * trigger edge was satisfied by the iteration N−1 gateway job — the body
   * executed on the False iteration, its completion re-fired the loopback,
   * and the run died at max_iterations (PAUSED) with duplicate side effects.
   *
   * Deterministic agent-loop shape (no LLM): ForEach drives the cycle and
   * its boolean `has_more` output is the gateway decision. Iteration 1
   * (has_more=TRUE) takes the True branch through the body and loops back;
   * iteration 2 (has_more=FALSE) must take ONLY the False branch to the
   * terminal node — the stale iteration-1 True decision must not run the
   * body clone.
   *
   * Covers spec-registry: BR-6 (only the newest source job satisfies a
   * gate).
   */
  public function testLoopCloneTriggerNotSatisfiedByPreviousIterationGateway(): void {
    $workflow = $this->createStateGraphWorkflow('sg_iteration_gate', [
      $this->repeatNode('seed', 'item', 2),
      $this->forEachNode('fe'),
      $this->gatewayNode('gateway'),
      $this->loggerNode('body', 'loop body'),
      $this->loggerNode('exit', 'done'),
    ], [
      [
        'id' => 'e0',
        'source' => 'seed',
        'target' => 'fe',
        'sourceHandle' => 'seed-output-items',
        'targetHandle' => 'fe-input-items',
      ],
      [
        'id' => 'e1',
        'source' => 'fe',
        'target' => 'gateway',
        'sourceHandle' => 'fe-output-has_more',
        'targetHandle' => 'gateway-input-value',
      ],
      // The body mirrors the agent-loop `invoke` node: a data input from
      // the cycle driver plus a True trigger from the gateway.
      [
        'id' => 'e2',
        'source' => 'fe',
        'target' => 'body',
        'sourceHandle' => 'fe-output-current_item',
        'targetHandle' => 'body-input-message',
      ],
      [
        'id' => 'e3',
        'source' => 'gateway',
        'target' => 'body',
        'sourceHandle' => 'gateway-output-True',
        'targetHandle' => 'body-input-trigger',
      ],
      [
        'id' => 'e4',
        'source' => 'gateway',
        'target' => 'exit',
        'sourceHandle' => 'gateway-output-False',
        'targetHandle' => 'exit-input-trigger',
      ],
      [
        'id' => 'e5',
        'source' => 'body',
        'target' => 'fe',
        'sourceHandle' => 'body-output-message',
        'targetHandle' => 'fe-input-loop_back',
      ],
    ]);

    $result = $this->launchAndWait($workflow);

    $pipeline = $this->loadPipeline($result->pipelineId);
    $trail = [];
    foreach ($pipeline->getJobs() as $job) {
      $trail[] = $job->getNodeId() . '=' . $job->getStatus()
        . ' out:' . json_encode($job->getOutputData());
    }
    $this->assertSame(PipelineStatus::Completed->value, $result->status,
      'The run must COMPLETE on the False branch, not die at max_iterations: '
      . implode(' | ', $trail));

    $bodyRuns = 0;
    $exitRuns = 0;
    foreach ($pipeline->getJobsByStatus(JobStatus::Completed->value) as $job) {
      if ($job->getNodeId() === 'body') {
        $bodyRuns++;
      }
      if ($job->getNodeId() === 'exit') {
        $exitRuns++;
      }
    }
    $this->assertSame(1, $bodyRuns,
      'The body must run exactly once (True iteration only) — a stale '
      . 'iteration-1 gateway decision must not execute the iteration-2 clone.');
    $this->assertSame(1, $exitRuns, 'The terminal False branch must execute.');
  }

  /**
   * Branch gating on plain DATA ports is also iteration-scoped.
   *
   * Same cycle as the trigger fixture, but the gateway's True branch lands
   * on an ordinary data port (`isEdgeBranchActive` path instead of trigger
   * satisfaction). The body keeps its direct data edge from the cycle
   * driver — that is what creates the iteration-2 body clone BEFORE the
   * iteration-2 gateway completes, the precondition for the leak: without
   * iteration scoping, the stale iteration-1 `active_branches` satisfies
   * the clone's gateway port and the body runs on the False iteration.
   *
   * Covers spec-registry: BR-6 (only the newest source job satisfies a
   * gate).
   *
   * Covers spec-registry: BR-5 (branch gating applies to data ports too).
   */
  public function testLoopCloneDataPortNotActivatedByPreviousIterationGateway(): void {
    // The body needs a second, distinct data input to carry the gateway edge
    // (e3) alongside its current_item edge (e2). The logger's `level` port
    // ships hidden (it is configuration, not data), so reveal it explicitly —
    // exactly the exposure override the editor writes when an author wires a
    // hidden port.
    $body = $this->loggerNode('body', 'loop body');
    $bodyData = $body['data'];
    $this->assertIsArray($bodyData);
    $bodyConfig = $bodyData['config'] ?? [];
    $this->assertIsArray($bodyConfig);
    $bodyPorts = $bodyConfig['ports'] ?? [];
    $this->assertIsArray($bodyPorts);
    $bodyInputs = $bodyPorts['inputs'] ?? [];
    $this->assertIsArray($bodyInputs);
    $bodyInputs[] = ['id' => 'level', 'exposed' => TRUE];
    $bodyPorts['inputs'] = $bodyInputs;
    $bodyConfig['ports'] = $bodyPorts;
    $bodyData['config'] = $bodyConfig;
    $body['data'] = $bodyData;
    $workflow = $this->createStateGraphWorkflow('sg_iteration_gate_data', [
      $this->repeatNode('seed', 'item', 2),
      $this->forEachNode('fe'),
      $this->gatewayNode('gateway'),
      $body,
      $this->loggerNode('exit', 'done'),
    ], [
      [
        'id' => 'e0',
        'source' => 'seed',
        'target' => 'fe',
        'sourceHandle' => 'seed-output-items',
        'targetHandle' => 'fe-input-items',
      ],
      [
        'id' => 'e1',
        'source' => 'fe',
        'target' => 'gateway',
        'sourceHandle' => 'fe-output-has_more',
        'targetHandle' => 'gateway-input-value',
      ],
      [
        'id' => 'e2',
        'source' => 'fe',
        'target' => 'body',
        'sourceHandle' => 'fe-output-current_item',
        'targetHandle' => 'body-input-message',
      ],
      // Distinct target port: AND-across-ports makes the gateway branch a
      // genuine data dependency of the body (same port would OR with e2).
      [
        'id' => 'e3',
        'source' => 'gateway',
        'target' => 'body',
        'sourceHandle' => 'gateway-output-True',
        'targetHandle' => 'body-input-level',
      ],
      [
        'id' => 'e4',
        'source' => 'gateway',
        'target' => 'exit',
        'sourceHandle' => 'gateway-output-False',
        'targetHandle' => 'exit-input-message',
      ],
      [
        'id' => 'e5',
        'source' => 'body',
        'target' => 'fe',
        'sourceHandle' => 'body-output-message',
        'targetHandle' => 'fe-input-loop_back',
      ],
    ]);

    $result = $this->launchAndWait($workflow);

    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Completed->value, $result->status,
      'The run must COMPLETE on the False branch, not die at max_iterations.');

    $bodyRuns = 0;
    foreach ($pipeline->getJobsByStatus(JobStatus::Completed->value) as $job) {
      if ($job->getNodeId() === 'body') {
        $bodyRuns++;
      }
    }
    $this->assertSame(1, $bodyRuns,
      'The body must run exactly once — a stale iteration-1 branch decision '
      . 'must not activate the iteration-2 clone through a data port.');
  }

  /**
   * A gateway wired into loop_back terminates the loop on its false branch.
   *
   * The shape a termination rule takes when it is a node on the canvas
   * rather than an expression hidden in an edge's `data.condition`: the
   * loopback edge leaves a gateway BRANCH port, so the loop re-enters only
   * while that branch is active. Every other loopback fixture here leaves an
   * ordinary node, which never emits `active_branches`.
   *
   * What this pins is the end-to-end behaviour, NOT the loop-re-entry gate:
   * neutering StateGraphOrchestrator::isLoopbackBranchActive() leaves the
   * fixture byte-identical, same eight jobs and statuses. ForEach is why.
   * shouldFollowLoopbackEdge() forks on iterator state, and an
   * iterator-driven loop ends on the iterator's own exhaustion — the branch
   * decision never gets to matter, because the loop was stopping regardless.
   *
   * For the fixture with teeth, see StateGraphBranchDrivenLoopTest: no
   * ForEach, so no iterator, so the branch is the only thing that can end
   * the loop before the per-node cap.
   */
  public function testGatewayBranchOnLoopBackTerminatesTheLoop(): void {
    $workflow = $this->createStateGraphWorkflow('sg_loopback_branch', [
      $this->repeatNode('seed', 'item', 2),
      $this->forEachNode('fe'),
      $this->gatewayNode('gateway'),
      $this->loggerNode('body', 'loop body'),
      $this->loggerNode('exit', 'done'),
    ], [
      [
        'id' => 'e0',
        'source' => 'seed',
        'target' => 'fe',
        'sourceHandle' => 'seed-output-items',
        'targetHandle' => 'fe-input-items',
      ],
      // The cycle driver's own has_more is the termination signal.
      [
        'id' => 'e1',
        'source' => 'fe',
        'target' => 'gateway',
        'sourceHandle' => 'fe-output-has_more',
        'targetHandle' => 'gateway-input-value',
      ],
      [
        'id' => 'e2',
        'source' => 'fe',
        'target' => 'body',
        'sourceHandle' => 'fe-output-current_item',
        'targetHandle' => 'body-input-message',
      ],
      // THE edge under test: a loopback leaving a gateway branch port.
      [
        'id' => 'e3',
        'source' => 'gateway',
        'target' => 'fe',
        'sourceHandle' => 'gateway-output-True',
        'targetHandle' => 'fe-input-loop_back',
      ],
      [
        'id' => 'e4',
        'source' => 'gateway',
        'target' => 'exit',
        'sourceHandle' => 'gateway-output-False',
        'targetHandle' => 'exit-input-trigger',
      ],
    ]);

    $result = $this->launchAndWait($workflow);

    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Completed->value, $result->status,
      'The loop must terminate on the gateway\'s False branch, not run to '
      . 'max_iterations: ' . $this->jobTrail($pipeline));

    $this->assertSame(2, $this->completedRunsOf($pipeline, 'fe'),
      'The cycle driver must run once per item and then stop — a third '
      . 'entry means the inactive True loopback was followed.');
    $this->assertSame(2, $this->completedRunsOf($pipeline, 'gateway'));
    $this->assertSame(1, $this->completedRunsOf($pipeline, 'exit'),
      'The terminal False branch must execute exactly once.');
  }

  /**
   * Loop termination survives a gateway whose branches were renamed.
   *
   * The gate compares the loopback edge's source PORT against the branch the
   * gateway emitted, and the editor names that port after the configured
   * branch. A gateway emitting a hardcoded "true"/"false" literal therefore
   * matches no port once a sitebuilder renames a branch: every branch reads
   * as inactive, and with the loop gate in place that silently terminates
   * the loop on its first pass instead of merely stalling downstream.
   *
   * Renaming is the ordinary case — "Continue"/"Stop" reads better on a
   * canvas than "True"/"False" — so this pins the two halves together.
   *
   * Unlike the fixture above, this one has teeth: restore the hardcoded
   * literal in BooleanGateway::process() and it fails, with the loop
   * terminating on its first pass instead of iterating.
   */
  public function testRenamedGatewayBranchRoutesTheLoop(): void {
    $gateway = $this->gatewayNode('gateway', [
      ['name' => 'Continue', 'value' => TRUE],
      ['name' => 'Stop', 'value' => FALSE],
    ]);

    $workflow = $this->createStateGraphWorkflow('sg_loopback_renamed', [
      $this->repeatNode('seed', 'item', 2),
      $this->forEachNode('fe'),
      $gateway,
      $this->loggerNode('body', 'loop body'),
      $this->loggerNode('exit', 'done'),
    ], [
      [
        'id' => 'e0',
        'source' => 'seed',
        'target' => 'fe',
        'sourceHandle' => 'seed-output-items',
        'targetHandle' => 'fe-input-items',
      ],
      [
        'id' => 'e1',
        'source' => 'fe',
        'target' => 'gateway',
        'sourceHandle' => 'fe-output-has_more',
        'targetHandle' => 'gateway-input-value',
      ],
      [
        'id' => 'e2',
        'source' => 'fe',
        'target' => 'body',
        'sourceHandle' => 'fe-output-current_item',
        'targetHandle' => 'body-input-message',
      ],
      [
        'id' => 'e3',
        'source' => 'gateway',
        'target' => 'fe',
        'sourceHandle' => 'gateway-output-Continue',
        'targetHandle' => 'fe-input-loop_back',
      ],
      [
        'id' => 'e4',
        'source' => 'gateway',
        'target' => 'exit',
        'sourceHandle' => 'gateway-output-Stop',
        'targetHandle' => 'exit-input-trigger',
      ],
    ]);

    $result = $this->launchAndWait($workflow);

    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Completed->value, $result->status,
      'A renamed branch must route exactly like the default one: '
      . $this->jobTrail($pipeline));

    $this->assertSame(2, $this->completedRunsOf($pipeline, 'fe'),
      'The Continue branch must re-enter the loop while it is active — a '
      . 'single run means the emitted name matched no port.');
    $this->assertSame(1, $this->completedRunsOf($pipeline, 'exit'),
      'The Stop branch must terminate the loop exactly once.');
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

}
