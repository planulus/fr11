<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Diagnostic\Mutation;

/**
 * Re-anchors a workflow-level exposure entry to a different node and/or port.
 *
 * Matched by side and exposed name — the {@see RemoveExposureEntry}
 * identifier — leaving the exposed name itself untouched, only its target
 * `node_id`/`port`. Each of `newNodeId`/`newPort` is independently optional:
 * NULL means "leave this field as stored". A no-op when no entry on the
 * given side has the given name.
 *
 * @api
 */
final class RewriteExposureEntry implements WorkflowMutationInterface {

  /**
   * Constructs a RewriteExposureEntry mutation.
   *
   * @param string $side
   *   The exposure side: 'input' or 'output'.
   * @param string $name
   *   The exposed name of the entry to rewrite.
   * @param string|null $newNodeId
   *   The new target node id, or NULL to leave it unchanged.
   * @param string|null $newPort
   *   The new target port, or NULL to leave it unchanged.
   */
  public function __construct(
    public readonly string $side,
    public readonly string $name,
    public readonly ?string $newNodeId = NULL,
    public readonly ?string $newPort = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function summary(): string {
    return sprintf('Rewrite the workflow %s exposure "%s".', $this->side, $this->name);
  }

}
