<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Orchestrator;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_orchestration\DTO\Snapshot\NodeSnapshot;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_pipeline\Service\JobGenerationService;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeServiceInterface;
use Drupal\flowdrop_runtime\Service\Storage\JobStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface;
use Drupal\flowdrop_runtime\Service\WorkflowState\WorkflowStateManagerInterface;
use Drupal\flowdrop_workflow\FlowDropWorkflowInterface;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Pins the pipeline → WorkflowSnapshot conversion every engine shares.
 *
 * A snapshot is what a later run resumes from, so the mapping between job
 * status and node status is load-bearing in two directions: it must not lose
 * a distinction a resume needs, and it must not invent completion. Two
 * collapses are deliberate and easy to break by accident — CANCELLED becomes
 * `skipped` (a cancelled node did not run and must not be replayed as
 * failed), and an unrecognised status becomes `idle` (unknown means "not done
 * yet", the only safe default).
 *
 * Generation is also strictly best-effort: it runs on the way out of a run
 * that has already produced its result, so a failure to snapshot logs and
 * returns NULL rather than turning a completed run into a failed one.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
class SnapshotFromPipelineTest extends UnitTestCase {

  /**
   * The structural version the fake state manager returns.
   */
  private const VERSION = 'deadbeefdeadbeef';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $logger = $this->createMock(LoggerInterface::class);
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggerFactory->method('get')->willReturn($logger);
    $container = new ContainerBuilder();
    $container->set('logger.factory', $loggerFactory);
    \Drupal::setContainer($container);
  }

  /**
   * Every job becomes one NodeSnapshot, with the documented status mapping.
   *
   * The two collapses (cancelled → skipped, unknown → idle) and the two
   * payload gates (output only when COMPLETED, error only when FAILED) are
   * asserted together, because it is their combination that decides what a
   * resume believes about each node.
   *
   * Covers spec-registry: INT-6 (snapshot content and job → node mapping)
   */
  public function testJobStatusesMapOntoNodeSnapshotStatuses(): void {
    $jobs = [
      $this->job('n_idle', JobStatus::Idle->value),
      $this->job('n_pending', JobStatus::Pending->value),
      $this->job('n_running', JobStatus::Running->value),
      $this->job('n_done', JobStatus::Completed->value, ['result' => 'ok']),
      $this->job('n_failed', JobStatus::Failed->value, ['result' => 'ignored'], 'it blew up'),
      $this->job('n_skipped', JobStatus::Skipped->value),
      $this->job('n_cancelled', JobStatus::Cancelled->value),
      $this->job('n_interrupted', JobStatus::Interrupted->value),
      $this->job('n_bogus', 'not_a_status'),
    ];

    $snapshot = $this->makeOrchestrator()->call(
      $this->pipeline($jobs, ['question' => 'hi']),
      'exec-1',
      'paused',
    );

    $this->assertNotNull($snapshot);
    $this->assertSame('wf_probe', $snapshot->workflowId);
    $this->assertSame(self::VERSION, $snapshot->workflowVersion);
    $this->assertSame('exec-1', $snapshot->executionId);
    $this->assertSame('paused', $snapshot->status);
    $this->assertSame(['question' => 'hi'], $snapshot->initialInput);
    $this->assertSame('flowdrop_runtime:probe', $snapshot->metadata['orchestrator_type']);
    $this->assertSame('77', $snapshot->metadata['pipeline_id']);

    $statuses = array_map(
      static fn(NodeSnapshot $node): string => $node->status,
      $snapshot->nodeStates,
    );
    $this->assertSame([
      'n_idle' => NodeSnapshot::STATUS_IDLE,
      'n_pending' => NodeSnapshot::STATUS_PENDING,
      'n_running' => NodeSnapshot::STATUS_RUNNING,
      'n_done' => NodeSnapshot::STATUS_COMPLETED,
      'n_failed' => NodeSnapshot::STATUS_FAILED,
      // A skipped and a cancelled job are indistinguishable here on purpose.
      'n_skipped' => NodeSnapshot::STATUS_SKIPPED,
      'n_cancelled' => NodeSnapshot::STATUS_SKIPPED,
      'n_interrupted' => NodeSnapshot::STATUS_INTERRUPTED,
      // Anything unrecognised is treated as "not done yet".
      'n_bogus' => NodeSnapshot::STATUS_IDLE,
    ], $statuses);

    // Output travels only for a COMPLETED job; error only for a FAILED one.
    $this->assertSame(['result' => 'ok'], $snapshot->nodeStates['n_done']->output);
    $this->assertNull($snapshot->nodeStates['n_done']->error);
    $this->assertNull($snapshot->nodeStates['n_failed']->output,
      'A failed job must not carry stale output into the snapshot.');
    $this->assertSame('it blew up', $snapshot->nodeStates['n_failed']->error);
    $this->assertNull($snapshot->nodeStates['n_running']->output);
    $this->assertNull($snapshot->nodeStates['n_running']->error);
    $this->assertSame(3, $snapshot->nodeStates['n_done']->executionOrder);
    $this->assertSame(['job_id' => 'job_n_done'], $snapshot->nodeStates['n_done']->metadata);
  }

  /**
   * A pipeline with no workflow still snapshots, with placeholder identity.
   *
   * Covers spec-registry: INT-6 (missing workflow → "unknown", empty version)
   */
  public function testMissingWorkflowYieldsUnknownIdAndEmptyVersion(): void {
    $snapshot = $this->makeOrchestrator()->call(
      $this->pipeline([$this->job('n_done', JobStatus::Completed->value, [])], [], FALSE),
      'exec-2',
      'completed',
    );

    $this->assertNotNull($snapshot);
    $this->assertSame('unknown', $snapshot->workflowId);
    $this->assertSame('', $snapshot->workflowVersion,
      'With no workflow there is nothing to hash, so the version stays empty.');
  }

  /**
   * A throwing state manager logs and returns NULL — the run is unaffected.
   *
   * Covers spec-registry: INT-6 (generation failure is never fatal)
   */
  public function testGenerationFailureIsLoggedAndYieldsNull(): void {
    $stateManager = $this->createMock(WorkflowStateManagerInterface::class);
    $stateManager->method('computeWorkflowVersion')
      ->willThrowException(new \RuntimeException('hash service down'));

    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('error')
      ->with($this->stringContains('Failed to generate snapshot'), $this->anything());

    $orchestrator = $this->makeOrchestrator($stateManager, $logger);

    $this->assertNull($orchestrator->call(
      $this->pipeline([$this->job('n_done', JobStatus::Completed->value, [])], []),
      'exec-3',
      'completed',
    ));
  }

  /**
   * With no state manager at all nothing is read and NULL comes back.
   *
   * Covers spec-registry: INT-6 (a missing state manager yields NULL)
   */
  public function testMissingStateManagerYieldsNullWithoutTouchingThePipeline(): void {
    $pipeline = $this->createMock(FlowDropPipelineRuntimeInterface::class);
    $pipeline->expects($this->never())->method('getJobs');

    $orchestrator = new SnapshotGeneratingOrchestrator(
      $this->createMock(PipelineStorageRegistryInterface::class),
      $this->createMock(JobStorageInterface::class),
      $this->createMock(NodeRuntimeServiceInterface::class),
      $this->createMock(JobGenerationService::class),
      $this->createMock(EventDispatcherInterface::class),
      $this->createMock(LoggerInterface::class),
    );

    $this->assertNull($orchestrator->call($pipeline, 'exec-4', 'completed'));
  }

  /**
   * Builds the orchestrator under test.
   *
   * @param \Drupal\flowdrop_runtime\Service\WorkflowState\WorkflowStateManagerInterface|null $stateManager
   *   The state manager, or NULL for one returning the canned version.
   * @param \Psr\Log\LoggerInterface|null $logger
   *   The logger, or NULL for a silent mock.
   *
   * @return \Drupal\Tests\flowdrop_runtime\Unit\Service\Orchestrator\SnapshotGeneratingOrchestrator
   *   The orchestrator.
   */
  private function makeOrchestrator(
    ?WorkflowStateManagerInterface $stateManager = NULL,
    ?LoggerInterface $logger = NULL,
  ): SnapshotGeneratingOrchestrator {
    if ($stateManager === NULL) {
      $stateManager = $this->createMock(WorkflowStateManagerInterface::class);
      $stateManager->method('computeWorkflowVersion')->willReturn(self::VERSION);
    }

    return new SnapshotGeneratingOrchestrator(
      $this->createMock(PipelineStorageRegistryInterface::class),
      $this->createMock(JobStorageInterface::class),
      $this->createMock(NodeRuntimeServiceInterface::class),
      $this->createMock(JobGenerationService::class),
      $this->createMock(EventDispatcherInterface::class),
      $logger ?? $this->createMock(LoggerInterface::class),
      $stateManager,
    );
  }

  /**
   * Builds a job mock.
   *
   * @param string $nodeId
   *   The node id the job ran for.
   * @param string $status
   *   The raw job status string.
   * @param array<string, mixed> $output
   *   The job's output data.
   * @param string $error
   *   The job's error message.
   *
   * @return \Drupal\flowdrop_job\FlowDropJobInterface
   *   The job.
   */
  private function job(string $nodeId, string $status, array $output = [], string $error = ''): FlowDropJobInterface {
    $job = $this->createMock(FlowDropJobInterface::class);
    $job->method('id')->willReturn('job_' . $nodeId);
    $job->method('getNodeId')->willReturn($nodeId);
    $job->method('getStatus')->willReturn($status);
    $job->method('getOutputData')->willReturn($output);
    $job->method('getErrorMessage')->willReturn($error);
    $job->method('getMetadata')->willReturn(['execution_order' => 3]);
    return $job;
  }

  /**
   * Builds a pipeline mock carrying the given jobs.
   *
   * @param array<int, \Drupal\flowdrop_job\FlowDropJobInterface> $jobs
   *   The jobs the pipeline reports.
   * @param array<string, mixed> $input
   *   The pipeline's input data.
   * @param bool $withWorkflow
   *   Whether the pipeline resolves a workflow entity.
   *
   * @return \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface
   *   The pipeline.
   */
  private function pipeline(array $jobs, array $input, bool $withWorkflow = TRUE): FlowDropPipelineRuntimeInterface {
    $workflow = NULL;
    if ($withWorkflow) {
      $workflow = $this->createMock(FlowDropWorkflowInterface::class);
      $workflow->method('id')->willReturn('wf_probe');
      $workflow->method('getNodes')->willReturn([]);
      $workflow->method('getEdges')->willReturn([]);
    }

    $pipeline = $this->createMock(FlowDropPipelineRuntimeInterface::class);
    $pipeline->method('id')->willReturn('77');
    $pipeline->method('getWorkflow')->willReturn($workflow);
    $pipeline->method('getJobs')->willReturn($jobs);
    $pipeline->method('getInputData')->willReturn($input);
    return $pipeline;
  }

}
