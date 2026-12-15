<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Constants;

/**
 * The kinds of edge a workflow graph can contain.
 *
 * One bag for the five type strings, so the compiler
 * (\Drupal\flowdrop_runtime\DTO\Compiler\DependencyEdge), job generation
 * (flowdrop_pipeline) and the loop-extent computation
 * (\Drupal\flowdrop\Utility\LoopExtent) all name the same values. The strings
 * are persisted in workflow edge `data.edgeType` and in compiled-graph
 * payloads, so they are a stored contract — add types, never rename these.
 *
 * The classification *rule* that maps an edge to one of these lives on
 * {@see \Drupal\flowdrop\Utility\EdgePortClassifier::edgeType()}.
 *
 * @api
 */
final class EdgeType {

  public const DATA = 'data';
  public const TRIGGER = 'trigger';
  public const TOOL_AVAILABILITY = 'tool_availability';
  public const LOOPBACK = 'loopback';
  public const AGENT_RESULT = 'agent_result';

  private function __construct() {}

  /**
   * Every type string the engine understands.
   *
   * @return list<string>
   *   The five type strings.
   */
  public static function all(): array {
    return [
      self::DATA,
      self::TRIGGER,
      self::TOOL_AVAILABILITY,
      self::LOOPBACK,
      self::AGENT_RESULT,
    ];
  }

  /**
   * Whether a string names a type the engine understands.
   *
   * The guard for a stored `data.edgeType`, which is author- and API-writable
   * and therefore arbitrary. An unrecognised value must not be carried through
   * as a type of its own: nothing matches it, so it is neither excluded from
   * execution nor classified, and it silently becomes an ordering edge.
   *
   * @param string $edgeType
   *   The candidate type string.
   *
   * @return bool
   *   TRUE when the string is one of the known types.
   */
  public static function isKnown(string $edgeType): bool {
    return in_array($edgeType, self::all(), TRUE);
  }

  /**
   * Whether an edge of this type is excluded from the execution graph.
   *
   * Tool, loopback and agent-result edges express availability or re-entry,
   * not "run after". They are dropped from cycle detection (CMP-5), from
   * dependency gating (DATA-5), and from the forward graph the loop-extent
   * computation walks.
   *
   * The complement of this predicate is what makes the forward graph a DAG:
   * every cycle CMP-5 tolerates is drawn from one of these three types.
   *
   * @param string $edgeType
   *   The edge type string.
   *
   * @return bool
   *   TRUE when edges of this type carry no execution ordering.
   */
  public static function isExcludedFromExecution(string $edgeType): bool {
    return in_array($edgeType, [
      self::TOOL_AVAILABILITY,
      self::LOOPBACK,
      self::AGENT_RESULT,
    ], TRUE);
  }

}
