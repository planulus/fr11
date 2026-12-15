<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Utility;

use Drupal\flowdrop\Constants\ReservedName;

/**
 * Reads a node instance's dynamic (user-defined) port definitions.
 *
 * A dynamic port lives in the node's own `data.config.dynamicInputs` /
 * `dynamicOutputs`, never in its plugin's schema, so a check run against the
 * plugin alone cannot see it. This is the single reader of that shape for the
 * save-time exposure check and the schema snapshot, so the two cannot disagree
 * about whether a name is a port (DYN-6).
 *
 * Normalisation mirrors `DynamicPortTrait::normalizePortDefs()`: a
 * non-array wrapper is an empty list and non-array items are skipped.
 *
 * @internal
 */
final class DynamicPorts {

  private function __construct() {}

  /**
   * The config key holding a side's dynamic port definitions.
   *
   * @param string $side
   *   Either 'input' or 'output'.
   *
   * @return string
   *   The reserved config key.
   */
  public static function configKey(string $side): string {
    return $side === 'output' ? ReservedName::DYNAMIC_OUTPUTS : ReservedName::DYNAMIC_INPUTS;
  }

  /**
   * Whether a node type's config schema opts in to a side's dynamic ports.
   *
   * Opt-in is the node type's `configurable` flag (DYN-7): only then does the
   * reserved parameter reach the config schema, and only then can an instance
   * carry definitions that mean anything at runtime.
   *
   * @param array<mixed> $configSchema
   *   The node type's config schema.
   * @param string $side
   *   Either 'input' or 'output'.
   *
   * @return bool
   *   TRUE when the side's definitions are part of the config schema.
   */
  public static function optsIn(array $configSchema, string $side): bool {
    $properties = $configSchema['properties'] ?? NULL;
    return is_array($properties) && isset($properties[self::configKey($side)]);
  }

  /**
   * The instance's definition of a dynamic port, matched on its exact name.
   *
   * @param array<string, mixed> $node
   *   The workflow node.
   * @param string $side
   *   Either 'input' or 'output'.
   * @param string $port
   *   The port name.
   *
   * @return array<int|string, mixed>|null
   *   The first definition whose `name` is the string $port, or NULL.
   */
  public static function definition(array $node, string $side, string $port): ?array {
    if ($port === '') {
      return NULL;
    }
    $data = $node['data'] ?? NULL;
    $config = is_array($data) ? ($data['config'] ?? NULL) : NULL;
    $defs = is_array($config) ? ($config[self::configKey($side)] ?? NULL) : NULL;
    if (!is_array($defs)) {
      return NULL;
    }
    foreach ($defs as $def) {
      if (is_array($def) && ($def['name'] ?? NULL) === $port) {
        return $def;
      }
    }
    return NULL;
  }

  /**
   * The schema fragment a dynamic port definition stands for.
   *
   * A lane (`x-data-type`, `mixed` when the definition names none) plus
   * title and description. Deliberately no JSON `type`: a dynamic port is
   * unconstrained beyond its lane.
   *
   * @param array<int|string, mixed> $def
   *   The port definition.
   *
   * @return array<string, string>
   *   The fragment.
   */
  public static function schemaFragment(array $def): array {
    $lane = $def['dataType'] ?? NULL;
    $fragment = ['x-data-type' => is_string($lane) && $lane !== '' ? $lane : 'mixed'];
    $label = $def['label'] ?? NULL;
    if (is_string($label) && $label !== '') {
      $fragment['title'] = $label;
    }
    $description = $def['description'] ?? NULL;
    if (is_string($description) && $description !== '') {
      $fragment['description'] = $description;
    }
    return $fragment;
  }

}
