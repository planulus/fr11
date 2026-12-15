<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Diagnostic\Mutation;

/**
 * Appends an entry to the workflow's input or output exposure map.
 *
 * Idempotent by exposed name: a no-op when the side already has an entry of
 * that name (names are unique per side, R4.b), so a remedy applied twice, or
 * an update hook re-run, never duplicates an entry.
 *
 * @api
 */
final class AddExposureEntry implements WorkflowMutationInterface {

  /**
   * Constructs an AddExposureEntry mutation.
   *
   * @param string $side
   *   The exposure side: 'input' or 'output'.
   * @param array{name: string, node_id: string, port: string, turn?: string, meta?: array<string, mixed>} $entry
   *   The entry to append, in the stored exposure-entry shape.
   */
  public function __construct(
    public readonly string $side,
    public readonly array $entry,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function summary(): string {
    $turn = $this->entry['turn'] ?? NULL;
    return $turn !== NULL
      ? sprintf('Expose port "%s" of node "%s" as workflow %s "%s" (chat turn "%s").', $this->entry['port'], $this->entry['node_id'], $this->side, $this->entry['name'], $turn)
      : sprintf('Expose port "%s" of node "%s" as workflow %s "%s".', $this->entry['port'], $this->entry['node_id'], $this->side, $this->entry['name']);
  }

}
