<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_trigger\Kernel\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\State\StateInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_runtime\Event\PipelineCompletedEvent;
use Drupal\flowdrop_runtime\Service\Runtime\PipelineCancellationAnnouncer;
use Drupal\flowdrop_trigger\Enum\OverlapPolicy;
use Drupal\flowdrop_trigger\Service\OverlapPolicyHandler;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\NullLogger;

/**
 * Tests the cron overlap policies against real pipeline entities.
 *
 * This handler decides, with nobody watching, whether a cron firing runs at
 * all — and two of its four arms cancel a production run to make room. Each
 * arm is asserted separately and by its effect on storage, because every way
 * it can be wrong is invisible: Skip that fails to block pile-up, Buffer that
 * loses the deferred payload or never releases it, Cancel that leaves the old
 * pipeline running alongside the new one, Terminate that cancels the pipeline
 * but leaves its jobs for a queue worker to pick up afterwards.
 *
 * The buffered payload is round-tripped through the real State API rather
 * than a mock, since it is the deferred run's only copy of its trigger data.
 *
 * Covers spec-registry: TRIG-1 (what counts as an overlapping run, and the
 * four policies' distinct behaviours — including the one-slot buffer, the
 * unknown-policy fallback to Skip, and Terminate's extra job pass).
 *
 * @group flowdrop
 * @group flowdrop_trigger
 */
#[Group('flowdrop')]
#[Group('flowdrop_trigger')]
#[RunTestsInSeparateProcesses]
#[CoversClass(OverlapPolicyHandler::class)]
final class OverlapPolicyHandlerTest extends KernelTestBase {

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
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_workflow',
    'flowdrop_orchestration',
    'flowdrop_runtime',
    'flowdrop_pipeline',
    'flowdrop_job',
    'flowdrop_trigger',
  ];

  /**
   * The handler under test.
   */
  private OverlapPolicyHandler $handler;

  /**
   * The state backend holding buffered runs.
   */
  private StateInterface $state;

  /**
   * The entity type manager.
   */
  private EntityTypeManagerInterface $entityTypeManager;

  /**
   * Pipeline ids announced as cancelled, in dispatch order.
   *
   * @var list<string>
   */
  private array $announced = [];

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

    $entityTypeManager = $this->container->get('entity_type.manager');
    self::assertInstanceOf(EntityTypeManagerInterface::class, $entityTypeManager);
    $this->entityTypeManager = $entityTypeManager;

    $state = $this->container->get('state');
    self::assertInstanceOf(StateInterface::class, $state);
    $this->state = $state;

    // Cancellation is announced, not merely written: the run is terminal and
    // every other terminal outcome dispatches PipelineCompletedEvent, so the
    // real announcer is wired here and its dispatch recorded.
    $dispatcher = $this->container->get('event_dispatcher');
    self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
    $dispatcher->addListener(
      PipelineCompletedEvent::NAME,
      function (PipelineCompletedEvent $event): void {
        $this->announced[] = (string) $event->getPipelineId();
      },
    );

    $this->handler = new OverlapPolicyHandler(
      $this->entityTypeManager,
      $this->state,
      new NullLogger(),
      new PipelineCancellationAnnouncer($dispatcher),
    );
  }

  /**
   * With nothing active every policy proceeds on the current trigger data.
   */
  public function testNoActivePipelineAlwaysProceedsUnchanged(): void {
    foreach (OverlapPolicy::cases() as $policy) {
      [$proceed, $data] = $this->handler->resolveExecution(
        $policy->value,
        'wf_free',
        'trigger_' . $policy->value,
        ['payload' => $policy->value],
        [],
      );

      $this->assertTrue($proceed, $policy->value . ' should proceed');
      $this->assertSame(['payload' => $policy->value], $data);
    }
  }

  /**
   * A terminal pipeline is not an overlap — it does not block anything.
   */
  public function testTerminalPipelinesDoNotBlock(): void {
    $this->createPipeline('wf1', PipelineStatus::Completed->value);
    $this->createPipeline('wf1', PipelineStatus::Failed->value);
    $this->createPipeline('wf1', PipelineStatus::Cancelled->value);

    [$proceed] = $this->handler->resolveExecution(OverlapPolicy::Skip->value, 'wf1', 't1', [], []);
    $this->assertTrue($proceed);
  }

  /**
   * Only the same workflow's runs count as an overlap.
   */
  public function testAnotherWorkflowsActiveRunIsIgnored(): void {
    $this->createPipeline('wf_other', PipelineStatus::Running->value);

    [$proceed] = $this->handler->resolveExecution(OverlapPolicy::Skip->value, 'wf1', 't1', [], []);
    $this->assertTrue($proceed);
  }

  /**
   * Skip blocks the firing and touches nothing.
   */
  public function testSkipBlocksAndLeavesTheActiveRunAlone(): void {
    $active = $this->createPipeline('wf1', PipelineStatus::Running->value);

    [$proceed, $data] = $this->handler->resolveExecution(
      OverlapPolicy::Skip->value,
      'wf1',
      't1',
      ['a' => 1],
      [],
    );

    $this->assertFalse($proceed);
    $this->assertSame(['a' => 1], $data);
    $this->assertSame(PipelineStatus::Running->value, $this->reload($active)->getStatus());
    $this->assertSame([], $this->announced);
  }

  /**
   * Pending and paused count as active, not just running.
   */
  public function testPendingAndPausedRunsBlockToo(): void {
    $this->createPipeline('wf_pending', PipelineStatus::Pending->value);
    [$proceed] = $this->handler->resolveExecution(OverlapPolicy::Skip->value, 'wf_pending', 't1', [], []);
    $this->assertFalse($proceed);

    $this->createPipeline('wf_paused', PipelineStatus::Paused->value);
    [$proceed] = $this->handler->resolveExecution(OverlapPolicy::Skip->value, 'wf_paused', 't2', [], []);
    $this->assertFalse($proceed);
  }

  /**
   * An unrecognised policy value falls back to Skip, the safe arm.
   *
   * The alternative — treating an unknown string as "proceed" — would turn a
   * typo in stored config into unbounded pile-up.
   */
  public function testUnknownPolicyFallsBackToSkip(): void {
    $this->createPipeline('wf1', PipelineStatus::Running->value);

    [$proceed] = $this->handler->resolveExecution('nonsense', 'wf1', 't1', [], []);
    $this->assertFalse($proceed);
  }

  /**
   * Buffer defers the firing: blocked now, payload kept for later.
   */
  public function testBufferStoresTheDeferredRunAndBlocks(): void {
    $active = $this->createPipeline('wf1', PipelineStatus::Running->value);

    [$proceed] = $this->handler->resolveExecution(
      OverlapPolicy::Buffer->value,
      'wf1',
      't1',
      ['payload' => 'deferred'],
      ['cron' => 'ctx'],
    );

    $this->assertFalse($proceed);

    $buffer = $this->state->get('flowdrop_trigger.buffer.t1');
    $this->assertIsArray($buffer);
    $this->assertSame(['payload' => 'deferred'], $buffer['trigger_data'] ?? NULL);
    $this->assertSame(['cron' => 'ctx'], $buffer['context'] ?? NULL);
    $this->assertSame($active->id(), $buffer['blocked_by_pipeline'] ?? NULL);
    $this->assertIsInt($buffer['buffered_at'] ?? NULL);
  }

  /**
   * Only one run is buffered: a second firing is dropped, not queued behind.
   *
   * Buffering every firing would replay a backlog of runs the moment the
   * blocking pipeline ends — a burst nobody asked for.
   */
  public function testSecondFiringDoesNotOverwriteOrStackTheBuffer(): void {
    $this->createPipeline('wf1', PipelineStatus::Running->value);

    $this->handler->resolveExecution(OverlapPolicy::Buffer->value, 'wf1', 't1', ['n' => 1], []);
    [$proceed] = $this->handler->resolveExecution(OverlapPolicy::Buffer->value, 'wf1', 't1', ['n' => 2], []);

    $this->assertFalse($proceed);
    $buffer = $this->state->get('flowdrop_trigger.buffer.t1');
    $this->assertIsArray($buffer);
    $this->assertSame(['n' => 1], $buffer['trigger_data'] ?? NULL);
  }

  /**
   * A released buffer fires with its own payload, not the current firing's.
   *
   * The deferred run exists to carry the data of the firing that was held
   * back; returning the current data instead would silently execute a
   * different run than the one that was deferred.
   */
  public function testBufferedRunFiresWithItsOwnPayloadOnceUnblocked(): void {
    $active = $this->createPipeline('wf1', PipelineStatus::Running->value);
    $this->handler->resolveExecution(OverlapPolicy::Buffer->value, 'wf1', 't1', ['n' => 'buffered'], []);

    $active->setStatus(PipelineStatus::Completed->value)->save();

    [$proceed, $data] = $this->handler->resolveExecution(
      OverlapPolicy::Buffer->value,
      'wf1',
      't1',
      ['n' => 'current'],
      [],
    );

    $this->assertTrue($proceed);
    $this->assertSame(['n' => 'buffered'], $data);
    // Released, so the next firing is not a replay of the same payload.
    $this->assertNull($this->state->get('flowdrop_trigger.buffer.t1'));
  }

  /**
   * A buffered run stays held while its blocking pipeline is still active.
   */
  public function testBufferedRunIsNotReleasedWhileStillBlocked(): void {
    $this->createPipeline('wf1', PipelineStatus::Running->value);
    $this->handler->resolveExecution(OverlapPolicy::Buffer->value, 'wf1', 't1', ['n' => 'buffered'], []);

    $this->assertNull($this->handler->popReadyBuffer('t1'));
    $this->assertIsArray($this->state->get('flowdrop_trigger.buffer.t1'));
  }

  /**
   * A buffer whose blocking pipeline no longer exists is released, not stuck.
   *
   * A deleted pipeline would otherwise wedge the trigger permanently: the
   * buffer never becomes ready, and no further firing can replace it.
   */
  public function testBufferBlockedByDeletedPipelineIsReleased(): void {
    $active = $this->createPipeline('wf1', PipelineStatus::Running->value);
    $this->handler->resolveExecution(OverlapPolicy::Buffer->value, 'wf1', 't1', ['n' => 'buffered'], []);
    $active->delete();

    $buffer = $this->handler->popReadyBuffer('t1');
    $this->assertIsArray($buffer);
    $this->assertSame(['n' => 'buffered'], $buffer['trigger_data'] ?? NULL);
    $this->assertNull($this->state->get('flowdrop_trigger.buffer.t1'));
  }

  /**
   * A buffer with no usable blocking id is released rather than stranded.
   */
  public function testBufferWithoutBlockingIdIsReleasedImmediately(): void {
    $this->state->set('flowdrop_trigger.buffer.t1', [
      'trigger_data' => ['n' => 'orphan'],
      'context' => [],
      'blocked_by_pipeline' => NULL,
      'buffered_at' => time(),
    ]);

    $buffer = $this->handler->popReadyBuffer('t1');
    $this->assertIsArray($buffer);
    $this->assertSame(['n' => 'orphan'], $buffer['trigger_data'] ?? NULL);
    $this->assertNull($this->state->get('flowdrop_trigger.buffer.t1'));
  }

  /**
   * A released buffer with an unusable payload still fires, with empty data.
   */
  public function testReleasedBufferWithoutTriggerDataFiresWithEmptyData(): void {
    $this->state->set('flowdrop_trigger.buffer.t1', [
      'trigger_data' => 'not-an-array',
      'blocked_by_pipeline' => NULL,
    ]);

    [$proceed, $data] = $this->handler->resolveExecution(
      OverlapPolicy::Buffer->value,
      'wf1',
      't1',
      ['n' => 'current'],
      [],
    );

    $this->assertTrue($proceed);
    $this->assertSame([], $data);
  }

  /**
   * An absent or empty buffer is not a ready buffer.
   */
  public function testEmptyBufferIsNotReady(): void {
    $this->assertNull($this->handler->popReadyBuffer('t1'));

    $this->state->set('flowdrop_trigger.buffer.t1', []);
    $this->assertNull($this->handler->popReadyBuffer('t1'));

    $this->state->set('flowdrop_trigger.buffer.t2', 'corrupt');
    $this->assertNull($this->handler->popReadyBuffer('t2'));
  }

  /**
   * Clearing the buffer drops a pending deferred run.
   */
  public function testClearBufferDropsThePendingRun(): void {
    $this->createPipeline('wf1', PipelineStatus::Running->value);
    $this->handler->resolveExecution(OverlapPolicy::Buffer->value, 'wf1', 't1', ['n' => 1], []);

    $this->handler->clearBuffer('t1');

    $this->assertNull($this->state->get('flowdrop_trigger.buffer.t1'));
  }

  /**
   * Cancel marks every active pipeline cancelled, announces it, and proceeds.
   */
  public function testCancelCancelsEveryActivePipelineAndAnnounces(): void {
    $first = $this->createPipeline('wf1', PipelineStatus::Running->value);
    $second = $this->createPipeline('wf1', PipelineStatus::Paused->value);

    [$proceed, $data] = $this->handler->resolveExecution(
      OverlapPolicy::Cancel->value,
      'wf1',
      't1',
      ['a' => 1],
      [],
    );

    $this->assertTrue($proceed);
    $this->assertSame(['a' => 1], $data);
    $this->assertSame(PipelineStatus::Cancelled->value, $this->reload($first)->getStatus());
    $this->assertSame(PipelineStatus::Cancelled->value, $this->reload($second)->getStatus());
    $this->assertEqualsCanonicalizing(
      [(string) $first->id(), (string) $second->id()],
      $this->announced,
    );
  }

  /**
   * Cancel stops the pipeline but leaves its jobs alone.
   *
   * Cancelling the jobs too is Terminate's job, and the difference between the
   * two arms is exactly this.
   */
  public function testCancelDoesNotTouchJobs(): void {
    $pipeline = $this->createPipeline('wf1', PipelineStatus::Running->value);
    $job = $this->attachJob($pipeline, JobStatus::Running->value);

    $this->handler->resolveExecution(OverlapPolicy::Cancel->value, 'wf1', 't1', [], []);

    $this->assertSame(PipelineStatus::Cancelled->value, $this->reload($pipeline)->getStatus());
    $this->assertSame(JobStatus::Running->value, $this->reloadJob($job)->getStatus());
  }

  /**
   * Terminate cancels the active jobs as well as the pipeline.
   *
   * Otherwise a queue worker picks one up after the pipeline is already gone.
   */
  public function testTerminateCancelsActiveJobsAndThePipeline(): void {
    $pipeline = $this->createPipeline('wf1', PipelineStatus::Running->value);
    $running = $this->attachJob($pipeline, JobStatus::Running->value);
    $pending = $this->attachJob($pipeline, JobStatus::Pending->value);
    $idle = $this->attachJob($pipeline, JobStatus::Idle->value);
    $interrupted = $this->attachJob($pipeline, JobStatus::Interrupted->value);

    [$proceed] = $this->handler->resolveExecution(OverlapPolicy::Terminate->value, 'wf1', 't1', [], []);

    $this->assertTrue($proceed);
    $this->assertSame(PipelineStatus::Cancelled->value, $this->reload($pipeline)->getStatus());
    foreach ([$running, $pending, $idle, $interrupted] as $job) {
      $this->assertSame(JobStatus::Cancelled->value, $this->reloadJob($job)->getStatus());
    }
    $this->assertSame([(string) $pipeline->id()], $this->announced);
  }

  /**
   * Terminate leaves jobs that already finished exactly as they were.
   *
   * Rewriting a completed job to cancelled would falsify the run's history.
   */
  public function testTerminateLeavesTerminalJobsUntouched(): void {
    $pipeline = $this->createPipeline('wf1', PipelineStatus::Running->value);
    $completed = $this->attachJob($pipeline, JobStatus::Completed->value);
    $failed = $this->attachJob($pipeline, JobStatus::Failed->value);

    $this->handler->resolveExecution(OverlapPolicy::Terminate->value, 'wf1', 't1', [], []);

    $this->assertSame(JobStatus::Completed->value, $this->reloadJob($completed)->getStatus());
    $this->assertSame(JobStatus::Failed->value, $this->reloadJob($failed)->getStatus());
  }

  /**
   * Terminate on a pipeline with no jobs is a plain cancellation.
   */
  public function testTerminateWithoutJobs(): void {
    $pipeline = $this->createPipeline('wf1', PipelineStatus::Pending->value);

    [$proceed] = $this->handler->resolveExecution(OverlapPolicy::Terminate->value, 'wf1', 't1', [], []);

    $this->assertTrue($proceed);
    $this->assertSame(PipelineStatus::Cancelled->value, $this->reload($pipeline)->getStatus());
  }

  /**
   * Buffers are keyed per trigger config, not per workflow.
   */
  public function testBuffersAreScopedPerTriggerConfig(): void {
    $this->createPipeline('wf1', PipelineStatus::Running->value);

    $this->handler->resolveExecution(OverlapPolicy::Buffer->value, 'wf1', 't1', ['n' => 1], []);
    $this->handler->resolveExecution(OverlapPolicy::Buffer->value, 'wf1', 't2', ['n' => 2], []);

    $first = $this->state->get('flowdrop_trigger.buffer.t1');
    $second = $this->state->get('flowdrop_trigger.buffer.t2');
    $this->assertIsArray($first);
    $this->assertIsArray($second);
    $this->assertSame(['n' => 1], $first['trigger_data'] ?? NULL);
    $this->assertSame(['n' => 2], $second['trigger_data'] ?? NULL);
  }

  /**
   * Creates and saves a pipeline for a workflow in a given status.
   */
  private function createPipeline(string $workflowId, string $status): FlowDropPipelineInterface {
    $storage = $this->entityTypeManager->getStorage('flowdrop_pipeline');
    $pipeline = $storage->create([
      'label' => 'Pipeline ' . $workflowId,
      'bundle' => 'default',
      'workflow_id' => $workflowId,
      'status' => $status,
      'started' => time() - 60,
    ]);
    self::assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    $pipeline->save();
    return $pipeline;
  }

  /**
   * Creates a job in the given status and attaches it to a pipeline.
   */
  private function attachJob(FlowDropPipelineInterface $pipeline, string $status): FlowDropJobInterface {
    $storage = $this->entityTypeManager->getStorage('flowdrop_job');
    $job = $storage->create([
      'label' => 'Job ' . $status,
      'bundle' => 'default',
      'status' => $status,
    ]);
    self::assertInstanceOf(FlowDropJobInterface::class, $job);
    $job->save();

    $existing = $pipeline->get('job_id')->getValue();
    self::assertIsArray($existing);
    $existing[] = ['target_id' => $job->id()];
    $pipeline->set('job_id', $existing);
    $pipeline->save();

    return $job;
  }

  /**
   * Reloads a pipeline, bypassing the static cache.
   */
  private function reload(FlowDropPipelineInterface $pipeline): FlowDropPipelineInterface {
    $storage = $this->entityTypeManager->getStorage('flowdrop_pipeline');
    $id = $pipeline->id();
    self::assertNotNull($id);
    $storage->resetCache([$id]);
    $reloaded = $storage->load($id);
    self::assertInstanceOf(FlowDropPipelineInterface::class, $reloaded);
    return $reloaded;
  }

  /**
   * Reloads a job, bypassing the static cache.
   */
  private function reloadJob(FlowDropJobInterface $job): FlowDropJobInterface {
    $storage = $this->entityTypeManager->getStorage('flowdrop_job');
    $id = $job->id();
    self::assertNotNull($id);
    $storage->resetCache([$id]);
    $reloaded = $storage->load($id);
    self::assertInstanceOf(FlowDropJobInterface::class, $reloaded);
    return $reloaded;
  }

}
