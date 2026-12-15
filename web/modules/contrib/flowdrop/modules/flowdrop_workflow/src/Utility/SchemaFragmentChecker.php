<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Utility;

/**
 * Checks PHP values against FlowDrop Schema contract fragments.
 *
 * A contract fragment is the stripped per-port schema stored in a workflow's
 * snapshot ({@see \Drupal\flowdrop_workflow\Service\WorkflowSchemaBuilder}):
 * `type`, `enum`, and friends. This checker is deliberately shallow — type
 * and enum only, no coercion — because it guards boundaries (launch input
 * validation, stale-example detection) where a wrong-shaped value should be
 * refused loudly rather than massaged.
 *
 * Type matching mirrors the workflow form's example handling: declared data
 * types are classified into a small set of checking kinds, and structured
 * kinds (object/array/list/map/json) all accept any PHP array — port data
 * has already been through JSON, which cannot distinguish them reliably.
 *
 * `mixed`/`any` are the declared way to say "this port constrains nothing",
 * and they check as a distinct kind that accepts every value. They are not
 * unknown types falling through to the `string` default: the runtime already
 * reads them as no-constraint in two places — `ParameterResolver` short-
 * circuits validation on `mixed`, and `ToolParameterScope::normalizeForModel()`
 * drops both when emitting JSON Schema, since omitting `type` is the standard
 * "any type" form. A boundary that refused what the runtime accepts would make
 * a port's declared type mean two different things.
 *
 * @internal
 */
final class SchemaFragmentChecker {

  private function __construct() {}

  /**
   * Classifies a declared port data type into a value-checking kind.
   *
   * This reads two vocabularies at once, ON PURPOSE (SCH-40). The
   * `$dataType` comes off a STORED SNAPSHOT via WorkflowInterfaceProjection
   * and may have been written under any release, so the arms cover JSON
   * Schema's type words, the port lanes that used to be written into the same
   * key, and the informal `float`/`int`/`bool`/`list`/`map` spellings nothing
   * ever formally declared.
   *
   * Do not tidy them away. This classifier sits behind
   * {@see \Drupal\flowdrop_workflow\Utility\WorkflowInputChecker}, the shared
   * answer to "what may a caller supply?" for the launch and session-turn
   * endpoints, so dropping an arm narrows a public API for every workflow
   * whose snapshot still carries that word. Tightening it to JSON Schema's
   * seven words alone is a reasonable and strictly stronger thing to do — as
   * an announced semver change, never as part of a refactor.
   *
   * @param string $dataType
   *   The declared data type (e.g. "integer", "float", "json").
   *
   * @return 'string'|'integer'|'number'|'boolean'|'json'|'mixed'
   *   The checking kind.
   */
  public static function kind(string $dataType): string {
    return match (strtolower(trim($dataType))) {
      'integer', 'int' => 'integer',
      'number', 'float', 'double', 'decimal' => 'number',
      'boolean', 'bool' => 'boolean',
      'object', 'array', 'list', 'map', 'json' => 'json',
      // The sinks and the control lanes, which constrain nothing. `trigger`
      // and `tool` need an arm because the loopback ports that used to say
      // `any` now say `trigger`: without one they would fall to `default`
      // and go from unconstrained to scalar-only, a narrowing nothing asked
      // for and nothing would have caught.
      'mixed', 'any', 'trigger', 'tool' => 'mixed',
      default => 'string',
    };
  }

  /**
   * Whether a PHP value matches a declared port data type.
   *
   * No coercion: the numeric string "5" does not match "integer". A `mixed`
   * (or `any`) port declares no constraint, so every value matches — including
   * NULL and an array, neither of which the `string` default accepts.
   *
   * @param mixed $value
   *   The value to check.
   * @param string $dataType
   *   The declared data type.
   *
   * @return bool
   *   TRUE when the value's PHP type satisfies the declared type.
   */
  public static function matchesType(mixed $value, string $dataType): bool {
    return match (self::kind($dataType)) {
      'mixed' => TRUE,
      'integer' => is_int($value),
      'number' => is_int($value) || is_float($value),
      'boolean' => is_bool($value),
      'json' => is_array($value),
      default => is_scalar($value),
    };
  }

  /**
   * Checks a value against a contract fragment's type and enum constraints.
   *
   * Constraints the fragment does not declare (or declares in an unexpected
   * shape, e.g. a union type array) are skipped rather than failed — the
   * checker refuses provable mismatches only.
   *
   * @param mixed $value
   *   The supplied value.
   * @param array<mixed> $fragment
   *   The contract fragment (keys per WorkflowSchemaBuilder::CONTRACT_KEYS),
   *   accepted untyped because it is read straight from the stored snapshot;
   *   only string offsets are read.
   *
   * @return string|null
   *   A human-readable violation ("expected integer, got string"), or NULL
   *   when the value satisfies the checked constraints.
   */
  public static function checkValue(mixed $value, array $fragment): ?string {
    $type = $fragment['type'] ?? NULL;
    if (is_string($type) && $type !== '' && !self::matchesType($value, $type)) {
      return sprintf('expected %s, got %s', $type, get_debug_type($value));
    }

    $enum = $fragment['enum'] ?? NULL;
    if (is_array($enum) && $enum !== [] && !in_array($value, $enum, TRUE)) {
      $allowed = implode(', ', array_map(
        static fn (mixed $option): string => json_encode($option, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '?',
        $enum,
      ));
      return 'not one of the allowed values: ' . $allowed;
    }

    return NULL;
  }

}
