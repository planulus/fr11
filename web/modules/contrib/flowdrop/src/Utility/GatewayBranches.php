<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Utility;

/**
 * Reads a gateway's configured branch definitions.
 *
 * A gateway's branches are instance config (the reserved `branches` parameter,
 * shaped `[{name, value}, …]`), and the editor draws one output port per
 * branch NAME. A gateway must therefore emit the configured name in
 * `active_branches`, because that name is what the edge's source handle
 * carries — anything else is compared against a port that does not exist.
 *
 * Three gateways used to emit a hardcoded literal instead: BooleanGateway and
 * IfElse emitted "true"/"false" against configured names "True"/"False", and
 * AorB emitted the configured VALUES "a"/"b" against names "A"/"B". All three
 * survived only because branch membership is matched case-insensitively, and
 * all three broke the moment a sitebuilder renamed a branch — the emitted
 * literal then matched no port, every branch was gated off, and the workflow
 * stalled downstream of the gateway with no error.
 *
 * Emitting the configured name fixed the common case; the literal survived as
 * a fallback for a NON-match, where it kept exactly the same failure mode for
 * a gateway whose branch VALUES answer no outcome (`Yes`/`yes`, `No`/`no`).
 * BR-4 says a gateway must not emit a name no port carries, so the fallback is
 * now scoped to its one legitimate use — a node with no configured branches at
 * all, whose declared default ports are the ones the literal names. Configured
 * branches that match nothing yield NULL, and the gateway fails.
 *
 * @internal
 *   Engine-internal shape handling for the reserved `branches` parameter.
 */
final class GatewayBranches {

  /**
   * Normalises a raw `branches` config value into usable definitions.
   *
   * Tolerant by design: the value arrives from stored node config, so entries
   * without a usable name are skipped rather than fatal.
   *
   * @param mixed $branches
   *   The raw `branches` parameter value.
   *
   * @return list<array{name: string, value: mixed}>
   *   The branch definitions, in configured order.
   */
  public static function normalize(mixed $branches): array {
    if (!is_array($branches)) {
      return [];
    }

    $definitions = [];
    foreach ($branches as $branch) {
      if (!is_array($branch)) {
        continue;
      }
      $name = $branch['name'] ?? NULL;
      if (!is_string($name) || $name === '') {
        continue;
      }
      $definitions[] = ['name' => $name, 'value' => $branch['value'] ?? NULL];
    }

    return $definitions;
  }

  /**
   * The configured branch names, which are the gateway's output port names.
   *
   * @param mixed $branches
   *   The raw `branches` parameter value.
   *
   * @return list<string>
   *   The branch names, in configured order.
   */
  public static function names(mixed $branches): array {
    return array_map(
      static fn(array $branch): string => $branch['name'],
      self::normalize($branches),
    );
  }

  /**
   * The configured name of the branch a given outcome selects.
   *
   * Three outcomes, and the difference between the last two is BR-4:
   * - A node with NO configured branches has no branch authority to consult,
   *   and its declared default ports are the ones the historical literal
   *   names. That literal is returned, and it does name a real port.
   * - A node WITH configured branches, one of which matches, gets that
   *   branch's name.
   * - A node with configured branches, none of which matches, gets NULL.
   *   Returning the literal there was the defect: it named a port the node
   *   does not carry, so every outgoing edge was gated off and the run
   *   stalled downstream with nothing said. The caller must fail instead.
   *
   * @param mixed $outcome
   *   The value the gateway resolved to, compared against each branch's
   *   configured `value`.
   * @param mixed $branches
   *   The raw `branches` parameter value.
   * @param string $fallback
   *   Name to emit when the node carries no branch config at all, so an
   *   unconfigured gateway keeps its historical literal.
   *
   * @return string|null
   *   The matching branch name, the fallback where nothing is configured, or
   *   NULL where configured branches exist and none of them matches.
   */
  public static function nameForOutcome(mixed $outcome, mixed $branches, string $fallback): ?string {
    $definitions = self::normalize($branches);
    if ($definitions === []) {
      return $fallback;
    }

    foreach ($definitions as $branch) {
      if (self::valuesMatch($outcome, $branch['value'])) {
        return $branch['name'];
      }
    }

    return NULL;
  }

  /**
   * The message a gateway fails with when nothing matched.
   *
   * Shared so the three gateways refuse in the same words, and so the
   * message carries what an author needs to fix it: the outcome that found
   * no home, and the branches that were on offer.
   *
   * @param mixed $outcome
   *   The unmatched outcome.
   * @param mixed $branches
   *   The raw `branches` parameter value.
   *
   * @return string
   *   The failure message.
   */
  public static function unmatchedOutcomeMessage(mixed $outcome, mixed $branches): string {
    $names = self::names($branches);

    return sprintf(
      'No configured branch matches the outcome %s. Configured branches: %s.',
      self::describe($outcome),
      $names === [] ? '(none)' : implode(', ', $names),
    );
  }

  /**
   * Renders an outcome for the failure message.
   *
   * @param mixed $outcome
   *   The outcome.
   *
   * @return string
   *   A short readable rendering.
   */
  private static function describe(mixed $outcome): string {
    if (is_bool($outcome)) {
      return $outcome ? 'true' : 'false';
    }
    if (is_string($outcome)) {
      return '"' . $outcome . '"';
    }
    if (is_scalar($outcome)) {
      return (string) $outcome;
    }

    return get_debug_type($outcome);
  }

  /**
   * Compares an outcome against a configured branch value.
   *
   * Deliberately type-aware rather than loose: PHP's `==` treats every
   * non-empty string as equal to TRUE, so a boolean gateway resolving TRUE
   * would match a branch configured with value "a".
   *
   * @param mixed $outcome
   *   The resolved outcome.
   * @param mixed $configured
   *   The branch's configured value.
   *
   * @return bool
   *   TRUE when the outcome selects this branch.
   */
  private static function valuesMatch(mixed $outcome, mixed $configured): bool {
    if (is_bool($outcome)) {
      // Only a branch that genuinely carries a boolean can answer a boolean
      // outcome. Casting the configured value instead would make TRUE match a
      // branch configured with "a", since (bool) "a" is TRUE.
      $configuredBool = self::asBool($configured);
      return $configuredBool !== NULL && $configuredBool === $outcome;
    }

    if (is_string($outcome) && is_string($configured)) {
      return strcasecmp($outcome, $configured) === 0;
    }

    return $outcome === $configured;
  }

  /**
   * Reads a configured branch value as a boolean, if it is one.
   *
   * Config reaches us from YAML (real booleans) and from stored JSON node
   * config (often the strings "true"/"false", or 1/0), so all three spellings
   * count. Anything else is not a boolean branch.
   *
   * @param mixed $configured
   *   The branch's configured value.
   *
   * @return bool|null
   *   The boolean it denotes, or NULL when it denotes none.
   */
  private static function asBool(mixed $configured): ?bool {
    if (is_bool($configured)) {
      return $configured;
    }

    if (is_int($configured) && ($configured === 0 || $configured === 1)) {
      return $configured === 1;
    }

    if (is_string($configured)) {
      return match (strtolower($configured)) {
        'true', '1' => TRUE,
        'false', '0' => FALSE,
        default => NULL,
      };
    }

    return NULL;
  }

}
