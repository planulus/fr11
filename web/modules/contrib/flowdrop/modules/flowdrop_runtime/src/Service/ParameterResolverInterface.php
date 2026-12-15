<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Service;

use Drupal\flowdrop\DTO\ParameterBagInterface;

/**
 * Interface for parameter resolution services.
 *
 * The ParameterResolver is responsible for resolving parameter values
 * from multiple sources (runtime inputs, workflow values, defaults)
 * into a single ParameterBag for node execution.
 *
 * Resolution Priority (highest to lowest):
 * 1. Runtime input (from upstream node connection) - if connectable=TRUE
 *    OR if the parameter is internal (name starts with "__")
 * 2. Workflow value (set by user in workflow editor) - if configurable=TRUE
 * 3. Entity default (from config entity YAML)
 * 4. Schema default (from plugin's getParameterSchema())
 *
 * Internal Parameters:
 * Parameters with names starting with "__" (e.g., __iterator__, __context__)
 * are treated as internal/system parameters. They:
 * - Always accept runtime inputs (bypass connectable check)
 * - Cannot be configured by users (bypass configurable check)
 * These are used for internal state management by the orchestrator.
 *
 * @see docs/development/internal-parameters.md
 *
 * Flag Resolution (entity config → system defaults):
 * - connectable: entity config, else FALSE (bypassed for internal params)
 * - configurable: entity config, else FALSE
 * - required: entity config, else FALSE
 *
 * @see \Drupal\flowdrop\DTO\ParameterBagInterface
 * @see docs/development/flowdrop-node-processor.md
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 *
 * @phpstan-import-type SchemaPropertyMap from \Drupal\flowdrop_node_type\Service\NodeMetadataResolver
 */
interface ParameterResolverInterface {

  /**
   * Resolve parameters for node execution.
   *
   * Takes parameter definitions from multiple sources and resolves
   * them into a single ParameterBag with validated values.
   *
   * `properties` is NOT pinned to SchemaPropertyMap. SCH-34 is enforced
   * where a schema is DECLARED — on getParameterSchema() and
   * getOutputSchema() — not at every consumer of one. What arrives here is
   * a runtime schema, merged from the plugin declaration and the node
   * type's stored config, and the resolver reads `type` through its own
   * deliberately permissive matrix (`int`/`bool` aliases, `mixed`, and an
   * unknown word waiving the check) so that a snapshot written before
   * SCH-34 still resolves rather than throwing mid-run.
   *
   * @param array<string, mixed> $parameterSchema
   *   The plugin's parameter schema from getParameterSchema().
   *   Contains standard JSON Schema properties (type, default, enum, etc.).
   *   Expected structure:
   *   [
   *     "type" => "object",
   *     "properties" => [
   *       "paramName" => [
   *         "type" => "string",
   *         "description" => "Parameter description",
   *         "default" => "value",
   *       ],
   *     ],
   *   ].
   * @param array<string, array<string, mixed>> $entityConfig
   *   The config entity's parameter configuration.
   *   Controls connectable/configurable/required flags.
   *   Expected structure:
   *   [
   *     "paramName" => [
   *       "configurable" => TRUE,
   *       "connectable" => TRUE,
   *       "required" => FALSE,
   *       "when_missing" => "skip",
   *       "default" => "override_value",
   *     ],
   *   ].
   * @param array<string, mixed> $workflowValues
   *   Values from the workflow node instance (user-configured values).
   * @param array<string, mixed> $runtimeInputs
   *   Values from upstream node connections (runtime values).
   *
   * @return \Drupal\flowdrop\DTO\ParameterBagInterface
   *   The resolved parameters ready for plugin execution.
   *
   * @throws \Drupal\flowdrop_runtime\Exception\MissingParameterException
   *   When a required parameter is missing from all sources, or a source
   *   supplied an explicit null for it (CFG-7).
   * @throws \Drupal\flowdrop_runtime\Exception\ParameterMissingSkipException
   *   When a required parameter whose node type marks it `when_missing: skip`
   *   was supplied by no source and has a null default: the node is to be
   *   skipped, not failed (CFG-21). Thrown before any other parameter after
   *   it is resolved.
   * @throws \Drupal\flowdrop_runtime\Exception\ParameterValidationException
   *   When a parameter value fails schema validation.
   *
   * @phpstan-param array{type?: string, properties?: array<string, array<string, mixed>>, ...<string, mixed>} $parameterSchema
   */
  public function resolve(
    array $parameterSchema,
    array $entityConfig,
    array $workflowValues,
    array $runtimeInputs,
  ): ParameterBagInterface;

}
