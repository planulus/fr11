<?php

declare(strict_types=1);

namespace Drupal\flowdrop_chat\Turn;

/**
 * The server tools available to a chat turn.
 *
 * @internal
 */
interface ServerToolRegistryInterface {

  /**
   * The registered tools as catalogue records, origin `server`.
   *
   * @return array<int, array{name: string, description: string, input_schema: array<string, mixed>, readOnly: bool, origin: string}>
   *   The tools.
   */
  public function getCatalogue(): array;

  /**
   * The tool with this name, or NULL.
   */
  public function get(string $name): ?ServerToolInterface;

}
