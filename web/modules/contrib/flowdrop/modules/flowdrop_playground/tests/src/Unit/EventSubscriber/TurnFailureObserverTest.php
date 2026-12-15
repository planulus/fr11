<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_playground\Unit\EventSubscriber;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop_playground\EventSubscriber\TurnFailureObserver;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Event\SessionTurnCompletedEvent;
use Drupal\flowdrop_session\Event\SessionTurnFailedEvent;
use Drupal\flowdrop_session\Event\SessionTurnResultsEvent;
use Drupal\flowdrop_session\Room\MessageDraft;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers which failures TurnFailureObserver posts a row for, and the row.
 *
 * The rows themselves are pinned against the pre-move transcripts in
 * PlaygroundReportingRowsTest; this covers the branches a kernel run does
 * not reach (a resumed run that returns a failed status without throwing)
 * and the events that must post nothing.
 *
 * Covers spec-registry: TURN-11 (the Playground's failure rows).
 *
 * @group flowdrop_playground
 */
#[Group('flowdrop_playground')]
#[CoversClass(TurnFailureObserver::class)]
final class TurnFailureObserverTest extends UnitTestCase {

  /**
   * The drafts posted, in order.
   *
   * @var list<\Drupal\flowdrop_session\Room\MessageDraft>
   */
  private array $posted = [];

  /**
   * The observer under test.
   */
  private TurnFailureObserver $observer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $session = $this->createMock(FlowDropSessionInterface::class);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->willReturnMap([['s1', $session]]);
    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')->willReturn($storage);
    $writer = $this->createMock(RoomWriterInterface::class);
    $writer->method('post')->willReturnCallback(function (FlowDropSessionInterface $room, MessageDraft $draft) {
      $this->posted[] = $draft;
      return $this->createStub(FlowDropSessionMessageInterface::class);
    });
    $this->observer = new TurnFailureObserver($entityTypeManager, $writer);
  }

  /**
   * A failed top-level turn: the turn path's row.
   */
  public function testFailedTurn(): void {
    $this->observer->onTurnResults($this->results(SessionTurnCompletedEvent::STATUS_FAILED, errorType: \RuntimeException::class));
    $this->assertPosted('Execution failed', [
      'level' => 'error',
      'error_type' => \RuntimeException::class,
      'user_message_id' => '7',
      'workflow_id' => 'wf',
    ]);
  }

  /**
   * A resumed run that returned failed: the execution error row.
   */
  public function testFailedResumedStop(): void {
    $this->observer->onTurnResults($this->results(SessionTurnCompletedEvent::STATUS_FAILED, resumed: TRUE));
    $this->assertPosted('Execution failed', ['level' => 'error', 'type' => 'execution_error']);
  }

  /**
   * A resumed nested run that returned failed: the row, as before the move.
   */
  public function testFailedResumedNestedStop(): void {
    $this->observer->onTurnResults($this->results(SessionTurnCompletedEvent::STATUS_FAILED, nested: TRUE, resumed: TRUE));
    $this->assertPosted('Execution failed', ['level' => 'error', 'type' => 'execution_error']);
  }

  /**
   * A resume that threw: the resume error row.
   */
  public function testResumeError(): void {
    $this->observer->onTurnFailed(new SessionTurnFailedEvent('s1', NULL, SessionTurnFailedEvent::REASON_RESUME_ERROR, interruptId: 'u-1'));
    $this->assertPosted('Execution failed', ['level' => 'error', 'type' => 'resume_error', 'interrupt_id' => 'u-1']);
  }

  /**
   * A session cron released: the recovery notice.
   */
  public function testStuckSession(): void {
    $this->observer->onTurnFailed(new SessionTurnFailedEvent('s1', NULL, SessionTurnFailedEvent::REASON_STUCK, previousStatus: 'awaiting_input'));
    $this->assertPosted(
      "Session recovered from stuck 'awaiting_input' state by cron.",
      ['level' => 'warning', 'type' => 'session_recovery'],
    );
  }

  /**
   * Stops that post nothing: not failed, nested, or without a turn.
   */
  #[DataProvider('silentStops')]
  public function testSilentStops(string $status, bool $nested, ?string $turnId): void {
    $this->observer->onTurnResults($this->results($status, nested: $nested, turnId: $turnId));
    $this->assertSame([], $this->posted);
  }

  /**
   * The stops that post nothing.
   *
   * @return array<string, array{string, bool, string|null}>
   *   Status, nested, turn id.
   */
  public static function silentStops(): array {
    return [
      'completed' => [SessionTurnCompletedEvent::STATUS_COMPLETED, FALSE, '7'],
      'awaiting input' => [SessionTurnCompletedEvent::STATUS_AWAITING_INPUT, FALSE, '7'],
      'paused' => [SessionTurnCompletedEvent::STATUS_PAUSED, FALSE, '7'],
      'nested failure: the parent reports it' => [SessionTurnCompletedEvent::STATUS_FAILED, TRUE, '7'],
      'failure without a turn' => [SessionTurnCompletedEvent::STATUS_FAILED, FALSE, NULL],
    ];
  }

  /**
   * The timeout is SessionNoticeObserver's notice, not a failure row here.
   */
  public function testTimeoutPostsNothing(): void {
    $this->observer->onTurnFailed(new SessionTurnFailedEvent('s1', '7', SessionTurnFailedEvent::REASON_TIMEOUT, 3));
    $this->assertSame([], $this->posted);
  }

  /**
   * A results event for session s1, turn 7, workflow wf.
   */
  private function results(string $status, bool $nested = FALSE, bool $resumed = FALSE, ?string $turnId = '7', ?string $errorType = NULL): SessionTurnResultsEvent {
    $workflow = $this->createMock(WorkflowDefinitionInterface::class);
    $workflow->method('id')->willReturn('wf');
    return new SessionTurnResultsEvent('s1', $turnId, 'p1', $workflow, $status, nested: $nested, resumed: $resumed, errorType: $errorType);
  }

  /**
   * Asserts exactly one Playground system row with this content and metadata.
   *
   * @param string $content
   *   The row's text.
   * @param array<string, mixed> $metadata
   *   The row's metadata, in order.
   */
  private function assertPosted(string $content, array $metadata): void {
    $this->assertCount(1, $this->posted);
    $draft = $this->posted[0];
    $this->assertSame('system', $draft->getRole());
    $this->assertSame($content, $draft->getContent());
    $this->assertSame('playground', $draft->getOrigin()->value);
    $this->assertSame($metadata, $draft->getMetadata());
  }

}
