<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Orchestrator;

use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop\DTO\Output;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_pipeline\Service\JobGenerationService;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionResult;
use Drupal\flowdrop_runtime\Exception\BookkeepingException;
use Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousPipelineOrchestrator;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeService;
use Drupal\flowdrop_runtime\Service\Storage\JobStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface;
use Drupal\flowdrop_workflow\FlowDropWorkflowInterface;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * A refused bookkeeping save is reported as such, not as a node failure.
 *
 * The two saves executeJob() makes on its own behalf (started together with
 * the resolved input data, then completed — one save each since #3592449)
 * can be refused by storage — a deadlock that outlived the
 * entity's retry, a lost connection. Before #3592445 the SQL text became the
 * job's error message and the run failed as if the node had raised it. Now
 * the job still fails (the record is what is unreliable, so the run cannot
 * go on), but with a message that names the save and says the node did not
 * run, and the exception that propagates is a BookkeepingException whose
 * previous is the storage failure.
 *
 * Covers spec-registry: ERR-16 (a refused bookkeeping save is not a node
 * failure)
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(\Drupal\flowdrop_runtime\Service\Orchestrator\AbstractOrchestratorBase::class)]
class SynchronousPipelineOrchestratorBookkeepingTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * Mock node runtime.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeService>
   */
  private $nodeRuntime;

  /**
   * Mock job storage.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_runtime\Service\Storage\JobStorageInterface>
   */
  private $jobStorage;

  /**
   * The orchestrator under test.
   */
  private SynchronousPipelineOrchestrator $orchestrator;

  /**
   * Shared state the prophecy callbacks write to.
   *
   * Prophecy rebinds a promise closure to the double on every call, so a
   * static variable or $this inside one does not persist; this object does.
   */
  private BookkeepingCallCounter $calls;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $logger = $this->prophesize(LoggerInterface::class);
    $logger->info(Argument::cetera());
    $logger->debug(Argument::cetera());
    $logger->error(Argument::cetera());
    $logger->warning(Argument::cetera());

    $this->calls = new BookkeepingCallCounter();
    $calls = $this->calls;

    $this->nodeRuntime = $this->prophesize(NodeRuntimeService::class);
    $this->nodeRuntime->executeNode(Argument::cetera())->will(function (array $args) use ($calls) {
      $calls->nodeExecutions++;
      $nodeId = $args[1];
      Assert::assertIsString($nodeId);
      $output = new Output();
      $output->set('text', 'done');
      return new NodeExecutionResult(nodeId: $nodeId, status: 'success', output: $output, executionTime: 0.01, metadata: []);
    });
    $this->jobStorage = $this->prophesize(JobStorageInterface::class);

    $pipelineStorage = $this->prophesize(PipelineStorageInterface::class);
    $registry = $this->prophesize(PipelineStorageRegistryInterface::class);
    $registry->getStorage(Argument::any())->willReturn($pipelineStorage->reveal());

    $eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
    $eventDispatcher->dispatch(Argument::any(), Argument::any())->willReturnArgument(0);

    $this->orchestrator = new SynchronousPipelineOrchestrator(
      $registry->reveal(),
      $this->jobStorage->reveal(),
      $this->nodeRuntime->reveal(),
      $this->prophesize(JobGenerationService::class)->reveal(),
      $eventDispatcher->reveal(),
      $logger->reveal(),
    );
  }

  /**
   * The "started" save is refused: the node never runs, the message says so.
   */
  public function testRefusedStartSaveNamesTheSaveAndSkipsTheNode(): void {
    $tracker = new \stdClass();
    $tracker->failureMessage = NULL;
    $tracker->completed = FALSE;
    $job = $this->buildJob($tracker);
    $pipeline = $this->buildPipeline($job);

    $storageFailure = self::deadlock();
    $calls = $this->calls;
    $this->jobStorage->save(Argument::any())->will(function () use ($storageFailure, $calls) {
      // Refuse the first (started) save; let the failure recorder's save land.
      if (++$calls->saves === 1) {
        throw $storageFailure;
      }
    });

    try {
      $this->invokeExecuteJob($job, $pipeline);
      $this->fail('A refused bookkeeping save must fail the job.');
    }
    catch (BookkeepingException $e) {
      $this->assertSame($storageFailure, $e->getPrevious(), 'The storage failure travels as the cause.');
      $this->assertStringContainsString('could not record the start of job job_0 (node boom)', $e->getMessage());
      $this->assertStringContainsString('the node did not run', $e->getMessage());
      $this->assertStringContainsString('Deadlock found', $e->getMessage(), 'The first line of the storage text is kept for the operator.');
      $this->assertStringNotContainsString("Array\n(", $e->getMessage(), 'The query argument dump is not.');
    }

    $this->assertSame(0, $this->calls->nodeExecutions, 'The node did not execute.');
    $this->assertFalse($tracker->completed);
    $this->assertIsString($tracker->failureMessage, 'The job is still marked failed: its record is what is unreliable.');
    $this->assertStringContainsString('could not record the start', $tracker->failureMessage);
    $this->assertStringStartsNotWith('SQLSTATE', $tracker->failureMessage, 'The job error is not the raw SQL text.');
  }

  /**
   * The "completed" save is refused: the message says the node had finished.
   */
  public function testRefusedCompletionSaveSaysTheNodeFinished(): void {
    $tracker = new \stdClass();
    $tracker->failureMessage = NULL;
    $tracker->completed = FALSE;
    $job = $this->buildJob($tracker);
    $pipeline = $this->buildPipeline($job);

    $calls = $this->calls;
    $this->jobStorage->save(Argument::any())->will(function () use ($tracker, $calls) {
      // Refuse the save right after markAsCompleted(); let the others land.
      if ($tracker->completed && !$calls->refused) {
        $calls->refused = TRUE;
        throw SynchronousPipelineOrchestratorBookkeepingTest::deadlock();
      }
    });

    $this->expectException(BookkeepingException::class);
    $this->expectExceptionMessage('could not record the completion of job job_0 (node boom) after retrying; the node had finished its work; its output is not recorded');

    try {
      $this->invokeExecuteJob($job, $pipeline);
    }
    finally {
      $this->assertSame(1, $this->calls->nodeExecutions);
      $this->assertIsString($tracker->failureMessage);
    }
  }

  /**
   * Started and input data are one save, made before the node runs.
   *
   * #3592449 merged what used to be two saves; a second save before the node
   * would mean the input-data record is back as a write of its own.
   */
  public function testOneSaveRecordsStartAndInputsBeforeTheNodeRuns(): void {
    $tracker = new \stdClass();
    $tracker->failureMessage = NULL;
    $tracker->completed = FALSE;
    $tracker->savesBeforeNode = NULL;
    // An interrupt id gives the job input data to record: without any, the
    // old code skipped the input save too and this test could not tell.
    $job = $this->buildJob($tracker, 'interrupt_7');
    $pipeline = $this->buildPipeline($job);

    $calls = $this->calls;
    $this->jobStorage->save(Argument::any())->will(function () use ($calls) {
      $calls->saves++;
    });
    $this->nodeRuntime->executeNode(Argument::cetera())->will(function (array $args) use ($calls, $tracker) {
      $tracker->savesBeforeNode = $calls->saves;
      $nodeId = $args[1];
      Assert::assertIsString($nodeId);
      $output = new Output();
      $output->set('text', 'done');
      return new NodeExecutionResult(nodeId: $nodeId, status: 'success', output: $output, executionTime: 0.01, metadata: []);
    });

    $this->invokeExecuteJob($job, $pipeline);

    $this->assertSame(1, $tracker->savesBeforeNode, 'One save — started with its inputs — precedes the node.');
    $this->assertSame(2, $this->calls->saves, 'Two saves per execution: started, completed.');
  }

  /**
   * Input resolution that throws fails the job without a "running" record.
   *
   * Input resolution has no throw site of its own today; this pins what a
   * future one would cause now that the start save waits for the inputs: the
   * job is never stored as running, the failure recorder's save is the only
   * one, and the original exception propagates (not a BookkeepingException —
   * no bookkeeping save was refused).
   */
  public function testInputResolutionFailureNeverStoresTheJobRunning(): void {
    $tracker = new \stdClass();
    $tracker->failureMessage = NULL;
    $tracker->completed = FALSE;
    $tracker->failedBeforeFirstSave = NULL;
    $job = $this->buildJob($tracker);

    $failure = new \RuntimeException('input resolution failed');
    $pipeline = $this->prophesize(FlowDropPipelineRuntimeInterface::class);
    $pipeline->id()->willReturn('pipeline_0');
    $pipeline->getExecutionContext()->willReturn([]);
    $pipeline->getJobs()->willReturn([$job]);
    $pipeline->getJobsByStatus(Argument::type('string'))->willThrow($failure);

    $calls = $this->calls;
    $this->jobStorage->save(Argument::any())->will(function () use ($calls, $tracker) {
      if (++$calls->saves === 1) {
        $tracker->failedBeforeFirstSave = $tracker->failureMessage !== NULL;
      }
    });

    try {
      $this->invokeExecuteJob($job, $pipeline->reveal());
      $this->fail('The input resolution failure must propagate.');
    }
    catch (\RuntimeException $e) {
      $this->assertSame($failure, $e, 'The original failure propagates.');
    }

    $this->assertSame(0, $this->calls->nodeExecutions, 'The node did not execute.');
    $this->assertSame(1, $this->calls->saves, 'Only the failure is saved.');
    $this->assertTrue($tracker->failedBeforeFirstSave, 'The one save already carries the failure: the job is never stored as running.');
  }

  /**
   * A storage failure raised by the node itself is not relabelled.
   *
   * Only the orchestrator's own saves are bookkeeping; a node that talks to
   * the database and fails keeps its own failure path (ERR-3).
   */
  public function testNodeRaisedStorageFailureIsNotRelabelled(): void {
    $tracker = new \stdClass();
    $tracker->failureMessage = NULL;
    $tracker->completed = FALSE;
    $job = $this->buildJob($tracker);
    $pipeline = $this->buildPipeline($job);
    $this->jobStorage->save(Argument::any());

    $nodeFailure = self::deadlock();
    $this->nodeRuntime->executeNode(Argument::cetera())->willThrow($nodeFailure);

    try {
      $this->invokeExecuteJob($job, $pipeline);
      $this->fail('The node failure must propagate.');
    }
    catch (EntityStorageException $e) {
      $this->assertSame($nodeFailure, $e, 'Unchanged: it is not a bookkeeping failure.');
    }
  }

  /**
   * A MySQL deadlock the way it reaches the orchestrator.
   */
  public static function deadlock(): EntityStorageException {
    $message = "SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction: DELETE FROM \"cache_entity\" WHERE \"cid\" IN (:db_condition_placeholder_0); Array\n(\n    [:db_condition_placeholder_0] => values:flowdrop_job:3290\n)\n";
    $pdo = new \PDOException($message);
    $pdo->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];
    $wrapper = new DatabaseExceptionWrapper($message, 0, $pdo);
    return new EntityStorageException($message, 0, $wrapper);
  }

  /**
   * Invokes the protected executeJob via reflection.
   *
   * @return array<mixed>
   *   The executeJob return value.
   */
  private function invokeExecuteJob(FlowDropJobInterface $job, FlowDropPipelineRuntimeInterface $pipeline): array {
    $method = (new \ReflectionClass($this->orchestrator))->getMethod('executeJob');
    $result = $method->invoke($this->orchestrator, $job, $pipeline, 'exec_test');
    $this->assertIsArray($result);
    return $result;
  }

  /**
   * Builds a mock job that records how it was marked.
   *
   * @param \stdClass $tracker
   *   Records ->failureMessage and ->completed.
   * @param string|null $interruptId
   *   The job's interrupt id. A resumed job carries one, which makes its
   *   runtime input data non-empty even with no upstream.
   */
  private function buildJob(\stdClass $tracker, ?string $interruptId = NULL): FlowDropJobInterface {
    $job = $this->prophesize(FlowDropJobInterface::class);
    $job->id()->willReturn('job_0');
    $job->getNodeId()->willReturn('boom');
    $job->getMetadata()->willReturn([
      'config' => [],
      'node_type_id' => 'processor',
      'incoming_edges' => [],
      'outgoing_edges' => [],
    ]);
    $job->getMetadataValue('interrupt_id', Argument::any())->willReturn($interruptId);
    $job->getMetadataValue('node_type_id', Argument::any())->willReturn('processor');
    $job->getMaxRetries()->willReturn(0);
    $job->getRetryCount()->willReturn(0);
    $job->canRetry()->willReturn(FALSE);
    $job->markAsStarted()->will(fn() => $job->reveal());
    $job->setInputData(Argument::any())->will(fn() => $job->reveal());
    $job->setOutputData(Argument::any())->will(fn() => $job->reveal());
    $job->setMetadata(Argument::any())->will(fn() => $job->reveal());
    $job->markAsFailed(Argument::type('string'))->will(function (array $args) use ($job, $tracker) {
      $tracker->failureMessage = $args[0];
      return $job->reveal();
    });
    $job->markAsCompleted(Argument::any())->will(function () use ($job, $tracker) {
      $tracker->completed = TRUE;
      return $job->reveal();
    });

    return $job->reveal();
  }

  /**
   * Builds a mock pipeline returning the given job.
   */
  private function buildPipeline(FlowDropJobInterface $job): FlowDropPipelineRuntimeInterface {
    $workflow = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflow->id()->willReturn('wf');

    $pipeline = $this->prophesize(FlowDropPipelineRuntimeInterface::class);
    $pipeline->id()->willReturn('pipeline_0');
    $pipeline->getWorkflow()->willReturn($workflow->reveal());
    $pipeline->getInputData()->willReturn([]);
    $pipeline->getExecutionContext()->willReturn([]);
    $pipeline->getJobs()->willReturn([$job]);
    $pipeline->getJobsByStatus(Argument::type('string'))->willReturn([]);

    return $pipeline->reveal();
  }

}
