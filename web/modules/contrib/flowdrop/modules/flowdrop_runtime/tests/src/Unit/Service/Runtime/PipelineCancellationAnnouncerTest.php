<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Runtime;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_runtime\Event\PipelineCompletedEvent;
use Drupal\flowdrop_runtime\Service\Runtime\PipelineCancellationAnnouncer;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Out-of-band cancellations are announced like every other terminal outcome.
 *
 * The announcer is the shared dispatch point for the entity-level cancel
 * paths (interaction form, trigger overlap Cancel/Terminate, session stop):
 * one call, one PipelineCompletedEvent carrying CANCELLED.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(PipelineCancellationAnnouncer::class)]
class PipelineCancellationAnnouncerTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * Every PipelineCompletedEvent the announcer dispatched.
   *
   * @var list<\Drupal\flowdrop_runtime\Event\PipelineCompletedEvent>
   */
  private array $completedEvents = [];

  /**
   * The announcer under test.
   */
  private PipelineCancellationAnnouncer $announcer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Prophecy rebinds will() callbacks to its own scope, so the capture
    // array is bound by reference instead of via $this.
    $completedRef = &$this->completedEvents;
    $eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
    $eventDispatcher
      ->dispatch(Argument::type(PipelineCompletedEvent::class), PipelineCompletedEvent::NAME)
      ->will(function (array $args) use (&$completedRef) {
        $completedRef[] = $args[0];
        return $args[0];
      });

    $this->announcer = new PipelineCancellationAnnouncer($eventDispatcher->reveal());
  }

  /**
   * Announce dispatches CANCELLED exactly once with the entity's data.
   *
   * Covers spec-registry: ORC-15 (a cancelled run is announced like every
   * other terminal outcome; the entity-level cancel paths dispatch a single
   * PipelineCompletedEvent carrying CANCELLED, execution id falling back to
   * the pipeline id and run time derived from the entity timestamps).
   */
  public function testAnnounceDispatchesCancelledExactlyOnce(): void {
    $pipeline = $this->prophesize(FlowDropPipelineRuntimeInterface::class);
    $pipeline->id()->willReturn('7');
    $pipeline->getStarted()->willReturn(1_000);
    $pipeline->getCompleted()->willReturn(1_003);
    $pipeline->getExecutionContext()->willReturn(['origin' => 'form']);

    $this->announcer->announce($pipeline->reveal());

    $this->assertCount(1, $this->completedEvents);
    $event = $this->completedEvents[0];
    $this->assertSame(PipelineStatus::Cancelled->value, $event->getStatus());
    $this->assertSame('7', $event->getPipelineId());
    $this->assertSame('7', $event->getExecutionId());
    $this->assertSame(3_000_000, $event->getExecutionTimeUs());
    $this->assertSame(['origin' => 'form'], $event->getPipelineContext());
  }

  /**
   * A never-started pipeline announces a zero run time, not a bogus one.
   *
   * Covers spec-registry: ORC-15 (announcement is well-formed even for a
   * pipeline cancelled before it ever started).
   */
  public function testAnnounceWithoutStartTimestampReportsZeroDuration(): void {
    $pipeline = $this->prophesize(FlowDropPipelineRuntimeInterface::class);
    $pipeline->id()->willReturn('9');
    $pipeline->getStarted()->willReturn(0);
    $pipeline->getCompleted()->willReturn(1_003);
    $pipeline->getExecutionContext()->willReturn([]);

    $this->announcer->announce($pipeline->reveal());

    $this->assertCount(1, $this->completedEvents);
    $this->assertSame(0, $this->completedEvents[0]->getExecutionTimeUs());
    $this->assertSame(PipelineStatus::Cancelled->value, $this->completedEvents[0]->getStatus());
  }

}
