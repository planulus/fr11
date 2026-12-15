<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\Core\Queue\QueueWorkerInterface;
use Symfony\Component\DependencyInjection\Reference;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptDirection;
use Drupal\flowdrop_interrupt\Enum\InterruptStatus;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_interrupt\EventSubscriber\PipelineSignalPollSubscriber;
use Drupal\flowdrop_interrupt\Message\InwardSignalMessage;
use Drupal\flowdrop_interrupt\Service\InterruptManagerInterface;
use Drupal\flowdrop_interrupt\DTO\ExecutionStamp;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_pipeline\Constants\ExecutionContextKeys;
use Drupal\flowdrop_pipeline\Constants\PausedReason;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_runtime\Event\PipelineSignalPollEvent;
use Drupal\flowdrop_runtime\Service\Orchestrator\AsynchronousOrchestrator;
use Drupal\flowdrop_runtime\Service\Orchestrator\PipelineExecutorResolver;
use Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousPipelineOrchestrator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A run is never executed by the queue worker and the inbox resume at once.
 *
 * An async run that hits its execution budget re-queues a continuation item
 * AND raises an "Execution budget reached" Pause signal for people. Resolving
 * that signal resumes the run inline; the worker takes the same run from the
 * queue. The two share one execution claim (the per-run lock), so whoever
 * holds it works the run and the other leaves it alone.
 *
 * @group flowdrop_interrupt
 */
#[Group('flowdrop_interrupt')]
#[RunTestsInSeparateProcesses]
class BudgetPauseResumeClaimTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   *
   * The kernel `lock` service is a NullLockBackend that never refuses; the
   * claim needs a real one, with the "other process" modelled as a second
   * independent backend instance.
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('lock', DatabaseLockBackend::class)
      ->addArgument(new Reference('database'));
  }

  /**
   * An inbox resume does not run the job while another process holds the run.
   *
   * Covers spec-registry: ORC-14 (the execution claim covers every executor
   * of a run, including the inline resume of a budget pause).
   */
  public function testInboxResumeLeavesClaimedRunToTheWorker(): void {
    $pipeline = $this->budgetPausedPipeline('claim_held');
    $pipelineId = (string) $pipeline->id();
    $signal = $this->container->get('flowdrop_interrupt.manager')->findPendingInwardSignal($pipelineId);
    $this->assertNotNull($signal, 'The budget pause raises a Pause signal for people.');

    // Another process (the queue worker) holds the run's execution claim.
    $worker = new DatabaseLockBackend($this->container->get('database'));
    $this->assertTrue($worker->acquire(AsynchronousOrchestrator::CLAIM_PREFIX . $pipelineId, 120.0));

    $resolved = $this->container->get('flowdrop_interrupt.manager')
      ->resolveInterrupt((string) $signal->uuid(), ['resume' => TRUE], 1);
    $this->assertNotNull($resolved, "The person's resolve still succeeds.");

    $after = $this->loadPipeline($pipelineId);
    $this->assertSame(PipelineStatus::Paused->value, $after->getStatus(),
      'The inline resume must not execute a run another process has claimed: ' . $this->jobTrail($after));
    $this->assertSame(1, $this->completedJobCount($after), $this->jobTrail($after));

    // Once the claim is free the worker finishes the run.
    $worker->release(AsynchronousOrchestrator::CLAIM_PREFIX . $pipelineId);
    $orchestrator = $this->container->get('flowdrop_runtime.asynchronous_orchestrator');
    $this->assertInstanceOf(AsynchronousOrchestrator::class, $orchestrator);
    $orchestrator->executePipeline($after);
    $this->assertSame(PipelineStatus::Completed->value, $this->loadPipeline($pipelineId)->getStatus());
  }

  /**
   * Resolving the budget signal adds no continuation of its own.
   *
   * Covers spec-registry: ORC-14. The budget pause has already queued the
   * continuation, and every chunk queues the next, so a second item would
   * start a second chain that runs until the run ends. A claim held by the
   * first lets the other in once it expires.
   */
  public function testResolvingTheBudgetSignalQueuesNoSecondContinuation(): void {
    $pipeline = $this->chunkPausedPipeline('d1_single', OrchestratorHelperInterface::ASYNCHRONOUS);
    $pipelineId = (string) $pipeline->id();
    $queue = $this->container->get('queue')->get('flowdrop_runtime_pipeline_execution');
    $this->assertSame(1, $queue->numberOfItems(), 'The budget pause queued its continuation.');
    $signal = $this->container->get('flowdrop_interrupt.manager')->findPendingInwardSignal($pipelineId);
    $this->assertNotNull($signal);

    $this->container->get('flowdrop_interrupt.manager')
      ->resolveInterrupt((string) $signal->uuid(), ['resume' => TRUE], 1);

    $after = $this->loadPipeline($pipelineId);
    $this->assertSame(PipelineStatus::Paused->value, $after->getStatus(), 'The run stays for the worker.');
    $this->assertSame(1, $queue->numberOfItems(), 'The resolve queues nothing beyond the pause continuation.');

    $item = $queue->claimItem();
    $this->assertIsObject($item);
    $worker = $this->container->get('plugin.manager.queue_worker')
      ->createInstance('flowdrop_runtime_pipeline_execution');
    $this->assertInstanceOf(QueueWorkerInterface::class, $worker);
    $data = $item->data ?? NULL;
    $this->assertIsArray($data);
    $worker->processItem($data);
    $queue->deleteItem($item);
    $this->assertSame(PipelineStatus::Completed->value, $this->loadPipeline($pipelineId)->getStatus());
    $this->assertSame(0, $queue->numberOfItems(), 'The finished run leaves no second chain behind.');
    $this->assertArrayNotHasKey(ExecutionContextKeys::CONTINUATION_QUEUED, $this->loadPipeline($pipelineId)->getExecutionContext(),
      'The next chunk clears the flag.');
  }

  /**
   * A run the worker paused is left to the queue whatever it declares.
   *
   * Covers spec-registry: ORC-14. Only the workflow launcher stamps an
   * orchestrator type; an admin start queues the run without one. What
   * decides is that a chunk queued the continuation, not what was declared.
   */
  public function testChunkPausedRunWithoutStampIsLeftToTheQueue(): void {
    $pipeline = $this->chunkPausedPipeline('d3_unstamped', NULL);
    $pipelineId = (string) $pipeline->id();
    $this->assertArrayNotHasKey(PipelineExecutorResolver::CONTEXT_ORCHESTRATOR_TYPE, $pipeline->getExecutionContext());
    $this->assertTrue($pipeline->getExecutionContext()[ExecutionContextKeys::CONTINUATION_QUEUED] ?? FALSE, 'The chunk recorded its queued continuation.');
    $signal = $this->container->get('flowdrop_interrupt.manager')->findPendingInwardSignal($pipelineId);
    $this->assertNotNull($signal);
    $completedBefore = $this->completedJobCount($pipeline);

    $this->container->get('flowdrop_interrupt.manager')
      ->resolveInterrupt((string) $signal->uuid(), ['resume' => TRUE], 1);

    $after = $this->loadPipeline($pipelineId);
    $this->assertSame($completedBefore, $this->completedJobCount($after),
      'No job runs in the request that resolved the signal: ' . $this->jobTrail($after));
    $this->assertSame(PipelineStatus::Paused->value, $after->getStatus());
    $this->assertSame(1, $this->container->get('queue')->get('flowdrop_runtime_pipeline_execution')->numberOfItems());
  }

  /**
   * A sync-declared run still resumes inline, and releases its claim after.
   *
   * Covers spec-registry: ORC-14. No worker competes for a sync run, so the
   * inline resume is its only continuation.
   */
  public function testInboxResumeRunsSyncRunInlineAndReleasesTheClaim(): void {
    $pipeline = $this->budgetPausedPipeline('k2_sync', OrchestratorHelperInterface::SYNCHRONOUS_PIPELINE);
    $pipelineId = (string) $pipeline->id();
    $signal = $this->container->get('flowdrop_interrupt.manager')->findPendingInwardSignal($pipelineId);
    $this->assertNotNull($signal);

    $this->container->get('flowdrop_interrupt.manager')
      ->resolveInterrupt((string) $signal->uuid(), ['resume' => TRUE], 1);

    $after = $this->loadPipeline($pipelineId);
    $this->assertSame(PipelineStatus::Completed->value, $after->getStatus(), $this->jobTrail($after));

    $other = new DatabaseLockBackend($this->container->get('database'));
    $this->assertTrue($other->acquire(AsynchronousOrchestrator::CLAIM_PREFIX . $pipelineId, 5.0),
      'The inline resume released its claim.');
  }

  /**
   * The worker's continuation chunk makes progress past its own budget signal.
   *
   * Covers spec-registry: INT-5 (a pending Pause signal pauses the loop) and
   * ORC-14 (async chunking is budget pause -> re-queue -> resume).
   */
  public function testContinuationChunkRunsDespiteThePendingBudgetSignal(): void {
    $pipeline = $this->budgetPausedPipeline('chunk_stall');
    $pipelineId = (string) $pipeline->id();
    $this->assertNotNull(
      $this->container->get('flowdrop_interrupt.manager')->findPendingInwardSignal($pipelineId),
    );
    $this->assertSame(1, $this->completedJobCount($pipeline));

    $orchestrator = $this->container->get('flowdrop_runtime.asynchronous_orchestrator');
    $this->assertInstanceOf(AsynchronousOrchestrator::class, $orchestrator);
    // The queued continuation runs in a later request; the poll subscriber's
    // per-request 100 ms "no signal" memo must not hide the pending signal.
    usleep(150_000);
    $orchestrator->executePipeline($pipeline);

    $after = $this->loadPipeline($pipelineId);
    $this->assertGreaterThan(1, $this->completedJobCount($after),
      'The queued continuation must run jobs, not pause on the signal its own budget pause raised: ' . $this->jobTrail($after));
  }

  /**
   * The budget Pause signal carries no session; only the generic resume runs.
   *
   * Covers spec-registry: ORC-14. SessionInterruptResolvedSubscriber resumes
   * only interrupts that carry a session id and are the pipeline's pending
   * question; an inward signal is neither (the signal handler stamps no
   * session, and only the HITL hand-off sets the pending slot). That is why
   * the inline resume of a budget pause has one door, and that door takes the
   * claim.
   */
  public function testBudgetSignalIsNotSessionBound(): void {
    $pipeline = $this->budgetPausedPipeline('claim_session');
    $signal = $this->container->get('flowdrop_interrupt.manager')
      ->findPendingInwardSignal((string) $pipeline->id());
    $this->assertNotNull($signal);
    $this->assertNull($signal->getSessionId());
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    $this->assertNull($pipeline->getPendingInterruptId());
  }

  /**
   * A person's Cancel queued behind the budget signal ends the continuation.
   *
   * Covers spec-registry: INT-5 (a pending Cancel signal cancels the loop at
   * the next poll). The system budget signal is the oldest pending inward row,
   * so a poll that only skips it never reaches the person's signal.
   */
  public function testPersonsCancelEndsTheContinuation(): void {
    $pipeline = $this->budgetPausedPipeline('k1_cancel');
    $this->dispatchSignal($pipeline, InterruptType::Cancel);

    $this->runContinuation($pipeline);

    $after = $this->loadPipeline((string) $pipeline->id());
    $this->assertSame(PipelineStatus::Cancelled->value, $after->getStatus(),
      'The Cancel from uid 7 must be honoured: ' . $this->jobTrail($after));
  }

  /**
   * A person's Pause queued behind the budget signal pauses the continuation.
   *
   * Covers spec-registry: INT-5.
   */
  public function testPersonsPauseHoldsTheContinuation(): void {
    $pipeline = $this->budgetPausedPipeline('k1_pause');
    $this->dispatchSignal($pipeline, InterruptType::Pause);

    $this->runContinuation($pipeline);

    $after = $this->loadPipeline((string) $pipeline->id());
    $this->assertSame(PipelineStatus::Paused->value, $after->getStatus(), $this->jobTrail($after));
    $this->assertSame(1, $this->completedJobCount($after),
      'The Pause from uid 7 must stop the continuation before it runs a job: ' . $this->jobTrail($after));
  }

  /**
   * Once the continuation polls, the budget signal no longer blocks signals.
   *
   * Covers spec-registry: INT-5 and INT-16 (a second Cancel/Pause is refused
   * while an inward signal is pending). A running run has no use for the
   * budget signal, so it must not hold that slot.
   */
  public function testContinuationRetiresTheBudgetSignal(): void {
    $pipeline = $this->budgetPausedPipeline('k1_retire');
    $pipelineId = (string) $pipeline->id();
    $manager = $this->container->get('flowdrop_interrupt.manager');
    $budgetSignalId = $manager->findPendingInwardSignal($pipelineId)?->id();
    $this->assertNotNull($budgetSignalId);

    // The continuation's first poll, as the loop dispatches it.
    usleep(150_000);
    $this->container->get('event_dispatcher')->dispatch(
      new PipelineSignalPollEvent(pipelineId: $pipelineId, executionId: 'k1', workflowId: 'k1_retire'),
      PipelineSignalPollEvent::NAME,
    );

    $this->assertNull($manager->findPendingInwardSignal($pipelineId),
      'The running continuation retires the budget signal.');
    $retired = $this->container->get('entity_type.manager')->getStorage('flowdrop_interrupt')
      ->loadUnchanged($budgetSignalId);
    $this->assertInstanceOf(FlowDropInterruptInterface::class, $retired);
    $this->assertSame(InterruptStatus::Cancelled, $retired->getStatus());

    // The first user (uid 1) bypasses the signal route's access check.
    $this->setCurrentUser($this->createUser());
    $request = Request::create(
      sprintf('/api/flowdrop/pipeline/%s/cancel?_format=json', $pipelineId),
      'POST',
      server: ['CONTENT_TYPE' => 'application/json'],
      content: '{}',
    );
    $request->headers->set('X-CSRF-Token', $this->container->get('csrf_token')->get('rest'));
    $response = $this->container->get('http_kernel')->handle($request);
    $this->assertSame(Response::HTTP_ACCEPTED, $response->getStatusCode(), (string) $response->getContent());
  }

  /**
   * Retiring the budget signal never overwrites a resolve that got there first.
   *
   * Covers spec-registry: INT-3 and INT-16 (a signal row is decided under its
   * resolve lock, on the stored row). The poll looks the signal up, and a
   * person can resolve it from the inbox before the poll writes: the copy the
   * poll holds is still pending, so an unlocked save would turn `resolved`
   * back into `cancelled`.
   */
  public function testRetiringTheBudgetSignalKeepsConcurrentResolve(): void {
    $pipeline = $this->budgetPausedPipeline('d5_race');
    $pipelineId = (string) $pipeline->id();
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_interrupt');
    $manager = $this->container->get('flowdrop_interrupt.manager');
    $signalId = $manager->findPendingInwardSignal($pipelineId)?->id();
    $this->assertNotNull($signalId);

    // The copy the poll looks up, loaded before the person's resolve lands.
    $polled = $storage->loadUnchanged($signalId);
    $other = $storage->loadUnchanged($signalId);
    $this->assertInstanceOf(FlowDropInterruptInterface::class, $polled);
    $this->assertInstanceOf(FlowDropInterruptInterface::class, $other);
    $this->assertNotSame($polled, $other);
    $lookups = 0;
    $lookup = $this->createMock(InterruptManagerInterface::class);
    $lookup->method('findPendingInwardSignal')->willReturnCallback(
      function () use (&$lookups, $polled, $other) {
        $lookups++;
        if ($lookups === 1) {
          // The resolve from the inbox lands after the lookup read the row.
          $other->resolve(['resume' => TRUE], 1);
          $other->save();
          return $polled;
        }
        return NULL;
      },
    );
    $subscriber = new PipelineSignalPollSubscriber(
      $lookup,
      $this->container->get('logger.channel.flowdrop_interrupt'),
      $this->container->get('flowdrop_interrupt.outward_interrupt_canceller'),
      $this->container->get('lock'),
      $this->container->get('entity_type.manager'),
    );

    usleep(150_000);
    $subscriber->onPoll(new PipelineSignalPollEvent(pipelineId: $pipelineId, executionId: 'd5', workflowId: 'd5_race'));

    $stored = $storage->loadUnchanged($signalId);
    $this->assertInstanceOf(FlowDropInterruptInterface::class, $stored);
    $this->assertSame(InterruptStatus::Resolved, $stored->getStatus(),
      'The poll must not retire a signal a person has already resolved.');
  }

  /**
   * A busy resolve lock leaves the budget signal for the next poll.
   *
   * Covers spec-registry: INT-3.
   */
  public function testBudgetSignalIsLeftWhileItsResolveLockIsHeld(): void {
    $pipeline = $this->budgetPausedPipeline('d5_busy');
    $pipelineId = (string) $pipeline->id();
    $manager = $this->container->get('flowdrop_interrupt.manager');
    $signal = $manager->findPendingInwardSignal($pipelineId);
    $this->assertNotNull($signal);

    $other = new DatabaseLockBackend($this->container->get('database'));
    $this->assertTrue($other->acquire('flowdrop_interrupt_resolve_' . $signal->uuid(), 30.0));

    usleep(150_000);
    $this->container->get('event_dispatcher')->dispatch(
      new PipelineSignalPollEvent(pipelineId: $pipelineId, executionId: 'd5', workflowId: 'd5_busy'),
      PipelineSignalPollEvent::NAME,
    );
    $this->assertSame((string) $signal->uuid(), (string) $manager->findPendingInwardSignal($pipelineId)?->uuid(),
      'A signal someone is resolving right now is not retired under them.');

    $other->release('flowdrop_interrupt_resolve_' . $signal->uuid());
    usleep(150_000);
    $this->container->get('event_dispatcher')->dispatch(
      new PipelineSignalPollEvent(pipelineId: $pipelineId, executionId: 'd5', workflowId: 'd5_busy'),
      PipelineSignalPollEvent::NAME,
    );
    $this->assertNull($manager->findPendingInwardSignal($pipelineId), 'The next poll retires it.');
  }

  /**
   * Raises an inward signal from uid 7 while the budget signal is pending.
   */
  protected function dispatchSignal(FlowDropPipelineRuntimeInterface $pipeline, InterruptType $type): void {
    $this->container->get('flowdrop_interrupt.message_bus')->dispatch(
      new InwardSignalMessage(
        type: $type,
        message: 'from a person',
        targetPipelineId: (string) $pipeline->id(),
        initiatorUid: 7,
        reason: 'person',
      ),
      new ExecutionStamp(
        workflowId: (string) $pipeline->getWorkflow()?->id(),
        nodeId: 'signal:' . $type->value,
        direction: InterruptDirection::Inward,
      ),
    );
  }

  /**
   * Runs the queued continuation chunk, in a later request.
   */
  protected function runContinuation(FlowDropPipelineRuntimeInterface $pipeline): void {
    $orchestrator = $this->container->get('flowdrop_runtime.asynchronous_orchestrator');
    $this->assertInstanceOf(AsynchronousOrchestrator::class, $orchestrator);
    usleep(150_000);
    $orchestrator->executePipeline($pipeline);
  }

  /**
   * Builds a queued async run that has run one job and hit its budget.
   */
  protected function budgetPausedPipeline(string $id, string $orchestratorType = OrchestratorHelperInterface::ASYNCHRONOUS): FlowDropPipelineRuntimeInterface {
    $workflow = $this->createWorkflow($id, [
      $this->loggerNode('first', 'one'),
      $this->loggerNode('second', 'two'),
      $this->loggerNode('third', 'three'),
    ], [
      $this->edge('first', 'trigger', 'second', 'trigger'),
      $this->edge('second', 'trigger', 'third', 'trigger'),
    ]);

    $orchestrator = $this->container->get('flowdrop_runtime.asynchronous_orchestrator');
    $this->assertInstanceOf(AsynchronousOrchestrator::class, $orchestrator);
    $response = $orchestrator->orchestrate(new OrchestrationRequest(
      (string) $workflow->id(),
      OrchestrationRequest::generatePipelineId((string) $workflow->id()),
      [
        'id' => $workflow->id(),
        'label' => $workflow->getLabel(),
        'nodes' => $workflow->getNodes(),
        'edges' => $workflow->getEdges(),
        'metadata' => $workflow->getMetadata(),
      ],
      [],
      [],
    ));
    $pipelineId = $response->getResults()['pipeline_id'] ?? NULL;
    $this->assertIsScalar($pipelineId);
    $pipeline = $this->loadPipeline((string) $pipelineId);
    // The launcher stamps the declared orchestrator on every run it creates.
    $pipeline->setExecutionContext([PipelineExecutorResolver::CONTEXT_ORCHESTRATOR_TYPE => $orchestratorType] + $pipeline->getExecutionContext());
    $pipeline->save();

    // One iteration of budget: the engine pauses with ready jobs left, which
    // is what the worker's chunk does at its own limits.
    $sync = $this->container->get('flowdrop_runtime.synchronous_pipeline_orchestrator');
    $this->assertInstanceOf(SynchronousPipelineOrchestrator::class, $sync);
    $sync->executePipeline($pipeline, 1);

    $pipeline = $this->loadPipeline((string) $pipelineId);
    $this->assertSame(PipelineStatus::Paused->value, $pipeline->getStatus(), $this->jobTrail($pipeline));
    $this->assertSame(PausedReason::MAX_ITERATIONS, $pipeline->getExecutionContext()[PausedReason::CONTEXT_KEY] ?? NULL);
    return $pipeline;
  }

  /**
   * Builds an async run that the worker's own chunk budget-paused.
   *
   * The chunk allows 50 iterations, so a chain just past that pauses with
   * the continuation queued, exactly as in production. The queue holds that
   * one continuation and nothing else.
   *
   * @param string $id
   *   The workflow id.
   * @param string|null $orchestratorType
   *   The `orchestrator_type` to stamp, or NULL for an unstamped run (an
   *   admin start does not stamp one).
   */
  protected function chunkPausedPipeline(string $id, ?string $orchestratorType): FlowDropPipelineRuntimeInterface {
    $nodes = [];
    $edges = [];
    for ($i = 1; $i <= 52; $i++) {
      $nodes[] = $this->loggerNode('n' . $i, 'step ' . $i);
      if ($i > 1) {
        $edges[] = $this->edge('n' . ($i - 1), 'trigger', 'n' . $i, 'trigger');
      }
    }
    $workflow = $this->createWorkflow($id, $nodes, $edges);

    $orchestrator = $this->container->get('flowdrop_runtime.asynchronous_orchestrator');
    $this->assertInstanceOf(AsynchronousOrchestrator::class, $orchestrator);
    $response = $orchestrator->orchestrate(new OrchestrationRequest(
      (string) $workflow->id(),
      OrchestrationRequest::generatePipelineId((string) $workflow->id()),
      [
        'id' => $workflow->id(),
        'label' => $workflow->getLabel(),
        'nodes' => $workflow->getNodes(),
        'edges' => $workflow->getEdges(),
        'metadata' => $workflow->getMetadata(),
      ],
      [],
      [],
    ));
    $pipelineId = $response->getResults()['pipeline_id'] ?? NULL;
    $this->assertIsScalar($pipelineId);
    $pipeline = $this->loadPipeline((string) $pipelineId);
    if ($orchestratorType !== NULL) {
      $pipeline->setExecutionContext([PipelineExecutorResolver::CONTEXT_ORCHESTRATOR_TYPE => $orchestratorType] + $pipeline->getExecutionContext());
      $pipeline->save();
    }

    // The item the start queued is the worker's current one; the chunk it
    // runs queues the continuation.
    $this->container->get('queue')->get('flowdrop_runtime_pipeline_execution')->deleteQueue();
    $orchestrator->executePipeline($pipeline);

    $pipeline = $this->loadPipeline((string) $pipelineId);
    $this->assertSame(PipelineStatus::Paused->value, $pipeline->getStatus(), $this->jobTrail($pipeline));
    $this->assertSame(PausedReason::MAX_ITERATIONS, $pipeline->getExecutionContext()[PausedReason::CONTEXT_KEY] ?? NULL);
    return $pipeline;
  }

  /**
   * Counts a pipeline's completed jobs.
   */
  protected function completedJobCount(FlowDropPipelineRuntimeInterface $pipeline): int {
    $count = 0;
    foreach ($pipeline->getJobs() as $job) {
      if ($job->getStatus() === JobStatus::Completed->value) {
        $count++;
      }
    }
    return $count;
  }

}
