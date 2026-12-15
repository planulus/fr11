<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Utility;

use Drupal\flowdrop_workflow\Enum\InterfaceTurn;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * Reads a workflow interface's chat turn ports (`turn`) as a turn uses them.
 *
 * The validator refuses a bad `turn` at save (R15), but never at launch, so a
 * stored workflow can still carry one: an unknown value, a value on the wrong
 * side, a second input entry for the same value. A turn ignores each of them,
 * and reads the rest the way the validator would keep it: the first input
 * entry per value wins, every `reply` output counts.
 *
 * Deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Read a
 * workflow's chat binding through TurnBindingResolverInterface; this reads
 *   only the deprecated interface `turn`.
 *
 * Written as prose, not as a `@deprecated` tag, while the module itself
 * still reads `turn` at run time: the tag would make PHPStan flag every
 * internal use.
 *
 * @see https://www.drupal.org/project/flowdrop/issues/3592465
 *
 * @internal
 */
final class WorkflowTurnPorts {

  /**
   * Whether the interface declares at least one usable turn port.
   *
   * A workflow that declares none is "undeclared": a top-level turn on it
   * rides the deprecated fallback (removed in 3.0).
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   *
   * @return bool
   *   TRUE when an input or output entry carries a valid `turn`.
   */
  public static function declaresAny(WorkflowDefinitionInterface $workflow): bool {
    return self::inputs($workflow) !== [] || self::replies($workflow) !== [];
  }

  /**
   * Whether the interface declares a `message` input.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   *
   * @return bool
   *   TRUE when the turn's content has a port to go to.
   */
  public static function hasMessage(WorkflowDefinitionInterface $workflow): bool {
    return isset(self::inputs($workflow)[InterfaceTurn::Message->value]);
  }

  /**
   * The input entries a turn fills, keyed by their `turn` value.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   *
   * @return array<string, array{name: string, node_id: string, port: string, title?: string, description?: string, examples?: list<mixed>, required?: bool, turn?: string, meta?: array<string, mixed>}>
   *   The first valid input entry per input-side value, in vocabulary order
   *   of first appearance.
   */
  public static function inputs(WorkflowDefinitionInterface $workflow): array {
    $entries = [];
    foreach ($workflow->getInputPorts() as $entry) {
      $turn = self::turnOf($entry, 'input');
      if ($turn === NULL || isset($entries[$turn->value]) || !self::isBound($entry)) {
        continue;
      }
      $entries[$turn->value] = $entry;
    }
    return $entries;
  }

  /**
   * The output entries whose values become assistant rows (`turn: reply`).
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   *
   * @return list<array{name: string, node_id: string, port: string, turn?: string, meta?: array<string, mixed>}>
   *   The reply entries, in declaration order.
   */
  public static function replies(WorkflowDefinitionInterface $workflow): array {
    $entries = [];
    foreach ($workflow->getOutputPorts() as $entry) {
      if (self::turnOf($entry, 'output') === InterfaceTurn::Reply && self::isBound($entry)) {
        $entries[] = $entry;
      }
    }
    return $entries;
  }

  /**
   * The valid `turn` of an entry on one side, or NULL.
   *
   * @param array<string, mixed> $entry
   *   The stored exposure entry.
   * @param 'input'|'output' $side
   *   The side the entry is on.
   *
   * @return \Drupal\flowdrop_workflow\Enum\InterfaceTurn|null
   *   The value, or NULL when absent, unknown or on the wrong side.
   */
  private static function turnOf(array $entry, string $side): ?InterfaceTurn {
    $raw = $entry['turn'] ?? NULL;
    if (!is_string($raw)) {
      return NULL;
    }
    $turn = InterfaceTurn::tryFrom($raw);
    return $turn !== NULL && $turn->side() === $side ? $turn : NULL;
  }

  /**
   * Whether an entry names a node and a port.
   *
   * @param array<string, mixed> $entry
   *   The stored exposure entry.
   *
   * @return bool
   *   TRUE when both are non-empty strings.
   */
  private static function isBound(array $entry): bool {
    return is_string($entry['node_id'] ?? NULL) && $entry['node_id'] !== ''
      && is_string($entry['port'] ?? NULL) && $entry['port'] !== '';
  }

}
