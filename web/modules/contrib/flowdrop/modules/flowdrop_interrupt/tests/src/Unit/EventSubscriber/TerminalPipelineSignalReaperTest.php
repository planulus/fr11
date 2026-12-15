<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Unit\EventSubscriber;

use Drupal\flowdrop_interrupt\EventSubscriber\TerminalPipelineSignalReaper;
use Drupal\flowdrop_interrupt\Service\InterruptManagerInterface;
use Drupal\flowdrop_interrupt\Service\OutwardInterruptCanceller;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_runtime\Event\PipelineCompletedEvent;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;

/**
 * Tests reaping of inward signals stranded on a terminal pipeline.
 *
 * Covers spec-registry: INT-17 (a terminal outcome reaps inward signals it
 * never observed; PAUSED never reaps).
 *
 * A signal is accepted whenever the pipeline is non-terminal, but the engine
 * only observes it at a poll boundary. A run that ends before reaching one
 * leaves the row `pending` forever, so a terminal outcome has to reconcile
 * it. The load-bearing subtlety is the PAUSED exclusion: the same event
 * announces pauses, and a pending Pause signal is that run's resume key.
 *
 * @group flowdrop_interrupt
 */
#[Group('flowdrop_interrupt')]
#[CoversClass(TerminalPipelineSignalReaper::class)]
class TerminalPipelineSignalReaperTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The interrupt manager.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_interrupt\Service\InterruptManagerInterface>
   */
  protected $interruptManager;

  /**
   * The subscriber under test.
   */
  protected TerminalPipelineSignalReaper $subscriber;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->interruptManager = $this->prophesize(InterruptManagerInterface::class);
    $this->subscriber = new TerminalPipelineSignalReaper(
      $this->interruptManager->reveal(),
      new OutwardInterruptCanceller($this->interruptManager->reveal()),
      $this->prophesize(LoggerInterface::class)->reveal(),
    );
  }

  /**
   * Every terminal outcome reaps the pipeline's pending inward signals.
   */
  #[DataProvider('terminalStatusProvider')]
  public function testTerminalOutcomeReapsPendingSignals(string $status): void {
    $this->interruptManager
      ->cancelInwardSignalsForPipeline('42')
      ->shouldBeCalledOnce()
      ->willReturn(1);
    // The outward half is covered by the kernel test, which exercises real
    // entities; here it only has to be reachable.
    $this->interruptManager
      ->getPendingInterruptsForPipeline('42')
      ->willReturn([]);

    $this->subscriber->onPipelineCompleted(
      new PipelineCompletedEvent([], 'exec-1', $status, 1000, '42'),
    );
  }

  /**
   * Data provider: the three terminal statuses.
   *
   * @return array<string, array{string}>
   *   Test cases keyed by status.
   */
  public static function terminalStatusProvider(): array {
    return [
      'completed' => [PipelineStatus::Completed->value],
      'failed' => [PipelineStatus::Failed->value],
      'cancelled' => [PipelineStatus::Cancelled->value],
    ];
  }

  /**
   * A PAUSED announcement must never reap — the interrupt is the resume key.
   *
   * PipelineCompletedEvent fires for 'paused' as well as terminal outcomes.
   * Reaping there would cancel the pending inward Pause signal that
   * `/resume` resolves to restart the run, stranding it permanently — and
   * equally the outward interrupt a paused run is blocked on.
   */
  public function testPausedOutcomeNeverReaps(): void {
    $this->interruptManager
      ->cancelInwardSignalsForPipeline(Argument::any())
      ->shouldNotBeCalled();
    // Nor the outward half: on a paused run that interrupt is the resume key.
    $this->interruptManager
      ->getPendingInterruptsForPipeline(Argument::any())
      ->shouldNotBeCalled();

    $this->subscriber->onPipelineCompleted(
      new PipelineCompletedEvent([], 'exec-1', PipelineStatus::Paused->value, 1000, '42'),
    );
  }

  /**
   * A run with no pipeline entity has nothing targeting it.
   */
  public function testStatelessRunIsSkipped(): void {
    $this->interruptManager
      ->cancelInwardSignalsForPipeline(Argument::any())
      ->shouldNotBeCalled();

    $this->subscriber->onPipelineCompleted(
      new PipelineCompletedEvent([], 'exec-1', PipelineStatus::Completed->value, 1000, NULL),
    );
  }

  /**
   * A manager failure is swallowed: the run's outcome is already recorded.
   */
  public function testManagerFailureDoesNotEscape(): void {
    $this->interruptManager
      ->cancelInwardSignalsForPipeline('42')
      ->willThrow(new \RuntimeException('storage exploded'));

    $this->subscriber->onPipelineCompleted(
      new PipelineCompletedEvent([], 'exec-1', PipelineStatus::Failed->value, 1000, '42'),
    );
    $this->addToAssertionCount(1);
  }

}
