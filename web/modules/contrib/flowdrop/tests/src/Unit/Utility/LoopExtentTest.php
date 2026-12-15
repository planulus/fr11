<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\Utility;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop\DTO\JsApi\Edge as TransportEdge;
use Drupal\flowdrop\DTO\LoopMap;
use Drupal\flowdrop\Utility\LoopExtent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the loop-extent computation.
 *
 * Covers spec-registry: SG-16
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
#[CoversClass(LoopExtent::class)]
#[CoversClass(LoopMap::class)]
class LoopExtentTest extends UnitTestCase {

  /**
   * Builds a forward edge pair.
   *
   * @param string $source
   *   The source node id.
   * @param string $target
   *   The target node id.
   *
   * @return array{source: string, target: string}
   *   The edge.
   */
  private static function forward(string $source, string $target): array {
    return ['source' => $source, 'target' => $target];
  }

  /**
   * A workflow with no loopback edges has no loops.
   */
  public function testLoopFreeWorkflowYieldsTheEmptyMap(): void {
    $map = LoopExtent::fromClassified(
      [self::forward('a', 'b'), self::forward('b', 'c')],
      []
    );

    $this->assertTrue($map->isEmpty());
    $this->assertSame([], $map->loopIds());
    $this->assertSame([], $map->loopsForNode('b'));
    $this->assertSame([], $map->initialStampFor('b'));

    // No loopback edge, no reachability sweep: the map returns before the
    // adjacency lists are built, so nothing is walked and nothing is stored.
    $this->assertSame([], $map->ancestorsOf('b'));
    $this->assertSame([], $map->toArray()['ancestors']);
  }

  /**
   * Ancestor sets are keyed by body node and include the node itself.
   *
   * Start -> head -> body -> tail -> exit, tail looping back. `exit` and
   * `start` are outside the body, so neither is a KEY — the sets exist to be
   * asked about nodes whose round can lag, and only body nodes have rounds.
   * `start` is nevertheless a member of the in-loop nodes' sets, because it can
   * reach them.
   */
  public function testAncestorSetsAreKeyedByBodyNodeAndIncludeTheNodeItself(): void {
    $map = LoopExtent::fromClassified(
      [
        self::forward('start', 'head'),
        self::forward('head', 'body'),
        self::forward('body', 'tail'),
        self::forward('tail', 'exit'),
      ],
      [self::forward('tail', 'head')]
    );

    $this->assertSame(['head', 'start'], $map->ancestorsOf('head'));
    $this->assertSame(['body', 'head', 'start'], $map->ancestorsOf('body'));
    $this->assertSame(['body', 'head', 'start', 'tail'], $map->ancestorsOf('tail'));

    // Keys are body nodes only: neither the entry nor the exit path is stored,
    // even though `exit` has ancestors and `start` is in one of the sets above.
    $this->assertSame(['body', 'head', 'tail'], array_keys($map->toArray()['ancestors']));
    $this->assertSame([], $map->ancestorsOf('exit'));
    $this->assertSame([], $map->ancestorsOf('start'));
  }

  /**
   * An out-of-loop ancestor of an in-loop node is in that node's set.
   *
   * The trap this test exists for: restricting the ancestor SETS to body nodes
   * — as against restricting only the keys — looks like the same bound and is
   * not. `load_corpus` sits outside the loop and feeds `fact_check` inside it.
   * While `load_corpus` is still running, `fact_check`'s round-N job cannot
   * complete; a body-restricted set would omit it, a liveness test over that
   * set would conclude nothing could reach `fact_check`, and a consumer would
   * be failed while its input was still on the way.
   */
  public function testAnOutOfLoopAncestorOfAnInLoopNodeIsStored(): void {
    $map = LoopExtent::fromClassified(
      [
        self::forward('head', 'fact_check'),
        self::forward('load_corpus', 'fact_check'),
        self::forward('fact_check', 'tail'),
      ],
      [self::forward('tail', 'head')]
    );

    $this->assertSame(['fact_check', 'head', 'tail'], $map->bodyOf('head'));
    $this->assertNotContains('load_corpus', $map->bodyOf('head'),
      'The corpus load is upstream of the loop, not inside it.');
    $this->assertContains('load_corpus', $map->ancestorsOf('fact_check'),
      'An out-of-loop ancestor must be in the stored set, or a liveness test '
      . 'over it fails the consumer while its input is still on the way.');
    $this->assertSame(
      ['fact_check', 'head', 'load_corpus'],
      $map->ancestorsOf('fact_check')
    );
  }

  /**
   * Folding tangled loops leaves the ancestor sets alone.
   *
   * The fold re-attributes body nodes to one surviving head; it never adds or
   * removes a node, and it cannot change who can reach one. Every node of the
   * union stays keyed.
   */
  public function testFoldedLoopsKeepAncestorSetsForEveryBodyNode(): void {
    $map = LoopExtent::fromClassified(
      [
        self::forward('head_a', 'shared'),
        self::forward('head_b', 'shared'),
        self::forward('shared', 'tail_a'),
        self::forward('shared', 'tail_b'),
      ],
      [
        self::forward('tail_a', 'head_a'),
        self::forward('tail_b', 'head_b'),
      ]
    );

    $survivor = $map->loopIds()[0];
    $this->assertSame(
      $map->bodyOf($survivor),
      array_keys($map->toArray()['ancestors'])
    );
    $this->assertSame(
      ['head_a', 'head_b', 'shared'],
      $map->ancestorsOf('shared')
    );
  }

  /**
   * The body spans head to tail; the exit path stays outside.
   *
   * Start -> head -> body -> tail -> exit, with tail looping back to head.
   * `exit` is downstream of the tail but not upstream of it, `start` is
   * upstream of the head but not downstream of it: neither can influence a
   * later round, so neither is in the body.
   */
  public function testBodySpansHeadToTailAndExcludesEntryAndExitPaths(): void {
    $map = LoopExtent::fromClassified(
      [
        self::forward('start', 'head'),
        self::forward('head', 'body'),
        self::forward('body', 'tail'),
        self::forward('tail', 'exit'),
      ],
      [self::forward('tail', 'head')]
    );

    $this->assertSame(['head'], $map->loopIds());
    $this->assertSame(['body', 'head', 'tail'], $map->bodyOf('head'));
    $this->assertSame(['head'], $map->loopsForNode('body'));
    $this->assertSame([], $map->loopsForNode('start'));
    $this->assertSame([], $map->loopsForNode('exit'));
    $this->assertSame(['head' => 0], $map->initialStampFor('tail'));
  }

  /**
   * A node inside the loop that only runs on some rounds is still in the body.
   *
   * This is the case the whole record exists for: `sometimes` sits on a
   * conditional arm and may never execute, so it never gets a loop-iteration
   * clone — yet it is unambiguously inside the loop. Membership is topological,
   * not observed.
   */
  public function testConditionalArmInsideTheLoopIsInTheBody(): void {
    $map = LoopExtent::fromClassified(
      [
        self::forward('head', 'gateway'),
        self::forward('gateway', 'sometimes'),
        self::forward('gateway', 'always'),
        self::forward('sometimes', 'tail'),
        self::forward('always', 'tail'),
      ],
      [self::forward('tail', 'head')]
    );

    $this->assertSame(
      ['always', 'gateway', 'head', 'sometimes', 'tail'],
      $map->bodyOf('head')
    );
  }

  /**
   * A dead end inside the loop's span that cannot reach the tail is outside.
   */
  public function testDeadEndInsideTheSpanIsOutsideTheBody(): void {
    $map = LoopExtent::fromClassified(
      [
        self::forward('head', 'tail'),
        self::forward('head', 'dead_end'),
      ],
      [self::forward('tail', 'head')]
    );

    $this->assertSame(['head', 'tail'], $map->bodyOf('head'));
    $this->assertSame([], $map->loopsForNode('dead_end'));
  }

  /**
   * Two loopback edges into one head are one loop, with the union as its body.
   *
   * Keying loops by the head rather than by the loopback edge is what keeps a
   * single body from acquiring two independent round counters.
   */
  public function testTwoTailsIntoOneHeadAreOneLoop(): void {
    $map = LoopExtent::fromClassified(
      [
        self::forward('head', 'gateway'),
        self::forward('gateway', 'tail_a'),
        self::forward('gateway', 'tail_b'),
      ],
      [
        self::forward('tail_a', 'head'),
        self::forward('tail_b', 'head'),
      ]
    );

    $this->assertSame(['head'], $map->loopIds());
    $this->assertSame(
      ['gateway', 'head', 'tail_a', 'tail_b'],
      $map->bodyOf('head')
    );
  }

  /**
   * A loopback edge that closes no cycle yields a head-only loop.
   */
  public function testLoopbackThatClosesNoCycleYieldsHeadOnlyBody(): void {
    $map = LoopExtent::fromClassified(
      [self::forward('a', 'b')],
      [self::forward('elsewhere', 'head')]
    );

    $this->assertSame(['head'], $map->loopIds());
    $this->assertSame(['head'], $map->bodyOf('head'));
    $this->assertSame([], $map->loopsForNode('elsewhere'));
  }

  /**
   * Nested loops stay distinct, and a shared node reports outermost first.
   */
  public function testNestedLoopsAreKeptApartAndOrderedOutermostFirst(): void {
    $map = LoopExtent::fromClassified(
      [
        self::forward('outer_head', 'inner_head'),
        self::forward('inner_head', 'inner_tail'),
        self::forward('inner_tail', 'outer_tail'),
      ],
      [
        self::forward('inner_tail', 'inner_head'),
        self::forward('outer_tail', 'outer_head'),
      ]
    );

    $this->assertSame(['inner_head', 'outer_head'], $map->loopIds());
    $this->assertSame(['inner_head', 'inner_tail'], $map->bodyOf('inner_head'));
    $this->assertSame(
      ['inner_head', 'inner_tail', 'outer_head', 'outer_tail'],
      $map->bodyOf('outer_head')
    );

    // A node in both reports the enclosing loop first.
    $this->assertSame(
      ['outer_head', 'inner_head'],
      $map->loopsForNode('inner_tail')
    );
    $this->assertSame(
      ['outer_head' => 0, 'inner_head' => 0],
      $map->initialStampFor('inner_tail')
    );

    // A node only in the outer loop reports only that one.
    $this->assertSame(['outer_head'], $map->loopsForNode('outer_tail'));
    $this->assertSame([], $map->mergedHeads());
  }

  /**
   * Loops that overlap without nesting are merged into one, and recorded.
   *
   * `shared` belongs to both spans while neither body contains the other, so no
   * assignment of rounds to it is consistent. The map degrades to a single
   * coarser loop over the union rather than rejecting the workflow.
   */
  public function testOverlappingLoopsAreMergedAndTheFoldIsRecorded(): void {
    $map = LoopExtent::fromClassified(
      [
        self::forward('head_a', 'shared'),
        self::forward('head_b', 'shared'),
        self::forward('shared', 'tail_a'),
        self::forward('shared', 'tail_b'),
      ],
      [
        self::forward('tail_a', 'head_a'),
        self::forward('tail_b', 'head_b'),
      ]
    );

    $this->assertCount(1, $map->loopIds());
    $survivor = $map->loopIds()[0];
    $this->assertSame(
      ['head_a', 'head_b', 'shared', 'tail_a', 'tail_b'],
      $map->bodyOf($survivor)
    );
    $folded = $map->mergedHeads();
    $this->assertArrayHasKey($survivor, $folded);
    $this->assertCount(1, $folded[$survivor]);
  }

  /**
   * Tool, agent-result and loopback edges never carry the forward walk.
   *
   * Classification runs through the shared rule, so an explicit
   * `data.edgeType` wins over the handle exactly as it does in the compiler.
   */
  public function testExcludedEdgeTypesAreNotPartOfTheForwardGraph(): void {
    $map = LoopExtent::fromTransportEdges([
      TransportEdge::fromArray([
        'id' => 'e1',
        'source' => 'head',
        'target' => 'tail',
        'sourceHandle' => 'head-output-output',
        'targetHandle' => 'tail-input-input',
      ]),
      // A tool edge into the body must not extend it.
      TransportEdge::fromArray([
        'id' => 'e2',
        'source' => 'tail',
        'target' => 'toolish',
        'sourceHandle' => 'tail-output-output',
        'targetHandle' => 'toolish-input-tool',
      ]),
      // An agent-result edge is typed only by declaration.
      TransportEdge::fromArray([
        'id' => 'e3',
        'source' => 'tail',
        'target' => 'agentish',
        'sourceHandle' => 'tail-output-output',
        'targetHandle' => 'agentish-input-input',
        'data' => ['edgeType' => 'agent_result'],
      ]),
      TransportEdge::fromArray([
        'id' => 'e4',
        'source' => 'tail',
        'target' => 'head',
        'sourceHandle' => 'tail-output-output',
        'targetHandle' => 'head-input-loop_back',
      ]),
    ]);

    $this->assertSame(['head'], $map->loopIds());
    $this->assertSame(['head', 'tail'], $map->bodyOf('head'));
  }

  /**
   * The map survives the pipeline execution-context round trip.
   */
  public function testSnapshotRoundTrip(): void {
    $map = LoopExtent::fromClassified(
      [self::forward('head', 'tail')],
      [self::forward('tail', 'head')]
    );

    $restored = LoopMap::fromArray($map->toArray());
    $this->assertSame($map->toArray(), $restored->toArray());
    $this->assertSame(['head'], $restored->ancestorsOf('head'));
    $this->assertSame(['head', 'tail'], $restored->ancestorsOf('tail'));

    // A pipeline stored before the key existed restores as the empty map.
    $this->assertTrue(LoopMap::fromArray(NULL)->isEmpty());
    $this->assertTrue(LoopMap::fromArray(['nonsense' => 1])->isEmpty());
  }

  /**
   * A snapshot written before ancestors existed restores without them.
   *
   * Tolerance is the point: a pipeline whose jobs were generated by the
   * previous release has bodies and no ancestors, and must keep running with
   * empty sets rather than throwing several rounds into a loop. Same for a
   * key of the wrong shape.
   *
   * Covers spec-registry: SG-17
   */
  public function testSnapshotWithoutAncestorsRestoresWithEmptySets(): void {
    $legacy = LoopMap::fromArray([
      'bodies' => ['head' => ['head', 'tail']],
      'merged' => [],
    ]);

    $this->assertSame(['head'], $legacy->loopIds());
    $this->assertSame(['head', 'tail'], $legacy->bodyOf('head'));
    $this->assertSame([], $legacy->ancestorsOf('tail'));

    $malformed = LoopMap::fromArray([
      'bodies' => ['head' => ['head', 'tail']],
      'ancestors' => ['tail' => 'not-a-list'],
    ]);
    $this->assertSame([], $malformed->ancestorsOf('tail'));
    $this->assertSame(['head', 'tail'], $malformed->bodyOf('head'));
  }

  /**
   * Numeric node ids survive the round trip, keys included.
   *
   * PHP coerces a numeric-string array key to int, so a workflow whose nodes
   * are "1"/"2" — the editor's default generated ids — stores its heads as int
   * keys and reads them back as ints. A restore that type-checked the key
   * dropped every body of exactly those workflows and returned an empty map:
   * no error, no log, and extent silently off for the graphs least likely to
   * have been hand-authored. Every id crossing the boundary is a string.
   */
  public function testNumericNodeIdsSurviveTheSnapshotRoundTrip(): void {
    $map = LoopExtent::fromClassified(
      [self::forward('1', '2'), self::forward('2', '3')],
      [self::forward('3', '1')]
    );

    $this->assertSame(['1'], $map->loopIds());
    $this->assertSame(['1', '2', '3'], $map->bodyOf('1'));

    $restored = LoopMap::fromArray($map->toArray());
    $this->assertFalse($restored->isEmpty(),
      'A numeric-id workflow must not restore as the empty map.');
    $this->assertSame(['1'], $restored->loopIds());
    $this->assertSame(['1', '2', '3'], $restored->bodyOf('1'));
    $this->assertSame('1', $restored->loopIdForHead('1'));
    $this->assertSame(['1'], $restored->loopsForNode('2'));
    $this->assertSame(['1' => 0], $restored->initialStampFor('2'));

    // The ancestor keys are node ids too, and hit the coercion identically.
    $this->assertSame(['1', '2'], $restored->ancestorsOf('2'));
    $this->assertSame(['1', '2', '3'], $restored->ancestorsOf('3'));

    // json_encode/decode is the shape the execution context actually stores.
    $encoded = json_decode((string) json_encode($map->toArray()), TRUE);
    $this->assertSame(['1', '2', '3'], LoopMap::fromArray($encoded)->bodyOf('1'));
    $this->assertSame(['1', '2'], LoopMap::fromArray($encoded)->ancestorsOf('2'));
  }

}
