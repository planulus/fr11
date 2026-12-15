<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\DTO;

use Drupal\flowdrop_workflow\Diagnostic\Mutation\AddExposureEntry;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\SetExposureTurn;

/**
 * What a workflow's chat nodes say its interface should declare as turns.
 *
 * Produced by {@see \Drupal\flowdrop_workflow\Service\TurnPortDeriver}: the
 * exposure edits that would declare the turn ports of every `chat_input` and
 * `chat_output` node, grouped by the node they come from, plus the reasons
 * applying them would change how the workflow behaves today. Applying is the
 * caller's choice — the upgrade hook skips a derivation with problems, the
 * doctor offers it to the author either way.
 *
 * @internal
 */
final class TurnPortDerivation {

  /**
   * Constructs a TurnPortDerivation.
   *
   * @param array<string, list<\Drupal\flowdrop_workflow\Diagnostic\Mutation\AddExposureEntry|\Drupal\flowdrop_workflow\Diagnostic\Mutation\SetExposureTurn>> $mutationsByNode
   *   Chat node id => the exposure edits that declare its turn ports, in
   *   node order.
   * @param list<string> $problems
   *   Why applying the edits would change today's behaviour (empty when it
   *   would not). Each is one sentence naming the node and what to do.
   */
  public function __construct(
    public readonly array $mutationsByNode,
    public readonly array $problems,
  ) {}

  /**
   * Whether there is nothing to declare.
   *
   * @return bool
   *   TRUE when every chat node's ports are already declared.
   */
  public function isEmpty(): bool {
    return $this->mutationsByNode === [];
  }

  /**
   * Every edit, in node order.
   *
   * @return list<\Drupal\flowdrop_workflow\Diagnostic\Mutation\AddExposureEntry|\Drupal\flowdrop_workflow\Diagnostic\Mutation\SetExposureTurn>
   *   The edits.
   */
  public function mutations(): array {
    $all = [];
    foreach ($this->mutationsByNode as $mutations) {
      foreach ($mutations as $mutation) {
        $all[] = $mutation;
      }
    }
    return $all;
  }

  /**
   * One line naming what the edits declare, e.g. "message, history, reply".
   *
   * @param string|null $nodeId
   *   Limit to one node's edits, or NULL for all.
   *
   * @return string
   *   The exposed names, each with its turn when it gets one.
   */
  public function summary(?string $nodeId = NULL): string {
    $mutations = $nodeId === NULL ? $this->mutations() : ($this->mutationsByNode[$nodeId] ?? []);
    $parts = [];
    foreach ($mutations as $mutation) {
      if ($mutation instanceof AddExposureEntry) {
        $turn = $mutation->entry['turn'] ?? NULL;
        $parts[] = $turn === NULL
          ? sprintf('%s %s', $mutation->side, $mutation->entry['name'])
          : sprintf('%s %s (%s)', $mutation->side, $mutation->entry['name'], $turn);
      }
      elseif ($mutation instanceof SetExposureTurn) {
        $parts[] = sprintf('%s %s (%s)', $mutation->side, $mutation->name, $mutation->turn);
      }
    }
    return implode(', ', $parts);
  }

}
