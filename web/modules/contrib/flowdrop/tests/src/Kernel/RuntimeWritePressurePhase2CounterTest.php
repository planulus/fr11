<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Kernel;

use Drupal\flowdrop\DTO\LoopMap;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_stategraph\Service\StateGraphOrchestrator;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\flowdrop_workflow_executor\DTO\LaunchOptions;
use Drupal\flowdrop_write_pressure_test\SaveLog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Counts the entity saves one run makes, per engine (#3592449 Phase 2).
 *
 * A job is written several times per execution and a pipeline several times
 * per run; each save is a transaction against tables every parallel run
 * shares, so the save count is the multiplier on write contention. This test
 * pins today's count per orchestrator path so a change that lowers it shows
 * as a smaller number here, and one that raises it fails.
 *
 * Saves are counted, not SQL statements. A save is the unit the targets are
 * stated in (saves per executed job, pipeline saves per scheduling pass); a
 * statement count moves with core's storage internals, the database driver
 * and every unrelated read, and cannot tell a job save from a pipeline save
 * or a promotion from a completion. The `flowdrop_write_pressure_test`
 * module logs each FlowDrop content entity save from hook_entity_presave()
 * with the stored status before it and the status it writes, and counts
 * scheduling passes from the per-pass signal poll both engines make.
 *
 * The counts are exact. Every fixture is deterministic — no LLM, no clock in
 * a decision, an in-memory checkpointer — so a tolerance would only hide the
 * change this test exists to show.
 *
 * Reading the tallies: `job a>b` is a job update from stored status a to
 * written status b, and `completed>completed` is a write to a finished job (a
 * loop relabelling the job it cloned). A tally that is absent is zero: the
 * map is compared whole, so a reappearing kind of save fails the test.
 *
 * History of the asserted numbers:
 * - Stage 0 (baseline): three job saves per execution — started, input data
 *   (`job running>running`), completed.
 * - Stage (a): the input data rides on the start save, so `job
 *   running>running` is gone and an execution writes its job twice. Job
 *   totals 22 → 19 (synchronous pipeline, asynchronous) and 65 → 54
 *   (StateGraph).
 * - Stage (c): the loop-iteration clones one source's dispatch mints are
 *   listed by one pipeline save, not one each. StateGraph in-run pipeline
 *   saves 6 → 4, pipeline total 11 → 9, most in one pass 2 → 1.
 * - Generation writes each job once: a job is created after its upstream
 *   jobs, with its dependencies set, so the second write that stored them
 *   (`job idle>idle`, one per job with an upstream) is gone. Job totals
 *   19 → 16 (synchronous pipeline, asynchronous) and 54 → 49 (StateGraph).
 * - StateGraph's orchestrate() entry point counted (the runs above go
 *   through the launcher and executePipeline()). The StateGraph context is
 *   written with the pipeline's insert and the tool plan with job
 *   generation's save, instead of a save each: `pipeline pending>pending`
 *   3 → 1, pipeline total 6 → 4. The launcher path is unchanged —
 *   executePipeline() still saves its own stamp.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
#[RunTestsInSeparateProcesses]
class RuntimeWritePressurePhase2CounterTest extends WorkflowExecutionTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_write_pressure_test'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    SaveLog::reset();
  }

  /**
   * A four-node linear run on the synchronous pipeline engine.
   *
   * The `executeJob()` path: four jobs, one scheduling pass per wave.
   */
  public function testSynchronousPipelineLinearRun(): void {
    $workflow = $this->createWorkflow('wp_sync_linear', $this->linearNodes(), $this->linearEdges(), [
      'type' => OrchestratorHelperInterface::SYNCHRONOUS_PIPELINE,
    ]);

    SaveLog::reset();
    $result = $this->launchAndWait($workflow);
    $this->assertSame(PipelineStatus::Completed->value, $result->status,
      $this->jobTrail($this->loadPipeline($result->pipelineId)));

    $this->assertTallies([
      // Generation: one insert per job, its dependencies already set. No
      // `idle>idle`: the dependencies are no longer a second write.
      'job insert' => 4,
      // Promotion to pending (ORC-9), once per job.
      'job idle>pending' => 4,
      // executeJob(): started with its input data, completed. No
      // `running>running`: the input data is no longer a save of its own.
      'job pending>running' => 4,
      'job running>completed' => 4,
      'job total' => 16,
      // Created, saved with its jobs, started, finished, snapshot linked.
      'pipeline insert' => 1,
      'pipeline pending>pending' => 1,
      'pipeline pending>running' => 1,
      'pipeline running>completed' => 1,
      'pipeline completed>completed' => 1,
      'pipeline total' => 5,
      'workflow_snapshot insert' => 1,
      'workflow_snapshot total' => 1,
    ], 5, 0);
  }

  /**
   * The same linear run on the asynchronous engine, driven by its queue.
   *
   * The async engine runs the synchronous pipeline engine inside a queue
   * worker, so its job saves match the synchronous run; the difference is
   * in the pipeline saves around it.
   */
  public function testAsynchronousLinearRun(): void {
    $workflow = $this->createWorkflow('wp_async_linear', $this->linearNodes(), $this->linearEdges(), [
      'type' => OrchestratorHelperInterface::ASYNCHRONOUS,
    ]);

    SaveLog::reset();
    $launch = $this->container->get('flowdrop_workflow_executor.launcher')
      ->launch($workflow, [], new LaunchOptions());
    $this->drainPipelineQueue();

    $pipeline = $this->loadPipeline($launch->pipelineId);
    $this->assertSame(PipelineStatus::Completed->value, $pipeline->getStatus(), $this->jobTrail($pipeline));

    $this->assertTallies([
      'job insert' => 4,
      'job idle>pending' => 4,
      'job pending>running' => 4,
      'job running>completed' => 4,
      'job total' => 16,
      'pipeline insert' => 1,
      'pipeline pending>pending' => 1,
      // Started by the launcher before the enqueue, so a poller sees it
      // running at once.
      'pipeline pending>running' => 1,
      'pipeline running>completed' => 1,
      // The snapshot link, then the async engine's own completion write.
      'pipeline completed>completed' => 2,
      'pipeline total' => 6,
      'workflow_snapshot insert' => 1,
      'workflow_snapshot total' => 1,
    ], 5, 0);
  }

  /**
   * An agent-loop-shaped run on the StateGraph engine.
   *
   * The `executeJobWithState()` path and the per-iteration pipeline saves.
   * A ForEach over three items drives the cycle and its `has_more` output is
   * the gateway's decision, so the body runs twice on the True branch and
   * loops back, and the third round takes the False branch to a two-node
   * linear tail — the shape of a tool-calling agent that loops until it
   * decides to answer, without a model in the loop.
   */
  public function testStateGraphAgentLoopRun(): void {
    $workflow = $this->createAgentLoopWorkflow('wp_stategraph_loop');

    SaveLog::reset();
    $result = $this->launchAndWait($workflow);
    $this->assertSame(PipelineStatus::Completed->value, $result->status,
      $this->jobTrail($this->loadPipeline($result->pipelineId)));

    $this->assertTallies([
      // Six generated jobs and six loop-iteration clones: fe, gateway and
      // body once for each of rounds two and three.
      'job insert' => 12,
      'job idle>pending' => 11,
      // executeJobWithState(): started with its input data, completed —
      // eleven executions, two saves each.
      'job pending>running' => 11,
      'job running>completed' => 11,
      // The first clone of a node renames the job it was cloned from to
      // "#1" (fe, gateway, body).
      'job completed>completed' => 3,
      // The round-three body clone the False branch never reached.
      'job idle>skipped' => 1,
      'job total' => 49,
      // Created by the launcher, saved with its jobs, stamped with the
      // StateGraph context by executePipeline() — still a save of its own
      // on this path (see testStateGraphOrchestrateLinearRun() for the
      // orchestrate() path, where the stamp rides on the insert).
      'pipeline insert' => 1,
      'pipeline pending>pending' => 2,
      'pipeline pending>running' => 1,
      // One per source whose dispatch minted clones, listing them: body's
      // loopback mints the fe clone, and fe's re-run mints the gateway and
      // body clones together — twice each, once per extra round.
      'pipeline running>running' => 4,
      'pipeline running>completed' => 1,
      'pipeline total' => 9,
    ], 12, 1);
  }

  /**
   * A linear run through StateGraph's own entry point, orchestrate().
   *
   * The launcher runs StateGraph through executePipeline(); the
   * orchestration connector and the StateGraph test form call orchestrate(),
   * which creates the pipeline itself. There the StateGraph context is
   * written with the pipeline's insert and the tool plan with job
   * generation's save, not by saves of their own — and both must still be
   * on the stored row, or a later resume rebuilds the wrong configuration
   * and hydrates no tools. (A session turn hands orchestrate() a pipeline it
   * inserted itself; that one is stamped by a save of its own.)
   *
   * Covers spec-registry: SG-13 (on the orchestrate() path the stamp is
   * written with the insert and is on the stored pipeline).
   */
  public function testStateGraphOrchestrateLinearRun(): void {
    $workflow = $this->createStateGraphWorkflow('wp_stategraph_orchestrate', $this->linearNodes(), $this->linearEdges());

    SaveLog::reset();
    $response = $this->container->get('flowdrop_stategraph.orchestrator')->orchestrate(new OrchestrationRequest(
      workflowId: (string) $workflow->id(),
      pipelineId: '',
      workflow: [
        'id' => $workflow->id(),
        'label' => $workflow->getLabel(),
        'nodes' => $workflow->getNodes(),
        'edges' => $workflow->getEdges(),
        'metadata' => $workflow->getMetadata(),
      ],
      initialData: [],
      options: [
        'stategraph' => [
          'checkpointerType' => 'memory',
          'maxIterations' => 20,
          'threadId' => 'wp_orchestrate_thread',
        ],
      ],
    ));
    $pipeline = $this->loadPipeline($response->getExecutionId());
    $this->assertSame(PipelineStatus::Completed->value, $pipeline->getStatus(), $this->jobTrail($pipeline));

    $this->assertTallies([
      'job insert' => 4,
      'job idle>pending' => 4,
      'job pending>running' => 4,
      'job running>completed' => 4,
      'job total' => 16,
      // Created with the StateGraph context, then saved once with its jobs
      // and the tool plan; started; finished.
      'pipeline insert' => 1,
      'pipeline pending>pending' => 1,
      'pipeline pending>running' => 1,
      'pipeline running>completed' => 1,
      'pipeline total' => 4,
      'workflow_snapshot insert' => 1,
      'workflow_snapshot total' => 1,
    ], 5, 0);

    $context = $pipeline->getExecutionContext();
    $this->assertSame(OrchestratorHelperInterface::STATEGRAPH, $context[StateGraphOrchestrator::CONTEXT_ORCHESTRATOR_TYPE] ?? NULL,
      'The orchestrator type is on the stored row.');
    $config = $context[StateGraphOrchestrator::CONTEXT_STATEGRAPH_CONFIG] ?? NULL;
    $this->assertIsArray($config, 'The stategraph config is on the stored row.');
    $this->assertSame('wp_orchestrate_thread', $config['threadId'] ?? NULL);
    $this->assertSame('memory', $config['checkpointerType'] ?? NULL);
    $this->assertNotNull($pipeline->getToolPlan(), 'The tool plan rides on the generation save.');
  }

  /**
   * Dying between a clone's save and its listing strands only dead rows.
   *
   * The clones a source's dispatch mints are saved one by one and listed on
   * the pipeline by one save after the dispatch. The refused pipeline save
   * here stands in for a process that dies in that window: the clone rows
   * are written, the pipeline row is not. Before #3592449 the window held at
   * most one clone (each clone was listed by a save of its own right after
   * it was written); grouped, it holds every clone of one dispatch. Both
   * windows end the same way, differing only in how many rows are stranded:
   * - the stranded clones are never listed, so they never appear in the
   *   job list the poll reads and are never scheduled — readiness and the
   *   engine's ready set walk only the listed jobs — so they never run;
   * - they hold an active, never-run status: idle, or pending where a
   *   later target of the same dispatch already promoted an earlier clone
   *   (the promotion is part of deciding whether the next target needs a
   *   clone, and was made the same way before). Both statuses are in
   *   `JobStatus::activeStatuses()`, nothing outside the listed jobs
   *   schedules either, and they carry no inputs;
   * - a round restore walks the history by `pipeline_id`, so it does see
   *   them. A clone minted over a loopback carries the round it opens, one
   *   past anything listed, and a restore would count that round as begun —
   *   the loop gets one round fewer, never one more. That is the single-clone
   *   window, and it is what a lone clone's two saves always had. A forward
   *   clone carries its source's round, so the grouped window here adds
   *   nothing a restore would read;
   * - the run ends failed, not stuck running: the failure path reloads the
   *   pipeline and records the refusal. (A process that really dies leaves
   *   the run `running` either way; nothing re-enters a running StateGraph
   *   run on its own.)
   *
   * Covers spec-registry: SG-6 (the clones of one dispatch are listed by one
   * pipeline save; a crash before it strands only unlisted, never-run rows).
   *
   * @param int $refusedSave
   *   Which in-run pipeline save to refuse: 1 is body's loopback (one clone,
   *   fe), 2 is fe's re-run (two clones, gateway and body).
   * @param array<string, string> $strandedNodes
   *   The nodes whose clones the refused save would have listed, with the
   *   status each clone is stranded in.
   * @param array{listed: int, stranded: int} $expectedRounds
   *   The newest loop round among the listed and the stranded jobs.
   */
  #[DataProvider('cloneListingWindows')]
  public function testCloneListingWindowStrandsOnlyNeverRunRows(int $refusedSave, array $strandedNodes, array $expectedRounds): void {
    $workflow = $this->createAgentLoopWorkflow('wp_stategraph_window_' . $refusedSave);

    SaveLog::reset();
    SaveLog::refuseInRunPipelineSave($refusedSave);
    try {
      $this->launchAndWait($workflow);
    }
    catch (\Throwable) {
      // Whether the launcher reports or rethrows the failure is not what
      // this test is about; the stored rows are.
    }

    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline');
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('workflow_id', 'wp_stategraph_window_' . $refusedSave)->execute();
    $this->assertCount(1, $ids);
    $pipeline = $this->loadPipeline((string) reset($ids));
    $this->assertSame(PipelineStatus::Failed->value, $pipeline->getStatus(),
      'The run ends failed, not stuck running: ' . $this->jobTrail($pipeline));

    $listed = [];
    foreach ($pipeline->getJobs() as $job) {
      $listed[(string) $job->id()] = TRUE;
    }
    $jobStorage = $this->container->get('entity_type.manager')->getStorage('flowdrop_job');
    $jobStorage->resetCache();
    $byPipelineId = $jobStorage->loadByProperties(['pipeline_id' => $pipeline->id()]);

    $stranded = [];
    foreach ($byPipelineId as $id => $job) {
      $this->assertInstanceOf(FlowDropJobInterface::class, $job);
      if (isset($listed[(string) $id])) {
        continue;
      }
      $stranded[$job->getNodeId()] = $job->getStatus();
      $this->assertSame([], $job->getInputData(), 'A stranded clone never resolved inputs, so it never started.');
      $this->assertSame(1, $job->getMetadata()['loop_iteration'] ?? NULL, 'Stranded in the first re-entry.');
    }
    ksort($stranded);
    $this->assertSame($strandedNodes, $stranded,
      'Exactly the clones of the refused dispatch are stranded, in a status that never ran, and nothing else is unlisted.');

    // What a round restore would read: it walks the history by
    // `pipeline_id`, so it sees the stranded rows too. Compare the newest
    // round any stranded clone carries with what the listed jobs reached.
    $this->assertSame($expectedRounds, [
      'listed' => $this->newestRound($pipeline->getJobs()),
      'stranded' => $this->newestRound(array_values(array_filter(
        $byPipelineId,
        static fn($job, $id): bool => !isset($listed[(string) $id]),
        ARRAY_FILTER_USE_BOTH,
      ))),
    ]);
  }

  /**
   * The highest loop round stamped on any of the given jobs.
   *
   * @param array<mixed> $jobs
   *   Job entities.
   *
   * @return int
   *   The highest round; 0 when none is stamped.
   */
  private function newestRound(array $jobs): int {
    $newest = 0;
    foreach ($jobs as $job) {
      $this->assertInstanceOf(FlowDropJobInterface::class, $job);
      $stamp = $job->getMetadata()[LoopMap::JOB_METADATA_KEY] ?? [];
      $this->assertIsArray($stamp);
      foreach ($stamp as $round) {
        $this->assertIsInt($round);
        $newest = max($newest, $round);
      }
    }
    return $newest;
  }

  /**
   * The two clone-listing windows of the agent-loop fixture.
   *
   * @return array<string, array{int, array<string, string>, array{listed: int, stranded: int}}>
   *   Refused in-run pipeline save, the nodes it strands, and the newest
   *   loop round among the listed and the stranded jobs.
   */
  public static function cloneListingWindows(): array {
    return [
      // body's loopback re-enters fe: the clone carries the round it opens,
      // one past anything listed. A restore would count that round as begun —
      // the loop gets one round fewer, never one more. This window, and this
      // outcome, are what a single clone's two saves always had.
      'one clone (the pre-#3592449 window)' => [
        1,
        ['fe' => 'idle'],
        ['listed' => 0, 'stranded' => 1],
      ],
      // fe's re-run dispatches forward inside round 1: its clones carry the
      // round fe#2 already stamped, so a restore reads nothing new.
      'two clones (the grouped window)' => [
        2,
        ['body' => 'idle', 'gateway' => 'pending'],
        ['listed' => 1, 'stranded' => 1],
      ],
    ];
  }

  /**
   * The agent-loop fixture: ForEach-driven loop, gateway, two-node tail.
   *
   * @param string $id
   *   The workflow id.
   *
   * @return \Drupal\flowdrop_workflow\WorkflowDefinitionInterface
   *   The saved workflow.
   */
  private function createAgentLoopWorkflow(string $id): WorkflowDefinitionInterface {
    return $this->createStateGraphWorkflow($id, [
      $this->repeatNode('seed', 'item', 3),
      $this->forEachNode('fe'),
      $this->gatewayNode('gateway'),
      $this->loggerNode('body', 'tool call'),
      $this->loggerNode('answer', 'answer'),
      $this->loggerNode('reply', 'reply'),
    ], [
      $this->edge('seed', 'items', 'fe', 'items'),
      $this->edge('fe', 'has_more', 'gateway', 'value'),
      $this->edge('fe', 'current_item', 'body', 'message'),
      $this->edge('gateway', 'True', 'body', 'trigger'),
      $this->edge('body', 'message', 'fe', 'loop_back'),
      $this->edge('gateway', 'False', 'answer', 'trigger'),
      $this->edge('answer', 'message', 'reply', 'message'),
    ]);
  }

  /**
   * Four logger nodes in a chain.
   *
   * @return array<int, array<string, mixed>>
   *   The nodes.
   */
  private function linearNodes(): array {
    return [
      $this->loggerNode('first', 'one'),
      $this->loggerNode('second', 'two'),
      $this->loggerNode('third', 'three'),
      $this->loggerNode('fourth', 'four'),
    ];
  }

  /**
   * The edges joining linearNodes() into one chain.
   *
   * @return array<int, array<string, string>>
   *   The edges.
   */
  private function linearEdges(): array {
    return [
      $this->edge('first', 'message', 'second', 'message'),
      $this->edge('second', 'message', 'third', 'message'),
      $this->edge('third', 'message', 'fourth', 'message'),
    ];
  }

  /**
   * Runs the pipeline execution queue until it is empty.
   */
  private function drainPipelineQueue(): void {
    $queue = $this->container->get('queue')->get('flowdrop_runtime_pipeline_execution');
    $worker = $this->container->get('plugin.manager.queue_worker')
      ->createInstance('flowdrop_runtime_pipeline_execution');
    // Bounded: a budget pause re-queues, and a run that never ends must fail
    // this test rather than hang it.
    for ($i = 0; $i < 10; $i++) {
      $item = $queue->claimItem();
      if (!$item instanceof \stdClass) {
        break;
      }
      $worker->processItem($item->data);
      $queue->deleteItem($item);
    }
    $this->assertSame(0, $queue->numberOfItems(), 'The run must finish within the drained items.');
  }

  /**
   * Asserts the save tallies and the per-pass figures of the measured window.
   *
   * @param array<string, int> $expected
   *   Saves keyed by tally (see tallies()).
   * @param int $passes
   *   Scheduling passes across all pipelines in the window.
   * @param int $mostInRunPipelineSaves
   *   The most pipeline saves made while the pipeline was running (stored
   *   and written as `running`) within any one scheduling pass.
   */
  private function assertTallies(array $expected, int $passes, int $mostInRunPipelineSaves): void {
    $tallies = $this->tallies();
    $inRunPerPass = [];
    foreach (SaveLog::saves() as $save) {
      if ($save['type'] === 'flowdrop_pipeline' && !$save['new'] && $save['from'] === 'running' && $save['to'] === 'running') {
        $inRunPerPass[$save['pass']] = ($inRunPerPass[$save['pass']] ?? 0) + 1;
      }
    }
    $actual = [
      'passes' => array_sum(SaveLog::passes()),
      'most in-run pipeline saves in one pass' => $inRunPerPass === [] ? 0 : max($inRunPerPass),
    ];
    $summary = json_encode(['saves' => $tallies, 'per pass' => $actual], JSON_PRETTY_PRINT);
    ksort($expected);
    $this->assertSame($expected, $tallies, 'Save tallies: ' . $summary);
    $this->assertSame([
      'passes' => $passes,
      'most in-run pipeline saves in one pass' => $mostInRunPipelineSaves,
    ], $actual, 'Per-pass figures: ' . $summary);
  }

  /**
   * Groups the logged saves by entity type and status transition.
   *
   * @return array<string, int>
   *   Counts keyed `<short type> insert` or `<short type> <from>><to>`, the
   *   `flowdrop_` prefix dropped, plus a `<short type> total` per type.
   */
  private function tallies(): array {
    $tallies = [];
    foreach (SaveLog::saves() as $save) {
      $type = preg_replace('/^flowdrop_/', '', $save['type']);
      $key = $save['new']
        ? "$type insert"
        : sprintf('%s %s>%s', $type, $save['from'] ?? '-', $save['to'] ?? '-');
      $tallies[$key] = ($tallies[$key] ?? 0) + 1;
      $tallies["$type total"] = ($tallies["$type total"] ?? 0) + 1;
    }
    ksort($tallies);
    return $tallies;
  }

}
