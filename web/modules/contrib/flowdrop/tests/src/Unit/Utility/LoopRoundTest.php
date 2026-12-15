<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\Utility;

use Drupal\flowdrop\Utility\LoopRound;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests the shared-loop round comparison behind the staleness barrier.
 *
 * @group flowdrop
 */
#[CoversClass(LoopRound::class)]
class LoopRoundTest extends UnitTestCase {

  /**
   * Tests the comparison across every arm of the rule.
   *
   * Covers spec-registry: SG-19, BR-6 (a round-behind source on a SHARED
   * loop no longer satisfies an edge; an out-of-loop source still does).
   *
   * Covers spec-registry: SG-18 (inner rounds are comparable across outer
   * rounds only because an advancing outer round resets them, which is what
   * makes the outermost-first lexicographic order meaningful).
   *
   * @param bool $expected
   *   Whether the source is expected to count as behind.
   * @param mixed $source
   *   The source job's stored `loops` stamp.
   * @param mixed $consumer
   *   The consumer job's stored `loops` stamp.
   * @param string $case
   *   What the case pins.
   */
  #[DataProvider('isBehindProvider')]
  public function testIsBehind(bool $expected, mixed $source, mixed $consumer, string $case): void {
    $this->assertSame($expected, LoopRound::isBehind($source, $consumer), $case);
  }

  /**
   * Provides round-comparison cases.
   *
   * @return array<string, array{bool, mixed, mixed, string}>
   *   Expected verdict, source stamp, consumer stamp, case description.
   */
  public static function isBehindProvider(): array {
    return [
      // The load-bearing arm: an out-of-loop source will never re-fire, so
      // gating it would hang the consumer for a round that cannot arrive.
      'empty intersection: source outside the consumer\'s loop' => [
        FALSE,
        [],
        ['loop_a' => 3],
        'A source in no loop must never gate an in-loop consumer.',
      ],
      'empty intersection: disjoint loops' => [
        FALSE,
        ['loop_b' => 0],
        ['loop_a' => 4],
        'Loops the two do not share carry no comparison.',
      ],
      'both outside every loop' => [
        FALSE,
        [],
        [],
        'Two loop-free jobs are the ordinary acyclic case and never gate.',
      ],
      'equal rounds' => [
        FALSE,
        ['loop_a' => 2],
        ['loop_a' => 2],
        'The source is from the consumer\'s own round.',
      ],
      'round 0 on both, the very first pass' => [
        FALSE,
        ['loop_a' => 0],
        ['loop_a' => 0],
        'Round 0 is a real round, not an absent one.',
      ],
      'source behind on the shared loop' => [
        TRUE,
        ['loop_a' => 0],
        ['loop_a' => 1],
        'The defect itself: last round\'s value satisfying this round\'s port.',
      ],
      'source ahead on the shared loop' => [
        FALSE,
        ['loop_a' => 2],
        ['loop_a' => 1],
        'Ahead is not behind — the consumer is the laggard, not the source.',
      ],
      // Lexicographic, outermost first. The stamp's own order is containment
      // order, so the outer loop is visited first and settles the comparison
      // before any inner round is read.
      'ahead on the outer loop, behind on an inner one' => [
        FALSE,
        ['outer' => 2, 'inner' => 0],
        ['outer' => 1, 'inner' => 5],
        'The outermost differing loop decides; an inner round cannot overturn it.',
      ],
      'equal on the outer loop, behind on an inner one' => [
        TRUE,
        ['outer' => 1, 'inner' => 0],
        ['outer' => 1, 'inner' => 2],
        'With the outer rounds equal, the inner loop is the deciding one.',
      ],
      'behind on the outer loop, ahead on an inner one' => [
        TRUE,
        ['outer' => 0, 'inner' => 9],
        ['outer' => 1, 'inner' => 0],
        'An inner high-water mark from a previous outer round proves nothing.',
      ],
      'shared inner loop only' => [
        TRUE,
        ['inner' => 0],
        ['outer' => 1, 'inner' => 1],
        'Loops present on only one side are skipped, not treated as round 0.',
      ],
      // Tolerance. A pipeline in flight when the stamp was introduced, or one
      // whose context was hand-edited, keeps running with its old behaviour
      // rather than deadlocking several rounds deep.
      'source has no stamp at all' => [
        FALSE,
        NULL,
        ['loop_a' => 1],
        'A pre-stamp source job must not be gated.',
      ],
      'consumer has no stamp at all' => [
        FALSE,
        ['loop_a' => 0],
        NULL,
        'A pre-stamp consumer job must not gate its own inputs.',
      ],
      'stamp is not an array' => [
        FALSE,
        'loop_a:0',
        ['loop_a' => 1],
        'A stamp of the wrong type is unreadable, not zero.',
      ],
      'source round is a numeric string' => [
        FALSE,
        ['loop_a' => '0'],
        ['loop_a' => 1],
        'A round that is not an integer is not a round; do not guess it.',
      ],
      'consumer round is unreadable' => [
        FALSE,
        ['loop_a' => 0],
        ['loop_a' => NULL],
        'An unreadable round on either side abandons the comparison.',
      ],
      'an unreadable round elsewhere in the stamp' => [
        FALSE,
        ['outer' => 'x', 'inner' => 0],
        ['outer' => 1, 'inner' => 1],
        'A partially-read stamp names a different loop set than the job carries.',
      ],
      // Node ids the editor generates by default are "1", "2" — PHP coerces
      // them to int array keys on both sides, so they still match up.
      'numeric loop ids still intersect' => [
        TRUE,
        ['1' => 0],
        ['1' => 2],
        'A numeric head node id must not silently stop sharing a loop.',
      ],
    ];
  }

  /**
   * Tests the intersection test on its own, independent of round comparison.
   *
   * Covers spec-registry: BR-6 (severity split in `logCrossIterationDataRead()`
   * needs to tell "no shared loop" (FALSE) apart from "an unreadable stamp"
   * (NULL), which `isBehind()`'s single FALSE return conflates).
   *
   * @param bool|null $expected
   *   The expected verdict.
   * @param mixed $consumer
   *   The consumer job's stored `loops` stamp.
   * @param mixed $source
   *   The source job's stored `loops` stamp.
   * @param string $case
   *   What the case pins.
   */
  #[DataProvider('sharesLoopProvider')]
  public function testSharesLoop(?bool $expected, mixed $consumer, mixed $source, string $case): void {
    $this->assertSame($expected, LoopRound::sharesLoop($consumer, $source), $case);
  }

  /**
   * Provides shared-loop intersection cases.
   *
   * @return array<string, array{bool|null, mixed, mixed, string}>
   *   Expected verdict, consumer stamp, source stamp, case description.
   */
  public static function sharesLoopProvider(): array {
    return [
      'shared loop' => [
        TRUE,
        ['loop_a' => 2],
        ['loop_a' => 0],
        'Both stamps name the same loop id.',
      ],
      'disjoint loops' => [
        FALSE,
        ['loop_a' => 2],
        ['loop_b' => 0],
        'Readable stamps naming no loop in common — SG-19\'s anti-deadlock arm.',
      ],
      'source outside every loop' => [
        FALSE,
        ['loop_a' => 3],
        [],
        'An empty stamp shares nothing, but is still readable.',
      ],
      'both outside every loop' => [
        FALSE,
        [],
        [],
        'Two loop-free jobs never share a loop.',
      ],
      'consumer stamp unreadable' => [
        NULL,
        NULL,
        ['loop_a' => 0],
        'A pre-stamp consumer cannot be compared at all.',
      ],
      'source stamp unreadable' => [
        NULL,
        ['loop_a' => 0],
        'not-a-stamp',
        'A pre-stamp source cannot be compared at all.',
      ],
      'both stamps unreadable' => [
        NULL,
        NULL,
        NULL,
        'Neither side can be read as rounds.',
      ],
    ];
  }

}
