<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptDirection;
use Drupal\flowdrop_interrupt\Enum\InterruptStatus;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_session\Constants\MessageStatus;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Event\SessionResetEvent;
use Drupal\flowdrop_session\Event\SessionStoppedEvent;
use Drupal\flowdrop_session\Room\MessageDraft;
use Drupal\flowdrop_session\Room\MessageQuery;
use Drupal\flowdrop_session\Room\RoomReaderInterface;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use Drupal\flowdrop_session\Room\RoomSpec;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\flowdrop_session\Service\SessionRunControl;
use Drupal\flowdrop_session\Service\SessionRunControlInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Covers stop and reset of a session's run.
 *
 * State changes and the events announcing them; no row is written (the
 * Playground posts the notices).
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[RunTestsInSeparateProcesses]
#[CoversClass(SessionRunControl::class)]
class SessionRunControlTest extends WorkflowExecutionTestBase {

  /**
   * The service under test.
   */
  private SessionRunControlInterface $runControl;

  /**
   * The room under test.
   */
  private FlowDropSessionInterface $room;

  /**
   * The stop announcements seen.
   *
   * @var list<\Drupal\flowdrop_session\Event\SessionStoppedEvent>
   */
  private array $stopped = [];

  /**
   * The reset announcements seen.
   *
   * @var list<\Drupal\flowdrop_session\Event\SessionResetEvent>
   */
  private array $resets = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $runControl = $this->container->get(SessionRunControlInterface::class);
    $this->assertInstanceOf(SessionRunControl::class, $runControl);
    $this->runControl = $runControl;

    $workflow = $this->createWorkflow('run_control', [], []);
    $this->room = $this->container->get(RoomRepositoryInterface::class)->create(RoomSpec::forWorkflow($workflow));

    $dispatcher = $this->container->get('event_dispatcher');
    $dispatcher->addListener(SessionStoppedEvent::NAME, function (SessionStoppedEvent $event): void {
      $this->stopped[] = $event;
    });
    $dispatcher->addListener(SessionResetEvent::NAME, function (SessionResetEvent $event): void {
      $this->resets[] = $event;
    });
  }

  /**
   * Stop cancels the current pipeline, idles the room and says so.
   */
  public function testStopCancelsTheRunningPipeline(): void {
    $pipeline = $this->createPipeline(PipelineStatus::Running->value);
    $this->room->setStatus(SessionStatus::Running->value)
      ->setCurrentPipelineId((int) $pipeline->id())
      ->save();

    $this->runControl->stop($this->room);

    $this->assertSame(SessionStatus::Idle->value, $this->room->getStatus());
    $this->assertNull($this->room->getCurrentPipelineId());
    $this->assertSame(PipelineStatus::Cancelled->value, $this->reloadPipeline($pipeline)->getStatus());
    // State only: the stop is announced, not written into the room (the
    // Playground posts its notice on the event).
    $this->assertSame(0, $this->rowCount());
    $this->assertCount(1, $this->stopped);
    $this->assertSame((string) $this->room->id(), $this->stopped[0]->sessionId);
    $this->assertSame((string) $pipeline->id(), $this->stopped[0]->pipelineId);
  }

  /**
   * Stop refuses a room with nothing to stop: idle, completed.
   */
  public function testStopRefusesAnIdleRoom(): void {
    foreach ([SessionStatus::Idle, SessionStatus::Completed] as $status) {
      $this->room->setStatus($status->value)->save();
      $this->assertFalse($this->runControl->isStoppable($this->room));
      try {
        $this->runControl->stop($this->room);
        $this->fail('Stop accepted a ' . $status->value . ' session.');
      }
      catch (\RuntimeException) {
        $this->assertSame($status->value, $this->room->getStatus());
      }
    }
    $this->assertSame([], $this->stopped);
  }

  /**
   * Stop ends a session that waits for input.
   *
   * The paused pipeline is cancelled, its pending outward interrupt is no
   * longer pending (the terminal reaper, off the announced cancellation), the
   * sentinel a parent waits on is not cancelled (it carries the outcome), and
   * the room is idle.
   */
  public function testStopEndsWaitingSession(): void {
    $writer = $this->container->get(RoomWriterInterface::class);
    $waiting = $writer->post($this->room, MessageDraft::user('ask me')->status(MessageStatus::AwaitingInput));
    $pipeline = $this->createPipeline(PipelineStatus::Paused->value);
    $interrupt = $this->createInterrupt($pipeline, InterruptType::SchemaForm);
    $sentinel = $this->createInterrupt($pipeline, InterruptType::PipelineCompletion);
    $pipeline->setPendingInterruptId((string) $interrupt->uuid());
    $pipeline->setPendingInterruptType('schema_form');
    $pipeline->save();
    // The parent run, paused on the sub-workflow. The hand-off to
    // awaiting_input sets no current pipeline, so neither is the room's.
    $parent = $this->createPipeline(PipelineStatus::Paused->value);
    $parentInterrupt = $this->createInterrupt($parent, InterruptType::WorkflowExecution);
    // An earlier, finished run of the room stays as it was.
    $finished = $this->createPipeline(PipelineStatus::Completed->value);
    $this->room->setStatus(SessionStatus::AwaitingInput->value)->save();
    $this->assertNull($this->room->getCurrentPipelineId());

    $this->assertTrue($this->runControl->isStoppable($this->room));
    $this->runControl->stop($this->room);

    $this->assertSame(SessionStatus::Idle->value, $this->room->getStatus());
    $this->assertNull($this->room->getCurrentPipelineId());
    $cancelled = $this->reloadPipeline($pipeline);
    $this->assertSame(PipelineStatus::Cancelled->value, $cancelled->getStatus());
    $this->assertNull($cancelled->getPendingInterruptId());
    $this->assertSame(PipelineStatus::Cancelled->value, $this->reloadPipeline($parent)->getStatus());
    $this->assertSame(InterruptStatus::Cancelled->value, $this->reloadInterrupt($parentInterrupt)->getStatus()->value);
    $this->assertSame(PipelineStatus::Completed->value, $this->reloadPipeline($finished)->getStatus());
    $this->assertSame(InterruptStatus::Cancelled->value, $this->reloadInterrupt($interrupt)->getStatus()->value);
    $this->assertNotSame(InterruptStatus::Cancelled->value, $this->reloadInterrupt($sentinel)->getStatus()->value);
    $this->assertSame(MessageStatus::Cancelled->value, $this->statusOf($waiting));
    $this->assertCount(1, $this->stopped);
    $this->assertNotNull($this->stopped[0]->pipelineId);
  }

  /**
   * Reset cancels waiting rows, clears pending interrupts, idles the room.
   */
  public function testResetRecoversStuckRoom(): void {
    $writer = $this->container->get(RoomWriterInterface::class);
    $pending = $writer->post($this->room, MessageDraft::user('stuck'));
    $processing = $writer->post($this->room, MessageDraft::user('also stuck')->status(MessageStatus::Processing));
    $done = $writer->post($this->room, MessageDraft::assistant('done'));
    $pipeline = $this->createPipeline(PipelineStatus::Paused->value);
    $pipeline->setPendingInterruptId('interrupt-1');
    $pipeline->setPendingInterruptType('confirmation');
    $pipeline->save();
    $this->room->setStatus(SessionStatus::AwaitingInput->value)->save();

    $this->assertSame(2, $this->runControl->reset($this->room));

    $this->assertSame(SessionStatus::Idle->value, $this->room->getStatus());
    $this->assertSame(MessageStatus::Cancelled->value, $this->statusOf($pending));
    $this->assertSame(MessageStatus::Cancelled->value, $this->statusOf($processing));
    $this->assertSame(MessageStatus::Completed->value, $this->statusOf($done));
    $this->assertNull($this->reloadPipeline($pipeline)->getPendingInterruptId());
    // State only: no notice row, the reset is announced with its count.
    $this->assertSame(3, $this->rowCount());
    $this->assertCount(1, $this->resets);
    $this->assertSame(2, $this->resets[0]->cancelledCount);

    // Nothing left to cancel.
    $this->assertSame(0, $this->runControl->reset($this->room));
    $resets = array_map(static fn (SessionResetEvent $event): int => $event->cancelledCount, $this->resets);
    $this->assertSame([2, 0], $resets);
  }

  /**
   * A message's stored status.
   */
  private function statusOf(FlowDropSessionMessageInterface $message): string {
    $loaded = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_session_message')
      ->loadUnchanged((string) $message->id());
    $this->assertInstanceOf(FlowDropSessionMessageInterface::class, $loaded);
    return $loaded->getStatus();
  }

  /**
   * Creates a pipeline bound to the room.
   */
  private function createPipeline(string $status): FlowDropPipelineInterface {
    $pipeline = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_pipeline')
      ->create([
        'label' => 'Run control pipeline',
        'bundle' => 'default',
        'workflow_id' => $this->room->getWorkflowId(),
        'status' => $status,
        'session_id' => $this->room->id(),
      ]);
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    $pipeline->save();
    return $pipeline;
  }

  /**
   * Creates a pending outward interrupt on a pipeline.
   */
  private function createInterrupt(FlowDropPipelineInterface $pipeline, InterruptType $type): FlowDropInterruptInterface {
    $interrupt = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_interrupt')
      ->create([
        'workflow_id' => $this->room->getWorkflowId(),
        'node_id' => 'waiting_node',
        'type' => $type->value,
        'status' => InterruptStatus::Pending->value,
        'direction' => InterruptDirection::Outward->value,
        'message' => 'Waiting',
      ]);
    $this->assertInstanceOf(FlowDropInterruptInterface::class, $interrupt);
    $interrupt->setPipelineId((string) $pipeline->id());
    $interrupt->save();
    return $interrupt;
  }

  /**
   * Reloads an interrupt from storage.
   */
  private function reloadInterrupt(FlowDropInterruptInterface $interrupt): FlowDropInterruptInterface {
    $loaded = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_interrupt')
      ->loadUnchanged((string) $interrupt->id());
    $this->assertInstanceOf(FlowDropInterruptInterface::class, $loaded);
    return $loaded;
  }

  /**
   * Reloads a pipeline from storage.
   */
  private function reloadPipeline(FlowDropPipelineInterface $pipeline): FlowDropPipelineInterface {
    $loaded = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_pipeline')
      ->loadUnchanged((string) $pipeline->id());
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $loaded);
    return $loaded;
  }

  /**
   * How many rows the room holds.
   */
  private function rowCount(): int {
    return $this->container->get(RoomReaderInterface::class)->count($this->room, MessageQuery::latest(MessageQuery::MAX_LIMIT));
  }

}
