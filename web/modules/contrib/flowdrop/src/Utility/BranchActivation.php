<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Utility;

use Drupal\flowdrop\Constants\ReservedName;

/**
 * Decides whether a branch-port edge is on an active branch.
 *
 * A gateway declares which of its branches fired by emitting
 * `active_branches` in its output — a list of branch names. An edge leaving
 * a branch port should be followed only when that port's branch is among
 * them. A bare string is read as the one-branch spelling; see parse().
 *
 * This is the pure rule, deliberately free of scheduling state so both
 * orchestrators can share one definition of "active branch":
 * - the pipeline job loop (JobGenerationService) layers its own staleness
 *   check on top, because a completed source job may belong to a previous
 *   loop iteration;
 * - the stategraph orchestrator applies it to the output of the node it just
 *   executed, where staleness cannot arise.
 *
 * Two cases deliberately return TRUE, and both matter:
 *
 * 1. A source that emits no `active_branches` declares no branches at all.
 *    Its named output ports are ordinary values, not branches, and must not
 *    be gated.
 * 2. A port absent from the source's configured `branches` is a value carrier,
 *    not a branch. Dual-mode nodes have both — Confirmation declares a
 *    `confirmed` output and configures true/false branches — and without this
 *    check the `active_branches` emission poisons the node's own data edges
 *    (branch "confirmed" is not in ["true"], so everything downstream of the
 *    value port would be skipped).
 *
 * @internal
 *   The routing rule, not a supported extension point. Every caller is an
 *   orchestrator inside this package; the shape of the reserved
 *   `active_branches` output it reads is free to change with the engine.
 */
final class BranchActivation {

  /**
   * Whether a branch port is active for a source node's output.
   *
   * @param string $branchName
   *   The source port name the edge leaves from, or '' when the edge does not
   *   leave a named port.
   * @param array<string, mixed> $sourceOutput
   *   The source node's output data.
   * @param list<string>|null $declaredBranches
   *   The source node's configured branch names — the exact set of its branch
   *   ports. NULL when the source declares no `branches` config, which falls
   *   back to inspecting the payload.
   *
   * @return bool
   *   FALSE only when the source declares branches and this port is not one
   *   of the active ones.
   */
  public static function isActive(
    string $branchName,
    array $sourceOutput,
    ?array $declaredBranches = NULL,
  ): bool {
    if ($branchName === '') {
      return TRUE;
    }

    if (!self::declaresBranches($sourceOutput)) {
      return TRUE;
    }

    if (self::isValuePort($branchName, $sourceOutput, $declaredBranches)) {
      return TRUE;
    }

    return in_array(
      trim(strtolower($branchName)),
      self::parse($sourceOutput[ReservedName::ACTIVE_BRANCHES] ?? NULL),
      TRUE,
    );
  }

  /**
   * Whether a named source port carries a value rather than a branch.
   *
   * The gateway's configured `branches` are the authority, because they are
   * exactly the set of its branch ports — the editor draws one port per
   * configured branch name, and every other output port carries a value. A
   * port absent from that set is therefore a value port. Compared
   * case-insensitively, matching how branch membership is compared, so a
   * workflow stored before gateways emitted their configured casing still
   * resolves.
   *
   * When the source declares no `branches` at all there is no authority — a
   * third-party gateway may emit `active_branches` without configuring
   * branches — and the fallback is the payload: a port whose name is a key in
   * the output is taken for a value port. That is the historical heuristic,
   * and it is wrong in both directions: it cannot see a configured branch the
   * run did not emit a key for, and it misreads a branch that happens to
   * share a name with an emitted key. It survives only for sources that
   * declare nothing better.
   *
   * @param string $branchName
   *   The source port name.
   * @param array<string, mixed> $sourceOutput
   *   The source node's output data.
   * @param list<string>|null $declaredBranches
   *   Configured branch names, or NULL when the source declares none.
   *
   * @return bool
   *   TRUE when the port carries a value.
   */
  private static function isValuePort(
    string $branchName,
    array $sourceOutput,
    ?array $declaredBranches,
  ): bool {
    if ($declaredBranches === NULL) {
      return array_key_exists($branchName, $sourceOutput);
    }

    foreach ($declaredBranches as $declaredBranch) {
      if (strcasecmp($declaredBranch, $branchName) === 0) {
        return FALSE;
      }
    }

    return TRUE;
  }

  /**
   * Whether a source node declares branch semantics at all.
   *
   * @param array<string, mixed> $sourceOutput
   *   The source node's output data.
   *
   * @return bool
   *   TRUE when the output carries a non-empty `active_branches` value.
   */
  public static function declaresBranches(array $sourceOutput): bool {
    return self::parse($sourceOutput[ReservedName::ACTIVE_BRANCHES] ?? NULL) !== [];
  }

  /**
   * Normalises an `active_branches` value into a comparable list.
   *
   * A list of branch names is the shape every in-tree gateway emits. A bare
   * string is accepted as the one-branch spelling, because that is what
   * gateways emitted before and what a third-party processor may still
   * write.
   *
   * A string is ONE name, taken verbatim. It used to be split on commas, on
   * the theory that a gateway might name several branches at once; nothing
   * ever wrote that, and the split actively corrupts the legitimate case —
   * a SwitchGateway branch named "a, b" is a single port, and splitting it
   * produced two names matching no port at all. Several branches now travel
   * as several list entries, which cannot be ambiguous.
   *
   * @param mixed $activeBranches
   *   The raw value: a list of branch names, or a single name as a string.
   *   Non-string entries are dropped rather than coerced — a branch name is
   *   a port name, and anything else is not one.
   *
   * @return list<string>
   *   Lower-cased, trimmed, non-empty branch names.
   */
  public static function parse(mixed $activeBranches): array {
    if (is_string($activeBranches)) {
      $activeBranches = [$activeBranches];
    }
    if (!is_array($activeBranches)) {
      return [];
    }

    $names = [];
    foreach ($activeBranches as $name) {
      if (!is_string($name)) {
        continue;
      }
      $name = trim(strtolower($name));
      if ($name !== '') {
        $names[] = $name;
      }
    }

    return $names;
  }

}
