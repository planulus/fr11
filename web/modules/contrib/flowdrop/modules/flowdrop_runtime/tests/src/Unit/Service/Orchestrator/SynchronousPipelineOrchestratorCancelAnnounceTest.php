<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Orchestrator;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_pipeline\Service\JobGenerationService;
use Drupal\flowdrop_runtime\Event\PipelineCompletedEvent;
use Drupal\flowdrop_runtime\Event\PipelineSignalPollEvent;
use Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousPipelineOrchestrator;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeService;
use Drupal\flowdrop_runtime\Service\Storage\JobStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Cancellation is announced like every other terminal outcome.
 *
 * A Cancel signal picked up mid-run must not end the run silently: the
 * orchestrator dispatches a PipelineCompletedEvent carrying CANCELLED so
 * subscribers (session status notices, sub-workflow completion sentinels)
 * see the run end. The signal path lives in AbstractOrchestratorBase and
 * is shared by all three loop engines; this test drives it through the
 * sync pipeline strategy.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(SynchronousPipelineOrchestrator::class)]
class SynchronousPipelineOrchestratorCancelAnnounceTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The orchestrator under test.
   */
  private SynchronousPipelineOrchestrator $orchestrator;

  /**
   * Every PipelineCompletedEvent the orchestrator dispatched.
   *
   * @var list<\Drupal\flowdrop_runtime\Event\PipelineCompletedEvent>
   */
  private array $completedEvents = [];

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

    $pipelineStorage = $this->prophesize(PipelineStorageInterface::class);
    $pipelineStorage->save(Argument::any());
    $registry = $this->prophesize(PipelineStorageRegistryInterface::class);
    $registry->getStorage(Argument::any())->willReturn($pipelineStorage->reveal());

    // The poll subscriber side: answer the first signal poll with a pending
    // Cancel signal, and capture every PipelineCompletedEvent dispatched.
    // Prophecy rebinds will() callbacks to its own scope, so the capture
    // array is bound by reference instead of via $this.
    $completedRef = &$this->completedEvents;
    $eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
    $eventDispatcher->dispatch(Argument::any(), Argument::any())->willReturnArgument(0);
    $eventDispatcher
      ->dispatch(Argument::type(PipelineSignalPollEvent::class), PipelineSignalPollEvent::NAME)
      ->will(function (array $args) {
        $event = $args[0];
        Assert::assertInstanceOf(PipelineSignalPollEvent::class, $event);
        $event->attachCancel('signal-1', 'operator changed their mind', 7);
        return $event;
      });
    $eventDispatcher
      ->dispatch(Argument::type(PipelineCompletedEvent::class), PipelineCompletedEvent::NAME)
      ->will(function (array $args) use (&$completedRef) {
        $completedRef[] = $args[0];
        return $args[0];
      });

    $this->orchestrator = new SynchronousPipelineOrchestrator(
      $registry->reveal(),
      $this->prophesize(JobStorageInterface::class)->reveal(),
      $this->prophesize(NodeRuntimeService::class)->reveal(),
      $this->prophesize(JobGenerationService::class)->reveal(),
      $eventDispatcher->reveal(),
      $logger->reveal(),
    );
  }

  /**
   * A mid-run Cancel signal dispatches CANCELLED exactly once.
   *
   * Covers spec-registry: ORC-15 (a cancelled run is announced like every
   * other terminal outcome: the cancel path dispatches PipelineCompletedEvent
   * carrying CANCELLED exactly once instead of ending the run silently).
   */
  public function testCancelSignalAnnouncesCancelledExactlyOnce(): void {
    $pipeline = $this->prophesize(FlowDropPipelineRuntimeInterface::class);
    $pipeline->id()->willReturn('42');
    $pipeline->getStatus()->willReturn(PipelineStatus::Running->value);
    $pipeline->isReadyToStart()->willReturn(FALSE);
    $pipeline->isPaused()->willReturn(FALSE);
    $pipeline->isRunning()->willReturn(TRUE);
    $pipeline->getWorkflow()->willReturn(NULL);
    $pipeline->getExecutionContext()->willReturn(['origin' => 'test']);
    $pipeline->setExecutionContext(Argument::type('array'))->willReturn($pipeline);
    $pipeline->markAsCancelled()->willReturn($pipeline)->shouldBeCalledOnce();

    $response = $this->orchestrator->executePipeline($pipeline->reveal(), 5);

    $this->assertSame(PipelineStatus::Cancelled->value, $response->getStatus());
    $this->assertCount(1, $this->completedEvents, 'The cancellation is announced exactly once.');
    $event = $this->completedEvents[0];
    $this->assertSame(PipelineStatus::Cancelled->value, $event->getStatus());
    $this->assertSame('42', $event->getPipelineId());
    $this->assertSame('42', $event->getExecutionId());
    $this->assertSame('test', $event->getPipelineContext()['origin'] ?? NULL);
    $this->assertArrayHasKey('execution_time_us', $event->getPipelineContext());
  }

}
