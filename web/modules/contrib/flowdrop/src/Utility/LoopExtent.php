<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Utility;

use Drupal\flowdrop\Constants\EdgeType;
use Drupal\flowdrop\DTO\LoopMap;

/**
 * Computes which nodes are inside which loop.
 *
 * For a loopback edge S -> H (tail S, head H — the loopback handle is on the
 * node being re-entered, so H is the edge's *target*):
 *
 *   body(e) = ({H} + descendants(H)) intersect ({S} + ancestors(S))
 *
 * over the **forward graph** only: every edge whose type is not excluded from
 * execution (see EdgeType::isExcludedFromExecution()). Bodies of loopback edges
 * sharing a head are unioned, because two edges re-entering one node are two
 * continuations of one loop.
 *
 * The forward graph is a DAG by construction — the compiler hard-errors on any
 * forward cycle (CMP-5), and every cycle it tolerates is drawn from one of the
 * three excluded types. That guarantee is why this is two reachability sweeps
 * per loop rather than an SCC pass, and it is the reason not to "generalise"
 * this into Tarjan: doing so would quietly legalise the cycles CMP-5 rejects.
 *
 * The guarantee is not checked here, and cannot be cheaply: detecting the cycle
 * is the work being avoided. It is enforced upstream by
 * \Drupal\flowdrop_runtime\Service\Compiler\WorkflowCompiler, which every
 * execution path runs before jobs are generated. A caller that reaches this
 * class without compiling still gets a terminating walk and a defined
 * answer, but on a graph
 * with a forward cycle the bodies are over-broad — a cycle makes every node on
 * it mutually reachable, so they collapse into one loop. That degrades to a
 * coarser loop, which is the same failure mode as an irreducible tangle
 * (::foldTangledLoops()) and is sound for the same reason, but it is not what
 * the definition means.
 *
 * Membership is topological, not observed. A node on a conditional arm inside
 * the loop that only runs on some rounds is still in the body — that node is
 * precisely the one whose missing stamp was ambiguous before this existed. By
 * the same token a node on the loop's exit path (downstream of the tail but not
 * upstream of it) is outside, and so is a dead end inside the loop's span that
 * cannot reach the tail: neither can influence a later round.
 *
 * The same two sweeps also yield the forward-graph ancestors of every body
 * node, which the map carries so a later consumer does not have to rebuild the
 * adjacency lists from scratch (see LoopMap::ancestorsOf()). They are computed
 * only when there is at least one loopback edge — a loop-free workflow returns
 * the empty map before any walk happens.
 *
 * @internal
 *   Deliberately not @api. The shape of this class has one consumer today (job
 *   generation) and a second one still unwritten (#3592390, the data-edge
 *   staleness barrier). @internal can be promoted once that consumer exists and
 *   the surface has survived it; @api cannot be demoted without a major.
 */
final class LoopExtent {

  private function __construct() {}

  /**
   * Computes the loop map from the editor's transport edges.
   *
   * @param array<int, \Drupal\flowdrop\DTO\JsApi\Edge> $edges
   *   All workflow edges, in the camelCase wire shape.
   *
   * @return \Drupal\flowdrop\DTO\LoopMap
   *   The loops and their bodies.
   */
  public static function fromTransportEdges(array $edges): LoopMap {
    $forward = [];
    $loopback = [];
    foreach ($edges as $edge) {
      $source = $edge->getSource();
      $target = $edge->getTarget();
      if ($source === '' || $target === '') {
        continue;
      }
      $type = EdgePortClassifier::edgeType(
        $edge->getTargetHandle(),
        $edge->getData()['edgeType'] ?? NULL,
      );
      if ($type === EdgeType::LOOPBACK) {
        $loopback[] = ['source' => $source, 'target' => $target];
      }
      elseif (!EdgeType::isExcludedFromExecution($type)) {
        $forward[] = ['source' => $source, 'target' => $target];
      }
    }
    return self::fromClassified($forward, $loopback);
  }

  /**
   * Computes the loop map from already-classified edges.
   *
   * The graph algorithm proper: pure topology, no handles, no edge types. Job
   * generation reaches it through ::fromTransportEdges(); this is the entry
   * point for a caller that has already classified its edges — the compiler's
   * DependencyEdges are typed on construction and would enter here, though
   * nothing in flowdrop_runtime computes extent today.
   *
   * @param list<array{source: string, target: string}> $forwardEdges
   *   Execution-carrying edges only — no loopback, tool or agent-result edges.
   * @param list<array{source: string, target: string}> $loopbackEdges
   *   The loopback edges, each `source` = tail, `target` = head.
   *
   * @return \Drupal\flowdrop\DTO\LoopMap
   *   The loops and their bodies.
   */
  public static function fromClassified(array $forwardEdges, array $loopbackEdges): LoopMap {
    if ($loopbackEdges === []) {
      return LoopMap::empty();
    }

    $successors = [];
    $predecessors = [];
    foreach ($forwardEdges as $edge) {
      $successors[$edge['source']][] = $edge['target'];
      $predecessors[$edge['target']][] = $edge['source'];
    }

    // Group tails by head: loopback edges into one node are one loop (L2).
    $tailsByHead = [];
    foreach ($loopbackEdges as $edge) {
      $tailsByHead[$edge['target']][$edge['source']] = TRUE;
    }

    // Memoised per direction: a sweep is a pure function of (start, direction)
    // and the adjacency lists are fixed for this call. Tails of one loop share
    // most of their ancestry — a body with a conditional arm is the shape this
    // was built to describe — and separate loops routinely share an ancestor
    // region, so without this the same subgraph is walked once per tail.
    $downstreamOf = [];
    $upstreamOf = [];

    $bodies = [];
    foreach ($tailsByHead as $head => $tails) {
      $head = (string) $head;
      $downstream = $downstreamOf[$head] ??= self::reachable($head, $successors);
      $body = [$head => TRUE];
      foreach (array_keys($tails) as $tail) {
        $tail = (string) $tail;
        $upstream = $upstreamOf[$tail] ??= self::reachable($tail, $predecessors);
        // Walk the smaller set and probe the larger: the intersection is the
        // same either way, and the loop body is usually far smaller than the
        // half-graph on one side of it.
        [$walk, $probe] = count($upstream) <= count($downstream)
          ? [$upstream, $downstream]
          : [$downstream, $upstream];
        foreach ($walk as $nodeId => $unused) {
          if (isset($probe[$nodeId])) {
            $body[$nodeId] = TRUE;
          }
        }
      }
      // A loopback edge whose tail is not downstream of the head closes no
      // cycle; the body is the head alone. Left as a real (degenerate) loop
      // rather than dropped, so the head still gets a round counter.
      $bodies[$head] = array_keys($body);
    }

    // Ancestor sets for the body nodes, taken here because this is the only
    // place that holds the classified forward graph: the one consumer that
    // needs them (readiness) has per-job edge metadata and no graph at all, and
    // recomputing adjacency per readiness pass would be both unavailable and
    // the wrong shape. Keys are body nodes, sets are the whole forward graph —
    // see LoopMap::ancestorsOf() for why the asymmetry is load-bearing.
    //
    // The union of body nodes is invariant under ::foldTangledLoops(), which
    // only unions bodies under a surviving head, so computing this before the
    // fold keys exactly the same set of nodes as computing it after.
    $ancestors = [];
    foreach ($bodies as $body) {
      foreach ($body as $nodeId) {
        $nodeId = (string) $nodeId;
        if (isset($ancestors[$nodeId])) {
          continue;
        }
        // Shares the tails' memo: a tail is a body node, and body nodes on one
        // branch of a loop share most of their ancestry with each other.
        $ancestors[$nodeId] = array_map(
          'strval',
          array_keys($upstreamOf[$nodeId] ??= self::reachable($nodeId, $predecessors)),
        );
      }
    }

    return self::foldTangledLoops($bodies, $ancestors);
  }

  /**
   * Every node reachable from a start node, the start node included.
   *
   * Breadth-first with a visited set, so it terminates on a cyclic graph too —
   * the DAG guarantee is what makes the *result* meaningful, not what keeps the
   * walk from hanging.
   *
   * The queue is consumed with a cursor rather than array_shift(), which
   * reindexes the whole array on every call and would make a walk over n nodes
   * quadratic in n instead of linear in nodes plus edges.
   *
   * @param string $start
   *   The node to walk from.
   * @param array<string, list<string>> $adjacency
   *   Successor (or predecessor) lists keyed by node id.
   *
   * @return array<string, true>
   *   The reachable set, as a lookup keyed by node id.
   */
  private static function reachable(string $start, array $adjacency): array {
    $seen = [$start => TRUE];
    $queue = [$start];
    for ($cursor = 0; isset($queue[$cursor]); $cursor++) {
      foreach ($adjacency[$queue[$cursor]] ?? [] as $next) {
        if (isset($seen[$next])) {
          continue;
        }
        $seen[$next] = TRUE;
        $queue[] = $next;
      }
    }
    return $seen;
  }

  /**
   * Folds loops that overlap without nesting into one loop.
   *
   * Properly nested loops (one body a subset of the other) are kept apart and
   * carry a round each. Loops that share nodes without one containing the other
   * are irreducible: no assignment of rounds to their shared nodes is
   * consistent, so they are merged into a single loop over the union, keyed by
   * the outermost head, and the fold is recorded for the caller to log.
   *
   * Merging rather than rejecting is deliberate. A hard error here would fail
   * workflows that run today, at launch, on a topology no editor gesture makes
   * obvious. A coarser loop is sound — it never claims two nodes are in
   * different rounds when the topology cannot say so.
   *
   * @param array<string, list<string>> $bodies
   *   Bodies keyed by head.
   * @param array<string, list<string>> $ancestors
   *   Forward-graph ancestors keyed by body node id. Carried through untouched:
   *   folding changes which loop a node is attributed to, never which nodes can
   *   reach it, and the fold never adds or removes a body node.
   *
   * @return \Drupal\flowdrop\DTO\LoopMap
   *   The folded map.
   */
  private static function foldTangledLoops(array $bodies, array $ancestors): LoopMap {
    $heads = array_map('strval', array_keys($bodies));
    sort($heads);

    // Union-find over heads whose loops tangle.
    $parent = array_combine($heads, $heads);
    $find = static function (string $head) use (&$parent): string {
      while ($parent[$head] !== $head) {
        $parent[$head] = $parent[$parent[$head]];
        $head = $parent[$head];
      }
      return $head;
    };

    // Bodies as lookups, built once. The pairwise sweep below is unavoidably
    // quadratic in the number of LOOPS, but each comparison is then a single
    // pass over the smaller body with isset() rather than a list-based
    // array_intersect()/array_diff() over both.
    $sets = [];
    foreach ($heads as $head) {
      $sets[$head] = array_fill_keys($bodies[$head], TRUE);
    }

    $tangled = FALSE;
    $count = count($heads);
    for ($i = 0; $i < $count; $i++) {
      $a = $heads[$i];
      for ($j = $i + 1; $j < $count; $j++) {
        $b = $heads[$j];
        // A set cannot contain one larger than itself, so the size comparison
        // settles most pairs before any node is looked at.
        $aInB = count($sets[$a]) <= count($sets[$b]) && self::isSubset($sets[$a], $sets[$b]);
        $bInA = count($sets[$b]) <= count($sets[$a]) && self::isSubset($sets[$b], $sets[$a]);
        if ($aInB !== $bInA) {
          // Strict containment one way: proper nesting, keep them apart.
          continue;
        }
        if (!$aInB && !self::intersects($sets[$a], $sets[$b])) {
          // Neither contains the other and they share nothing: unrelated loops.
          continue;
        }
        // Identical bodies under two heads, or a partial overlap: tangled.
        $tangled = TRUE;
        $rootA = $find($a);
        $rootB = $find($b);
        if ($rootA !== $rootB) {
          $parent[$rootB] = $rootA;
        }
      }
    }

    if (!$tangled) {
      return LoopMap::create($bodies, [], $ancestors);
    }

    $groups = [];
    foreach ($heads as $head) {
      $groups[$find($head)][] = $head;
    }

    $folded = [];
    $merged = [];
    foreach ($groups as $group) {
      if (count($group) === 1) {
        $folded[$group[0]] = $bodies[$group[0]];
        continue;
      }
      $union = [];
      foreach ($group as $head) {
        foreach ($bodies[$head] as $nodeId) {
          $union[$nodeId] = TRUE;
        }
      }
      // The surviving head is the one whose own loop already spans the most of
      // the union — the outermost of the tangle. Lexicographic tie-break keeps
      // the choice deterministic.
      $survivor = $group[0];
      foreach ($group as $head) {
        $better = count($bodies[$head]) <=> count($bodies[$survivor]);
        if ($better > 0 || ($better === 0 && strcmp($head, $survivor) < 0)) {
          $survivor = $head;
        }
      }
      $folded[$survivor] = array_keys($union);
      $merged[$survivor] = array_values(array_diff($group, [$survivor]));
    }

    return LoopMap::create($folded, $merged, $ancestors);
  }

  /**
   * Whether every node of one body is also in another.
   *
   * @param array<string, true> $small
   *   The candidate subset, as a lookup.
   * @param array<string, true> $large
   *   The candidate superset, as a lookup.
   *
   * @return bool
   *   TRUE when $small is contained in $large.
   */
  private static function isSubset(array $small, array $large): bool {
    foreach ($small as $nodeId => $unused) {
      if (!isset($large[$nodeId])) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Whether two bodies share any node.
   *
   * @param array<string, true> $a
   *   One body, as a lookup.
   * @param array<string, true> $b
   *   The other body, as a lookup.
   *
   * @return bool
   *   TRUE when the bodies overlap at all.
   */
  private static function intersects(array $a, array $b): bool {
    if (count($b) < count($a)) {
      [$a, $b] = [$b, $a];
    }
    foreach ($a as $nodeId => $unused) {
      if (isset($b[$nodeId])) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
