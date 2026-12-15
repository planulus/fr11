<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Service\Runtime;

use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\Utility\PortExposure;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyEdge;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph;

/**
 * Decides which parameters a tool-exposed node leaves open for an LLM to fill.
 *
 * A param is *fillable* when it is a connectable input, the workflow author
 * has left it **exposed**, AND no data edge already feeds it. A not-exposed
 * param is neither shown to the model (projected out of the tool schema) nor
 * allowed to be overridden at call time (filtered out of the model's args),
 * so the author's configured value always wins. A **connected** param — one
 * with an incoming data edge — is likewise withheld from the model: the wire
 * supplies it deterministically from run state ({@see ScopedToolInvoker}), so
 * it would be wrong to also advertise it as the model's to fill. This lets an
 * author wire ground-truth context (e.g. a brand-state node) into a tool the
 * model must not author, WITHOUT hiding the port on the canvas (it stays
 * exposed and wireable — only its model-facing role is dropped).
 *
 * Exposure is the v2 semantic, read through {@see PortExposure::isExposed()}:
 * a port's instance `config.ports` override, else the node type's config
 * `exposed_by_default` (an absent key means exposed). Exposure is
 * config-only — the plugin schema's `x-exposed-by-default` is a form-time
 * suggestion and is never read here. This **decouples pinning from value
 * presence** — the author can pin a param to empty, or expose a param while
 * giving it a default the model may override — which keying off
 * `array_key_exists()` (the superseded "rule A") could not express. The same
 * fillable set drives both projection (ToolCollectionFactory) and enforcement
 * (ScopedToolInvoker) so the schema the model sees and the args it may
 * influence never diverge.
 *
 * @internal
 */
final class ToolParameterScope {

  /**
   * Computes the fillable parameter names for a tool-exposed node.
   *
   * @param array<string, array<string, mixed>> $parameters
   *   The node type's parameter config map (name => flags), as returned by
   *   \Drupal\flowdrop_node_type\FlowDropNodeTypeInterface::getParameters().
   * @param array<string, mixed> $config
   *   The node instance's author-set configuration. The reserved `ports` key
   *   ({@see ReservedName::PORTS}) carries any per-port exposure overrides.
   * @param list<string> $connectedInputs
   *   Input port names already fed by a data edge (from
   *   {@see self::connectedInputNames()}). These are supplied deterministically
   *   from run state, so they are withheld from the model even when otherwise
   *   fillable. Defaults to none — with no wired inputs the result is identical
   *   to the pre-connection behaviour.
   *
   * @return list<string>
   *   The names of connectable, exposed, non-connected parameters, in
   *   declaration order.
   */
  public static function fillableNames(array $parameters, array $config, array $connectedInputs = []): array {
    $configPorts = is_array($config[ReservedName::PORTS] ?? NULL) ? self::stringKeyed($config[ReservedName::PORTS]) : [];
    $connected = array_flip($connectedInputs);

    $fillable = [];
    foreach ($parameters as $name => $flags) {
      $name = (string) $name;
      // Internal/system params (e.g. __iterator__) are never model-facing.
      if (str_starts_with($name, '__')) {
        continue;
      }
      // A data edge already feeds this port: the graph supplies it, not the
      // model. Withhold it (dropped from the schema and stripped from args)
      // regardless of exposure — a connected port stays exposed and wireable
      // on the canvas; only its model-facing role is dropped.
      if (isset($connected[$name])) {
        continue;
      }
      $connectable = is_array($flags) && !empty($flags['connectable']);
      // Exposure is config-only: the node type's `exposed_by_default` (an
      // absent key means exposed), overridden per instance by config.ports.
      // The plugin schema's `x-exposed-by-default` is a form-time
      // suggestion, never read here.
      $exposedByDefault = (bool) (is_array($flags) ? ($flags['exposed_by_default'] ?? TRUE) : TRUE);
      $exposed = PortExposure::isExposed($configPorts, ReservedName::PORT_INPUT, $name, $exposedByDefault);
      if ($connectable && $exposed) {
        $fillable[] = $name;
      }
    }
    return $fillable;
  }

  /**
   * The input port names of a node that a data edge already feeds.
   *
   * A tool invocation bypasses graph scheduling — its args come from the model,
   * not from resolved edges — so a data edge drawn into a tool node's input
   * port would otherwise be silently ignored. This lists those wired target
   * ports so both the schema projection (ToolCollectionFactory) and the
   * enforcement + injection boundary ({@see ScopedToolInvoker}) can treat them
   * as graph-supplied rather than model-supplied, from the one shared
   * definition.
   *
   * @param \Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph $graph
   *   The dependency graph (carries all edges, including tool-node inputs).
   * @param string $nodeId
   *   The tool node whose incoming data edges to read.
   *
   * @return list<string>
   *   The distinct target input-port names fed by a data edge.
   */
  public static function connectedInputNames(DependencyGraph $graph, string $nodeId): array {
    $names = [];
    foreach ($graph->getParents($nodeId, DependencyEdge::TYPE_DATA) as $parent) {
      $target = (string) ($parent['targetPortName'] ?? '');
      if ($target !== '') {
        $names[$target] = TRUE;
      }
    }
    return array_keys($names);
  }

  /**
   * Projects a parameter JSON schema down to the fillable subset.
   *
   * @param array<string, mixed> $schema
   *   A processor's getParameterSchema() (object schema with `properties` and
   *   optional `required`).
   * @param list<string> $fillable
   *   Fillable parameter names from ::fillableNames().
   *
   * @return array<string, mixed>
   *   The schema with `properties` and `required` restricted to $fillable.
   */
  public static function projectSchema(array $schema, array $fillable): array {
    $allowed = array_flip($fillable);
    if (isset($schema['properties']) && is_array($schema['properties'])) {
      $schema['properties'] = array_intersect_key($schema['properties'], $allowed);
    }
    if (isset($schema['required']) && is_array($schema['required'])) {
      $schema['required'] = array_values(array_filter(
        $schema['required'],
        static fn ($name): bool => is_scalar($name) && isset($allowed[(string) $name]),
      ));
    }
    return $schema;
  }

  /**
   * Normalizes a projected schema into provider-safe standard JSON Schema.
   *
   * FlowDrop's parameter schemas use a relaxed internal dialect that providers
   * (Anthropic, OpenAI, …) reject or silently ignore when the schema is handed
   * over as a tool's `input_schema`. This rewrites the two divergences that
   * actually reach a model when an arbitrary node is exposed as a tool:
   *
   * - **Per-property `required` booleans.** A property carrying
   *   `'required' => TRUE` is the property-input dialect; standard JSON Schema
   *   expresses required-ness as a `required` array on the enclosing object.
   *   The boolean is lifted into (and merged with) the object's `required`
   *   array, then removed from the property. A consumer no longer needs to
   *   strip it client-side.
   * - **Non-standard `type` values.** `'mixed'` / `'any'` are not JSON Schema
   *   types; omitting `type` is the valid "any type" form, so they are dropped.
   *
   * Nested object `properties` and array `items` are normalized recursively so
   * structured params are covered too. All other keys are passed through
   * untouched.
   *
   * @param array<string, mixed> $schema
   *   A (typically already projected) parameter schema.
   *
   * @return array<string, mixed>
   *   The schema normalized to standard JSON Schema.
   */
  public static function normalizeForModel(array $schema): array {
    // Drop non-standard scalar type declarations ("any type" == no `type`).
    if (isset($schema['type']) && is_string($schema['type'])
      && in_array(strtolower($schema['type']), ['mixed', 'any'], TRUE)) {
      unset($schema['type']);
    }

    if (isset($schema['properties']) && is_array($schema['properties'])) {
      $lifted = [];
      foreach ($schema['properties'] as $name => $property) {
        if (!is_array($property)) {
          continue;
        }
        // Lift a per-property `required: true` into the object's required list.
        if (array_key_exists('required', $property)) {
          if (!empty($property['required'])) {
            $lifted[] = (string) $name;
          }
          unset($property['required']);
        }
        $schema['properties'][$name] = self::normalizeForModel(self::stringKeyed($property));
      }

      if ($lifted !== []) {
        $existing = (isset($schema['required']) && is_array($schema['required']))
          ? array_map(static fn ($name): string => is_scalar($name) ? (string) $name : '', $schema['required'])
          : [];
        $schema['required'] = array_values(array_unique([...$existing, ...$lifted]));
      }
    }

    // Normalize the element schema of an array property.
    if (isset($schema['items']) && is_array($schema['items'])) {
      $schema['items'] = self::normalizeForModel(self::stringKeyed($schema['items']));
    }

    return $schema;
  }

  /**
   * Drops any pinned args, keeping only the model's fillable values.
   *
   * @param array<string, mixed> $args
   *   The model-supplied tool-call arguments.
   * @param list<string> $fillable
   *   Fillable parameter names from ::fillableNames().
   *
   * @return array<string, mixed>
   *   The args restricted to fillable keys.
   */
  public static function filterArgs(array $args, array $fillable): array {
    return array_intersect_key($args, array_flip($fillable));
  }

  /**
   * Re-keys an array with string keys.
   *
   * PHP canonicalizes numeric-string keys back to integers, so this is a
   * runtime no-op; it exists to state the string-keyed shape a JSON-Schema
   * fragment carries.
   *
   * @param array<mixed> $values
   *   The raw array.
   *
   * @return array<string, mixed>
   *   The same array, typed with string keys.
   */
  private static function stringKeyed(array $values): array {
    $result = [];
    foreach ($values as $key => $item) {
      $result[(string) $key] = $item;
    }
    return $result;
  }

}
