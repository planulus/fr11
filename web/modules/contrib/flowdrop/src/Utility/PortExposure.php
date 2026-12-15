<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Utility;

use Drupal\flowdrop\Constants\ReservedName;

/**
 * Resolves a node port's effective exposure for a given instance.
 *
 * In v2 exposure is semantic, not cosmetic: a not-exposed port is hidden on the
 * canvas, not wireable, and not runtime-overridable (the author's config value
 * wins). The engine therefore must read exposure, and this is the single PHP
 * accessor it reads through — the mirror of fdnpm's `isPortExposed`
 * (libs/flowdrop/src/lib/utils/portUtils.ts).
 *
 * Effective exposure is the instance's explicit `data.config.ports` override
 * for the port, falling back to the port's metadata `exposedByDefault` (which
 * itself defaults to exposed). A locked port is always exposed, whatever either
 * says ({@see self::isLocked()}). The instance override is the
 * `ports` reserved config key ({@see ReservedName::PORTS}), a per-direction
 * ordered list of `{id, exposed?}` entries; the `exposed` flag is present only
 * when it diverges from the default.
 *
 * Consumers: ParameterResolver (gates runtime/LLM override), ToolParameterScope
 * (gates the model-fillable set), WorkflowValidator (rejects edges to/from a
 * non-exposed port, and exposure entries targeting one), FlowDropWorkflowForm
 * (the exposure picker offers only exposed ports). Keep all exposure resolution
 * here so the input-gathering paths, the save boundary and the authoring UI can
 * never drift.
 *
 * @api
 */
final class PortExposure {

  private function __construct() {}

  /**
   * Whether a property schema marks its parameter as hidden.
   *
   * The single reader of SCH-4's marker, and the reason it exists is that
   * there were FIVE copies of `$format === "hidden" || ($schema["hidden"] ??
   * FALSE) === TRUE` scattered across the resolver, the generator and the
   * node-type form — one spelling of the question written out five times,
   * which is how the two spellings of the ANSWER survived unnoticed.
   *
   * `format: hidden` is the spelling FlowDrop ships and the one to write.
   * The bare `hidden: TRUE` is DEPRECATED and still honoured: no plugin in
   * this repo writes it any more, but a third-party plugin may, and dropping
   * it would silently UN-hide that parameter — which is not cosmetic, since
   * a visible parameter becomes connectable and configurable. Retiring it
   * needs the same courtesy `x-display-order` got: a release of warning
   * first. Until then, both are read here and nowhere else.
   *
   * @param array<string, mixed> $propertySchema
   *   The property schema.
   *
   * @return bool
   *   TRUE when the parameter is runtime-injected plumbing, not authorable.
   */
  public static function isHiddenParameter(array $propertySchema): bool {
    return ($propertySchema['format'] ?? NULL) === 'hidden'
      || ($propertySchema['hidden'] ?? FALSE) === TRUE;
  }

  /**
   * Whether a port is exposed for an instance.
   *
   * @param array<string, mixed> $configPorts
   *   The instance's `data.config.ports` value (the {@see ReservedName::PORTS}
   *   key), shaped `{inputs: [{id, exposed?}], outputs: [{id, exposed?}]}`. An
   *   untouched node stores no `ports` key, so this is commonly an empty array.
   * @param string $direction
   *   The port direction: ReservedName::PORT_INPUT or ::PORT_OUTPUT.
   * @param string $portId
   *   The port id (for connectable params, the parameter name).
   * @param bool $exposedByDefault
   *   The port's metadata default exposure (NodePort::$exposedByDefault), used
   *   when the instance carries no explicit `exposed` flag for the port.
   *
   * @return bool
   *   TRUE when the port is exposed for this instance.
   */
  public static function isExposed(array $configPorts, string $direction, string $portId, bool $exposedByDefault = TRUE): bool {
    if (self::isLocked($portId)) {
      return TRUE;
    }
    $key = $direction === ReservedName::PORT_OUTPUT ? 'outputs' : 'inputs';
    $entries = $configPorts[$key] ?? [];
    if (is_array($entries)) {
      foreach ($entries as $entry) {
        if (is_array($entry) && ($entry['id'] ?? NULL) === $portId && array_key_exists('exposed', $entry)) {
          return (bool) $entry['exposed'];
        }
      }
    }
    return $exposedByDefault;
  }

  /**
   * Whether a port is always exposed, wherever a node has it.
   *
   * The `trigger` input and output are locked: every node that has one shows
   * it (a start node has no trigger input, a terminal node no trigger
   * output). Neither the node type's reserved-port setting nor an instance
   * override can hide it; stored values are ignored, not rewritten. This is
   * a FlowDrop for Drupal rule, not a language rule: other ports, `loop_back`
   * among them, stay the author's to toggle.
   *
   * @param string $portId
   *   The port id.
   *
   * @return bool
   *   TRUE when nothing can hide the port.
   */
  public static function isLocked(string $portId): bool {
    return $portId === ReservedName::PORT_TRIGGER;
  }

  /**
   * Reads a stored node's `data.config.ports` exposure overrides.
   *
   * The one place the override slot is located on a raw stored node, so every
   * caller that resolves exposure from a node array feeds the same value to
   * {@see self::isExposed}: the save-time validator, and the authoring form's
   * exposure picker.
   *
   * @param array<string, mixed> $node
   *   The stored node array (`{id, data: {config: {...}}}`).
   *
   * @return array<string, mixed>
   *   The {@see ReservedName::PORTS} config value, or [] when absent or not an
   *   array (an untouched node stores no `ports` key at all).
   */
  public static function instancePorts(array $node): array {
    $data = $node['data'] ?? NULL;
    $config = is_array($data) ? ($data['config'] ?? NULL) : NULL;
    $ports = is_array($config) ? ($config[ReservedName::PORTS] ?? NULL) : NULL;
    if (!is_array($ports)) {
      return [];
    }
    // Re-key for the declared string-keyed shape; runtime-identical (PHP
    // canonicalizes numeric-string keys back to integers on assignment).
    $result = [];
    foreach ($ports as $key => $value) {
      $result[(string) $key] = $value;
    }
    return $result;
  }

  /**
   * The metadata default exposure a port's schema declares.
   *
   * Reads the `x-exposed-by-default` schema extension: a port is exposed by
   * default unless its schema declares the flag *exactly* FALSE.
   *
   * This is a *form-time suggestion*, not the execution default. It is read in
   * exactly two places:
   * - The node type config form (NodeTypeFormSectionsTrait), to seed the
   *   "exposed by default" checkbox when the config carries no saved value yet
   *   (a new node type, or a newly-added parameter on an existing one).
   * - NodeMetadataResolver::transformSchemaToPorts, where the schema fed in has
   *   already had its flag materialized from config, so it reflects the human's
   *   config choice — not the plugin's raw suggestion.
   *
   * Execution and API-generation resolve a port's default exposure from config
   * only (`exposed_by_default`, absent = exposed); they never read this. A
   * one-time migration freezes the suggestion into config so the two agree.
   * The merge with the instance override is {@see self::isExposed()}.
   *
   * @param array<string, mixed> $portSchema
   *   The port/parameter's JSON-schema fragment (may be empty, e.g. a port the
   *   processor does not describe → exposed by default).
   *
   * @return bool
   *   FALSE only when the schema declares `x-exposed-by-default` exactly FALSE;
   *   TRUE otherwise.
   */
  public static function isExposedByDefault(array $portSchema): bool {
    return ($portSchema['x-exposed-by-default'] ?? TRUE) !== FALSE;
  }

}
