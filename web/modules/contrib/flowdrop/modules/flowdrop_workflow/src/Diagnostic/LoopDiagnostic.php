<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Diagnostic;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Constants\EdgeType;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\DTO\LoopMap;
use Drupal\flowdrop\Utility\EdgePortClassifier;
use Drupal\flowdrop\Utility\GatewayBranches;
use Drupal\flowdrop\Utility\LoopExtent;

/**
 * Reports loop topologies the engine tolerates but the author cannot see.
 *
 * Loop extent (SG-16) is computed at job generation, and where the topology is
 * degenerate the engine deliberately degrades rather than refusing to run: an
 * irreducible tangle is merged into one coarser loop (SG-18), and a loopback
 * edge that closes no cycle yields a head-only body. Both are sound and both
 * are almost always authoring mistakes.
 *
 * Neither is visible on the canvas — a loopback edge that closes no cycle is
 * drawn exactly like one that does — so the only place they could previously be
 * noticed was a warning in the log, written on every single run of the
 * workflow. That is the wrong place twice over: it repeats a static property of
 * the graph once per execution, and it reports it to whoever reads dblog rather
 * than to the person who drew the edge. This diagnostic is the right place, and
 * the runtime log is now debug-level.
 *
 * The third case is not a degeneracy of the extent but of the wiring: a data
 * port inside a loop whose every in-loop source sits behind a gateway, on a
 * consumer that another input still starts on a round the gateway routes away.
 * That one is reported because the engine FAILS such a job (the per-iteration
 * staleness barrier), and there is no editor gesture that makes the shape
 * visible. A consumer that nothing else starts is skipped on that round, which
 * is not reported. Reporting rather than rejecting at save time is the same
 * choice as for the tangle: it is a shape that runs today, and refusing it
 * would hard-fail workflows on a topology the canvas does not show.
 *
 * Informational only: there is no safe automatic remedy. Merging two tangled
 * loops correctly means deciding which shared nodes belong to which, and that
 * is an intent question, not a mechanical one. So is deciding whether an
 * unfillable port wants a default value or wants its consumer skipped.
 *
 * @internal
 */
final class LoopDiagnostic implements WorkflowDiagnosticInterface {

  use StringTranslationTrait;

  /**
   * Two tangled loops were merged into one coarser loop.
   */
  public const CODE_TANGLED = 'LOOP_TANGLED';

  /**
   * A loopback edge closes no cycle: its tail cannot reach its head.
   */
  public const CODE_NO_CYCLE = 'LOOP_NO_CYCLE';

  /**
   * Every in-loop source of a data port sits behind a gateway in that loop.
   *
   * Only raised where another input still starts the consumer on a round the
   * gateway routes away, which is where the job fails; elsewhere it is skipped.
   */
  public const CODE_PORT_BEHIND_GATEWAY = 'LOOP_PORT_BEHIND_GATEWAY';

  /**
   * {@inheritdoc}
   */
  public function id(): string {
    return 'loop';
  }

  /**
   * {@inheritdoc}
   */
  public function label(): TranslatableMarkup {
    return $this->t('Loops');
  }

  /**
   * {@inheritdoc}
   */
  public function diagnose(DiagnosticContext $context): array {
    $forward = [];
    $loopback = [];
    // Loopback edge ids by head, so a finding can point at the edge the author
    // drew rather than at the node it happens to land on.
    $loopbackEdgesByHead = [];
    // Forward adjacency and per-target incoming records, both needed by the
    // port-behind-gateway rule and both free to collect on this one pass.
    $successors = [];
    $incomingByTarget = [];

    foreach ($context->edgesById() as $edgeId => $edge) {
      $source = (string) ($edge['source'] ?? '');
      $target = (string) ($edge['target'] ?? '');
      if ($source === '' || $target === '') {
        continue;
      }
      $declared = $edge['data']['edgeType'] ?? NULL;
      $sourceHandle = (string) ($edge['sourceHandle'] ?? '');
      $targetHandle = (string) ($edge['targetHandle'] ?? '');
      $type = EdgePortClassifier::edgeType($targetHandle, $declared);

      if ($type === EdgeType::LOOPBACK) {
        $loopback[] = ['source' => $source, 'target' => $target];
        $loopbackEdgesByHead[$target][] = (string) $edgeId;
      }
      elseif (!EdgeType::isExcludedFromExecution($type)) {
        $forward[] = ['source' => $source, 'target' => $target];
        $successors[$source][] = $target;
        $incomingByTarget[$target][] = [
          'source' => $source,
          'source_handle' => $sourceHandle,
          'target_handle' => $targetHandle,
          // Error first, exactly as readiness classifies it: an error path is
          // never an ordinary data dependency.
          'class' => EdgePortClassifier::isReservedOutputPort($sourceHandle, ReservedName::PORT_ERROR)
            ? 'error'
            : ($type === EdgeType::TRIGGER ? 'trigger' : 'data'),
        ];
      }
    }

    if ($loopback === []) {
      return [];
    }

    $map = LoopExtent::fromClassified($forward, $loopback);
    $findings = [];

    foreach ($map->mergedHeads() as $survivor => $folded) {
      $findings[] = new Finding(
        $this->id(),
        self::CODE_TANGLED,
        Severity::Warning,
        'node.' . $survivor,
        sprintf(
          'The loops headed by %s and %s overlap without one containing the other, so they are run as a single loop sharing one round counter and one iteration budget. Rounds stay correct but are coarser than the graph suggests; separate the loops so that one is fully inside the other if you need them counted apart.',
          $survivor,
          implode(', ', $folded),
        ),
        ['head' => (string) $survivor, 'folded' => $folded],
      );
    }

    foreach ($map->degenerateHeads() as $head) {
      foreach ($loopbackEdgesByHead[$head] ?? [] as $edgeId) {
        $findings[] = new Finding(
          $this->id(),
          self::CODE_NO_CYCLE,
          Severity::Warning,
          'edge.' . $edgeId,
          sprintf(
            'This loopback edge into %s closes no loop: there is no path forward from %s back to its source, so nothing lies between them to re-run. The edge is drawn like a working one but can never carry execution around. Check that it starts at the node you meant, and that the path between the two still exists.',
            $head,
            $head,
          ),
          ['edge_id' => $edgeId, 'head' => $head],
        );
      }
    }

    return array_merge(
      $findings,
      $this->portsBehindGateways($context, $map, $incomingByTarget, $successors),
    );
  }

  /**
   * Data ports behind a gateway on a consumer that something else starts.
   *
   * These are ports inside a loop whose every in-loop source sits behind a
   * gateway, on a consumer that another input can still start that round.
   *
   * Such a port can be unfilled in a round the consumer still runs: the
   * gateway takes its other branch, nothing re-dispatches the source, and the
   * consumer's job for that round has a declared input with no producer left.
   * The engine does not deliver the PREVIOUS round's value there — a consumer
   * running on a mix of rounds, with every downstream artefact rendering as
   * coherent — it fails the job (SG-20). That is the right verdict and it is
   * undiscoverable from the canvas, so it is said here, before the run rather
   * than during it.
   *
   * A consumer is only ever given a job in a round by a node that completed in
   * that round and has an edge to it. So a consumer whose ONLY inputs are the
   * gated port has nothing to start it on a round where the gateway routes
   * away: it never gets a job for that round, is retired as superseded when
   * the loop re-enters (SG-21), and is skipped — no failure. That is the
   * common case (a save step behind an approval branch), and it is not
   * reported. The failure needs a second input that does run that round, which
   * starts the consumer while the gated port stays empty.
   *
   * Five restrictions, each of which mirrors the barrier so that the doctor
   * only ever warns about a shape the engine will actually fail:
   *
   * - **The consumer has no trigger and no error edges.** A trigger-driven
   *   consumer's data ports are not evaluated at readiness at all (DATA-4), and
   *   an error edge can still be satisfied by a failure that has not happened
   *   yet; the barrier's terminating clause skips both, so a finding on them
   *   would name a failure that never arrives.
   * - **Every source on the port is in-loop.** Sources on one port are an OR,
   *   and an out-of-loop source is never gated by the barrier — it has no later
   *   round to be behind — so one of those keeps the port fillable forever.
   * - **Every in-loop source is behind a gateway branch.** One source that can
   *   always run is again enough, by the same OR.
   * - **The gateway is inside a loop the consumer is in.** A gateway outside
   *   decides once, before the loop is entered, and cannot take a different
   *   branch on a later round.
   * - **Another port has an in-loop source that does not sit behind the same
   *   gateway branch(es).** That source completes on the round the branch is
   *   not taken and starts the consumer. A source on the gateway's OTHER
   *   branch counts: it runs exactly when the gated one does not.
   *
   * Deliberately conservative in the one direction left: a gateway that in
   * practice always takes the branch is flagged all the same. The rule is
   * static and the decision is not, and warning is the right side to err on
   * when the alternative is a first-run failure the author could not have
   * anticipated.
   *
   * @param \Drupal\flowdrop_workflow\Diagnostic\DiagnosticContext $context
   *   The workflow under diagnosis.
   * @param \Drupal\flowdrop\DTO\LoopMap $map
   *   The computed loop extent.
   * @param array<string, list<array{source: string, source_handle: string, target_handle: string, class: string}>> $incomingByTarget
   *   Incoming execution-carrying edges, keyed by target node id.
   * @param array<string, list<string>> $successors
   *   Forward-graph successor lists, keyed by source node id.
   *
   * @return list<\Drupal\flowdrop_workflow\Diagnostic\Finding>
   *   One finding per affected port.
   */
  private function portsBehindGateways(DiagnosticContext $context, LoopMap $map, array $incomingByTarget, array $successors): array {
    $behind = $this->reachFromGatewayBranches($context, $incomingByTarget, $successors);
    if ($behind === []) {
      return [];
    }

    $findings = [];
    foreach ($this->loopBodyNodes($map) as $consumer) {
      $loops = $map->loopsForNode($consumer);
      $ports = [];
      foreach ($incomingByTarget[$consumer] ?? [] as $edge) {
        if ($edge['class'] !== 'data') {
          // A trigger or error edge takes this consumer out of scope entirely,
          // not just the port it lands on.
          continue 2;
        }
        $port = EdgePortClassifier::portName($edge['target_handle'], ReservedName::PORT_INPUT);
        $ports[$port === '' ? $edge['target_handle'] : $port][] = $edge['source'];
      }

      foreach ($ports as $port => $sources) {
        $gateways = [];
        foreach (array_unique($sources) as $source) {
          if (array_intersect($map->loopsForNode($source), $loops) === []) {
            continue 2;
          }
          $gateway = $this->gatewayBehindSource($source, $loops, $map, $behind);
          if ($gateway === NULL) {
            continue 2;
          }
          $gateways[$gateway] = $gateway;
        }
        // A port exists only because an edge lands on it, so the loop above has
        // run at least once and $gateways is populated by construction.
        $sources = array_values(array_unique($sources));
        $starters = $this->sourcesThatStartTheConsumer((string) $port, $sources, $ports, $loops, $map, $behind);
        if ($starters === []) {
          // Nothing starts this consumer on a round the gateway routes away,
          // so it gets no job for that round and is skipped, not failed.
          continue;
        }
        $findings[] = $this->portBehindGatewayFinding(
          $consumer,
          (string) $port,
          $sources,
          array_values($gateways),
          $starters,
          $loops,
        );
      }
    }

    return $findings;
  }

  /**
   * What each gateway branch can reach over the forward graph.
   *
   * A gateway is recognised from its configured `branches` — the same
   * authority the engine's branch gating uses, and the only one available
   * statically: `active_branches` is a runtime emission, so which branch fires
   * cannot be known here, only that the port is a branch at all. A named source
   * port that is NOT one of the configured branches carries a value, not a
   * decision (dual-mode nodes have both), and is not followed.
   *
   * @param \Drupal\flowdrop_workflow\Diagnostic\DiagnosticContext $context
   *   The workflow under diagnosis.
   * @param array<string, list<array{source: string, source_handle: string, target_handle: string, class: string}>> $incomingByTarget
   *   Incoming execution-carrying edges, keyed by target node id.
   * @param array<string, list<string>> $successors
   *   Forward-graph successor lists, keyed by source node id.
   *
   * @return array<string, array<string, array<string, true>>>
   *   Reachable node sets, keyed by gateway node id then by branch name.
   */
  private function reachFromGatewayBranches(DiagnosticContext $context, array $incomingByTarget, array $successors): array {
    $branchNames = [];
    $entries = [];
    foreach ($incomingByTarget as $target => $edges) {
      foreach ($edges as $edge) {
        $source = $edge['source'];
        $names = $branchNames[$source] ??= array_map(
          'strtolower',
          GatewayBranches::names($context->nodeConfig($source)[ReservedName::BRANCHES] ?? NULL),
        );
        if ($names === []) {
          continue;
        }
        $port = strtolower(EdgePortClassifier::portName($edge['source_handle'], ReservedName::PORT_OUTPUT));
        if ($port === '' || !in_array($port, $names, TRUE)) {
          continue;
        }
        $entries[$source][$port][] = (string) $target;
      }
    }

    $behind = [];
    foreach ($entries as $gateway => $branches) {
      foreach ($branches as $branch => $targets) {
        $behind[(string) $gateway][(string) $branch] = self::reachableFrom($targets, $successors);
      }
    }
    ksort($behind);

    return $behind;
  }

  /**
   * The in-loop sources on other ports that start the consumer on their own.
   *
   * A consumer's job for a round is minted by a node that completed in that
   * round and has an edge to it. On a round where the gateway routes away from
   * the gated port's sources, the sources that can still complete are the ones
   * not downstream of the branch(es) those sources sit behind. Each of them, on
   * another port, starts the consumer while the gated port stays empty — the
   * shape SG-20 fails.
   *
   * @param string $port
   *   The gated port.
   * @param list<string> $gatedSources
   *   The gated port's sources, all behind a gateway.
   * @param array<string, list<string>> $ports
   *   The consumer's sources, keyed by port.
   * @param list<string> $loops
   *   The loops the consumer is in, outermost first.
   * @param \Drupal\flowdrop\DTO\LoopMap $map
   *   The computed loop extent.
   * @param array<string, array<string, array<string, true>>> $behind
   *   Reachable node sets, keyed by gateway node id then by branch name.
   *
   * @return list<string>
   *   The starting source node ids, sorted; empty when none can.
   */
  private function sourcesThatStartTheConsumer(string $port, array $gatedSources, array $ports, array $loops, LoopMap $map, array $behind): array {
    // Everything downstream of a branch the gated sources sit behind is
    // skipped together with them when that branch is not taken.
    $skippedTogether = [];
    foreach ($behind as $branches) {
      foreach ($branches as $reachable) {
        foreach ($gatedSources as $source) {
          if (isset($reachable[$source])) {
            $skippedTogether += $reachable;
            break;
          }
        }
      }
    }

    $starters = [];
    foreach ($ports as $otherPort => $sources) {
      if ((string) $otherPort === $port) {
        continue;
      }
      foreach ($sources as $source) {
        if (array_intersect($map->loopsForNode($source), $loops) !== [] && !isset($skippedTogether[$source])) {
          $starters[$source] = $source;
        }
      }
    }
    ksort($starters);

    return array_values($starters);
  }

  /**
   * The in-loop gateway a source node sits behind, if there is one.
   *
   * @param string $source
   *   The source node id.
   * @param list<string> $loops
   *   The loops the consumer is in, outermost first.
   * @param \Drupal\flowdrop\DTO\LoopMap $map
   *   The computed loop extent.
   * @param array<string, array<string, array<string, true>>> $behind
   *   Reachable node sets, keyed by gateway node id then by branch name.
   *
   * @return string|null
   *   The gateway node id, or NULL when the source can always be dispatched.
   */
  private function gatewayBehindSource(string $source, array $loops, LoopMap $map, array $behind): ?string {
    foreach ($behind as $gateway => $branches) {
      if (array_intersect($map->loopsForNode((string) $gateway), $loops) === []) {
        continue;
      }
      foreach ($branches as $reachable) {
        if (isset($reachable[$source])) {
          return (string) $gateway;
        }
      }
    }
    return NULL;
  }

  /**
   * Builds the finding for one unfillable port.
   *
   * Located on the node AND the port, not on an edge: the two existing cases
   * point at an edge because a wrong edge is what the author drew, whereas here
   * every edge present is fine and the problem is the one that is missing. The
   * port has to be in the locator too, or two bad ports on one node would
   * collapse into a single finding id.
   *
   * The wording deliberately reuses the runtime message's vocabulary — port,
   * in-loop source, skipped by gateway — so that an author who meets the
   * failure later recognises it as the thing the doctor warned about. It names
   * what starts the consumer, because that is what makes this a failure rather
   * than a skip.
   *
   * @param string $consumer
   *   The consumer node id.
   * @param string $port
   *   The input port that can be left unfilled.
   * @param list<string> $sources
   *   The port's source node ids.
   * @param list<string> $gateways
   *   The gateway node ids the sources sit behind.
   * @param list<string> $starters
   *   The in-loop sources on the consumer's other ports that start it on a
   *   round the gateway routes away.
   * @param list<string> $loops
   *   The loops the consumer is in, outermost first.
   *
   * @return \Drupal\flowdrop_workflow\Diagnostic\Finding
   *   The finding.
   */
  private function portBehindGatewayFinding(string $consumer, string $port, array $sources, array $gateways, array $starters, array $loops): Finding {
    sort($sources);
    sort($gateways);
    // Outermost first, so the last shared loop is the innermost one — the round
    // counter the author is watching turn.
    $loop = $loops === [] ? '' : (string) end($loops);

    return new Finding(
      $this->id(),
      self::CODE_PORT_BEHIND_GATEWAY,
      Severity::Warning,
      'node.' . $consumer . '.port.' . $port,
      sprintf(
        "Port '%s' on %s is fed only from inside the loop headed by %s, and every one of its in-loop sources (%s) sits downstream of gateway '%s'. On a round where that gateway routes the other way nothing produces a value for the port, but %s still gets started that round by its other input from %s, and then fails with \"port '%s' cannot be satisfied\" for that round rather than silently reading the previous round's value. Either wire the gateway's other branch to a node that feeds the same port — sources on one port are an OR, so a single fallback is enough — or wire it so that %s is skipped on that round too.",
        $port,
        $consumer,
        $loop,
        implode(', ', $sources),
        implode("', '", $gateways),
        $consumer,
        implode(', ', $starters),
        $port,
        $consumer,
      ),
      [
        'node_id' => $consumer,
        'port' => $port,
        'sources' => $sources,
        'gateways' => $gateways,
        'starters' => $starters,
        'loop' => $loop,
      ],
    );
  }

  /**
   * Every node in any loop body, sorted, each listed once.
   *
   * @param \Drupal\flowdrop\DTO\LoopMap $map
   *   The computed loop extent.
   *
   * @return list<string>
   *   The node ids.
   */
  private function loopBodyNodes(LoopMap $map): array {
    $nodes = [];
    foreach ($map->loopIds() as $loopId) {
      foreach ($map->bodyOf($loopId) as $nodeId) {
        $nodes[$nodeId] = TRUE;
      }
    }
    $ids = array_map('strval', array_keys($nodes));
    sort($ids);
    return $ids;
  }

  /**
   * Every node reachable forward from a set of start nodes, starts included.
   *
   * Breadth-first with a visited set, so it terminates whatever the graph
   * shape: the forward graph is a DAG by construction (CMP-5), but the doctor
   * runs on stored workflows that have not been compiled and may still carry
   * the cycle the compiler would reject.
   *
   * @param list<string> $starts
   *   The nodes to walk from.
   * @param array<string, list<string>> $successors
   *   Forward-graph successor lists, keyed by source node id.
   *
   * @return array<string, true>
   *   The reachable set, as a lookup keyed by node id.
   */
  private static function reachableFrom(array $starts, array $successors): array {
    $seen = [];
    $queue = [];
    foreach ($starts as $start) {
      if (!isset($seen[$start])) {
        $seen[$start] = TRUE;
        $queue[] = $start;
      }
    }
    for ($cursor = 0; isset($queue[$cursor]); $cursor++) {
      foreach ($successors[$queue[$cursor]] ?? [] as $next) {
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
   * {@inheritdoc}
   */
  public function buildMutations(Finding $finding, string $remedyId, array $params, DiagnosticContext $context): array {
    // Informational findings only — none of them offers a remedy, so there is
    // nothing to rebuild.
    return [];
  }

}
