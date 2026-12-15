<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Observer;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_runtime\Service\Observer\ToolArtifactCollector;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\Argument;
use Psr\Log\LoggerInterface;

/**
 * Covers ToolArtifactCollector: the opt-in, capped artifact side channel.
 *
 * The collector is the one thing standing between a tool that emits
 * artifacts and unbounded process-lifetime memory growth on every path that
 * never drains, so its whole contract is negative space: it keeps nothing
 * for a run nobody registered, nothing over the caps, and nothing after a
 * release.
 *
 * Covers spec-registry: RT-TOOL-5 (opt-in collection).
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(ToolArtifactCollector::class)]
final class ToolArtifactCollectorTest extends UnitTestCase {

  /**
   * Builds an artifact entry in the shape ToolInvoke hands over.
   *
   * @param string $type
   *   The artifact type.
   * @param array<string, mixed> $payload
   *   The artifact payload.
   * @param string $toolCallId
   *   The originating tool call id.
   *
   * @return array{type: string, payload: array<string, mixed>, tool_call_id: string}
   *   The artifact.
   */
  private function artifact(string $type = 'citation', array $payload = ['ref' => 'a'], string $toolCallId = 'call_1'): array {
    return ['type' => $type, 'payload' => $payload, 'tool_call_id' => $toolCallId];
  }

  /**
   * Builds a collector whose logger expects no warning at all.
   *
   * @return \Drupal\flowdrop_runtime\Service\Observer\ToolArtifactCollector
   *   The collector.
   */
  private function quietCollector(): ToolArtifactCollector {
    $logger = $this->prophesize(LoggerInterface::class);
    $logger->warning(Argument::cetera())->shouldNotBeCalled();
    return new ToolArtifactCollector($logger->reveal());
  }

  /**
   * Nothing is kept for a pipeline id no drain owner expected.
   *
   * This is the leak fix: a trigger-launched pipeline, a playground direct
   * run, drush, or a queue worker running an asynchronous job all reach
   * collect() with no drain in sight, and the container they share lives
   * for the whole process.
   */
  public function testCollectWithoutExpectationIsIgnored(): void {
    $collector = $this->quietCollector();

    $collector->collect('pipeline-a', $this->artifact());

    $this->assertSame([], $collector->drain('pipeline-a'));
  }

  /**
   * An expected run collects, in order, and drains what it collected.
   */
  public function testExpectedRunCollectsInOrder(): void {
    $collector = $this->quietCollector();
    $collector->expect('pipeline-a');

    $collector->collect('pipeline-a', $this->artifact('citation', ['ref' => 'one'], 'call_1'));
    $collector->collect('pipeline-a', $this->artifact('record', ['id' => 7], 'call_2'));

    $drained = $collector->drain('pipeline-a');
    $this->assertCount(2, $drained);
    $this->assertSame('citation', $drained[0]['type']);
    $this->assertSame(['ref' => 'one'], $drained[0]['payload']);
    $this->assertSame('call_1', $drained[0]['tool_call_id']);
    $this->assertSame('record', $drained[1]['type']);
  }

  /**
   * Expecting twice is idempotent and never discards what is already held.
   */
  public function testExpectIsIdempotent(): void {
    $collector = $this->quietCollector();
    $collector->expect('pipeline-a');
    $collector->collect('pipeline-a', $this->artifact());
    $collector->expect('pipeline-a');

    $this->assertCount(1, $collector->drain('pipeline-a'));
  }

  /**
   * Draining is destructive: a second drain re-delivers nothing.
   */
  public function testDrainIsDestructive(): void {
    $collector = $this->quietCollector();
    $collector->expect('pipeline-a');
    $collector->collect('pipeline-a', $this->artifact());

    $this->assertCount(1, $collector->drain('pipeline-a'));
    $this->assertSame([], $collector->drain('pipeline-a'), 'A second drain must not re-persist the same entries.');
  }

  /**
   * A drain does not end the expectation — a later tool call still collects.
   */
  public function testDrainKeepsTheRunExpected(): void {
    $collector = $this->quietCollector();
    $collector->expect('pipeline-a');
    $collector->drain('pipeline-a');

    $collector->collect('pipeline-a', $this->artifact());
    $this->assertCount(1, $collector->drain('pipeline-a'));
  }

  /**
   * Concurrent runs are isolated: one pipeline never sees another's list.
   */
  public function testRunsAreIsolatedByPipelineId(): void {
    $collector = $this->quietCollector();
    $collector->expect('pipeline-a');
    $collector->expect('pipeline-b');

    $collector->collect('pipeline-a', $this->artifact('citation', ['ref' => 'a'], 'call_a'));
    $collector->collect('pipeline-b', $this->artifact('citation', ['ref' => 'b'], 'call_b'));

    $drainedA = $collector->drain('pipeline-a');
    $this->assertCount(1, $drainedA);
    $this->assertSame(['ref' => 'a'], $drainedA[0]['payload']);

    $drainedB = $collector->drain('pipeline-b');
    $this->assertCount(1, $drainedB);
    $this->assertSame(['ref' => 'b'], $drainedB[0]['payload']);
  }

  /**
   * Release drops both the held entries and the expectation itself.
   */
  public function testReleaseDropsEntriesAndExpectation(): void {
    $collector = $this->quietCollector();
    $collector->expect('pipeline-a');
    $collector->collect('pipeline-a', $this->artifact());

    $collector->release('pipeline-a');
    $this->assertSame([], $collector->drain('pipeline-a'));

    // Un-expected again: a late collect() must not resurrect the run.
    $collector->collect('pipeline-a', $this->artifact());
    $this->assertSame([], $collector->drain('pipeline-a'));
  }

  /**
   * An empty pipeline id is never expected and never collects.
   */
  public function testEmptyPipelineIdIsIgnored(): void {
    $collector = $this->quietCollector();
    $collector->expect('');
    $collector->collect('', $this->artifact());

    $this->assertSame([], $collector->drain(''));
  }

  /**
   * An over-sized payload is dropped with a warning naming tool and pipeline.
   *
   * Dropped, not truncated, and the retained list carries no placeholder
   * for it — a consumer sees the artifacts that survived, nothing else.
   *
   * Covers spec-registry: RT-TOOL-6 (caps).
   */
  public function testOversizedPayloadIsDroppedAndLogged(): void {
    $logger = $this->prophesize(LoggerInterface::class);
    $logger->warning(
      Argument::containingString('Dropped'),
      Argument::that(static function (array $context): bool {
        $reason = $context['@reason'] ?? '';
        return ($context['@tool'] ?? NULL) === 'fetch_report'
          && ($context['@pipeline'] ?? NULL) === 'pipeline-a'
          && is_string($reason)
          && str_contains($reason, 'over the');
      }),
    )->shouldBeCalledOnce();
    $collector = new ToolArtifactCollector($logger->reveal());
    $collector->expect('pipeline-a');

    $huge = str_repeat('x', ToolArtifactCollector::MAX_PAYLOAD_BYTES + 1);
    $collector->collect('pipeline-a', $this->artifact('report', ['body' => $huge]), 'fetch_report');
    $collector->collect('pipeline-a', $this->artifact('citation', ['ref' => 'kept']), 'search');

    $drained = $collector->drain('pipeline-a');
    $this->assertCount(1, $drained, 'Only the within-cap artifact survives.');
    $this->assertSame('citation', $drained[0]['type']);
  }

  /**
   * A payload that cannot be encoded is dropped rather than kept.
   *
   * Covers spec-registry: RT-TOOL-6 (caps).
   */
  public function testUnencodablePayloadIsDropped(): void {
    $logger = $this->prophesize(LoggerInterface::class);
    $logger->warning(Argument::cetera())->shouldBeCalledOnce();
    $collector = new ToolArtifactCollector($logger->reveal());
    $collector->expect('pipeline-a');

    // Invalid UTF-8 cannot be JSON-encoded, so it could not be persisted
    // onto message metadata either.
    $collector->collect('pipeline-a', $this->artifact('blob', ['bytes' => "\xB1\x31"]));

    $this->assertSame([], $collector->drain('pipeline-a'));
  }

  /**
   * Artifacts past the per-run count cap are dropped, earlier ones kept.
   *
   * Covers spec-registry: RT-TOOL-6 (caps).
   */
  public function testCountCapDropsTheOverflow(): void {
    $logger = $this->prophesize(LoggerInterface::class);
    $logger->warning(Argument::cetera())->shouldBeCalledTimes(2);
    $collector = new ToolArtifactCollector($logger->reveal());
    $collector->expect('pipeline-a');

    $total = ToolArtifactCollector::MAX_ARTIFACTS_PER_RUN + 2;
    for ($i = 0; $i < $total; $i++) {
      $collector->collect('pipeline-a', $this->artifact('citation', ['n' => $i], 'call_' . $i));
    }

    $drained = $collector->drain('pipeline-a');
    $this->assertCount(ToolArtifactCollector::MAX_ARTIFACTS_PER_RUN, $drained);
    $this->assertSame(['n' => 0], $drained[0]['payload'], 'The kept artifacts are the first ones, in order.');
  }

  /**
   * Artifacts past the aggregate byte budget are dropped, not the run.
   *
   * Each payload here is well under the per-artifact cap; only their sum
   * crosses the budget. The drop is per-artifact, not sticky: a later
   * artifact that still fits the remaining budget is kept.
   *
   * Covers spec-registry: RT-TOOL-6 (caps).
   */
  public function testAggregateByteBudgetDropsTheOverflow(): void {
    $logger = $this->prophesize(LoggerInterface::class);
    $logger->warning(
      Argument::containingString('Dropped'),
      Argument::that(static function (array $context): bool {
        $reason = $context['@reason'] ?? '';
        return is_string($reason) && str_contains($reason, 'byte budget');
      }),
    )->shouldBeCalledOnce();
    $collector = new ToolArtifactCollector($logger->reveal());
    $collector->expect('pipeline-a');

    // Four fit ("{"body":"…"}" encodes to 450 011 bytes each, 1 800 044
    // total); the same-sized fifth would cross the 2 097 152 budget.
    $chunk = str_repeat('x', 450000);
    for ($i = 0; $i < 5; $i++) {
      $collector->collect('pipeline-a', $this->artifact('report', ['body' => $chunk], 'call_' . $i));
    }
    // A small artifact still fits what is left of the budget.
    $collector->collect('pipeline-a', $this->artifact('citation', ['ref' => 'kept'], 'call_last'));

    $drained = $collector->drain('pipeline-a');
    $this->assertCount(5, $drained);
    $this->assertSame('call_3', $drained[3]['tool_call_id'], 'The first four large artifacts survive in order.');
    $this->assertSame('citation', $drained[4]['type'], 'The within-budget artifact after the drop survives.');
  }

  /**
   * A drain resets the byte budget along with the held list.
   *
   * The budget bounds what one message will carry; after a drain has moved
   * the payloads onto a message, the next collection window starts fresh.
   *
   * Covers spec-registry: RT-TOOL-6 (caps).
   */
  public function testDrainResetsTheAggregateByteBudget(): void {
    $collector = $this->quietCollector();
    $collector->expect('pipeline-a');

    $chunk = str_repeat('x', 450000);
    for ($i = 0; $i < 4; $i++) {
      $collector->collect('pipeline-a', $this->artifact('report', ['body' => $chunk], 'call_' . $i));
    }
    $this->assertCount(4, $collector->drain('pipeline-a'));

    $collector->collect('pipeline-a', $this->artifact('report', ['body' => $chunk], 'call_next'));
    $this->assertCount(1, $collector->drain('pipeline-a'), 'A post-drain artifact collects against a fresh budget.');
  }

}
