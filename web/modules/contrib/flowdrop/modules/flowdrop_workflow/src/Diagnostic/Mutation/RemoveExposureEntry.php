<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Diagnostic\Mutation;

/**
 * Removes a workflow-level exposure entry by its side and exposed name.
 *
 * Deletes the `{name, node_id, port}` entry from the workflow's `input_ports`
 * or `output_ports` map. Exposed names are unique per side (R4), so the pair
 * identifies exactly one entry. The node and its ports are untouched — only
 * the workflow's public manifest shrinks.
 *
 * @api
 */
final class RemoveExposureEntry implements WorkflowMutationInterface {

  /**
   * Constructs a RemoveExposureEntry mutation.
   *
   * @param string $side
   *   The exposure side: 'input' or 'output'.
   * @param string $name
   *   The exposed name of the entry to remove.
   */
  public function __construct(
    public readonly string $side,
    public readonly string $name,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function summary(): string {
    return sprintf('Remove the workflow %s exposure "%s".', $this->side, $this->name);
  }

}
