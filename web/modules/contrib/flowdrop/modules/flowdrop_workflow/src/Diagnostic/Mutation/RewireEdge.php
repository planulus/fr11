<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Diagnostic\Mutation;

/**
 * Re-anchors a stored edge, by id, to a different source and/or target.
 *
 * Each of the four anchor fields is independently optional: NULL means
 * "leave this field as stored", not "clear it" — a partial rewire (e.g. only
 * `newTargetHandle`) touches nothing else on the edge. Matched by edge id,
 * with the same numeric-index fallback {@see RemoveEdge} uses for an
 * id-less, hand-edited edge.
 *
 * @api
 */
final class RewireEdge implements WorkflowMutationInterface {

  /**
   * Constructs a RewireEdge mutation.
   *
   * @param string $edgeId
   *   The id of the edge to re-anchor (or its numeric index, id-less).
   * @param string|null $newSource
   *   The new source node id, or NULL to leave the source unchanged.
   * @param string|null $newSourceHandle
   *   The new source handle, or NULL to leave it unchanged.
   * @param string|null $newTarget
   *   The new target node id, or NULL to leave the target unchanged.
   * @param string|null $newTargetHandle
   *   The new target handle, or NULL to leave it unchanged.
   */
  public function __construct(
    public readonly string $edgeId,
    public readonly ?string $newSource = NULL,
    public readonly ?string $newSourceHandle = NULL,
    public readonly ?string $newTarget = NULL,
    public readonly ?string $newTargetHandle = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function summary(): string {
    return sprintf('Re-anchor edge "%s".', $this->edgeId);
  }

}
