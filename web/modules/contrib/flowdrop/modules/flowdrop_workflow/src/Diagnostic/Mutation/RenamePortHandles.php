<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Diagnostic\Mutation;

/**
 * Renames one node port everywhere it is referenced, by side.
 *
 * `$from`/`$to` are BARE port names, never qualified handle strings.
 * `$side` selects which of the node's port directions is being renamed:
 * - `'output'` rewrites every edge whose `source` is this node and whose
 *   `sourceHandle`, parsed via
 *   {@see \Drupal\flowdrop\Utility\EdgePortClassifier::portName()}, names
 *   `$from` — rewritten to the canonical `"{nodeId}-output-{$to}"` handle —
 *   and every workflow output-exposure entry whose `node_id`/`port` point at
 *   it.
 * - `'input'` does the same against `target`/`targetHandle` and the input
 *   exposure map.
 *
 * Port names are not unique across directions, so the side is required —
 * an output named `result` and an input named `result` on the same node are
 * renamed independently, and only the matching side's edges/exposure are
 * touched.
 *
 * @api
 */
final class RenamePortHandles implements WorkflowMutationInterface {

  /**
   * Constructs a RenamePortHandles mutation.
   *
   * @param string $nodeId
   *   The id of the node whose port is renamed.
   * @param string $side
   *   The port direction: 'input' or 'output'.
   * @param string $from
   *   The current port name (bare, not a qualified handle).
   * @param string $to
   *   The new port name (bare, not a qualified handle).
   */
  public function __construct(
    public readonly string $nodeId,
    public readonly string $side,
    public readonly string $from,
    public readonly string $to,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function summary(): string {
    return sprintf('Rename node "%s" %s port "%s" to "%s".', $this->nodeId, $this->side, $this->from, $this->to);
  }

}
