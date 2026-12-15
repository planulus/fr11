<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Diagnostic\Mutation;

/**
 * Sets the chat-turn annotation of an existing exposure entry.
 *
 * Matched by side and exposed name (the {@see RemoveExposureEntry}
 * identifier). Writes `turn`, and adds each `meta` key the entry does not
 * already state — an author's own `meta` value always wins. A no-op when no
 * entry of that name exists.
 *
 * Deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. `turn` on
 *   the workflow interface is deprecated; bind the chat in the workflow's
 *   Playground settings instead.
 *
 * Written as prose, not as a `@deprecated` tag, while the module itself
 * still reads `turn` at run time: the tag would make PHPStan flag every
 * internal use.
 *
 * @see https://www.drupal.org/project/flowdrop/issues/3592465
 *
 * @api
 */
final class SetExposureTurn implements WorkflowMutationInterface {

  /**
   * Constructs a SetExposureTurn mutation.
   *
   * @param string $side
   *   The exposure side: 'input' or 'output'.
   * @param string $name
   *   The exposed name of the entry to annotate.
   * @param string $turn
   *   The chat-turn value to write.
   * @param array<string, mixed> $meta
   *   Keys of `meta` to add when the entry does not already have them.
   */
  public function __construct(
    public readonly string $side,
    public readonly string $name,
    public readonly string $turn,
    public readonly array $meta = [],
  ) {}

  /**
   * {@inheritdoc}
   */
  public function summary(): string {
    return sprintf('Mark the workflow %s "%s" as chat turn "%s".', $this->side, $this->name, $this->turn);
  }

}
