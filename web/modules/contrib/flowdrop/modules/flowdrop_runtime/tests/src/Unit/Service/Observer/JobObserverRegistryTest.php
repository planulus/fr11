<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Observer;

use Prophecy\Argument;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_runtime\Event\JobCompletedEvent;
use Drupal\flowdrop_runtime\Service\Observer\JobObserverRegistry;
use Psr\Log\LoggerInterface;
use Drupal\Tests\UnitTestCase;

/**
 * Covers JobObserverRegistry: the per-run, request-scoped observer channel.
 *
 * The registry is consulted right after the global
 * `flowdrop_runtime.job.completed` event dispatch (see
 * AbstractOrchestratorBase::dispatchJobCompleted() and
 * ScopedToolInvoker::finalizeToolJob()) so a waited session turn can watch
 * its own pipeline without a global subscriber gated on request state. The
 * registry is never the persistence path: it holds callables in memory only,
 * keyed by pipeline id, and never touches storage.
 *
 * Invocation counts are tracked on a small stateful test double
 * ({@see RecordingObserver}) rather than a closure over a captured local —
 * PHPStan's flow analysis cannot see into notify()'s indirect call and
 * treats a captured-by-reference local as never mutated, which makes an
 * assertion on it a false-positive "always false" finding.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(JobObserverRegistry::class)]
class JobObserverRegistryTest extends UnitTestCase {

  /**
   * Builds a JobCompletedEvent for the given pipeline (execution) id.
   *
   * @param string $pipelineId
   *   The pipeline id the event carries as its executionId.
   *
   * @return \Drupal\flowdrop_runtime\Event\JobCompletedEvent
   *   The event.
   */
  protected function event(string $pipelineId): JobCompletedEvent {
    $job = $this->prophesize(FlowDropJobInterface::class)->reveal();
    return new JobCompletedEvent($job, [], $pipelineId);
  }

  /**
   * The notify() call routes an event to the observer for its pipeline id.
   */
  public function testNotifyRoutesByPipelineId(): void {
    $logger = $this->prophesize(LoggerInterface::class);
    $registry = new JobObserverRegistry($logger->reveal());

    $observer = new RecordingObserver();
    $registry->register('pipeline-a', $observer);

    // A different pipeline's event must not reach pipeline-a's observer.
    $registry->notify($this->event('pipeline-b'));
    $this->assertSame(0, $observer->calls);

    $registry->notify($this->event('pipeline-a'));
    $this->assertSame(1, $observer->calls);
    $this->assertSame('pipeline-a', $observer->lastPipelineId);

    // Multiple jobs on the same run all reach the observer.
    $registry->notify($this->event('pipeline-a'));
    $this->assertSame(2, $observer->calls);

    $logger->warning(Argument::cetera())->shouldNotHaveBeenCalled();
  }

  /**
   * An observer exception is caught and logged — never fails the run.
   *
   * Covers spec-registry: ORC-16 (a failure is a warning, never fatal).
   */
  public function testObserverExceptionIsSwallowedAndLogged(): void {
    $logger = $this->prophesize(LoggerInterface::class);
    $logger->warning(Argument::containingString('threw'), Argument::type('array'))
      ->shouldBeCalledOnce();
    $registry = new JobObserverRegistry($logger->reveal());

    $registry->register('pipeline-a', new ThrowingObserver());

    // Must not throw.
    $registry->notify($this->event('pipeline-a'));
  }

  /**
   * The release() call removes the registration; a later notify() is a no-op.
   */
  public function testReleaseStopsFutureNotifications(): void {
    $logger = $this->prophesize(LoggerInterface::class);
    $registry = new JobObserverRegistry($logger->reveal());

    $observer = new RecordingObserver();
    $registry->register('pipeline-a', $observer);
    $registry->notify($this->event('pipeline-a'));
    $this->assertSame(1, $observer->calls);

    $registry->release('pipeline-a');
    $registry->notify($this->event('pipeline-a'));
    $this->assertSame(1, $observer->calls, 'No further calls after release().');
  }

  /**
   * Registering again for the same pipeline id replaces the prior observer.
   */
  public function testRegisterReplacesExistingObserver(): void {
    $logger = $this->prophesize(LoggerInterface::class);
    $registry = new JobObserverRegistry($logger->reveal());

    $first = new RecordingObserver();
    $second = new RecordingObserver();
    $registry->register('pipeline-a', $first);
    $registry->register('pipeline-a', $second);

    $registry->notify($this->event('pipeline-a'));
    $this->assertSame(0, $first->calls);
    $this->assertSame(1, $second->calls);
  }

  /**
   * An event with an empty executionId is never routed to any observer.
   */
  public function testEmptyExecutionIdIsIgnored(): void {
    $logger = $this->prophesize(LoggerInterface::class);
    $registry = new JobObserverRegistry($logger->reveal());

    $observer = new RecordingObserver();
    $registry->register('', $observer);
    $registry->notify($this->event(''));
    $this->assertSame(0, $observer->calls);
  }

}

/**
 * A job-completion observer that records how often it was invoked.
 *
 * @internal
 */
final class RecordingObserver {

  /**
   * The number of times this observer was invoked.
   */
  public int $calls = 0;

  /**
   * The pipeline id of the last event this observer received.
   */
  public ?string $lastPipelineId = NULL;

  /**
   * Invokes the observer.
   *
   * @param \Drupal\flowdrop_runtime\Event\JobCompletedEvent $event
   *   The job-completed event.
   */
  public function __invoke(JobCompletedEvent $event): void {
    $this->calls++;
    $this->lastPipelineId = $event->getExecutionId();
  }

}

/**
 * A job-completion observer that always throws.
 *
 * @internal
 */
final class ThrowingObserver {

  /**
   * Invokes the observer, always throwing.
   */
  public function __invoke(): void {
    throw new \RuntimeException('observer boom');
  }

}
