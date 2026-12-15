<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Plugin\FlowDropNodeProcessor;

/**
 * Interface for FlowDropNodeProcessor plugins.
 *
 * This interface defines the contract for node processor plugins in FlowDrop.
 * Plugins must implement the Unified Parameter System via getParameterSchema().
 *
 * Note: Visual type is managed by the config entity (FlowDropNodeType),
 * not by the plugin. This allows site builders to choose the visual format.
 *
 * @see \Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor
 * @see docs/development/unified-parameter-system-spec.md
 *
 * A property's `type` is a JSON SCHEMA type — one of seven words fixed by the
 * standard — and NOT the editor's port lane, which is derived from the whole
 * schema and enumerated by {@see \Drupal\flowdrop\Enum\PortDataType}. The two
 * vocabularies overlap on `string`/`number`/`boolean`/`array`, so writing a
 * lane name here (`json`, `any`, `mixed`, `tool`) used to look right and
 * silently produce a string port. `SchemaTypeName` now refuses it at analysis
 * time; declare a lane the schema cannot express with `x-data-type` instead.
 *
 * @phpstan-import-type SchemaPropertyMap from \Drupal\flowdrop_node_type\Service\NodeMetadataResolver
 * @phpstan-type ProcessorSchema array{type?: 'object', properties: SchemaPropertyMap, required?: list<string>, ...<string, mixed>}
 * @phpstan-type ProcessorOutputSchema array{type?: 'object', properties?: SchemaPropertyMap, required?: list<string>, ...<string, mixed>}
 *
 * @api
 */
interface FlowDropNodeProcessorInterface extends NodeExecutorInterface {

  /**
   * Get the component ID.
   *
   * @return string
   *   The unique component identifier.
   */
  public function getId(): string;

  /**
   * Get the component name.
   *
   * @return string
   *   The human-readable component name.
   */
  public function getName(): string;

  /**
   * Get the component description.
   *
   * @return string
   *   The component description.
   */
  public function getDescription(): string;

  /**
   * Get the component version.
   *
   * @return string
   *   The component version.
   */
  public function getVersion(): string;

  /**
   * Get the output schema for this node.
   *
   * Same shape as getParameterSchema(), with one allowance: a node that
   * produces no declared outputs (a pure gateway, say) returns the empty
   * array rather than an empty `properties` map. That allowance is why this
   * used to sit at array<string, mixed> — and the widening let two output
   * ports ship a lane name in `type` (`json`, on MessageFromText's `message`
   * and Reason's `assistant_message`) that the analyser would have refused
   * on the parameter side. ProcessorOutputSchema keeps the escape hatch — it
   * is ProcessorSchema with `properties` optional — without reopening the
   * hole: SCH-34 is enforced on BOTH schema sides.
   *
   * @return array<string, mixed>
   *   The output schema in JSON Schema-like format.
   *
   * @phpstan-return ProcessorOutputSchema
   */
  public function getOutputSchema(): array;

  /**
   * Get the parameter schema for this node.
   *
   * Returns a standard JSON Schema structure defining all parameters this
   * node accepts. The schema describes the data contract (types, defaults,
   * constraints) but NOT the UI/workflow behavior (connectable, configurable).
   *
   * UI/workflow behavior (connectable, configurable, required) is controlled
   * entirely by the config entity, not by the plugin schema.
   *
   * Example:
   * @code
   * [
   *   "type" => "object",
   *   "properties" => [
   *     "operation" => [
   *       "type" => "string",
   *       "description" => "The operation to perform",
   *       "default" => "add",
   *       "enum" => ["add", "subtract"],
   *     ],
   *     "input_value" => [
   *       "type" => "number",
   *       "description" => "The input value",
   *       "minimum" => 0,
   *     ],
   *     "temperature" => [
   *       "type" => "number",
   *       "description" => "Sampling temperature",
   *       "default" => 0.7,
   *       "minimum" => 0,
   *       "maximum" => 2,
   *     ],
   *   ],
   * ]
   * @endcode
   *
   * Supported JSON Schema properties:
   * - type: string, number, integer, boolean, array, object, null — the
   *   seven JSON Schema types and nothing else (SCH-34). NOT `mixed`, `any`,
   *   `json`, `tool` or `trigger`: those are port LANES, declared with
   *   `x-data-type`.
   * - x-data-type: the port's lane, when the schema cannot express it
   *   ({@see \Drupal\flowdrop\Enum\PortDataType})
   * - description: Human-readable description
   * - default: Default value
   * - enum: Array of allowed values
   * - minimum, maximum: Numeric constraints
   * - minLength, maxLength: String length constraints
   * - pattern: Regex pattern for strings
   * - format: email, uri, date, date-time, etc.
   *
   * @return array<string, mixed>
   *   The parameter schema in JSON Schema format.
   *
   * @phpstan-return ProcessorSchema
   *
   * @see docs/development/flowdrop-node-processor.md
   */
  public function getParameterSchema(): array;

}
