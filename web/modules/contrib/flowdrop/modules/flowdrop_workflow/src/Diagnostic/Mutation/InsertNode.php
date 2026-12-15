<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Diagnostic\Mutation;

/**
 * Appends a complete, caller-supplied raw-shape node.
 *
 * The caller supplies the node's id (deterministic, so a re-run is
 * detectable) along with its full raw stored shape — this mutation does no
 * shape validation, mirroring the rest of the mutator. Idempotent: a no-op
 * when a node with the same id already exists, so replaying the same
 * mutation list against an already-migrated workflow is safe.
 *
 * @api
 */
final class InsertNode implements WorkflowMutationInterface {

  /**
   * Constructs an InsertNode mutation.
   *
   * @param array<string, mixed> $node
   *   The complete raw-shape node to append, including its `id`.
   */
  public function __construct(
    public readonly array $node,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function summary(): string {
    $id = $this->node['id'] ?? NULL;
    return sprintf('Insert node "%s".', is_scalar($id) ? (string) $id : '');
  }

}
