<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Diagnostic\Mutation;

/**
 * Appends a complete, caller-supplied raw-shape edge.
 *
 * The caller supplies the edge's id and full raw stored shape; no shape
 * validation happens here. Idempotent: a no-op when an edge with the same id
 * already exists. Subject to the same node-removal cascade as any other
 * edge — an added edge whose source or target is a node removed in the same
 * {@see \Drupal\flowdrop_workflow\Service\WorkflowMutatorInterface::apply()}
 * call does not survive.
 *
 * @api
 */
final class AddEdge implements WorkflowMutationInterface {

  /**
   * Constructs an AddEdge mutation.
   *
   * @param array<string, mixed> $edge
   *   The complete raw-shape edge to append, including its `id`.
   */
  public function __construct(
    public readonly array $edge,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function summary(): string {
    $id = $this->edge['id'] ?? NULL;
    return sprintf('Add edge "%s".', is_scalar($id) ? (string) $id : '');
  }

}
