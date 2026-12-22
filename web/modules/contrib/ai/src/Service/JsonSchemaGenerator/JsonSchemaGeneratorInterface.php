<?php

declare(strict_types=1);

namespace Drupal\ai\Service\JsonSchemaGenerator;

/**
 * Writes JSON schemas for structured output from a plain description.
 */
interface JsonSchemaGeneratorInterface {

  /**
   * Whether a chat model is set up to write schemas.
   */
  public function isAvailable(): bool;

  /**
   * Returns the provider and model that write schemas, for people.
   *
   * @return string
   *   For example "OpenAI · gpt-5.4", or an empty string.
   */
  public function getModelLabel(): string;

  /**
   * Names the structured output rules the schemas follow, for people.
   *
   * AI core does not know each provider's own schema rules, so one rule set
   * is used for all: OpenAI's strict mode, which most providers accept.
   *
   * @return string
   *   For example "OpenAI strict mode".
   */
  public function getRulesLabel(): string;

  /**
   * Writes a schema.
   *
   * @param string $description
   *   What the answer should contain, in plain words.
   * @param array $context
   *   Any of: current_schema (JSON text to start from), example (an example
   *   answer), bundle (an entity type and bundle as "node:article" whose
   *   fields to describe), previous (the last generated schema) and change
   *   (what to change in it).
   * @param array|null $changes
   *   Set to what normalize() changed in the model's schema, for people, as
   *   safe HTML (see normalize()).
   *
   * @return array
   *   The schema in the strict structured output shape: name, strict and
   *   schema.
   *
   * @throws \RuntimeException
   *   When no model is set up or the model does not return a usable schema.
   */
  public function generate(string $description, array $context = [], ?array &$changes = NULL): array;

  /**
   * Makes a schema follow the strict structured output rules.
   *
   * Every object lists all its properties as required and allows no other
   * properties. A property that was optional accepts null instead.
   *
   * @param array $schema
   *   A schema, either the full shape with name, strict and schema, or only
   *   the schema itself.
   * @param array|null $changes
   *   Set to a list of what was changed, for people. Empty when the schema
   *   already followed the rules. Each item is safe HTML: names from the
   *   schema are escaped, so render it as markup, not as plain text.
   *
   * @return array
   *   The schema with name, strict and schema.
   *
   * @throws \RuntimeException
   *   When the top level is not an object with properties.
   */
  public function normalize(array $schema, ?array &$changes = NULL): array;

  /**
   * Checks a schema against the strict structured output rules.
   *
   * @param array $schema
   *   A schema, either the full shape with name, strict and schema, or only
   *   the schema itself.
   *
   * @return string[]
   *   The problems, for people, as safe HTML like the changes of normalize().
   *   Empty when the schema is valid.
   */
  public function validate(array $schema): array;

  /**
   * Describes the fields of a schema for people.
   *
   * @param array $schema
   *   A schema as normalize() returns it.
   *
   * @return array
   *   Rows with name (plain text), type (a label as safe HTML: values from
   *   the schema are escaped), required (bool), description (plain text) and
   *   depth (0 for top level fields).
   */
  public function describeFields(array $schema): array;

  /**
   * Encodes a schema as JSON for a field or for display.
   *
   * Unlike json_encode(), an object with no properties stays an object.
   *
   * @param array $schema
   *   The schema, as returned by generate() or normalize().
   *
   * @return string
   *   Pretty-printed JSON.
   */
  public function encode(array $schema): string;

}
