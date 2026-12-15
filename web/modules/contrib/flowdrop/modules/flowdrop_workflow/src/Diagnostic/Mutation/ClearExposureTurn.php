<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Diagnostic\Mutation;

/**
 * Removes the chat-turn annotation of an existing exposure entry.
 *
 * Matched by side and exposed name. Removes `turn`, and the listed `meta`
 * keys the annotation owned (a `history` entry's `limit`); the rest of
 * `meta` is the author's and stays, and an emptied `meta` is dropped. A no-op
 * when no entry of that name exists or it carries no `turn`.
 *
 * Goes with `turn` itself in flowdrop:3.0.0 (#3592465).
 *
 * @internal
 */
final class ClearExposureTurn implements WorkflowMutationInterface {

  /**
   * Constructs a ClearExposureTurn mutation.
   *
   * @param string $side
   *   The exposure side: 'input' or 'output'.
   * @param string $name
   *   The exposed name of the entry.
   * @param list<string> $metaKeys
   *   The `meta` keys to remove with the turn.
   */
  public function __construct(
    public readonly string $side,
    public readonly string $name,
    public readonly array $metaKeys = [],
  ) {}

  /**
   * {@inheritdoc}
   */
  public function summary(): string {
    return sprintf('Remove the chat turn from the workflow %s "%s".', $this->side, $this->name);
  }

}
