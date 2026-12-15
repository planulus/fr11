<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\DTO\ExecutionEdge;
use Drupal\flowdrop\DTO\LoopMap;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_pipeline\Service\JobGenerationService;
use Drupal\flowdrop_runtime\Service\Orchestrator\Trait\JobSkippingTrait;
use Drupal\flowdrop_runtime\Service\Storage\DrupalJobStorage;
use Drupal\flowdrop_runtime\Service\Storage\JobStorageInterface;
use Drupal\flowdrop_write_pressure_test\SaveLog;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/**
 * Test the job generation service.
 *
 * @group flowdrop_pipeline
 */
#[Group('flowdrop_pipeline')]
#[RunTestsInSeparateProcesses]
class JobGenerationServiceTest extends KernelTestBase {

  use FlowDropKernelTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'options',
    'text',
    'flowdrop',
    'flowdrop_workflow',
    'flowdrop_orchestration',
    'flowdrop_runtime',
    'flowdrop_pipeline',
    'flowdrop_job',
    'flowdrop_node_type',
    'flowdrop_node_processor',
    'flowdrop_trigger',
  ];

  /**
   * The job generation service.
   *
   * @var \Drupal\flowdrop_pipeline\Service\JobGenerationService
   */
  protected $jobGenerationService;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('flowdrop_workflow');
    $this->installEntitySchema('flowdrop_workflow_snapshot');
    $this->installEntitySchema('flowdrop_pipeline');
    $this->installEntitySchema('flowdrop_job');
    $this->installEntitySchema('flowdrop_node_type');

    // The node type entity is now the authoritative source for a node's
    // executor plugin (slim storage no longer persists it on the node). Create
    // the types whose plugin identity drives filtering — Note (non-executable)
    // and Trigger — so the job generator can classify them post-strip.
    $nodeTypeStorage = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type');
    $nodeTypeStorage->create([
      'id' => 'note',
      'label' => 'Note',
      'enabled' => TRUE,
      'executor_plugin' => 'flowdrop_node_processor:note',
    ])->save();
    $nodeTypeStorage->create([
      'id' => 'trigger',
      'label' => 'Trigger',
      'enabled' => TRUE,
      'executor_plugin' => 'flowdrop_trigger:trigger',
    ])->save();
    // The AND-join primitive authors reach for when fanning in loop-body
    // branches, and so the node type most exposed to a mixed-round read.
    $nodeTypeStorage->create([
      'id' => 'merge',
      'label' => 'Merge',
      'enabled' => TRUE,
      'executor_plugin' => 'flowdrop_node_processor:merge',
    ])->save();

    $this->jobGenerationService = $this->container->get('flowdrop_pipeline.job_generation');
  }

  /**
   * Test job generation service is available.
   */
  public function testJobGenerationService(): void {
    $this->assertInstanceOf(JobGenerationService::class, $this->jobGenerationService);
  }

  /**
   * Test dependency graph building.
   */
  public function testDependencyGraph(): void {
    $nodes = [
      ['id' => 'node1'],
      ['id' => 'node2'],
      ['id' => 'node3'],
    ];

    $edges = [
      ['source' => 'node1', 'target' => 'node2'],
      ['source' => 'node2', 'target' => 'node3'],
    ];

    // Use reflection to test protected method.
    $reflection = new \ReflectionClass($this->jobGenerationService);
    $method = $reflection->getMethod('buildDependencyGraph');

    $dependency_graph = $method->invoke($this->jobGenerationService, $nodes, $edges);

    $expected = [
      'node1' => [],
      'node2' => ['node1'],
      'node3' => ['node2'],
    ];

    $this->assertEquals($expected, $dependency_graph);
  }

  /**
   * Test execution order calculation.
   */
  public function testExecutionOrder(): void {
    $dependency_graph = [
      'node1' => [],
      'node2' => ['node1'],
      'node3' => ['node2'],
      'node4' => ['node1'],
    ];

    // Use reflection to test protected method.
    $reflection = new \ReflectionClass($this->jobGenerationService);
    $method = $reflection->getMethod('calculateExecutionOrder');

    $execution_order = $method->invoke($this->jobGenerationService, $dependency_graph);
    $this->assertIsArray($execution_order);

    // node1 should be first (no dependencies)
    $this->assertEquals(0, $execution_order['node1']);

    // node2 and node4 should be after node1.
    $this->assertGreaterThan($execution_order['node1'], $execution_order['node2']);
    $this->assertGreaterThan($execution_order['node1'], $execution_order['node4']);

    // node3 should be after node2.
    $this->assertGreaterThan($execution_order['node2'], $execution_order['node3']);
  }

  /**
   * Two edges between one pair of nodes still give both nodes an order.
   *
   * The dependency graph holds one entry per edge, so B, wired to A twice,
   * lists A twice. The sort counts distinct upstream nodes: counting entries
   * left B, and C below it, without an order, so both fell back to priority
   * 10000+ and C sorted ahead of its own upstream B (#3592462). The graph and
   * the per-dependency priority bonus keep the per-edge count.
   */
  public function testExecutionOrderCountsDistinctUpstreamNodes(): void {
    $dependency_graph = [
      'A' => [],
      'B' => ['A', 'A'],
      'C' => ['B'],
      'D' => ['A'],
    ];

    $order = new \ReflectionMethod($this->jobGenerationService, 'calculateExecutionOrder');
    $execution_order = $order->invoke($this->jobGenerationService, $dependency_graph);
    $this->assertIsArray($execution_order);

    $this->assertEqualsCanonicalizing(['A', 'B', 'C', 'D'], array_keys($execution_order),
      'Every node gets an execution order.');
    $this->assertSame(0, $execution_order['A']);
    $this->assertGreaterThan($execution_order['A'], $execution_order['B']);
    $this->assertGreaterThan($execution_order['B'], $execution_order['C']);
    $this->assertGreaterThan($execution_order['A'], $execution_order['D']);

    $priority = new \ReflectionMethod($this->jobGenerationService, 'calculateJobPriority');
    $priorities = [];
    foreach (array_keys($dependency_graph) as $node_id) {
      $priorities[$node_id] = $priority->invoke($this->jobGenerationService, $node_id, $execution_order, $dependency_graph);
    }
    // A 0; B order 1 + two dependency entries; D order 2 + one; C order 3 +
    // one. Nothing falls back to the order-less 10000+.
    $this->assertSame(['A' => 0, 'B' => 20, 'C' => 35, 'D' => 25], $priorities);
    $this->assertGreaterThan($priorities['A'], $priorities['B']);
    $this->assertGreaterThan($priorities['B'], $priorities['C']);
  }

  /**
   * Jobs behind a double edge are listed in topological order.
   *
   * The same shape as testExecutionOrderCountsDistinctUpstreamNodes(), built
   * from real edges: A feeds two input ports of B, B feeds C, and A feeds D.
   * The pipeline's priority-sorted job list must put every job after its
   * upstream jobs (#3592462).
   */
  public function testDoubleEdgeJobsAreListedInTopologicalOrder(): void {
    $pipeline = $this->createMockPipeline($this->createDoubleEdgeChainWorkflow());
    $jobs = $this->container->get('flowdrop_pipeline.job_generation')->generateJobs($pipeline);

    $priorities = [];
    foreach ($this->jobsByNode($jobs) as $nodeId => $job) {
      $priorities[$nodeId] = $job->getPriority();
    }
    ksort($priorities);
    $this->assertSame(['a' => 0, 'b' => 20, 'c' => 35, 'd' => 25], $priorities,
      'Every job has a priority derived from its execution order.');

    $listed = array_map(static fn(FlowDropJobInterface $job): string => $job->getNodeId(), $pipeline->getJobs());
    $position = array_flip($listed);
    $this->assertLessThan($position['b'], $position['a']);
    $this->assertLessThan($position['c'], $position['b']);
    $this->assertLessThan($position['d'], $position['a']);
  }

  /**
   * Test ready jobs calculation.
   *
   * Covers spec-registry: ORC-9 (ready-job loop, priority-sorted).
   */
  public function testGetReadyJobs(): void {
    // Create a mock workflow.
    $workflow = $this->createMockWorkflow();

    // Create a pipeline.
    $pipeline = $this->createMockPipeline($workflow);

    // Generate jobs.
    $jobs = $this->jobGenerationService->generateJobs($pipeline);

    // Initially, only jobs with no dependencies should be ready.
    $ready_jobs = $this->jobGenerationService->getReadyJobs($pipeline);

    // Should have at least one ready job (the input node)
    $this->assertNotEmpty($ready_jobs);

    // Verify pipeline contains the jobs.
    $pipeline_jobs = $pipeline->getJobs();
    $this->assertNotEmpty($pipeline_jobs);
    $this->assertEquals(count($jobs), count($pipeline_jobs));

    // Ready jobs should be sorted by priority, ascending: a lower number runs
    // first.
    $priorities = array_map(fn($job) => $job->getPriority(), $ready_jobs);
    $sorted_priorities = $priorities;
    sort($sorted_priorities);
    $this->assertEquals($sorted_priorities, $priorities);

    // The IDLE→PENDING promotion is PERSISTED, not just returned: the engines
    // call this repeatedly and the next pass must see the new status, which is
    // also why a pending job stays in the returned set across passes.
    $job_storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_job');
    $ready_ids = array_map(fn($job) => (string) $job->id(), $ready_jobs);
    $job_storage->resetCache($ready_ids);
    foreach ($ready_ids as $id) {
      $reloaded = $job_storage->load($id);
      $this->assertInstanceOf(FlowDropJobInterface::class, $reloaded);
      $this->assertSame(
        JobStatus::Pending->value,
        $reloaded->getStatus(),
        'A dependency-met job is saved as pending, not merely returned as ready.',
      );
    }

    // A job whose dependencies are not met is left IDLE — untouched, not
    // promoted-and-filtered.
    $downstream_ids = array_values(array_diff(
      array_map(fn($job) => (string) $job->id(), $pipeline_jobs),
      $ready_ids,
    ));
    $this->assertNotEmpty($downstream_ids, 'The fixture must have at least one dependent job.');
    $job_storage->resetCache($downstream_ids);
    foreach ($downstream_ids as $id) {
      $reloaded = $job_storage->load($id);
      $this->assertInstanceOf(FlowDropJobInterface::class, $reloaded);
      $this->assertSame(
        JobStatus::Idle->value,
        $reloaded->getStatus(),
        'A job with unmet dependencies stays idle.',
      );
    }
  }

  /**
   * The job a pass promotes is returned from the list the pass read.
   *
   * Covers spec-registry: ORC-9, DATA-4 (the pending set is built from the one
   * job list the call read, never re-read from storage after the promotion
   * saves).
   *
   * Models #3592444: a StateGraph pass promoted a loop's last body job to
   * pending, and a concurrent admin page that had read the job while it was
   * idle wrote that copy into the persistent entity cache after the save's
   * invalidation. The pass re-read the pending set from storage, was served
   * the stale copy, returned nothing, and the engine stopped with the job
   * sitting ready.
   *
   * This test used to stage that late cache write and assert it landed on a
   * read-back, to prove the pass never made one. Since #3592449 jobs are not
   * persistently cached at all (`persistent_cache: FALSE`, pinned by
   * `RuntimeEntityCacheTest`), so the storage never consults the bin and the
   * race cannot be staged — do not re-add it. What remains pinned is the
   * contract itself: the promoted job is in the returned set, and the
   * promotion is persisted.
   */
  public function testPromotedJobIsReturnedFromTheListThePassRead(): void {
    $workflow = $this->createMockWorkflow();
    $pipeline = $this->createMockPipeline($workflow);
    $this->jobGenerationService->generateJobs($pipeline);

    // Run the first node so the second becomes ready on the next pass.
    $ready = $this->jobGenerationService->getReadyJobs($pipeline);
    $this->assertSame(['input1'], array_map(fn($job) => $job->getNodeId(), $ready));
    $ready[0]->markAsCompleted(['output' => 'done']);
    $ready[0]->save();

    $process = $this->jobsByNode(array_values($pipeline->getJobs()))['process1'];
    $this->assertSame(JobStatus::Idle->value, $process->getStatus());
    $processId = (string) $process->id();

    $ready = $this->jobGenerationService->getReadyJobs($pipeline);

    $this->assertSame(
      ['process1'],
      array_map(fn($job) => $job->getNodeId(), $ready),
      'The job promoted in this pass is in the returned set.',
    );
    $this->assertSame(JobStatus::Pending->value, $ready[0]->getStatus());

    // And the promotion was persisted, not merely returned.
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_job');
    $storage->resetCache([$processId]);
    $persisted = $storage->load($processId);
    $this->assertInstanceOf(FlowDropJobInterface::class, $persisted);
    $this->assertSame(JobStatus::Pending->value, $persisted->getStatus());
  }

  /**
   * Non-executable nodes (Note) produce no job; orphans still execute.
   *
   * Covers spec-registry: CMP-6 (NonExecutable out; edge-free node runs).
   */
  public function testNonExecutableNodeProducesNoJob(): void {
    $workflow = $this->createWorkflowWithNote();
    $pipeline = $this->createMockPipeline($workflow);

    $jobs = $this->jobGenerationService->generateJobs($pipeline);

    $nodeIds = array_map(fn($job) => $job->getNodeId(), $jobs);

    // The Note node is excluded even though an edge points at it: intent on
    // the processor beats graph topology.
    $this->assertNotContains('note1', $nodeIds);
    // Its upstream node and the disconnected ordinary node both execute —
    // orphans are legitimately executable, only the marker interface skips.
    $this->assertContains('start1', $nodeIds);
    $this->assertContains('orphan1', $nodeIds);
    $this->assertCount(2, $jobs);
  }

  /**
   * Every trigger node produces a job, whichever one the run names.
   *
   * Job generation no longer drops triggers by name (ORC-8, withdrawn): the
   * trigger that did not fire has nothing on its `event` input and skips
   * itself when it runs (CFG-21). `trigger_node_id` is provenance only.
   *
   * Covers spec-registry: CFG-21
   * Covers spec-registry: ORC-8
   */
  public function testEveryTriggerProducesJob(): void {
    $workflow = $this->createWorkflowWithTwoTriggers();
    $pipeline = $this->createMockPipeline($workflow, ['trigger_node_id' => 'trigger_a']);

    $jobs = $this->jobGenerationService->generateJobs($pipeline);
    $nodeIds = array_map(fn($job) => $job->getNodeId(), $jobs);

    $this->assertContains('trigger_a', $nodeIds);
    $this->assertContains('trigger_b', $nodeIds);
    $this->assertContains('downstream', $nodeIds);
  }

  /**
   * Each job is saved once, created after its upstream with depends_on set.
   *
   * A job's dependencies are entity references to its upstream jobs, so they
   * can only be set once those jobs have ids. Generation creates the upstream
   * jobs first and writes every job exactly once, dependencies included,
   * instead of inserting all jobs and then writing each one with an upstream
   * a second time (#3592449). The fixture lists its nodes downstream-first,
   * so creation order and node order differ: a diamond (top feeds left and
   * right, both feed join) with join listed first and top third, two edges
   * from top into left, and a note wired into join that produces no job.
   *
   * What the pipeline lists, what generation returns, and the dependencies
   * themselves must not notice: the job list and the returned array stay in
   * node order, and each stored job depends on exactly its upstream jobs.
   */
  public function testJobsAreSavedOnceWithTheirDependencies(): void {
    $this->enableModules(['flowdrop_write_pressure_test']);
    $pipeline = $this->createMockPipeline($this->createDiamondWorkflowListedDownstreamFirst());

    SaveLog::reset();
    $jobs = $this->container->get('flowdrop_pipeline.job_generation')->generateJobs($pipeline);

    $jobSaves = array_values(array_filter(
      SaveLog::saves(),
      static fn(array $save): bool => $save['type'] === 'flowdrop_job',
    ));
    $this->assertSame(array_fill(0, 4, TRUE), array_column($jobSaves, 'new'),
      'Four jobs, four inserts, and no job written a second time.');

    $nodeOrder = ['join', 'right', 'top', 'left'];
    $this->assertSame($nodeOrder, array_map(static fn(FlowDropJobInterface $job): string => $job->getNodeId(), $jobs),
      'Generation returns the jobs in node order.');
    $byId = [];
    foreach ($jobs as $job) {
      $byId[(string) $job->id()] = $job->getNodeId();
    }
    $this->assertSame($nodeOrder, array_map(static fn(string $id): ?string => $byId[$id] ?? NULL, $pipeline->getJobIds()),
      'The pipeline lists the jobs in node order.');

    // Read back from storage: the dependencies are what the single save
    // wrote, not what is still set on the entity in memory.
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_job');
    $storage->resetCache();
    $expected = [
      'join' => ['left', 'right'],
      'right' => ['top'],
      'top' => [],
      'left' => ['top'],
    ];
    foreach ($this->jobsByNode($jobs) as $nodeId => $job) {
      $stored = $storage->load((string) $job->id());
      $this->assertInstanceOf(FlowDropJobInterface::class, $stored);
      $upstream = array_values($stored->getDependentJobs());
      $this->assertSame($expected[$nodeId], array_map(static fn(FlowDropJobInterface $dependency): string => $dependency->getNodeId(), $upstream),
        "Job for $nodeId depends on exactly its upstream jobs.");
      foreach ($upstream as $dependency) {
        $this->assertLessThan((int) $stored->id(), (int) $dependency->id(),
          "The upstream job of $nodeId existed before it was created.");
      }
    }
  }

  /**
   * A routed failure activates its handler and suppresses the success path.
   *
   * Models the Phase 3 routing contract: a node marked FAILED + `error_routed`
   * satisfies an incoming error edge (the handler becomes ready) but never
   * satisfies a normal data edge (the success successor is not ready, and is
   * skipped at run finalisation).
   *
   * Covers spec-registry: ERR-10 (a routed failure satisfies only error edges;
   * success-path successors starve)
   */
  public function testErrorEdgeRoutesFailureToHandler(): void {
    $workflow = $this->createWorkflowWithErrorEdge();
    $pipeline = $this->createMockPipeline($workflow);

    $jobs = $this->jobGenerationService->generateJobs($pipeline);
    $byNode = [];
    foreach ($jobs as $job) {
      $byNode[$job->getNodeId()] = $job;
    }
    $this->assertArrayHasKey('boom', $byNode);
    $this->assertArrayHasKey('handler', $byNode);
    $this->assertArrayHasKey('next', $byNode);

    // Before the failure: only the source node is ready; neither the error
    // handler nor the success successor are.
    $initiallyReady = array_map(
      fn($job) => $job->getNodeId(),
      $this->jobGenerationService->getReadyJobs($pipeline)
    );
    $this->assertContains('boom', $initiallyReady);
    $this->assertNotContains('handler', $initiallyReady);
    $this->assertNotContains('next', $initiallyReady);

    // Route boom's failure: FAILED + error_routed, error payload on output.
    $boom = $byNode['boom'];
    $metadata = $boom->getMetadata();
    $metadata['error_routed'] = TRUE;
    $boom->setMetadata($metadata);
    $boom->setOutputData(['error' => ['message' => 'boom failed', 'node_id' => 'boom']]);
    $boom->markAsFailed('boom failed');
    $boom->save();

    // After routing: the error handler is ready; the success successor is not.
    $readyAfter = array_map(
      fn($job) => $job->getNodeId(),
      $this->jobGenerationService->getReadyJobs($pipeline)
    );
    $this->assertContains('handler', $readyAfter, 'Error handler must become ready once the source routes its failure.');
    $this->assertNotContains('next', $readyAfter, 'A FAILED source must not satisfy a normal data edge.');

    // The success successor is never readied, so it stays IDLE — exactly the
    // status the orchestrator's run-finalisation sweep (JobSkippingTrait::
    // markRemainingJobsAsSkipped) marks SKIPPED. Proving it is still IDLE here
    // (not stuck PENDING, which would wedge the run in PAUSE) substantiates the
    // "skipped at run finalisation" half of this contract without standing up a
    // full orchestrator run.
    $idleNodeIds = array_map(
      fn($job) => $job->getNodeId(),
      $pipeline->getJobsByStatus(JobStatus::Idle->value)
    );
    $this->assertContains('next', $idleNodeIds, 'The orphaned success successor must remain IDLE so finalisation skips it.');
    $this->assertNotContains('handler', $idleNodeIds, 'The readied handler must have left IDLE.');
  }

  /**
   * A FAILED source without the error_routed flag does not feed an error edge.
   *
   * Guards the opt-in contract: an ordinary (unrouted) failure must not
   * activate a handler — only a deliberately routed failure does. A pure
   * error handler (no other incoming edges) whose source has not failed-and-
   * routed is simply not ready.
   *
   * Covers spec-registry: ERR-10 (a pure error handler needs a routed failure)
   */
  public function testUnroutedFailureDoesNotActivateHandler(): void {
    $workflow = $this->createWorkflowWithErrorEdge();
    $pipeline = $this->createMockPipeline($workflow);

    $jobs = $this->jobGenerationService->generateJobs($pipeline);
    $byNode = [];
    foreach ($jobs as $job) {
      $byNode[$job->getNodeId()] = $job;
    }

    // Mark boom FAILED but WITHOUT the error_routed flag.
    $byNode['boom']->markAsFailed('boom failed');
    $byNode['boom']->save();

    $ready = array_map(
      fn($job) => $job->getNodeId(),
      $this->jobGenerationService->getReadyJobs($pipeline)
    );
    $this->assertNotContains('handler', $ready, 'An unrouted failure must not activate the error handler.');
  }

  /**
   * Error edges are evaluated before the trigger rule, and OR with it.
   *
   * A node reachable from BOTH a success path and an error path runs on
   * whichever fires first. Ordering matters because the trigger rule is
   * exclusive ("if a job has trigger inputs, ONLY triggers control
   * execution"): checked first, it would veto every routed failure reaching a
   * node that also has a trigger input, and the handler would starve. Checking
   * the error edges first means the routed failure activates the handler while
   * the trigger source has not even run — and the fall-through keeps the
   * success path working when nothing failed.
   *
   * Covers spec-registry: ERR-10 (error edges are evaluated before
   * trigger/data edges)
   */
  public function testErrorEdgeIsEvaluatedBeforeTheTriggerRule(): void {
    // First run: the error path fires, the trigger source never completes.
    $pipeline = $this->createMockPipeline($this->createWorkflowWithErrorAndTriggerEdge());
    $byNode = $this->jobsByNode($this->jobGenerationService->generateJobs($pipeline));

    $this->routeFailure($byNode['boom']);

    $ready = $this->readyNodeIds($pipeline);
    $this->assertContains('handler', $ready,
      'A routed failure must activate the handler even though its trigger source never ran.');

    // Second run, same topology: nothing fails, the trigger source completes.
    // The fall-through past the error rule must leave the success path intact.
    $pipeline2 = $this->createMockPipeline($this->createWorkflowWithErrorAndTriggerEdge());
    $byNode2 = $this->jobsByNode($this->jobGenerationService->generateJobs($pipeline2));

    $this->assertNotContains('handler', $this->readyNodeIds($pipeline2),
      'With neither path fired the handler must wait.');

    $byNode2['gate']->markAsCompleted(['result' => 'go']);
    $byNode2['gate']->save();

    $this->assertContains('handler', $this->readyNodeIds($pipeline2),
      'An unsatisfied error edge must fall through to the trigger rule, not veto it.');
  }

  /**
   * Round-0 jobs are stamped, so inside-the-loop is decidable at round 0.
   *
   * Before loop extent existed, only re-dispatched clones carried loop
   * metadata, so an unstamped job meant "outside the loop" and "inside it, at
   * round 0" at the same time. Every job now carries the `loops` key — empty
   * for a node in no loop — and the map is snapshotted onto the pipeline so a
   * mid-run edit cannot redraw a running loop's body.
   */
  public function testRoundZeroJobsAreStampedWithTheirLoopMembership(): void {
    $pipeline = $this->createMockPipeline($this->createWorkflowWithLoop());
    $byNode = $this->jobsByNode($this->jobGenerationService->generateJobs($pipeline));

    foreach (['head', 'body', 'tail'] as $inside) {
      $this->assertSame(
        ['head' => 0],
        $byNode[$inside]->getMetadataValue(LoopMap::JOB_METADATA_KEY),
        "Node '{$inside}' is inside the loop and must be stamped at round 0.",
      );
    }

    foreach (['start', 'exit'] as $outside) {
      $this->assertSame(
        [],
        $byNode[$outside]->getMetadataValue(LoopMap::JOB_METADATA_KEY),
        "Node '{$outside}' is outside the loop; the key is present and empty, not absent.",
      );
    }

    $snapshot = LoopMap::fromArray(
      $pipeline->getExecutionContext()[LoopMap::CONTEXT_KEY] ?? NULL
    );
    $this->assertSame(['head'], $snapshot->loopIds());
    $this->assertSame(['body', 'head', 'tail'], $snapshot->bodyOf('head'));
  }

  /**
   * Two incoming error edges OR: the first routed failure is enough.
   *
   * Error edges mirror trigger OR-semantics — a handler wired to several
   * fallible nodes activates on the first failure routed to it, and must not
   * wait for the others (which may never fail, or never run).
   *
   * Covers spec-registry: ERR-10 (error edges OR, like trigger edges)
   */
  public function testTwoErrorEdgesUseOrSemantics(): void {
    $pipeline = $this->createMockPipeline($this->createWorkflowWithTwoErrorSources());
    $byNode = $this->jobsByNode($this->jobGenerationService->generateJobs($pipeline));

    $this->assertNotContains('handler', $this->readyNodeIds($pipeline));

    // Only one of the two sources routes its failure.
    $this->routeFailure($byNode['boom_a']);

    $this->assertContains('handler', $this->readyNodeIds($pipeline),
      'One routed failure must be enough; error edges do not AND.');
  }

  /**
   * A stale routed failure cannot satisfy an error edge.
   *
   * Loop iterations produce several jobs per node. A routed failure gates the
   * error path only while it is its node's newest job: once a newer iteration
   * is in flight, the previous iteration's verdict is stale and must not fire
   * the handler again — the same staleness rule trigger and branch gating use.
   *
   * Covers spec-registry: ERR-10 (staleness applies to error edges)
   */
  public function testStaleRoutedFailureDoesNotSatisfyTheErrorEdge(): void {
    $pipeline = $this->createMockPipeline($this->createWorkflowWithErrorEdge());
    $byNode = $this->jobsByNode($this->jobGenerationService->generateJobs($pipeline));

    $this->routeFailure($byNode['boom']);

    // A newer job for the same node — the next loop iteration — supersedes the
    // routed failure before the handler is ever readied.
    $newerAttempt = $byNode['boom']->createDuplicate();
    $newerAttempt->markAsStarted();
    $newerAttempt->save();
    $this->assertGreaterThan(
      (int) $byNode['boom']->id(),
      (int) $newerAttempt->id(),
      'The duplicate must be the newer job for the node.',
    );
    $pipeline->addJob($newerAttempt);
    $pipeline->save();

    $this->assertNotContains('handler', $this->readyNodeIds($pipeline),
      'A superseded routed failure must not activate the error handler.');
  }

  /**
   * A tool edge never gates readiness: the consumer runs with no dependency.
   *
   * A tool node is excluded from job generation (it executes inline via the
   * tool invoker), so it can NEVER appear in the completed map. If its edge
   * gated readiness the consumer would wait forever. Both drop points are
   * exercised here: buildDependencyGraph() records no dependency (so the
   * consumer's `dependent_jobs` list is empty and the cycle check has nothing
   * to trip on) and areJobDependenciesMet() `continue`s past the tool edge.
   *
   * The reserved target port is `-input-tool` (ReservedName::PORT_TOOL).
   *
   * Covers spec-registry: DATA-5 (tool edges never gate readiness).
   */
  public function testToolEdgeDoesNotGateConsumerReadiness(): void {
    $pipeline = $this->createMockPipeline($this->createWorkflowWithToolEdge());

    $jobs = $this->jobGenerationService->generateJobs($pipeline);
    $byNode = $this->jobsByNode($jobs);

    // The tool node is not a job; only the consumer is.
    $this->assertArrayNotHasKey('tool_node', $byNode);
    $this->assertArrayHasKey('consumer', $byNode);
    $this->assertCount(1, $jobs);

    // No dependency was recorded for the tool edge.
    $this->assertSame([], $byNode['consumer']->getDependentJobs());

    // And the consumer is ready on the very first generation pass, with
    // nothing having completed.
    $this->assertContains('consumer', $this->readyNodeIds($pipeline),
      'A consumer whose only incoming edge is a tool edge must be ready immediately.');
  }

  /**
   * A newer job for a LOOP-FREE source does not make its data edge stale.
   *
   * Staleness on a data edge is now bounded by shared-loop membership, not by
   * "a newer job for this node exists". `boom` and `next` are in no loop, so
   * their stamps share nothing: whatever second job appears for `boom` — a
   * retry, a re-dispatch — its completed job is the only value that will ever
   * exist for that node, and gating it would hang `next` on a round that cannot
   * arrive. That is the deadlock the barrier's shared-loop bound exists to
   * avoid, and this fixture is where it would show up first.
   *
   * The branch half is asserted alongside it: a branch-emitting source
   * superseded by a newer job still stops activating its edge, on the older
   * newest-job rule, which the round comparison sits beside rather than
   * replaces.
   *
   * Covers spec-registry: SG-19, BR-6 (an empty shared-loop intersection is
   * never gated; branch decisions stay gated by the newest-job rule).
   */
  public function testStalenessDoesNotGateAnOrdinaryDataEdge(): void {
    $pipeline = $this->createMockPipeline($this->createWorkflowWithErrorEdge());
    $byNode = $this->jobsByNode($this->jobGenerationService->generateJobs($pipeline));

    // The source completes an ordinary (non-branch) output.
    $byNode['boom']->markAsCompleted(['output' => 'iteration one']);
    $byNode['boom']->save();

    // A newer job for the same node is now in flight — the next iteration.
    $newer = $byNode['boom']->createDuplicate();
    $newer->markAsStarted();
    $newer->save();
    $this->assertGreaterThan((int) $byNode['boom']->id(), (int) $newer->id());
    $pipeline->addJob($newer);
    $pipeline->save();

    $this->assertContains('next', $this->readyNodeIds($pipeline),
      'A data edge from a source in no shared loop stays satisfied: there is '
      . 'no later round for the consumer to wait for.');

    // The paired branch case: with `active_branches` emitted, the very same
    // superseded job no longer activates the edge.
    $this->assertFalse(
      $this->invokeIsEdgeBranchActive(
        'gw.1',
        'True',
        ['active_branches' => 'True'],
        [['name' => 'True', 'value' => TRUE]],
        newestJobId: 2,
      ),
      'A branch-emitting source superseded by a newer job must not activate.',
    );
    $this->assertTrue(
      $this->invokeIsEdgeBranchActive(
        'gw.1',
        'True',
        ['active_branches' => 'True'],
        [['name' => 'True', 'value' => TRUE]],
      ),
      'The same decision activates while it is still the newest job.',
    );
  }

  /**
   * A Merge inside a loop is not satisfied by a round-behind source.
   *
   * The headline defect. `assembler` is a Merge in the loop body with two
   * re-executing in-loop inputs, `draft` from `writer` and `citations` from
   * `fact_check`. StateGraph mints jobs on dispatch, not from a plan for the
   * round, so the round-1 wavefront crosses the body one node at a time:
   * `writer` lands its round-1 job and mints `assembler`'s, while `fact_check`
   * is still working. Before the barrier, `citations` was filled from
   * `fact_check`'s round-0 job — still the newest COMPLETED job for that node —
   * and the Merge ran on one round-1 value and one round-0 value.
   *
   * Merge is the exposed shape precisely because it does wait for all N ports:
   * the AND across ports is real, but each port was filled by the newest
   * completed job for its source with no regard for which round produced it.
   *
   * Covers spec-registry: SG-19, BR-6, DATA-4 (a round-behind source on a
   * shared loop no longer satisfies a data edge).
   */
  public function testRoundBehindSourceDoesNotSatisfyMergePortInsideLoop(): void {
    $pipeline = $this->createMockPipeline($this->createWorkflowWithMergeInsideLoop());
    $byNode = $this->jobsByNode($this->jobGenerationService->generateJobs($pipeline));

    // The loop's extent is what bounds the whole rule, so pin it first: a
    // fixture that accidentally put `load_corpus` inside the loop would make
    // the ungated assertion below vacuous.
    $this->assertSame(['planner'], LoopMap::fromArray(
      $pipeline->getExecutionContext()[LoopMap::CONTEXT_KEY] ?? NULL
    )->loopIds());
    $this->assertSame(
      ['assembler', 'fact_check', 'planner', 'writer'],
      LoopMap::fromArray($pipeline->getExecutionContext()[LoopMap::CONTEXT_KEY] ?? NULL)->bodyOf('planner'),
    );

    // Round 0 completes for every source, in and out of the loop.
    $this->completeAtRound($byNode['load_corpus'], [], ['output' => 'corpus']);
    $this->completeAtRound($byNode['writer'], ['planner' => 0], ['output' => 'draft 0']);
    $this->completeAtRound($byNode['fact_check'], ['planner' => 0], ['output' => 'citations 0']);

    // Round 1 opens. `writer` has caught up; `fact_check` has not, so its
    // newest COMPLETED job is still the round-0 one.
    $this->stampRound($byNode['assembler'], ['planner' => 1]);
    $this->completeClone($pipeline, $byNode['writer'], ['planner' => 1], ['output' => 'draft 1']);

    $this->assertNotContains('assembler', $this->readyNodeIds($pipeline),
      'A round-0 source must not fill a round-1 Merge port: the Merge would '
      . 'run on one round-1 value and one round-0 value.');

    // `fact_check` catches up — and only then is the Merge satisfied.
    $this->completeClone($pipeline, $byNode['fact_check'], ['planner' => 1], ['output' => 'citations 1']);

    $this->assertContains('assembler', $this->readyNodeIds($pipeline),
      'Once every in-loop source has landed its own round, the Merge runs.');
  }

  /**
   * An out-of-loop source keeps satisfying an in-loop consumer.
   *
   * The arm the whole rule rests on. `load_corpus` sits outside the loop: it
   * runs once and will never mint a round-1 job, so its round-0 completion IS
   * the current value forever. Gate it and `assembler` waits for a round that
   * cannot arrive — which is the deadlock the original rule avoided by never
   * gating delivery at all. Bounding the barrier by shared-loop membership is
   * what lets delivery be gated without reintroducing it.
   *
   * Covers spec-registry: SG-19, BR-6 (an empty shared-loop intersection is
   * never gated).
   */
  public function testAnOutOfLoopSourceStillSatisfiesAnInLoopConsumer(): void {
    $pipeline = $this->createMockPipeline($this->createWorkflowWithMergeInsideLoop());
    $byNode = $this->jobsByNode($this->jobGenerationService->generateJobs($pipeline));

    // The out-of-loop source completes ONCE, at the start of the run, and is
    // never stamped with a round because it is in no loop.
    $this->completeAtRound($byNode['load_corpus'], [], ['output' => 'corpus']);
    $this->assertSame([], $byNode['load_corpus']->getMetadataValue(LoopMap::JOB_METADATA_KEY),
      'The fixture only means anything if load_corpus is genuinely outside the loop.');

    // Both in-loop sources reach round 1 alongside the consumer.
    $this->stampRound($byNode['assembler'], ['planner' => 1]);
    $this->completeAtRound($byNode['writer'], ['planner' => 1], ['output' => 'draft 1']);
    $this->completeAtRound($byNode['fact_check'], ['planner' => 1], ['output' => 'citations 1']);

    $this->assertContains('assembler', $this->readyNodeIds($pipeline),
      'A source outside every loop the consumer is in has no later round to '
      . 'wait for and must never be gated.');
  }

  /**
   * A round-behind trigger no longer fires an in-loop consumer.
   *
   * The newest-job rule that already guards this arm only asks whether a NEWER
   * job for the source node exists. Inside a loop that is the rarer half of the
   * problem: far more often the consumer's round-1 job has been minted — the
   * wavefront reached it — while the trigger source has simply not been
   * re-dispatched yet, so its round-0 completion is still its newest job and
   * fires the consumer on the PREVIOUS round's routing decision.
   *
   * `worker`'s data edge from `router` is topology only: DATA-4 makes readiness
   * OR-over-triggers for any job with a trigger edge, so the assertions below
   * can only be moved by the trigger arm.
   *
   * Covers spec-registry: SG-19, BR-6 (a round-behind source no longer
   * satisfies a trigger edge), DATA-4 (trigger exclusivity is unchanged).
   */
  public function testRoundBehindTriggerDoesNotFireAnInLoopConsumer(): void {
    $pipeline = $this->createMockPipeline($this->createWorkflowWithTriggerInsideLoop());
    $byNode = $this->jobsByNode($this->jobGenerationService->generateJobs($pipeline));

    // Pin the extent first: a fixture that put `router` outside the loop would
    // make this vacuous, since an empty intersection is never gated.
    $snapshot = LoopMap::fromArray($pipeline->getExecutionContext()[LoopMap::CONTEXT_KEY] ?? NULL);
    $this->assertSame(['planner'], $snapshot->loopIds());
    $this->assertSame(['planner', 'router', 'worker'], $snapshot->bodyOf('planner'));

    // Round 0: the in-loop trigger source completes. The out-of-loop one never
    // does, so the OR over triggers rests entirely on `router`.
    $this->completeAtRound($byNode['router'], ['planner' => 0], ['output' => 'route 0']);

    // Round 1 opens on the consumer while `router` has not been re-dispatched:
    // its round-0 job is still that node's newest, so the newest-job rule sees
    // nothing wrong and only the round comparison can gate this.
    $this->stampRound($byNode['worker'], ['planner' => 1]);

    $this->assertNotContains('worker', $this->readyNodeIds($pipeline),
      'A round-0 trigger must not fire a round-1 consumer: the consumer would '
      . 'run on the previous round\'s routing decision.');

    // `router` catches up, and the very same edge fires.
    $this->completeClone($pipeline, $byNode['router'], ['planner' => 1], ['output' => 'route 1']);

    $this->assertContains('worker', $this->readyNodeIds($pipeline),
      'Once the trigger source has landed its own round, the consumer fires.');
  }

  /**
   * An out-of-loop trigger keeps firing an in-loop consumer.
   *
   * The anti-deadlock arm, on triggers. `beacon` runs once and will never mint
   * a round-1 job, so its decision is the current one forever; gate it and
   * `worker` waits for a round that cannot arrive. The in-loop trigger from
   * `router` is left a round behind at the same time, so this also pins that
   * the OR across trigger edges still fires from the ungated source alone.
   *
   * Covers spec-registry: SG-19, BR-6 (an empty shared-loop intersection is
   * never gated, on trigger edges too).
   */
  public function testAnOutOfLoopTriggerStillFiresAnInLoopConsumer(): void {
    $pipeline = $this->createMockPipeline($this->createWorkflowWithTriggerInsideLoop());
    $byNode = $this->jobsByNode($this->jobGenerationService->generateJobs($pipeline));

    $this->assertSame([], $byNode['beacon']->getMetadataValue(LoopMap::JOB_METADATA_KEY),
      'The fixture only means anything if beacon is genuinely outside the loop.');

    // The in-loop trigger is a round behind — gated. The out-of-loop one is
    // not, and must carry the OR on its own.
    $this->completeAtRound($byNode['router'], ['planner' => 0], ['output' => 'route 0']);
    $this->completeAtRound($byNode['beacon'], [], ['output' => 'go']);
    $this->stampRound($byNode['worker'], ['planner' => 1]);

    $this->assertContains('worker', $this->readyNodeIds($pipeline),
      'A trigger source outside every loop the consumer is in has no later '
      . 'round to wait for and must never be gated.');
  }

  /**
   * A gated consumer is SKIPPED at the end of the run, never FAILED.
   *
   * The half of this change that produces no error and is therefore the half an
   * author only notices as "the node stopped appearing in results". Gating a
   * trigger adds no new failure mode and needs no liveness test: an unfired
   * trigger already means "this node was not meant to run", so the consumer
   * stays IDLE and the orchestrators' run-finalisation sweep
   * (JobSkippingTrait::markRemainingJobsAsSkipped) collects it — the same path
   * an untaken branch has always used. Terminating by construction, which is
   * why the fail-and-route verdict is reserved for data ports.
   *
   * Asserted by driving the real sweep rather than by inspecting statuses, so
   * that a future verdict change on this arm has to break this test.
   *
   * Covers spec-registry: BR-7 (a node that was not meant to run is skipped,
   * not failed), SG-19, BR-6.
   */
  public function testGatedConsumerIsSkippedNotFailed(): void {
    $pipeline = $this->createMockPipeline($this->createWorkflowWithTriggerInsideLoop());
    $byNode = $this->jobsByNode($this->jobGenerationService->generateJobs($pipeline));

    $this->completeAtRound($byNode['router'], ['planner' => 0], ['output' => 'route 0']);
    $this->stampRound($byNode['worker'], ['planner' => 1]);

    $this->assertNotContains('worker', $this->readyNodeIds($pipeline));

    // Nothing failed, and the consumer did not get stuck in PENDING — a PENDING
    // job would wedge the run rather than be swept.
    $this->assertSame([], $pipeline->getJobsByStatus(JobStatus::Failed->value),
      'Gating a trigger must not fail anything: no verdict is reached here.');
    $this->assertContains('worker', array_map(
      fn($job) => $job->getNodeId(),
      $pipeline->getJobsByStatus(JobStatus::Idle->value),
    ), 'The gated consumer must remain IDLE so run finalisation sweeps it.');

    // The sweep the orchestrators run when a pipeline finishes.
    $this->sweepRemainingJobs($pipeline);

    $skipped = array_map(
      fn($job) => $job->getNodeId(),
      $pipeline->getJobsByStatus(JobStatus::Skipped->value),
    );
    $this->assertContains('worker', $skipped,
      'A consumer whose only trigger was a round behind ends the run SKIPPED.');
    $this->assertSame([], $pipeline->getJobsByStatus(JobStatus::Failed->value),
      'And still not FAILED — the fail-and-route verdict is data edges only.');
  }

  /**
   * A round-behind routed failure no longer activates an in-loop handler.
   *
   * Error edges have the same missing half as triggers. A failure routed in
   * round 0 stays its node's newest job for as long as the round-1 wavefront
   * has not re-dispatched it, so the newest-job rule lets it re-activate a
   * handler in a round where nothing has failed yet.
   *
   * Covers spec-registry: ERR-10, SG-19, BR-6 (a round-behind routed failure no
   * longer satisfies an error edge).
   */
  public function testRoundBehindRoutedFailureDoesNotActivateAnInLoopHandler(): void {
    $pipeline = $this->createMockPipeline($this->createWorkflowWithErrorEdgeInsideLoop());
    $byNode = $this->jobsByNode($this->jobGenerationService->generateJobs($pipeline));

    $snapshot = LoopMap::fromArray($pipeline->getExecutionContext()[LoopMap::CONTEXT_KEY] ?? NULL);
    $this->assertSame(['planner'], $snapshot->loopIds());
    $this->assertSame(['handler', 'planner', 'router'], $snapshot->bodyOf('planner'));

    // Round 0: the in-loop source fails and routes. Its stamp is the round-0
    // one job generation already wrote.
    $this->routeFailure($byNode['router']);
    $this->assertSame(['planner' => 0], $byNode['router']->getMetadataValue(LoopMap::JOB_METADATA_KEY));

    // Round 1 opens on the handler, with `router` not yet re-dispatched.
    $this->stampRound($byNode['handler'], ['planner' => 1]);

    $this->assertNotContains('handler', $this->readyNodeIds($pipeline),
      'A round-0 routed failure must not activate a round-1 handler.');

    // The source fails again in its own round, and the handler activates.
    $clone = $byNode['router']->createDuplicate();
    $this->stampRound($clone, ['planner' => 1]);
    $this->routeFailure($clone);
    $this->assertGreaterThan((int) $byNode['router']->id(), (int) $clone->id());
    $pipeline->addJob($clone);
    $pipeline->save();

    $this->assertContains('handler', $this->readyNodeIds($pipeline),
      'A failure routed in the handler\'s own round activates it.');
  }

  /**
   * An out-of-loop routed failure keeps activating an in-loop handler.
   *
   * The anti-deadlock arm, on error edges. `beacon` fails once, outside every
   * loop the handler is in; there is no later round in which it could fail
   * again, so gating it would starve the handler for the rest of the run.
   *
   * Covers spec-registry: ERR-10, SG-19, BR-6 (an empty shared-loop
   * intersection is never gated, on error edges too).
   */
  public function testAnOutOfLoopRoutedFailureStillActivatesAnInLoopHandler(): void {
    $pipeline = $this->createMockPipeline($this->createWorkflowWithErrorEdgeInsideLoop());
    $byNode = $this->jobsByNode($this->jobGenerationService->generateJobs($pipeline));

    $this->assertSame([], $byNode['beacon']->getMetadataValue(LoopMap::JOB_METADATA_KEY),
      'The fixture only means anything if beacon is genuinely outside the loop.');

    $this->routeFailure($byNode['beacon']);
    $this->stampRound($byNode['handler'], ['planner' => 1]);

    $this->assertContains('handler', $this->readyNodeIds($pipeline),
      'An error source outside every loop the handler is in has no later round '
      . 'to fail in and must never be gated.');
  }

  /**
   * An unfillable data port fails the consumer, and its error edge catches it.
   *
   * Clause 2, and the case the whole clause exists for. `planner` heads the
   * loop AND is the gateway inside it: in round 1 it takes only `write`, so
   * nothing re-dispatches `fact_check` and the `citations` port has no
   * round-1 producer left. Clause 1 has already stopped `fact_check`'s round-0
   * completion filling it, so without a termination clause `assembler` would
   * wait until the run's budget pause and report a vague paused_reason.
   *
   * The verdict is FAILED + `error_routed`, reached through the orchestrator's
   * own routing rather than a copy of it, so the failure is catchable by an
   * error edge exactly like any other node failure — which is the entire
   * reason the verdict is routed instead of taken in the scheduler. `rescue`
   * is wired to `assembler`'s error port and must activate.
   *
   * Covers spec-registry: SG-20, BR-6 (Clause 2 terminates a gate that can no
   * longer be satisfied), BR-7 (a node that WAS meant to run and cannot,
   * fails), ERR-10 (a routed failure satisfies an error edge).
   */
  public function testUnfillablePortFailsTheConsumerAndItsErrorEdgeCatchesIt(): void {
    $pipeline = $this->createMockPipeline($this->createWorkflowWithGatewayInsideLoop());
    $byNode = $this->jobsByNode($this->jobGenerationService->generateJobs($pipeline));

    // Pin the extent: `rescue` and `load_corpus` must be OUTSIDE the loop or
    // the assertions below stop meaning what they say.
    $snapshot = LoopMap::fromArray($pipeline->getExecutionContext()[LoopMap::CONTEXT_KEY] ?? NULL);
    $this->assertSame(['planner'], $snapshot->loopIds());
    $this->assertSame(['assembler', 'auditor', 'fact_check', 'planner', 'writer'], $snapshot->bodyOf('planner'));

    $this->completeAtRound($byNode['load_corpus'], [], ['output' => 'corpus']);
    $this->completeAtRound($byNode['planner'], ['planner' => 0], ['active_branches' => ['write', 'verify']]);
    $this->completeAtRound($byNode['writer'], ['planner' => 0], ['output' => 'draft 0']);
    $this->completeAtRound($byNode['fact_check'], ['planner' => 0], ['output' => 'citations 0']);

    // Round 1: the gateway routes away from `verify`, so `fact_check` is never
    // re-dispatched and nothing upstream of it is live any more.
    $this->stampRound($byNode['assembler'], ['planner' => 1]);
    $this->completeClone($pipeline, $byNode['planner'], ['planner' => 1], ['active_branches' => ['write']]);
    $this->completeClone($pipeline, $byNode['writer'], ['planner' => 1], ['output' => 'draft 1']);

    $this->assertNotContains('assembler', $this->readyNodeIds($pipeline),
      'Clause 1 still gates the round-0 citations value.');

    $verdicts = $this->jobGenerationService->getUnsatisfiableJobs($pipeline);
    $this->assertCount(1, $verdicts, 'Exactly the one consumer whose port died.');
    $this->assertSame('assembler', $verdicts[0]['job']->getNodeId());
    $this->assertSame(
      "port 'citations' cannot be satisfied in round 1 — its only in-loop "
      . "source 'fact_check' was skipped by gateway 'planner'",
      $verdicts[0]['reason'],
      'The message names the port, the round, the source and the gateway.',
    );

    // The orchestrator's own routing, not a reimplementation of it.
    $this->assertSame(1, $this->failUnsatisfiableJobs($pipeline));

    $failed = $this->jobsByNode(array_values($pipeline->getJobsByStatus(JobStatus::Failed->value)));
    $this->assertArrayHasKey('assembler', $failed);
    $this->assertTrue($failed['assembler']->getMetadata()['error_routed'] ?? FALSE,
      'The verdict is a HANDLED failure: the author wired an error edge for it.');

    $this->assertContains('rescue', $this->readyNodeIds($pipeline),
      'An unfillable port must be catchable by an error edge exactly as any '
      . 'other node failure is — that is why the verdict is routed.');
  }

  /**
   * An abandoned idle round-0 job does not hold the barrier open.
   *
   * B7.2, and the detail that decides whether Clause 2 terminates at all. The
   * liveness test asks whether any job still idle, pending or running can
   * reach the source. `auditor` is an in-loop ancestor of `fact_check` on a
   * gateway branch the run never took, so the job minted for it at generation
   * sits IDLE at round 0 for the rest of the run. Counted as live it satisfies
   * "something can still reach the source" forever and the barrier hangs —
   * reintroducing precisely what Clause 2 exists to prevent. Restricting the
   * liveness set to jobs that are not themselves a round behind the consumer
   * is what removes it.
   *
   * Covers spec-registry: SG-20, BR-6 (the liveness set excludes round-behind
   * jobs).
   */
  public function testAbandonedIdleRoundZeroJobDoesNotHoldTheBarrierOpen(): void {
    $pipeline = $this->createMockPipeline($this->createWorkflowWithGatewayInsideLoop());
    $byNode = $this->jobsByNode($this->jobGenerationService->generateJobs($pipeline));

    $this->assertContains('auditor', LoopMap::fromArray(
      $pipeline->getExecutionContext()[LoopMap::CONTEXT_KEY] ?? NULL
    )->ancestorsOf('fact_check'), 'The abandoned arm must be in the liveness set at all.');

    $this->completeAtRound($byNode['load_corpus'], [], ['output' => 'corpus']);
    $this->completeAtRound($byNode['planner'], ['planner' => 0], ['active_branches' => ['write', 'verify']]);
    $this->completeAtRound($byNode['writer'], ['planner' => 0], ['output' => 'draft 0']);
    $this->completeAtRound($byNode['fact_check'], ['planner' => 0], ['output' => 'citations 0']);

    // `auditor` was never dispatched: its generation-time job is still IDLE,
    // stamped round 0, and never will run.
    $this->assertSame(JobStatus::Idle->value, $byNode['auditor']->getStatus());
    $this->assertSame(['planner' => 0], $byNode['auditor']->getMetadataValue(LoopMap::JOB_METADATA_KEY));

    $this->stampRound($byNode['assembler'], ['planner' => 1]);
    $this->completeClone($pipeline, $byNode['planner'], ['planner' => 1], ['active_branches' => ['write']]);
    $this->completeClone($pipeline, $byNode['writer'], ['planner' => 1], ['output' => 'draft 1']);

    $verdicts = $this->jobGenerationService->getUnsatisfiableJobs($pipeline);
    $this->assertCount(1, $verdicts,
      'An idle job from an OLDER round must not count as something that can '
      . 'still produce this round\'s value, or the barrier never terminates.');
    $this->assertSame('assembler', $verdicts[0]['job']->getNodeId());
    $this->assertStringContainsString("port 'citations' cannot be satisfied in round 1", $verdicts[0]['reason']);
  }

  /**
   * A live loop head holds the barrier open across a re-entry.
   *
   * The case that must not regress into a premature failure, and the reason
   * the liveness set is the source's ancestors rather than the source alone.
   * The head is an ancestor of every node in its own body, so while the head's
   * round-1 job is still running the whole body is still on its way — no job
   * for `fact_check` exists yet simply because the wavefront has not reached
   * it. Failing here would break every loop with a Merge in it.
   *
   * Covers spec-registry: SG-20, BR-6 (a live ancestor holds the gate open).
   */
  public function testLiveLoopHeadHoldsTheBarrierOpen(): void {
    $pipeline = $this->createMockPipeline($this->createWorkflowWithGatewayInsideLoop());
    $byNode = $this->jobsByNode($this->jobGenerationService->generateJobs($pipeline));

    $this->completeAtRound($byNode['load_corpus'], [], ['output' => 'corpus']);
    $this->completeAtRound($byNode['planner'], ['planner' => 0], ['active_branches' => ['write', 'verify']]);
    $this->completeAtRound($byNode['writer'], ['planner' => 0], ['output' => 'draft 0']);
    $this->completeAtRound($byNode['fact_check'], ['planner' => 0], ['output' => 'citations 0']);

    // Round 1 has just re-entered the head. Nothing in the body has been
    // re-dispatched yet, so on the source alone the port looks dead.
    $this->stampRound($byNode['assembler'], ['planner' => 1]);
    $head = $byNode['planner']->createDuplicate();
    $this->stampRound($head, ['planner' => 1]);
    $head->markAsStarted();
    $head->save();
    $pipeline->addJob($head);
    $pipeline->save();

    $this->assertSame([], $this->jobGenerationService->getUnsatisfiableJobs($pipeline),
      'A running loop head is an ancestor of everything in its body: the '
      . 'round-1 value for every in-loop source is still on its way.');
  }

  /**
   * An out-of-loop ancestor still on its way holds the barrier open.
   *
   * B5's trap, asserted from the consuming end. `load_corpus` sits outside the
   * loop and feeds the in-loop `fact_check`; while it is still running,
   * `fact_check`'s round-1 job cannot complete, but nothing INSIDE the loop is
   * live to say so. An ancestor set restricted to loop-body nodes would not
   * contain `load_corpus`, the liveness test would report "nothing can reach
   * it", and `assembler` would fail while its input was still on the way. The
   * keys of the stored sets are bounded; the sets themselves are not, and this
   * is why.
   *
   * Covers spec-registry: SG-17 (ancestor sets are unrestricted over the
   * forward graph), SG-20, BR-6.
   */
  public function testOutOfLoopAncestorStillOnItsWayHoldsTheBarrierOpen(): void {
    $pipeline = $this->createMockPipeline($this->createWorkflowWithGatewayInsideLoop());
    $byNode = $this->jobsByNode($this->jobGenerationService->generateJobs($pipeline));

    $snapshot = LoopMap::fromArray($pipeline->getExecutionContext()[LoopMap::CONTEXT_KEY] ?? NULL);
    $this->assertContains('load_corpus', $snapshot->ancestorsOf('fact_check'),
      'The fixture only means anything if the stored set reaches outside the loop.');
    $this->assertSame([], $byNode['load_corpus']->getMetadataValue(LoopMap::JOB_METADATA_KEY),
      'And only if load_corpus is genuinely outside it.');

    // Round 0 ran; round 1 has opened and the gateway took BOTH branches, so
    // `fact_check` is meant to run again — it is waiting on the slow
    // out-of-loop input, which is still going.
    $this->completeAtRound($byNode['planner'], ['planner' => 0], ['active_branches' => ['write', 'verify']]);
    $this->completeAtRound($byNode['writer'], ['planner' => 0], ['output' => 'draft 0']);
    $this->completeAtRound($byNode['fact_check'], ['planner' => 0], ['output' => 'citations 0']);
    $byNode['load_corpus']->markAsStarted();
    $byNode['load_corpus']->save();

    $this->stampRound($byNode['assembler'], ['planner' => 1]);
    $this->completeClone($pipeline, $byNode['planner'], ['planner' => 1], ['active_branches' => ['write', 'verify']]);
    $this->completeClone($pipeline, $byNode['writer'], ['planner' => 1], ['output' => 'draft 1']);

    $this->assertSame([], $this->jobGenerationService->getUnsatisfiableJobs($pipeline),
      'A running out-of-loop ancestor of an in-loop source must hold the gate '
      . 'open: the round-1 value is still on its way.');
  }

  /**
   * A gated trigger consumer is never reported unsatisfiable.
   *
   * Clause 2's verdict is data edges only, and this is the assertion that stops
   * it leaking onto the trigger plane. A trigger that never fires means the
   * node was not meant to run, which already terminates through the end-of-run
   * skip sweep (see testGatedConsumerIsSkippedNotFailed); adding a failure
   * verdict there would turn "did not run" into "blew up".
   *
   * Covers spec-registry: BR-7 (fail vs skip), SG-20, BR-6, DATA-4.
   */
  public function testGatedTriggerConsumerIsNeverReportedUnsatisfiable(): void {
    $pipeline = $this->createMockPipeline($this->createWorkflowWithTriggerInsideLoop());
    $byNode = $this->jobsByNode($this->jobGenerationService->generateJobs($pipeline));

    $this->completeAtRound($byNode['router'], ['planner' => 0], ['output' => 'route 0']);
    $this->stampRound($byNode['worker'], ['planner' => 1]);

    $this->assertNotContains('worker', $this->readyNodeIds($pipeline));
    $this->assertSame([], $this->jobGenerationService->getUnsatisfiableJobs($pipeline),
      'Clause 2 must not reach the trigger plane: an unfired trigger is a '
      . 'skip, not a failure.');
  }

  /**
   * Runs the orchestrators' Clause-2 verdict over a pipeline.
   *
   * Reaches the real orchestrator service rather than reimplementing the
   * routing, so this exercises exactly the code StateGraph runs — the point of
   * routing the verdict through flowdrop_runtime instead of copying six lines
   * of it into the scheduler.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline.
   *
   * @return int
   *   How many jobs were failed.
   */
  protected function failUnsatisfiableJobs($pipeline): int {
    $orchestrator = $this->container->get('flowdrop_runtime.synchronous_pipeline_orchestrator');
    $method = new \ReflectionMethod($orchestrator, 'failUnsatisfiableJobs');

    $count = $method->invoke($orchestrator, $pipeline, 'test-execution');
    $this->assertIsInt($count);

    return $count;
  }

  /**
   * Creates a loop whose head is also the gateway that routes inside it.
   *
   * `planner` heads the loop and emits `active_branches`, so a round in which
   * it takes only `write` never re-dispatches `fact_check`. `assembler` is a
   * Merge joining `writer` (port `draft`) and `fact_check` (port `citations`)
   * and closes the cycle. `load_corpus` sits OUTSIDE the loop and feeds
   * `fact_check` — the out-of-loop ancestor of an in-loop source that B5's
   * trap is about. `rescue` hangs off `assembler`'s error port, also outside
   * the loop, so the routed verdict has somewhere to go.
   *
   * `auditor` is the abandoned arm. It sits on the gateway's third branch and
   * lands on the SAME `fact_check` input port as the `verify` branch, so it is
   * an in-loop ancestor of `fact_check` whose generation-time job is never
   * dispatched and stays IDLE at round 0 for the whole run — the stale-live
   * job B7.2 is about.
   *
   * @return \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow
   *   The saved workflow entity.
   */
  protected function createWorkflowWithGatewayInsideLoop() {
    $workflow_storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow');

    $node = fn(string $id, string $nodeTypeId = 'process', array $config = []) => [
      'id' => $id,
      'type' => 'universalNode',
      'position' => ['x' => 0, 'y' => 0],
      'data' => [
        'label' => ucfirst($id),
        'config' => $config,
        'metadata' => ['node_type_id' => $nodeTypeId, 'name' => ucfirst($id), 'inputs' => [], 'outputs' => []],
      ],
    ];
    $edge = fn(string $id, string $source, string $sourcePort, string $target, string $targetPort) => [
      'id' => $id,
      'source' => $source,
      'sourceHandle' => $source . '-output-' . $sourcePort,
      'target' => $target,
      'targetHandle' => $target . '-input-' . $targetPort,
    ];

    /** @var \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow $workflow */
    $workflow = $workflow_storage->create([
      'id' => 'test_workflow_gateway_loop_' . uniqid(),
      'label' => 'Test Workflow With A Gateway Inside A Loop',
      'nodes' => [
        $node('load_corpus'),
        $node('planner', 'process', [
          ReservedName::BRANCHES => [
            ['name' => 'write', 'value' => 'write'],
            ['name' => 'verify', 'value' => 'verify'],
            ['name' => 'audit', 'value' => 'audit'],
          ],
        ]),
        $node('writer'),
        $node('auditor'),
        $node('fact_check'),
        $node('assembler', 'merge'),
        $node('rescue'),
      ],
      'edges' => [
        $edge('e_write', 'planner', 'write', 'writer', 'input'),
        $edge('e_verify', 'planner', 'verify', 'fact_check', 'input'),
        $edge('e_audit', 'planner', 'audit', 'auditor', 'input'),
        $edge('e_audited', 'auditor', 'output', 'fact_check', 'input'),
        $edge('e_corpus', 'load_corpus', 'output', 'fact_check', 'corpus'),
        $edge('e_draft', 'writer', 'output', 'assembler', 'draft'),
        $edge('e_citations', 'fact_check', 'output', 'assembler', 'citations'),
        $edge('e_loop', 'assembler', 'output', 'planner', 'loop_back'),
        $edge('e_rescue', 'assembler', 'error', 'rescue', 'input'),
      ],
    ]);

    $workflow->save();
    return $workflow;
  }

  /**
   * Runs the orchestrators' end-of-run skip sweep over a pipeline.
   *
   * The sweep is a trait on the orchestrator base, in flowdrop_runtime, and the
   * job storage it needs is a private service. Both are reached directly rather
   * than reimplemented, so this exercises the same code an orchestrator does.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The finished pipeline.
   */
  protected function sweepRemainingJobs($pipeline): void {
    $storage = new DrupalJobStorage(
      $this->container->get('entity_type.manager'),
      $this->jobGenerationService,
    );
    $logger = $this->container->get('logger.factory')->get('flowdrop_pipeline');

    $sweeper = new class($storage, $logger) {
      use JobSkippingTrait;

      /**
       * Constructs the sweeper with the two collaborators the trait needs.
       *
       * @param \Drupal\flowdrop_runtime\Service\Storage\JobStorageInterface $jobStorage
       *   The job storage the sweep saves through.
       * @param \Psr\Log\LoggerInterface $logger
       *   The logger the sweep reports its count to.
       */
      public function __construct(
        protected JobStorageInterface $jobStorage,
        protected LoggerInterface $logger,
      ) {}

      /**
       * Runs the sweep over a pipeline.
       *
       * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
       *   The finished pipeline.
       */
      public function sweep(FlowDropPipelineRuntimeInterface $pipeline): void {
        $this->markRemainingJobsAsSkipped($pipeline);
      }

      /**
       * {@inheritdoc}
       */
      protected function getJobSkippingLogger(): LoggerInterface {
        return $this->logger;
      }

      /**
       * {@inheritdoc}
       */
      protected function getJobSkippingStorage(): JobStorageInterface {
        return $this->jobStorage;
      }

    };

    $sweeper->sweep($pipeline);
  }

  /**
   * Creates a loop whose body holds a trigger-driven consumer.
   *
   * `planner` heads the loop; `router` is the in-loop trigger source and
   * `worker` the consumer, closing the cycle back into `planner`. `beacon`
   * sits outside the loop and triggers `worker` too — the case that must stay
   * ungated. Both trigger edges land on the reserved `trigger` port — that name
   * is what classifies an edge as a trigger at all, and trigger edges OR
   * regardless of port. `worker`'s data edge from `router` is there only to
   * place it in the body: with a trigger edge present, DATA-4 ignores data
   * ports entirely.
   *
   * @return \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow
   *   The saved workflow entity.
   */
  protected function createWorkflowWithTriggerInsideLoop() {
    return $this->createLoopWorkflow('trigger_loop', 'worker', [
      [
        'id' => 'e_trigger_in',
        'source' => 'router',
        'sourceHandle' => 'router-output-output',
        'target' => 'worker',
        'targetHandle' => 'worker-input-trigger',
      ],
      [
        'id' => 'e_trigger_out',
        'source' => 'beacon',
        'sourceHandle' => 'beacon-output-output',
        'target' => 'worker',
        'targetHandle' => 'worker-input-trigger',
      ],
      [
        'id' => 'e_chain',
        'source' => 'router',
        'sourceHandle' => 'router-output-output',
        'target' => 'worker',
        'targetHandle' => 'worker-input-input',
      ],
    ]);
  }

  /**
   * Creates a loop whose body holds a pure error handler.
   *
   * Same shape as the trigger fixture, except `handler` is wired to the `error`
   * ports of the in-loop `router` and the out-of-loop `beacon` and has no data
   * or trigger edge at all — so its readiness is settled entirely by the error
   * arm.
   *
   * @return \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow
   *   The saved workflow entity.
   */
  protected function createWorkflowWithErrorEdgeInsideLoop() {
    return $this->createLoopWorkflow('error_loop', 'handler', [
      [
        'id' => 'e_error_in',
        'source' => 'router',
        'sourceHandle' => 'router-output-error',
        'target' => 'handler',
        'targetHandle' => 'handler-input-input',
      ],
      [
        'id' => 'e_error_out',
        'source' => 'beacon',
        'sourceHandle' => 'beacon-output-error',
        'target' => 'handler',
        'targetHandle' => 'handler-input-fallback',
      ],
    ]);
  }

  /**
   * Builds `beacon -> planner -> router -> $consumer -> planner` plus edges.
   *
   * The loopback from the consumer back into `planner` is what makes `planner`
   * a loop head and puts `router` and the consumer in its body; `beacon` feeds
   * the head from outside and is therefore not in it.
   *
   * @param string $idPrefix
   *   A prefix for the generated workflow id.
   * @param string $consumer
   *   The node id of the in-loop consumer under test.
   * @param array<int, array<string, string>> $extraEdges
   *   The edges that wire the consumer to its sources.
   *
   * @return \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow
   *   The saved workflow entity.
   */
  protected function createLoopWorkflow(string $idPrefix, string $consumer, array $extraEdges) {
    $workflow_storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow');

    $node = fn(string $id) => [
      'id' => $id,
      'type' => 'universalNode',
      'position' => ['x' => 0, 'y' => 0],
      'data' => [
        'label' => ucfirst($id),
        'metadata' => ['node_type_id' => 'process', 'name' => 'Process', 'inputs' => [], 'outputs' => []],
      ],
    ];
    $edge = fn(string $id, string $source, string $target, string $targetPort) => [
      'id' => $id,
      'source' => $source,
      'sourceHandle' => $source . '-output-output',
      'target' => $target,
      'targetHandle' => $target . '-input-' . $targetPort,
    ];

    /** @var \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow $workflow */
    $workflow = $workflow_storage->create([
      'id' => 'test_workflow_' . $idPrefix . '_' . uniqid(),
      'label' => 'Test Workflow With A Gated Edge Inside A Loop',
      'nodes' => [
        $node('beacon'),
        $node('planner'),
        $node('router'),
        $node($consumer),
      ],
      'edges' => array_merge([
        $edge('e_kick', 'beacon', 'planner', 'input'),
        $edge('e_router', 'planner', 'router', 'input'),
      ], $extraEdges, [
        $edge('e_loop', $consumer, 'planner', 'loop_back'),
      ]),
    ]);

    $workflow->save();
    return $workflow;
  }

  /**
   * Marks a job completed, stamped with the loop rounds it ran for.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job to complete.
   * @param array<string, int> $stamp
   *   The `loops` stamp: loop id => round, empty for a node in no loop.
   * @param array<string, mixed> $output
   *   The output payload.
   */
  protected function completeAtRound(FlowDropJobInterface $job, array $stamp, array $output): void {
    $this->stampRound($job, $stamp);
    $job->markAsCompleted($output);
    $job->save();
  }

  /**
   * Mints the next round's completed job for a node, as re-dispatch would.
   *
   * A loop clone is a new job entity for the same node with a higher id, so it
   * becomes that node's newest completed job — which is exactly why the round
   * comparison is needed on top of the newest-job rule.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline to attach the clone to.
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The previous round's job for the node.
   * @param array<string, int> $stamp
   *   The clone's `loops` stamp.
   * @param array<string, mixed> $output
   *   The output payload.
   */
  protected function completeClone($pipeline, FlowDropJobInterface $job, array $stamp, array $output): void {
    $clone = $job->createDuplicate();
    $this->completeAtRound($clone, $stamp, $output);
    $this->assertGreaterThan((int) $job->id(), (int) $clone->id(),
      'The clone must be the newer job for the node.');
    $pipeline->addJob($clone);
    $pipeline->save();
  }

  /**
   * Overwrites a job's loop-round stamp.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job to stamp.
   * @param array<string, int> $stamp
   *   The `loops` stamp: loop id => round.
   */
  protected function stampRound(FlowDropJobInterface $job, array $stamp): void {
    $metadata = $job->getMetadata();
    $metadata[LoopMap::JOB_METADATA_KEY] = $stamp;
    $job->setMetadata($metadata);
    $job->save();
  }

  /**
   * Creates a loop whose body holds a Merge fed from inside and outside it.
   *
   * `planner` heads the loop; `writer` and `fact_check` are the two in-loop
   * arms; `assembler` is a Merge joining them and closes the cycle back into
   * `planner`. `load_corpus` sits outside the loop and feeds a third Merge
   * port — the case that must stay ungated.
   *
   * @return \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow
   *   The saved workflow entity.
   */
  protected function createWorkflowWithMergeInsideLoop() {
    $workflow_storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow');

    $node = fn(string $id, string $nodeTypeId = 'process') => [
      'id' => $id,
      'type' => 'universalNode',
      'position' => ['x' => 0, 'y' => 0],
      'data' => [
        'label' => ucfirst($id),
        'metadata' => ['node_type_id' => $nodeTypeId, 'name' => ucfirst($id), 'inputs' => [], 'outputs' => []],
      ],
    ];
    $edge = fn(string $id, string $source, string $target, string $targetPort) => [
      'id' => $id,
      'source' => $source,
      'sourceHandle' => $source . '-output-output',
      'target' => $target,
      'targetHandle' => $target . '-input-' . $targetPort,
    ];

    /** @var \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow $workflow */
    $workflow = $workflow_storage->create([
      'id' => 'test_workflow_merge_loop_' . uniqid(),
      'label' => 'Test Workflow With A Merge Inside A Loop',
      'nodes' => [
        $node('load_corpus'),
        $node('planner'),
        $node('writer'),
        $node('fact_check'),
        $node('assembler', 'merge'),
      ],
      'edges' => [
        $edge('e_writer', 'planner', 'writer', 'input'),
        $edge('e_fact_check', 'planner', 'fact_check', 'input'),
        $edge('e_draft', 'writer', 'assembler', 'draft'),
        $edge('e_citations', 'fact_check', 'assembler', 'citations'),
        $edge('e_corpus', 'load_corpus', 'assembler', 'corpus'),
        $edge('e_loop', 'assembler', 'planner', 'loop_back'),
      ],
    ]);

    $workflow->save();
    return $workflow;
  }

  /**
   * A cross-iteration stale data read with an unreadable stamp warns.
   *
   * Same non-branch data edge as testStalenessDoesNotGateAnOrdinaryDataEdge()
   * (`boom` and `next`), but this time the CONSUMER carries the OLDER
   * `is_loop_iteration` + `loop_iteration` metadata, as
   * StateGraphOrchestrator::createLoopIterationJob() sets on a re-executing
   * node — AND the `loops` stamp `generateJobs()` wrote is removed from both
   * jobs, simulating BR-6 case (2): a pipeline whose jobs predate the stamp.
   *
   * This is what the logging is now FOR. Where both jobs carry readable
   * `loops` stamps that share a loop, the barrier gates the edge and the log
   * never fires. Where both are readable and share NO loop (case 3, SG-19's
   * anti-deadlock arm) the log fires at `debug`, not `warning` — see
   * testCrossIterationOutOfLoopSourceReadIsLoggedAtDebugNotWarning(). This
   * test pins case (2): an UNREADABLE stamp still warns, because it is a
   * genuine gap, not an intentional one. The per-node `loop_iteration`
   * counter still spots the stale read, and it is still delivered — the log
   * is the observability floor beneath the barrier, not a second gate.
   *
   * Covers spec-registry: BR-6 (observability floor for the staleness the
   * barrier does not reach; severity split by case).
   */
  public function testCrossIterationDataReadIsLoggedButNotGated(): void {
    $pipeline = $this->createMockPipeline($this->createWorkflowWithErrorEdge());
    $byNode = $this->jobsByNode($this->jobGenerationService->generateJobs($pipeline));

    // The source completes for loop iteration 0 (its first execution), with
    // its `loops` stamp removed — a pre-stamp job.
    $boom = $byNode['boom'];
    $boomMetadata = $boom->getMetadata();
    $boomMetadata['is_loop_iteration'] = TRUE;
    $boomMetadata['loop_iteration'] = 0;
    unset($boomMetadata[LoopMap::JOB_METADATA_KEY]);
    $boom->setMetadata($boomMetadata);
    $boom->markAsCompleted(['output' => 'iteration zero']);
    $boom->save();

    // The consumer is itself a loop-iteration clone at iteration 1 — one
    // iteration ahead of the source job that will satisfy its data edge —
    // also with its `loops` stamp removed.
    $next = $byNode['next'];
    $nextMetadata = $next->getMetadata();
    $nextMetadata['is_loop_iteration'] = TRUE;
    $nextMetadata['loop_iteration'] = 1;
    unset($nextMetadata[LoopMap::JOB_METADATA_KEY]);
    $next->setMetadata($nextMetadata);
    $next->save();

    $records = $this->captureLogs();

    $ready = array_map(
      fn($job) => $job->getNodeId(),
      $this->jobGenerationService->getReadyJobs($pipeline),
    );

    // No gating: the consumer is promoted exactly as BR-6 requires for an
    // ordinary (non-branch) data edge, stale source or not.
    $this->assertContains('next', $ready,
      'Staleness the round barrier cannot see is logged, not gated — the '
      . 'stamp cannot be read, so there is no round to compare.');

    // But the stale read was logged, once, naming both jobs and iterations.
    $warnings = array_filter(
      iterator_to_array($records),
      static fn(array $record): bool => is_string($record['message'] ?? NULL)
        && str_contains($record['message'], 'Cross-iteration data read'),
    );
    $this->assertCount(1, $warnings, 'Exactly one cross-iteration warning must be logged.');
    $warning = reset($warnings);
    $this->assertIsArray($warning);
    $this->assertSame(RfcLogLevel::WARNING, $warning['level']);
    $this->assertIsString($warning['message']);
    $this->assertStringContainsString('BR-6 case 2', $warning['message'],
      'An unreadable stamp is named as case 2 — the only case an unreadable stamp can mean at this call site.');
    $context = $warning['context'];
    $this->assertIsArray($context);
    $this->assertEquals($next->id(), $context['@job_id']);
    $this->assertSame('next', $context['@node']);
    $this->assertSame(1, $context['@consumer_iteration']);
    $this->assertSame('boom', $context['@source_node']);
    $this->assertEquals($boom->id(), $context['@source_job_id']);
    $this->assertSame(0, $context['@source_iteration']);

    // Re-evaluating readiness again must not log a second warning for the
    // same (job, source job) pair — the in-request memo suppresses repeats.
    $this->jobGenerationService->getReadyJobs($pipeline);
    $warningsAfterSecondPass = array_filter(
      iterator_to_array($records),
      static fn(array $record): bool => is_string($record['message'] ?? NULL)
        && str_contains($record['message'], 'Cross-iteration data read'),
    );
    $this->assertCount(1, $warningsAfterSecondPass, 'The memo must suppress a repeat warning for the same job+source pair.');
  }

  /**
   * BR-6 case (3) — an out-of-loop source read cross-iteration logs `debug`.
   *
   * Same fixture and metadata shape as
   * testCrossIterationDataReadIsLoggedButNotGated(), except the `loops` stamp
   * `generateJobs()` wrote is left INTACT on both jobs. `boom` and `next`
   * share no loop (the workflow has none), so both stamps read as the empty
   * array: readable, and the intersection is empty. That is SG-19's
   * anti-deadlock arm — the source will never produce a newer round, so
   * delivering the value it already has is the intended behaviour, not an
   * anomaly an author needs to act on. The edge must still be delivered
   * (BR-6 does not gate it), but the log line must be `debug`, never
   * `warning`.
   *
   * Covers spec-registry: BR-6 (severity split: case 3 is not case 1 or 2).
   */
  public function testCrossIterationOutOfLoopSourceReadIsLoggedAtDebugNotWarning(): void {
    $pipeline = $this->createMockPipeline($this->createWorkflowWithErrorEdge());
    $byNode = $this->jobsByNode($this->jobGenerationService->generateJobs($pipeline));

    // The source completes for loop iteration 0 (its first execution). Its
    // `loops` stamp is whatever generateJobs() wrote — readable, empty,
    // since this workflow has no loop.
    $boom = $byNode['boom'];
    $boomMetadata = $boom->getMetadata();
    $boomMetadata['is_loop_iteration'] = TRUE;
    $boomMetadata['loop_iteration'] = 0;
    $boom->setMetadata($boomMetadata);
    $boom->markAsCompleted(['output' => 'iteration zero']);
    $boom->save();

    // The consumer is itself a loop-iteration clone at iteration 1, also
    // with its generateJobs()-written `loops` stamp left intact.
    $next = $byNode['next'];
    $nextMetadata = $next->getMetadata();
    $nextMetadata['is_loop_iteration'] = TRUE;
    $nextMetadata['loop_iteration'] = 1;
    $next->setMetadata($nextMetadata);
    $next->save();

    $this->assertSame([], $boom->getMetadataValue(LoopMap::JOB_METADATA_KEY),
      'Precondition: a non-loop workflow stamps every job with the empty (readable) array.');
    $this->assertSame([], $next->getMetadataValue(LoopMap::JOB_METADATA_KEY),
      'Precondition: both stamps readable, so the intersection test is meaningful.');

    $records = $this->captureLogs();

    $ready = array_map(
      fn($job) => $job->getNodeId(),
      $this->jobGenerationService->getReadyJobs($pipeline),
    );

    $this->assertContains('next', $ready,
      'An out-of-loop source keeps satisfying the edge — SG-19\'s anti-deadlock arm.');

    $crossIterationRecords = array_filter(
      iterator_to_array($records),
      static fn(array $record): bool => is_string($record['message'] ?? NULL)
        && str_contains($record['message'], 'Cross-iteration data read'),
    );
    $this->assertCount(1, $crossIterationRecords, 'Exactly one cross-iteration line must be logged.');
    $record = reset($crossIterationRecords);
    $this->assertIsArray($record);
    $this->assertSame(RfcLogLevel::DEBUG, $record['level'],
      'The anti-deadlock arm (case 3) is intended behaviour — debug, not warning.');
    $this->assertIsString($record['message']);
    $this->assertStringContainsString('BR-6 case 3', $record['message']);
    $this->assertStringContainsString('SG-19', $record['message']);

    // No warning-level line at all for this pair.
    $warnings = array_filter(
      iterator_to_array($records),
      static fn(array $rec): bool => $rec['level'] === RfcLogLevel::WARNING
        && is_string($rec['message'] ?? NULL)
        && str_contains($rec['message'], 'Cross-iteration data read'),
    );
    $this->assertCount(0, $warnings, 'The out-of-loop case must never warn.');
  }

  /**
   * Captures every log record emitted through `logger.factory` channels.
   *
   * @return \ArrayObject<int, array<string, mixed>>
   *   Live sink of records shaped
   *   ['level' => int|string, 'message' => string, 'context' => array].
   */
  private function captureLogs(): \ArrayObject {
    /** @var \ArrayObject<int, array<string, mixed>> $records */
    $records = new \ArrayObject();

    $recorder = new class($records) extends AbstractLogger {

      /**
       * Constructs the recorder.
       *
       * @param \ArrayObject<int, array<string, mixed>> $records
       *   The sink to append every record to.
       */
      public function __construct(private readonly \ArrayObject $records) {
      }

      /**
       * {@inheritdoc}
       */
      public function log(mixed $level, string|\Stringable $message, array $context = []): void {
        $this->records->append([
          'level' => $level,
          'message' => (string) $message,
          'context' => $context,
        ]);
      }

    };

    $factory = $this->container->get('logger.factory');
    assert($factory instanceof LoggerChannelFactoryInterface);
    $factory->addLogger($recorder);

    return $records;
  }

  /**
   * Create a consumer whose only incoming edge supplies a tool.
   *
   * @return \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow
   *   The saved workflow entity.
   */
  protected function createWorkflowWithToolEdge() {
    $workflow_storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow');

    $node = fn(string $id) => [
      'id' => $id,
      'type' => 'universalNode',
      'position' => ['x' => 0, 'y' => 0],
      'data' => [
        'label' => $id,
        'metadata' => ['node_type_id' => 'process', 'name' => 'Process', 'inputs' => [], 'outputs' => []],
      ],
    ];

    /** @var \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow $workflow */
    $workflow = $workflow_storage->create([
      'id' => 'test_workflow_tool_edge_' . uniqid(),
      'label' => 'Test Workflow With Tool Edge',
      'nodes' => [
        $node('tool_node'),
        $node('consumer'),
      ],
      'edges' => [
        [
          'id' => 'edge_tool',
          'source' => 'tool_node',
          'sourceHandle' => 'tool_node-output-tool',
          'target' => 'consumer',
          'targetHandle' => 'consumer-input-tool',
        ],
      ],
    ]);

    $workflow->save();
    return $workflow;
  }

  /**
   * Marks a job FAILED and flags its failure as routed down an error edge.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The failing job.
   */
  protected function routeFailure(FlowDropJobInterface $job): void {
    $metadata = $job->getMetadata();
    $metadata['error_routed'] = TRUE;
    $job->setMetadata($metadata);
    $job->setOutputData([
      'error' => ['message' => 'boom failed', 'node_id' => $job->getNodeId()],
    ]);
    $job->markAsFailed('boom failed');
    $job->save();
  }

  /**
   * Indexes jobs by their workflow node id.
   *
   * @param array<int, \Drupal\flowdrop_job\FlowDropJobInterface> $jobs
   *   The generated jobs.
   *
   * @return array<string, \Drupal\flowdrop_job\FlowDropJobInterface>
   *   The jobs keyed by node id.
   */
  protected function jobsByNode(array $jobs): array {
    $byNode = [];
    foreach ($jobs as $job) {
      $byNode[$job->getNodeId()] = $job;
    }
    return $byNode;
  }

  /**
   * The node ids of the pipeline's currently ready jobs.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline.
   *
   * @return array<int, string>
   *   The ready node ids.
   */
  protected function readyNodeIds($pipeline): array {
    return array_map(
      fn($job) => $job->getNodeId(),
      $this->jobGenerationService->getReadyJobs($pipeline),
    );
  }

  /**
   * Create a handler fed by both an error edge and a trigger edge.
   *
   * @return \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow
   *   The saved workflow entity.
   */
  protected function createWorkflowWithErrorAndTriggerEdge() {
    $workflow_storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow');

    $node = fn(string $id) => [
      'id' => $id,
      'type' => 'universalNode',
      'position' => ['x' => 0, 'y' => 0],
      'data' => [
        'label' => $id,
        'metadata' => ['node_type_id' => 'process', 'name' => 'Process', 'inputs' => [], 'outputs' => []],
      ],
    ];

    /** @var \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow $workflow */
    $workflow = $workflow_storage->create([
      'id' => 'test_workflow_error_and_trigger_' . uniqid(),
      'label' => 'Test Workflow With Error And Trigger Edge',
      'nodes' => [
        $node('boom'),
        $node('gate'),
        $node('handler'),
      ],
      'edges' => [
        [
          'id' => 'edge_error',
          'source' => 'boom',
          'sourceHandle' => 'boom-output-error',
          'target' => 'handler',
          'targetHandle' => 'handler-input-input',
        ],
        [
          'id' => 'edge_trigger',
          'source' => 'gate',
          'sourceHandle' => 'gate-output-result',
          'target' => 'handler',
          'targetHandle' => 'handler-input-trigger',
        ],
      ],
    ]);

    $workflow->save();
    return $workflow;
  }

  /**
   * Create one handler wired to the error ports of two fallible nodes.
   *
   * @return \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow
   *   The saved workflow entity.
   */
  protected function createWorkflowWithTwoErrorSources() {
    $workflow_storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow');

    $node = fn(string $id) => [
      'id' => $id,
      'type' => 'universalNode',
      'position' => ['x' => 0, 'y' => 0],
      'data' => [
        'label' => $id,
        'metadata' => ['node_type_id' => 'process', 'name' => 'Process', 'inputs' => [], 'outputs' => []],
      ],
    ];

    /** @var \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow $workflow */
    $workflow = $workflow_storage->create([
      'id' => 'test_workflow_two_error_sources_' . uniqid(),
      'label' => 'Test Workflow With Two Error Sources',
      'nodes' => [
        $node('boom_a'),
        $node('boom_b'),
        $node('handler'),
      ],
      'edges' => [
        [
          'id' => 'edge_error_a',
          'source' => 'boom_a',
          'sourceHandle' => 'boom_a-output-error',
          'target' => 'handler',
          'targetHandle' => 'handler-input-input',
        ],
        [
          'id' => 'edge_error_b',
          'source' => 'boom_b',
          'sourceHandle' => 'boom_b-output-error',
          'target' => 'handler',
          'targetHandle' => 'handler-input-other',
        ],
      ],
    ]);

    $workflow->save();
    return $workflow;
  }

  /**
   * The injected `maxRetries` config property flows into the generated job.
   *
   * Pins the author-facing retry contract: the reserved `maxRetries` config
   * key (camelCase, injected by NodeMetadataResolver) is read into the job's
   * max_retries budget, snake_case `max_retries` is tolerated as a fallback,
   * an absent value yields the opt-in default of 0, and negatives clamp to 0.
   *
   * Covers spec-registry: ERR-11 (retry is opt-in, max_retries default 0).
   */
  public function testMaxRetriesConfigFlowsToGeneratedJob(): void {
    $workflow = $this->createWorkflowWithRetryConfig();
    $pipeline = $this->createMockPipeline($workflow);

    $jobs = $this->jobGenerationService->generateJobs($pipeline);
    $byNode = [];
    foreach ($jobs as $job) {
      $byNode[$job->getNodeId()] = $job;
    }

    $this->assertSame(2, $byNode['retryer']->getMaxRetries(), 'camelCase maxRetries must be read into the job budget.');
    $this->assertSame(5, $byNode['legacy']->getMaxRetries(), 'snake_case max_retries must be tolerated as a fallback.');
    $this->assertSame(0, $byNode['plain']->getMaxRetries(), 'No retry config means opt-in default of 0.');
    $this->assertSame(0, $byNode['negative']->getMaxRetries(), 'A negative budget clamps to 0.');
  }

  /**
   * The author's `instanceTitle` names the generated job.
   *
   * The editor keeps `data.label` as the node *type*'s name and stores a
   * rename in the reserved `instanceTitle` config key, so a job labelled from
   * the label alone reports the type ("HTTP Request") for a node the author
   * renamed ("Customer Lookup") — and reports it identically for every other
   * instance of that type on the pipeline.
   */
  public function testInstanceTitleNamesTheGeneratedJob(): void {
    $workflow = $this->createWorkflowWithInstanceTitles();
    $pipeline = $this->createMockPipeline($workflow);

    $jobs = $this->jobGenerationService->generateJobs($pipeline);
    $byNode = [];
    foreach ($jobs as $job) {
      $byNode[$job->getNodeId()] = $job;
    }

    $this->assertSame('Customer Lookup', $byNode['renamed']->label());
    $this->assertSame('HTTP Request', $byNode['plain']->label(), 'With no override the node label stands.');
    $this->assertSame('HTTP Request', $byNode['blank']->label(), 'A whitespace-only title is not a rename.');
  }

  /**
   * Creates a workflow whose nodes carry instance-title overrides.
   *
   * @return \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow
   *   The saved workflow entity.
   */
  protected function createWorkflowWithInstanceTitles() {
    $workflow_storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow');

    $node = fn(string $id, array $config) => [
      'id' => $id,
      'type' => 'universalNode',
      'position' => ['x' => 0, 'y' => 0],
      'data' => [
        'label' => 'HTTP Request',
        'config' => $config,
        'metadata' => ['node_type_id' => 'process', 'name' => 'Process', 'inputs' => [], 'outputs' => []],
      ],
    ];

    /** @var \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow $workflow */
    $workflow = $workflow_storage->create([
      'id' => 'test_workflow_instance_titles_' . uniqid(),
      'label' => 'Test Workflow With Instance Titles',
      'nodes' => [
        $node('renamed', ['instanceTitle' => 'Customer Lookup']),
        $node('plain', []),
        $node('blank', ['instanceTitle' => '   ']),
      ],
      'edges' => [],
    ]);

    $workflow->save();
    return $workflow;
  }

  /**
   * A data-output edge from a branch-emitting source is never branch-gated.
   *
   * Regression cover for the dual-mode Confirmation node: a source that emits
   * `active_branches` (gateway signal) may still expose ordinary data-output
   * ports (e.g. `confirmed`). An edge leaving such a data port must flow
   * regardless of the active branch — otherwise the node's `active_branches`
   * emission poisons its own data edge (branch "confirmed" not in ["true"]),
   * skipping every downstream node. See isEdgeBranchActive().
   *
   * Covers spec-registry: BR-2 (a value port is never branch-gated).
   */
  public function testDataPortEdgeFromBranchEmittingSourceIsActive(): void {
    // Source emits BOTH a data value (`confirmed`) and a gateway branch.
    $output = ['confirmed' => TRUE, 'active_branches' => 'true'];

    // The edge leaves the `confirmed` data port (branch name == data key).
    $active = $this->invokeIsEdgeBranchActive('confirmation.1', 'confirmed', $output);
    $this->assertTrue($active, 'A data-output port must not be gated by active_branches.');
  }

  /**
   * A genuine branch port from a branch-emitting source respects membership.
   *
   * Guards the gateway path the data-port exemption must not regress: ports
   * whose name is absent from the output payload ("true"/"false") are real
   * branches and stay gated by `active_branches` membership.
   *
   * Covers spec-registry: BR-1 (branch edge follows active_branches
   * membership).
   */
  public function testBranchPortEdgeRespectsActiveBranchMembership(): void {
    $output = ['confirmed' => TRUE, 'active_branches' => 'true'];

    $activeBranch = $this->invokeIsEdgeBranchActive('confirmation.1', 'true', $output);
    $this->assertTrue($activeBranch, 'The active branch port must be reachable.');

    $inactiveBranch = $this->invokeIsEdgeBranchActive('confirmation.1', 'false', $output);
    $this->assertFalse($inactiveBranch, 'The inactive branch port must be gated off.');
  }

  /**
   * Trigger edges obey the same branch rule as data edges.
   *
   * The trigger path used to carry its own copy of the membership check, and
   * that copy had no value-port exemption: a trigger edge leaving a dual-mode
   * node's data port (`confirmed`) was gated as if `confirmed` were a branch,
   * so it could never be satisfied and the consumer wedged IDLE forever.
   * A genuine inactive branch must still be gated — that half is the contract
   * the exemption must not swallow.
   *
   * Covers spec-registry: BR-5 (branch gating applies to trigger edges too).
   */
  public function testTriggerEdgeFromValuePortIsSatisfied(): void {
    $workflow = $this->createWorkflowWithGatewayTriggers();
    $pipeline = $this->createMockPipeline($workflow);

    $jobs = $this->jobGenerationService->generateJobs($pipeline);
    $byNode = [];
    foreach ($jobs as $job) {
      $byNode[$job->getNodeId()] = $job;
    }
    $this->assertArrayHasKey('on_value', $byNode);
    $this->assertArrayHasKey('on_false', $byNode);

    // Complete the gateway: `true` branch active, plus a `confirmed` value.
    $byNode['gw']->markAsCompleted([
      'confirmed' => TRUE,
      'active_branches' => 'true',
    ]);
    $byNode['gw']->save();

    $ready = array_map(
      fn($job) => $job->getNodeId(),
      $this->jobGenerationService->getReadyJobs($pipeline)
    );

    $this->assertContains(
      'on_value',
      $ready,
      'A trigger edge from a value port must not be gated by branch membership.',
    );
    $this->assertNotContains(
      'on_false',
      $ready,
      'A trigger edge from an inactive branch port must stay gated.',
    );
  }

  /**
   * Create a gateway whose value port and inactive branch both feed triggers.
   *
   * @return \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow
   *   The saved workflow entity.
   */
  protected function createWorkflowWithGatewayTriggers() {
    $workflow_storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow');

    $node = fn(string $id, string $label) => [
      'id' => $id,
      'type' => 'universalNode',
      'position' => ['x' => 0, 'y' => 0],
      'data' => [
        'label' => $label,
        'metadata' => ['node_type_id' => 'process', 'name' => 'Process', 'inputs' => [], 'outputs' => []],
      ],
    ];

    /** @var \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow $workflow */
    $workflow = $workflow_storage->create([
      'id' => 'test_workflow_gateway_triggers_' . uniqid(),
      'label' => 'Test Workflow With Gateway Triggers',
      'nodes' => [
        $node('gw', 'Gateway'),
        $node('on_value', 'Fed By Value Port'),
        $node('on_false', 'Fed By Inactive Branch'),
      ],
      'edges' => [
        [
          'id' => 'edge_value_port',
          'source' => 'gw',
          'sourceHandle' => 'gw-output-confirmed',
          'target' => 'on_value',
          'targetHandle' => 'on_value-input-trigger',
        ],
        [
          'id' => 'edge_inactive_branch',
          'source' => 'gw',
          'sourceHandle' => 'gw-output-false',
          'target' => 'on_false',
          'targetHandle' => 'on_false-input-trigger',
        ],
      ],
    ]);

    $workflow->save();
    return $workflow;
  }

  /**
   * The branch set comes from job metadata, not from the emitted payload.
   *
   * Proves the wiring reaches a real authority: an edge leaving a port that is
   * NOT one of the source's configured branches flows even though the run
   * emitted no key for it — which the payload heuristic could not do — and a
   * configured branch still gates even when a key of that name IS emitted,
   * which the heuristic got wrong.
   *
   * Covers spec-registry: BR-4 (configured branches are the authority).
   */
  public function testConfiguredBranchesDecideGating(): void {
    $output = ['active_branches' => 'True', 'False' => 'a red herring'];
    $branchConfig = [
      ['name' => 'True', 'value' => TRUE],
      ['name' => 'False', 'value' => FALSE],
    ];

    $this->assertTrue(
      $this->invokeIsEdgeBranchActive('gw.1', 'response_time', $output, $branchConfig),
      'A port outside the configured branch set is a value port, even with no '
      . 'key emitted for it on this run.',
    );
    $this->assertFalse(
      $this->invokeIsEdgeBranchActive('gw.1', 'False', $output, $branchConfig),
      'A configured branch that did not fire must gate despite an emitted key '
      . 'of the same name.',
    );
    $this->assertTrue(
      $this->invokeIsEdgeBranchActive('gw.1', 'True', $output, $branchConfig),
      'The active configured branch is reachable.',
    );
  }

  /**
   * Invoke protected isEdgeBranchActive() against a mocked completed source.
   *
   * @param string $sourceNode
   *   The source node id.
   * @param string $branchName
   *   The edge's branch name (source output port name).
   * @param array<string, mixed> $outputData
   *   The completed source job's output payload.
   * @param list<array{name: string, value: mixed}>|null $branchConfig
   *   The source node's `branches` config as job metadata carries it, or NULL
   *   to model a node that declares none (the payload-heuristic fallback).
   * @param int $newestJobId
   *   The newest job id recorded for the source node. Leave at 1 (the mocked
   *   job's own id) to model a current decision; pass a higher value to model
   *   a superseded one.
   *
   * @return bool
   *   The gating decision.
   */
  protected function invokeIsEdgeBranchActive(string $sourceNode, string $branchName, array $outputData, ?array $branchConfig = NULL, int $newestJobId = 1): bool {
    $edge = ExecutionEdge::fromMetadata([
      'source' => $sourceNode,
      'target' => 'downstream.1',
      'source_handle' => $sourceNode . '-output-' . $branchName,
      'target_handle' => 'downstream.1-input-value',
      'branch_name' => $branchName,
    ]);

    $job = $this->createMock(FlowDropJobInterface::class);
    $job->method('getNodeId')->willReturn($sourceNode);
    $job->method('getOutputData')->willReturn($outputData);
    $job->method('id')->willReturn(1);
    $job->method('getMetadataValue')->willReturnCallback(
      static fn(string $key, mixed $default = NULL): mixed => match ($key) {
        'config' => $branchConfig === NULL ? [] : [ReservedName::BRANCHES => $branchConfig],
        default => $default,
      },
    );

    $reflection = new \ReflectionClass($this->jobGenerationService);
    $method = $reflection->getMethod('isEdgeBranchActive');

    $decision = $method->invoke(
      $this->jobGenerationService,
      $edge,
      [$sourceNode => $job],
      [$sourceNode => $newestJobId],
    );
    $this->assertIsBool($decision);

    return $decision;
  }

  /**
   * Create a workflow whose nodes carry assorted retry-budget config.
   *
   * @return \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow
   *   The saved workflow entity.
   */
  protected function createWorkflowWithRetryConfig() {
    $workflow_storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow');

    $node = fn(string $id, array $config) => [
      'id' => $id,
      'type' => 'universalNode',
      'position' => ['x' => 0, 'y' => 0],
      'data' => [
        'label' => $id,
        'config' => $config,
        'metadata' => ['node_type_id' => 'process', 'name' => 'Process', 'inputs' => [], 'outputs' => []],
      ],
    ];

    /** @var \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow $workflow */
    $workflow = $workflow_storage->create([
      'id' => 'test_workflow_retry_config_' . uniqid(),
      'label' => 'Test Workflow With Retry Config',
      'nodes' => [
        $node('retryer', ['maxRetries' => 2]),
        $node('legacy', ['max_retries' => 5]),
        $node('plain', []),
        $node('negative', ['maxRetries' => -3]),
      ],
      'edges' => [],
    ]);

    $workflow->save();
    return $workflow;
  }

  /**
   * Create a workflow: a source node with an error edge and a success edge.
   *
   * The "boom" node fans out to "handler" via its error port and to "next" via
   * an ordinary data port.
   *
   * @return \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow
   *   The saved workflow entity.
   */
  protected function createWorkflowWithErrorEdge() {
    $workflow_storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow');

    $node = fn(string $id, string $label) => [
      'id' => $id,
      'type' => 'universalNode',
      'position' => ['x' => 0, 'y' => 0],
      'data' => [
        'label' => $label,
        'metadata' => ['node_type_id' => 'process', 'name' => 'Process', 'inputs' => [], 'outputs' => []],
      ],
    ];

    /** @var \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow $workflow */
    $workflow = $workflow_storage->create([
      'id' => 'test_workflow_error_edge_' . uniqid(),
      'label' => 'Test Workflow With Error Edge',
      'nodes' => [
        $node('boom', 'Boom'),
        $node('handler', 'Error Handler'),
        $node('next', 'Success Successor'),
      ],
      'edges' => [
        [
          'id' => 'edge_error',
          'source' => 'boom',
          'sourceHandle' => 'boom-output-error',
          'target' => 'handler',
          'targetHandle' => 'handler-input-input',
        ],
        [
          'id' => 'edge_data',
          'source' => 'boom',
          'sourceHandle' => 'boom-output-output',
          'target' => 'next',
          'targetHandle' => 'next-input-input',
        ],
      ],
    ]);

    $workflow->save();
    return $workflow;
  }

  /**
   * Create a workflow with two trigger nodes and a downstream node.
   *
   * @return \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow
   *   The saved workflow entity.
   */
  protected function createWorkflowWithTwoTriggers() {
    $workflow_storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow');

    $trigger = fn(string $id) => [
      'id' => $id,
      'type' => 'universalNode',
      'position' => ['x' => 0, 'y' => 0],
      'data' => [
        'label' => 'Trigger',
        'metadata' => [
          'node_type_id' => 'trigger',
          'executor_plugin' => 'flowdrop_trigger:trigger',
          'name' => 'Trigger',
          'inputs' => [],
          'outputs' => [],
        ],
      ],
    ];

    /** @var \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow $workflow */
    $workflow = $workflow_storage->create([
      'id' => 'test_workflow_triggers_' . uniqid(),
      'label' => 'Test Workflow With Triggers',
      'nodes' => [
        $trigger('trigger_a'),
        $trigger('trigger_b'),
        [
          'id' => 'downstream',
          'type' => 'universalNode',
          'position' => ['x' => 200, 'y' => 0],
          'data' => [
            'label' => 'Downstream',
            'metadata' => ['node_type_id' => 'process', 'name' => 'Process', 'inputs' => [], 'outputs' => []],
          ],
        ],
      ],
      'edges' => [
        ['id' => 'edge_a', 'source' => 'trigger_a', 'target' => 'downstream'],
        ['id' => 'edge_b', 'source' => 'trigger_b', 'target' => 'downstream'],
      ],
    ]);

    $workflow->save();
    return $workflow;
  }

  /**
   * Creates a diamond workflow whose nodes are listed downstream-first.
   *
   * Top feeds left (over two edges) and right; left and right feed join; a
   * note is wired into join. Nodes are listed join, right, top, left, memo.
   *
   * @return \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow
   *   The saved workflow entity.
   */
  protected function createDiamondWorkflowListedDownstreamFirst() {
    $workflow_storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow');

    $node = fn(string $id) => [
      'id' => $id,
      'type' => 'universalNode',
      'position' => ['x' => 0, 'y' => 0],
      'data' => [
        'label' => ucfirst($id),
        'metadata' => ['node_type_id' => 'process', 'name' => 'Process', 'inputs' => [], 'outputs' => []],
      ],
    ];
    $edge = fn(string $id, string $source, string $target, string $targetPort = 'input') => [
      'id' => $id,
      'source' => $source,
      'sourceHandle' => $source . '-output-output',
      'target' => $target,
      'targetHandle' => $target . '-input-' . $targetPort,
    ];

    /** @var \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow $workflow */
    $workflow = $workflow_storage->create([
      'id' => 'test_workflow_diamond_' . uniqid(),
      'label' => 'Test Workflow Diamond',
      'nodes' => [
        $node('join'),
        $node('right'),
        $node('top'),
        $node('left'),
        [
          'id' => 'memo',
          'type' => 'universalNode',
          'position' => ['x' => 0, 'y' => 0],
          'data' => [
            'label' => 'Note',
            'metadata' => [
              'node_type_id' => 'note',
              'executor_plugin' => 'flowdrop_node_processor:note',
              'name' => 'Note',
              'inputs' => [],
              'outputs' => [],
            ],
          ],
        ],
      ],
      'edges' => [
        $edge('e_join_left', 'left', 'join'),
        $edge('e_join_right', 'right', 'join', 'other'),
        $edge('e_join_memo', 'memo', 'join', 'memo'),
        $edge('e_right', 'top', 'right'),
        $edge('e_left', 'top', 'left'),
        $edge('e_left_again', 'top', 'left', 'other'),
      ],
    ]);

    $workflow->save();
    return $workflow;
  }

  /**
   * Creates a chain whose first link is a double edge, plus a sibling.
   *
   * A feeds two input ports of B, B feeds C, and A feeds D.
   *
   * @return \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow
   *   The saved workflow entity.
   */
  protected function createDoubleEdgeChainWorkflow() {
    $workflow_storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow');

    $node = fn(string $id) => [
      'id' => $id,
      'type' => 'universalNode',
      'position' => ['x' => 0, 'y' => 0],
      'data' => [
        'label' => strtoupper($id),
        'metadata' => ['node_type_id' => 'process', 'name' => 'Process', 'inputs' => [], 'outputs' => []],
      ],
    ];
    $edge = fn(string $id, string $source, string $target, string $targetPort = 'input') => [
      'id' => $id,
      'source' => $source,
      'sourceHandle' => $source . '-output-output',
      'target' => $target,
      'targetHandle' => $target . '-input-' . $targetPort,
    ];

    /** @var \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow $workflow */
    $workflow = $workflow_storage->create([
      'id' => 'test_workflow_double_edge_' . uniqid(),
      'label' => 'Test Workflow Double Edge',
      'nodes' => [$node('a'), $node('b'), $node('c'), $node('d')],
      'edges' => [
        $edge('e_b', 'a', 'b'),
        $edge('e_b_again', 'a', 'b', 'other'),
        $edge('e_c', 'b', 'c'),
        $edge('e_d', 'a', 'd'),
      ],
    ]);

    $workflow->save();
    return $workflow;
  }

  /**
   * Create a workflow containing a Note node and an orphan executable node.
   *
   * @return \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow
   *   The saved workflow entity.
   */
  protected function createWorkflowWithNote() {
    $workflow_storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow');

    /** @var \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow $workflow */
    $workflow = $workflow_storage->create([
      'id' => 'test_workflow_note_' . uniqid(),
      'label' => 'Test Workflow With Note',
      'nodes' => [
        [
          'id' => 'start1',
          'type' => 'universalNode',
          'position' => ['x' => 0, 'y' => 0],
          'data' => [
            'label' => 'Start Node',
            'metadata' => ['node_type_id' => 'process', 'name' => 'Process', 'inputs' => [], 'outputs' => []],
          ],
        ],
        [
          'id' => 'note1',
          'type' => 'universalNode',
          'position' => ['x' => 100, 'y' => 0],
          'data' => [
            'label' => 'Note',
            'metadata' => [
              'node_type_id' => 'note',
              'executor_plugin' => 'flowdrop_node_processor:note',
              'name' => 'Note',
              'inputs' => [],
              'outputs' => [],
            ],
          ],
        ],
        [
          'id' => 'orphan1',
          'type' => 'universalNode',
          'position' => ['x' => 200, 'y' => 0],
          'data' => [
            'label' => 'Orphan Node',
            'metadata' => ['node_type_id' => 'process', 'name' => 'Process', 'inputs' => [], 'outputs' => []],
          ],
        ],
      ],
      'edges' => [
        ['id' => 'edge1', 'source' => 'start1', 'target' => 'note1'],
      ],
    ]);

    $workflow->save();
    return $workflow;
  }

  /**
   * Create a mock workflow for testing.
   *
   * @return \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow
   *   The saved workflow entity.
   */
  protected function createMockWorkflow() {
    $workflow_storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow');

    /** @var \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow $workflow */
    $workflow = $workflow_storage->create([
      'id' => 'test_workflow_' . uniqid(),
      'label' => 'Test Workflow',
      'nodes' => [
        [
          'id' => 'input1',
          'type' => 'universalNode',
          'position' => ['x' => 0, 'y' => 0],
          'data' => [
            'label' => 'Input Node',
            'metadata' => [
              'node_type_id' => 'input',
              'name' => 'Input',
              'type' => 'default',
              'description' => 'Input node',
              'category' => 'input',
              'inputs' => [],
              'outputs' => [],
            ],
          ],
        ],
        [
          'id' => 'process1',
          'type' => 'universalNode',
          'position' => ['x' => 100, 'y' => 0],
          'data' => [
            'label' => 'Process Node',
            'metadata' => [
              'node_type_id' => 'process',
              'name' => 'Process',
              'type' => 'default',
              'description' => 'Process node',
              'category' => 'process',
              'inputs' => [],
              'outputs' => [],
            ],
          ],
        ],
        [
          'id' => 'output1',
          'type' => 'universalNode',
          'position' => ['x' => 200, 'y' => 0],
          'data' => [
            'label' => 'Output Node',
            'metadata' => [
              'node_type_id' => 'output',
              'name' => 'Output',
              'type' => 'default',
              'description' => 'Output node',
              'category' => 'output',
              'inputs' => [],
              'outputs' => [],
            ],
          ],
        ],
      ],
      'edges' => [
        [
          'id' => 'edge1',
          'source' => 'input1',
          'target' => 'process1',
        ],
        [
          'id' => 'edge2',
          'source' => 'process1',
          'target' => 'output1',
        ],
      ],
    ]);

    $workflow->save();
    return $workflow;
  }

  /**
   * Creates a workflow with one loop and an entry and exit path outside it.
   *
   * Start -> head -> body -> tail -> exit, with tail wired back into head's
   * loopback port. `start` and `exit` are outside the loop's extent.
   *
   * @return \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow
   *   The saved workflow entity.
   */
  protected function createWorkflowWithLoop() {
    $workflow_storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow');

    $node = fn(string $id) => [
      'id' => $id,
      'type' => 'universalNode',
      'position' => ['x' => 0, 'y' => 0],
      'data' => [
        'label' => ucfirst($id),
        'metadata' => ['node_type_id' => 'process', 'name' => 'Process', 'inputs' => [], 'outputs' => []],
      ],
    ];
    $edge = fn(string $id, string $source, string $target, string $targetPort = 'input') => [
      'id' => $id,
      'source' => $source,
      'sourceHandle' => $source . '-output-output',
      'target' => $target,
      'targetHandle' => $target . '-input-' . $targetPort,
    ];

    /** @var \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow $workflow */
    $workflow = $workflow_storage->create([
      'id' => 'test_workflow_loop_' . uniqid(),
      'label' => 'Test Workflow With Loop',
      'nodes' => [
        $node('start'),
        $node('head'),
        $node('body'),
        $node('tail'),
        $node('exit'),
      ],
      'edges' => [
        $edge('e_start', 'start', 'head'),
        $edge('e_body', 'head', 'body'),
        $edge('e_tail', 'body', 'tail'),
        $edge('e_exit', 'tail', 'exit'),
        $edge('e_loop', 'tail', 'head', 'loop_back'),
      ],
    ]);

    $workflow->save();
    return $workflow;
  }

  /**
   * Creates a mock pipeline for a workflow.
   *
   * @param \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow $workflow
   *   The workflow entity.
   * @param array<string, mixed> $input_data
   *   The pipeline input data.
   *
   * @return \Drupal\flowdrop_pipeline\Entity\FlowDropPipeline
   *   The saved pipeline entity.
   */
  protected function createMockPipeline($workflow, array $input_data = ['test' => 'data']) {
    $pipeline_storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline');

    /** @var \Drupal\flowdrop_pipeline\Entity\FlowDropPipeline $pipeline */
    $pipeline = $pipeline_storage->create([
      'label' => 'Test Pipeline',
      'bundle' => 'default',
      'workflow_id' => ['target_id' => $workflow->id()],
      'input_data' => json_encode($input_data),
      'status' => 'pending',
    ]);

    $pipeline->save();
    return $pipeline;
  }

}
