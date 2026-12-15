<?php

declare(strict_types=1);

namespace Drupal\flowdrop\DTO;

/**
 * The loops in a workflow and which nodes are inside each one.
 *
 * FlowDrop's language says what a loop *does* (SG-4, SG-5, SG-7, ORC-10) but
 * historically never said what a loop *is*: only re-dispatched clones carried
 * `loop_iteration`, so an absent stamp meant "outside the loop" and "inside it,
 * round 0" at the same time. This map is the missing definition, computed by
 * {@see \Drupal\flowdrop\Utility\LoopExtent}.
 *
 * A loop is keyed by its **head** — the node a loopback edge re-enters. Two
 * loopback edges into one head are two continuations of one loop, not two
 * loops, so they share an id and a round counter.
 *
 * The map is a *snapshot*: it is computed once when a pipeline's jobs are
 * generated and persisted on the pipeline, so a mid-run workflow edit cannot
 * redraw the body of a loop that is already several rounds deep. Same argument
 * as the branch-declaration snapshot in JobGenerationService.
 *
 * @internal
 *   Deliberately not @api. See {@see \Drupal\flowdrop\Utility\LoopExtent} — the
 *   accessors here are shaped by their one consumer, and ::innerLoopsOf() does
 *   not even fix its ordering yet. Promote when #3592390 has exercised them.
 */
final class LoopMap {

  /**
   * Key under which the snapshot lives in the pipeline's execution context.
   */
  public const CONTEXT_KEY = 'loop_map';

  /**
   * Key under which a job records the loops it is in, and at which round.
   *
   * The value is `array<string, int>`: loop id => round, outermost loop first.
   * It is written on EVERY job, including jobs in no loop (an empty array), so
   * that an absent stamp no longer means "outside the loop" and "inside it at
   * round 0" at the same time. The older `is_loop_iteration` /
   * `loop_iteration` keys are unchanged and still written beside it.
   */
  public const JOB_METADATA_KEY = 'loops';

  /**
   * Node id => the loops containing it, outermost first.
   *
   * The inversion of $bodies, built once. Membership is asked per node —
   * once per job at generation time and again per dispatch — and answering it
   * by scanning every body is O(loops x body) on every call.
   *
   * @var array<string, list<string>>
   */
  private readonly array $nodeLoops;

  /**
   * Constructs a LoopMap.
   *
   * @param array<string, list<string>> $bodies
   *   Body node ids (head included), keyed by head node id. Both the keys and
   *   each body are sorted, so the map is order-stable across runs.
   * @param array<string, list<string>> $merged
   *   For each surviving head, the heads that were folded into it because their
   *   loops overlapped without nesting. Empty for every ordinary loop; carried
   *   so callers can log the degradation rather than discover it.
   * @param array<string, list<string>> $ancestors
   *   Forward-graph ancestors keyed by loop-body node id; see ::ancestorsOf()
   *   for what is and is not restricted, and why.
   */
  private function __construct(
    private readonly array $bodies,
    private readonly array $merged,
    private readonly array $ancestors,
  ) {
    // Containment order: a properly nested loop's body is a strict subset of
    // its enclosing loop's, so descending body size puts the outermost loop
    // first. Equal-size bodies cannot both survive — overlapping loops are
    // merged — so the tie-break is only for determinism across unrelated loops
    // a node cannot be in at once.
    $heads = array_map('strval', array_keys($bodies));
    usort($heads, function (string $a, string $b) use ($bodies): int {
      return count($bodies[$b]) <=> count($bodies[$a]) ?: strcmp($a, $b);
    });

    $index = [];
    foreach ($heads as $head) {
      foreach ($bodies[$head] as $nodeId) {
        $index[(string) $nodeId][] = $head;
      }
    }
    $this->nodeLoops = $index;
  }

  /**
   * Builds a map from computed bodies.
   *
   * @param array<string, list<string>> $bodies
   *   Body node ids keyed by head node id.
   * @param array<string, list<string>> $merged
   *   Folded-in heads keyed by surviving head.
   * @param array<string, list<string>> $ancestors
   *   Forward-graph ancestors keyed by loop-body node id.
   *
   * @return self
   *   The map.
   */
  public static function create(array $bodies, array $merged = [], array $ancestors = []): self {
    ksort($bodies);
    foreach ($bodies as $head => $body) {
      // Cast: the bodies arrive from array_keys() over a node-id-keyed lookup,
      // and PHP has already coerced any numeric-string id to int on the way in.
      // This is the one choke point every construction path passes through, so
      // normalising here is what lets every accessor promise strings.
      $body = array_values(array_unique(array_map('strval', $body)));
      sort($body);
      $bodies[$head] = $body;
    }
    ksort($merged);
    foreach ($merged as $survivor => $folded) {
      $merged[$survivor] = array_values(array_map('strval', $folded));
    }
    ksort($ancestors);
    foreach ($ancestors as $nodeId => $set) {
      $set = array_values(array_unique(array_map('strval', $set)));
      sort($set);
      $ancestors[$nodeId] = $set;
    }
    return new self($bodies, $merged, $ancestors);
  }

  /**
   * The empty map — a workflow with no loopback edges.
   *
   * @return self
   *   A map containing no loops.
   */
  public static function empty(): self {
    return new self([], [], []);
  }

  /**
   * Whether the workflow contains no loops at all.
   *
   * @return bool
   *   TRUE when there is nothing to stamp.
   */
  public function isEmpty(): bool {
    return $this->bodies === [];
  }

  /**
   * Every loop id (head node id), sorted.
   *
   * @return list<string>
   *   The loop ids.
   */
  public function loopIds(): array {
    // Cast, don't return raw keys: PHP coerces a numeric-string array key to
    // int, and workflow node ids are frequently "1", "2" (the editor's default
    // generated ids). Every id crossing this boundary is a string.
    return array_map('strval', array_keys($this->bodies));
  }

  /**
   * The body of one loop, head included.
   *
   * @param string $loopId
   *   The loop id (head node id).
   *
   * @return list<string>
   *   Sorted body node ids; empty when the loop is unknown.
   */
  public function bodyOf(string $loopId): array {
    return $this->bodies[$loopId] ?? [];
  }

  /**
   * The loops a node is inside, outermost first.
   *
   * Ordering is containment order and is fixed when the map is built; see the
   * $nodeLoops index for why.
   *
   * @param string $nodeId
   *   The node id.
   *
   * @return list<string>
   *   Loop ids, outermost first. Empty when the node is in no loop.
   */
  public function loopsForNode(string $nodeId): array {
    return $this->nodeLoops[$nodeId] ?? [];
  }

  /**
   * The round-0 stamp for a node: every loop it is in, at round 0.
   *
   * This is the value written into job metadata under `loops` when a pipeline's
   * jobs are generated. A node outside every loop gets an empty array — which
   * is the whole point: absence of the key stops being ambiguous, because the
   * key is always present.
   *
   * @param string $nodeId
   *   The node id.
   *
   * @return array<string, int>
   *   Loop id => round, outermost first, all rounds 0.
   */
  public function initialStampFor(string $nodeId): array {
    return array_fill_keys($this->loopsForNode($nodeId), 0);
  }

  /**
   * The loop id to use for a node that a loopback edge re-enters.
   *
   * Normally the head *is* the loop id. When two tangled loops were folded
   * (see ::mergedHeads()) the folded head no longer names a loop of its own, so
   * re-entering it advances the surviving loop's round.
   *
   * @param string $head
   *   The node a loopback edge re-enters.
   *
   * @return string|null
   *   The loop id, or NULL when the node heads no known loop — which means the
   *   snapshot predates this edge, so the caller should fall back rather than
   *   invent a round counter.
   */
  public function loopIdForHead(string $head): ?string {
    if (isset($this->bodies[$head])) {
      return $head;
    }
    foreach ($this->merged as $survivor => $folded) {
      if (in_array($head, $folded, TRUE)) {
        return (string) $survivor;
      }
    }
    return NULL;
  }

  /**
   * The loops nested strictly inside a given loop.
   *
   * Containment is nesting: a properly nested loop's body is a strict subset.
   * Used to reset inner rounds when an outer round advances — without that, an
   * inner loop's budget is spent once for the whole run instead of once per
   * outer round, and inner round numbers stop being comparable across outer
   * rounds, which is exactly what a staleness barrier would need them for.
   *
   * @param string $loopId
   *   The enclosing loop id.
   *
   * @return list<string>
   *   Nested loop ids, innermost ordering unspecified.
   */
  public function innerLoopsOf(string $loopId): array {
    $outer = $this->bodies[$loopId] ?? NULL;
    if ($outer === NULL) {
      return [];
    }
    $inner = [];
    foreach ($this->bodies as $candidate => $body) {
      $candidate = (string) $candidate;
      if ($candidate === $loopId) {
        continue;
      }
      if (array_diff($body, $outer) === []) {
        $inner[] = $candidate;
      }
    }
    return $inner;
  }

  /**
   * Loops whose loopback edges close no cycle: the head is the whole body.
   *
   * A loopback edge whose tail is not downstream of its head cannot carry
   * execution back around — there is nothing between them to re-run — so the
   * body degenerates to the head alone. That is almost always an authoring
   * mistake (the edge was drawn from the wrong node, or the path between the
   * two was later deleted) and it is invisible on the canvas, where the edge
   * looks exactly like a working one. The engine tolerates it: the head keeps a
   * round counter and the workflow runs. Surfacing it is the doctor's job.
   *
   * Derived from the bodies rather than stored, so it survives a snapshot round
   * trip for free.
   *
   * @return list<string>
   *   Loop ids whose body is just the head. Empty in the normal case.
   */
  public function degenerateHeads(): array {
    $heads = [];
    foreach ($this->bodies as $head => $body) {
      if (count($body) === 1) {
        $heads[] = (string) $head;
      }
    }
    return $heads;
  }

  /**
   * Every node that can reach a loop-body node over the forward graph.
   *
   * Snapshotted rather than recomputed for the same reason the bodies are
   * (SG-17): the two halves of a round-staleness rule would otherwise be able
   * to disagree, one reading the graph as it was when the run started and the
   * other as an author has since redrawn it.
   *
   * **The node itself is included**, exactly as a loop body includes its head.
   * The set answers "what could still produce this node's result", and a job
   * for the node itself that has not run yet is the first thing that could.
   *
   * **The KEYS are restricted to loop-body nodes; the SETS are not.** Only body
   * nodes are ever asked about, because the question only arises once two jobs
   * are known to share a loop — so keying on them is what bounds the storage.
   * Restricting the sets the same way would be a bug, not a saving: a node
   * outside the loop can legitimately be an ancestor of one inside it (a slow
   * corpus load feeding an in-loop fact check), and a body-restricted set would
   * report "nothing can reach it" while that input was still on its way.
   *
   * Worst-case storage is `Σ over loops |body| × |graph|` — every body node
   * carrying the whole graph. For workflow-canvas-sized graphs that is small;
   * revisit if a real workflow disproves it.
   *
   * @param string $nodeId
   *   The node id.
   *
   * @return list<string>
   *   Sorted ancestor node ids, the node itself included. Empty when the node
   *   is in no loop, or when the snapshot predates this key.
   */
  public function ancestorsOf(string $nodeId): array {
    return $this->ancestors[$nodeId] ?? [];
  }

  /**
   * Heads folded into a surviving head because their loops tangled.
   *
   * @return array<string, list<string>>
   *   Folded-in heads keyed by the surviving head. Empty in the normal case.
   */
  public function mergedHeads(): array {
    $heads = [];
    foreach ($this->merged as $survivor => $folded) {
      $heads[(string) $survivor] = $folded;
    }
    return $heads;
  }

  /**
   * Serializes for the pipeline execution-context snapshot.
   *
   * @return array{bodies: array<string, list<string>>, merged: array<string, list<string>>, ancestors: array<string, list<string>>}
   *   The stored shape.
   */
  public function toArray(): array {
    return [
      'bodies' => $this->bodies,
      'merged' => $this->merged,
      'ancestors' => $this->ancestors,
    ];
  }

  /**
   * Normalizes a stored list of node ids.
   *
   * Scalars are cast rather than filtered for the same reason keys are: a
   * numeric node id is a legitimate id that some encodings return as an int.
   *
   * @param array<mixed> $ids
   *   The stored list.
   *
   * @return list<string>
   *   The node ids, non-scalars dropped.
   */
  private static function nodeIdList(array $ids): array {
    $out = [];
    foreach ($ids as $id) {
      if (is_string($id) || is_int($id)) {
        $out[] = (string) $id;
      }
    }
    return $out;
  }

  /**
   * Restores a snapshot written by ::toArray().
   *
   * Tolerant by design: a pipeline stored before this key existed, or one whose
   * context was hand-edited, restores as the empty map rather than throwing
   * mid-run.
   *
   * Node ids are CAST rather than type-checked. PHP coerces a numeric-string
   * array key to int, so a workflow whose node ids are "1"/"2" — which is what
   * the editor generates by default — round-trips its heads back as ints. An
   * `is_string()` guard on the key would drop every body of such a workflow and
   * restore an empty map, silently disabling extent for exactly the graphs
   * least likely to be hand-authored, with no error to notice.
   *
   * @param mixed $data
   *   The stored value.
   *
   * @return self
   *   The restored map, or the empty map.
   */
  public static function fromArray(mixed $data): self {
    if (!is_array($data) || !isset($data['bodies']) || !is_array($data['bodies'])) {
      return self::empty();
    }
    $bodies = [];
    foreach ($data['bodies'] as $head => $body) {
      if (!is_array($body)) {
        continue;
      }
      $bodies[(string) $head] = self::nodeIdList($body);
    }
    $merged = [];
    $rawMerged = $data['merged'] ?? [];
    if (is_array($rawMerged)) {
      foreach ($rawMerged as $head => $folded) {
        if (!is_array($folded)) {
          continue;
        }
        $merged[(string) $head] = self::nodeIdList($folded);
      }
    }
    // Ancestors are read on the same tolerant terms as the rest: a pipeline
    // whose jobs were generated before this key existed keeps running, with an
    // empty set per node, rather than throwing several rounds into a loop.
    $ancestors = [];
    $rawAncestors = $data['ancestors'] ?? [];
    if (is_array($rawAncestors)) {
      foreach ($rawAncestors as $nodeId => $set) {
        if (!is_array($set)) {
          continue;
        }
        $ancestors[(string) $nodeId] = self::nodeIdList($set);
      }
    }
    return self::create($bodies, $merged, $ancestors);
  }

}
