<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_stategraph\Unit\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Service\JobGenerationService;
use Drupal\flowdrop_runtime\Event\ExecutionCancelledEvent;
use Drupal\flowdrop_runtime\Event\ExecutionPausedEvent;
use Drupal\flowdrop_runtime\Event\PipelineCompletedEvent;
use Drupal\flowdrop_runtime\Event\PipelineSignalPollEvent;
use Drupal\flowdrop_runtime\Exception\OrchestrationException;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeService;
use Drupal\flowdrop_runtime\Service\Storage\JobStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface;
use Drupal\flowdrop_stategraph\Checkpointer\MemoryCheckpointer;
use Drupal\flowdrop_stategraph\DTO\ExecutionConfig;
use Drupal\flowdrop_stategraph\Service\CheckpointerFactory;
use Drupal\flowdrop_stategraph\Service\StateGraphOrchestrator;
use Drupal\flowdrop_stategraph\Service\StateManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * A cancelled StateGraph run persists its cancellation.
 *
 * A Cancel signal ends the run, so the run's final state records CANCELLED
 * and a final checkpoint stores it. Without that, the outcome would be
 * re-derived from `isComplete` on the next read and come back as COMPLETED.
 *
 * @group flowdrop_stategraph
 */
#[Group('flowdrop_stategraph')]
#[CoversClass(StateGraphOrchestrator::class)]
class StateGraphCancelCheckpointTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The thread the cancelled run belongs to.
   */
  private const THREAD_ID = "thread_cancel";

  /**
   * The orchestrator under test.
   */
  private StateGraphOrchestrator $orchestrator;

  /**
   * The state manager (real service).
   */
  private StateManager $stateManager;

  /**
   * The request-scoped checkpointer the run writes to.
   */
  private MemoryCheckpointer $memoryCheckpointer;

  /**
   * Every event dispatched during the run under test, in order.
   *
   * @var list<object>
   */
  private array $dispatched = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->buildOrchestrator(PipelineSignalPollEvent::ACTION_CANCEL);
  }

  /**
   * Builds the orchestrator, answering the first signal poll with $action.
   *
   * @param string $action
   *   `PipelineSignalPollEvent::ACTION_CANCEL` or `::ACTION_PAUSE`.
   */
  private function buildOrchestrator(string $action): void {
    $this->dispatched = [];

    $logger = $this->prophesize(LoggerInterface::class);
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

    $pipelineStorage = $this->prophesize(PipelineStorageInterface::class);
    $pipelineStorage->save(Argument::any());
    $registry = $this->prophesize(PipelineStorageRegistryInterface::class);
    $registry->getStorage(Argument::any())->willReturn($pipelineStorage->reveal());

    // Record every dispatched event, and answer the first signal poll with a
    // pending signal of the requested kind.
    $dispatched = &$this->dispatched;
    $eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
    $eventDispatcher->dispatch(Argument::any(), Argument::any())
      ->will(function (array $args) use (&$dispatched): object {
        $event = $args[0];
        if (!is_object($event)) {
          throw new \RuntimeException('dispatch() expects an event object.');
        }
        $dispatched[] = $event;
        return $event;
      });
    $eventDispatcher
      ->dispatch(Argument::type(PipelineSignalPollEvent::class), PipelineSignalPollEvent::NAME)
      ->will(function (array $args) use ($action, &$dispatched): object {
        $event = $args[0];
        if (!$event instanceof PipelineSignalPollEvent) {
          throw new \RuntimeException('dispatch() expects a signal poll event.');
        }
        $dispatched[] = $event;
        if ($action === PipelineSignalPollEvent::ACTION_PAUSE) {
          $event->attachPause('signal-1', 'operator paused the run', 7);
        }
        else {
          $event->attachCancel('signal-1', 'operator stopped the run', 7);
        }
        return $event;
      });

    $this->orchestrator = new StateGraphOrchestrator(
      $registry->reveal(),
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
   * Builds a running pipeline stamped with a memory-checkpointer config.
   *
   * @return \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface
   *   The pipeline to execute.
   */
  private function runningPipeline(): FlowDropPipelineRuntimeInterface {
    $stamped = new ExecutionConfig(
      checkpointerType: "memory",
      threadId: self::THREAD_ID,
    );

    $pipeline = $this->prophesize(FlowDropPipelineRuntimeInterface::class);
    $pipeline->id()->willReturn('42');
    $pipeline->getInputData()->willReturn(["question" => "hi"]);
    $pipeline->getExecutionContext()->willReturn([
      StateGraphOrchestrator::CONTEXT_ORCHESTRATOR_TYPE => 'flowdrop_stategraph',
      StateGraphOrchestrator::CONTEXT_STATEGRAPH_CONFIG => $stamped->toArray(),
    ]);
    $pipeline->setExecutionContext(Argument::type('array'))->willReturn($pipeline);
    $pipeline->getWorkflow()->willReturn(NULL);
    $pipeline->getStatus()->willReturn('running');
    $pipeline->isReadyToStart()->willReturn(FALSE);
    $pipeline->isPaused()->willReturn(FALSE);
    $pipeline->isRunning()->willReturn(TRUE);
    $pipeline->markAsCancelled()->willReturn($pipeline);
    $pipeline->pause()->willReturn($pipeline);

    return $pipeline->reveal();
  }

  /**
   * The dispatched events of the given class.
   *
   * @param class-string $class
   *   The event class to filter for.
   *
   * @return list<object>
   *   The matching events, in dispatch order.
   */
  private function eventsOfType(string $class): array {
    return array_values(array_filter(
      $this->dispatched,
      static fn(object $event): bool => $event instanceof $class,
    ));
  }

  /**
   * A cancelled run writes CANCELLED into its final checkpoint and response.
   *
   * Covers spec-registry: INT-13 (cancellation is persisted on the state and
   * in the checkpoint payload, so it survives the round-trip instead of being
   * re-derived as COMPLETED).
   */
  public function testCancelSignalPersistsCancellation(): void {
    $response = $this->orchestrator->executePipeline($this->runningPipeline(), 5);

    $this->assertSame(WorkflowSnapshot::STATUS_CANCELLED, $response->getStatus());

    // The final state travels on the response metadata, the same channel a
    // normally-finishing run uses, and it carries the cancellation.
    $finalState = $response->getMetadata()["final_state"] ?? NULL;
    $this->assertIsArray($finalState);
    $this->assertSame(WorkflowSnapshot::STATUS_CANCELLED, $finalState["status"]);
    $this->assertTrue($finalState["isComplete"]);

    // And the checkpoint written for the thread says the same after a read.
    $latest = $this->memoryCheckpointer->getLatest(self::THREAD_ID);
    $this->assertNotNull($latest);
    $this->assertSame("workflow_end", $latest->nodeId);
    $this->assertSame(WorkflowSnapshot::STATUS_CANCELLED, $latest->state->status);
    $this->assertSame(WorkflowSnapshot::STATUS_CANCELLED, $latest->state->resolveSnapshotStatus());
    $this->assertTrue($latest->state->isCancelled());
  }

  /**
   * A cancel signal announces the run's end on the completion channel.
   *
   * Cancellation is a terminal outcome, so it must ride the same channel as
   * completion and failure: subscribers that close out a run (session status
   * notices, the sub-workflow completion sentinel) listen to
   * PipelineCompletedEvent only, and a cancel that dispatched merely
   * ExecutionCancelledEvent would leave them waiting forever on a run that is
   * already dead. Both events must fire, and the completion one must carry
   * `cancelled` rather than a green `completed`.
   *
   * Covers spec-registry: INT-5 (cancel dispatches both events)
   */
  public function testCancelAnnouncesCompletionWithCancelledStatus(): void {
    $response = $this->orchestrator->executePipeline($this->runningPipeline(), 5);

    $this->assertSame(WorkflowSnapshot::STATUS_CANCELLED, $response->getStatus());
    $this->assertSame('signal-1', $response->getMetadata()['signal_id']);
    $this->assertSame('operator stopped the run', $response->getMetadata()['reason']);

    $this->assertCount(1, $this->eventsOfType(ExecutionCancelledEvent::class),
      'The cancellation itself is announced exactly once.');

    $completions = $this->eventsOfType(PipelineCompletedEvent::class);
    $this->assertCount(1, $completions,
      'A cancelled run must announce its end like any other terminal outcome.');
    $completion = $completions[0];
    $this->assertInstanceOf(PipelineCompletedEvent::class, $completion);
    $this->assertSame(PipelineStatus::Cancelled->value, $completion->getStatus());
    $this->assertSame('42', $completion->getPipelineId());
  }

  /**
   * A pause signal pauses without announcing the run as finished.
   *
   * The mirror of the case above, and the reason the completion announcement
   * cannot simply be moved into the shared signal path: a pause is NOT a
   * terminal outcome. The signal row stays pending so the standard
   * InterruptResolved path can resume it, and nothing may tell subscribers the
   * run ended — a session that closed its notice here would never reopen it.
   *
   * Covers spec-registry: INT-5 (pause dispatches only ExecutionPausedEvent)
   */
  public function testPauseDoesNotAnnounceCompletion(): void {
    $this->buildOrchestrator(PipelineSignalPollEvent::ACTION_PAUSE);

    $response = $this->orchestrator->executePipeline($this->runningPipeline(), 5);

    $this->assertSame(WorkflowSnapshot::STATUS_PAUSED, $response->getStatus());
    $this->assertSame('signal-1', $response->getMetadata()['signal_id']);
    $this->assertCount(1, $this->eventsOfType(ExecutionPausedEvent::class));
    $this->assertSame([], $this->eventsOfType(PipelineCompletedEvent::class),
      'A paused run has not finished, so nothing may announce that it has.');
    $this->assertSame([], $this->eventsOfType(ExecutionCancelledEvent::class));
  }

  /**
   * The checkpoint a cancelled run leaves behind cannot be resumed.
   *
   * Covers spec-registry: INT-13 and INT-14 (a terminal checkpoint — now
   * including a demonstrably cancelled one — is never re-entered).
   */
  public function testTheCancelledCheckpointIsNotResumable(): void {
    $this->orchestrator->executePipeline($this->runningPipeline(), 5);
    $latest = $this->memoryCheckpointer->getLatest(self::THREAD_ID);
    $this->assertNotNull($latest);

    $request = new OrchestrationRequest(
      workflowId: "wf_cancelled",
      pipelineId: "pipeline_test",
      workflow: ["id" => "wf_cancelled", "nodes" => [], "edges" => []],
      initialData: [],
      options: [
        "stategraph" => [
          "checkpointer_type" => "memory",
          "resume_from_checkpoint" => $latest->id,
        ],
      ],
    );

    $this->expectException(OrchestrationException::class);
    $this->expectExceptionMessage('status "' . WorkflowSnapshot::STATUS_CANCELLED . '"');

    $this->orchestrator->orchestrate($request);
  }

}
