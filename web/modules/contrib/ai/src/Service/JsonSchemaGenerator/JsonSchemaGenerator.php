<?php

declare(strict_types=1);

namespace Drupal\ai\Service\JsonSchemaGenerator;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Unicode;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatMessage;

/**
 * Writes JSON schemas for structured output with the default chat model.
 */
class JsonSchemaGenerator implements JsonSchemaGeneratorInterface {

  use StringTranslationTrait;

  /**
   * The operation types tried for the model, in order.
   */
  protected const OPERATION_TYPES = ['chat_with_structured_response', 'chat'];

  /**
   * The types strict structured output accepts.
   */
  protected const TYPES = ['string', 'integer', 'number', 'boolean', 'array', 'object', 'null'];

  /**
   * Keywords strict structured output does not support.
   */
  protected const UNSUPPORTED_KEYWORDS = [
    'allOf',
    'oneOf',
    'not',
    'if',
    'then',
    'else',
    'dependentRequired',
    'dependentSchemas',
    'patternProperties',
  ];

  /**
   * Keywords that hold subschemas by name, for references.
   */
  protected const DEFINITION_KEYWORDS = ['$defs', 'definitions'];

  /**
   * The instructions for the model.
   */
  protected const SYSTEM_PROMPT = <<<'PROMPT'
You write JSON Schemas for structured output of language models.
Reply with one JSON object and nothing else, in this shape:
{"name": "snake_case_name", "strict": true, "schema": {"type": "object", "properties": {...}, "required": [...], "additionalProperties": false}}
Rules:
- Use only these keywords: type, properties, items, required, additionalProperties, enum, description.
- Types are string, integer, number, boolean, array and object.
- Every object lists all of its properties in "required" and sets "additionalProperties": false.
- A field that may be missing gets a type array with "null", for example ["integer", "null"].
- Give every field a short description.
- Use snake_case names in English.
PROMPT;

  public function __construct(
    protected AiProviderPluginManager $providerManager,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityFieldManagerInterface $entityFieldManager,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function isAvailable(): bool {
    return $this->getDefault() !== NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getModelLabel(): string {
    $default = $this->getDefault();
    if (!$default) {
      return '';
    }
    $definition = $this->providerManager->getDefinition($default['provider_id'], FALSE);
    return ($definition['label'] ?? $default['provider_id']) . ' · ' . $default['model_id'];
  }

  /**
   * {@inheritdoc}
   */
  public function getRulesLabel(): string {
    return (string) $this->t('OpenAI strict mode');
  }

  /**
   * {@inheritdoc}
   */
  public function generate(string $description, array $context = [], ?array &$changes = NULL): array {
    $text = $this->callModel(self::SYSTEM_PROMPT, $this->buildPrompt($description, $context));
    $schema = $this->decodeJson($text);
    if (!is_array($schema) || !$schema) {
      throw new \RuntimeException('The model did not return a JSON schema. Try again or describe the answer differently.');
    }
    return $this->normalize($schema, $changes);
  }

  /**
   * {@inheritdoc}
   */
  public function normalize(array $schema, ?array &$changes = NULL): array {
    $changes = [];
    $wrapped = isset($schema['schema']) && is_array($schema['schema']);
    $wrapper = $wrapped ? $schema : ['schema' => $schema];
    $name = trim((string) preg_replace('/[^a-z0-9_]+/', '_', strtolower((string) ($wrapper['name'] ?? 'response'))), '_') ?: 'response';
    $body = $wrapper['schema'];
    if (($body['type'] ?? NULL) !== 'object' || !isset($body['properties']) || !is_array($body['properties'])) {
      throw new \RuntimeException('The schema needs an object with properties at the top.');
    }
    if (!$wrapped) {
      $changes[] = (string) $this->t('Put the schema under name, strict and schema keys.');
    }
    elseif (($wrapper['name'] ?? NULL) !== $name) {
      $changes[] = (string) $this->t('Named the schema @name.', ['@name' => $name]);
    }
    if ($wrapped && ($wrapper['strict'] ?? NULL) !== TRUE) {
      $changes[] = (string) $this->t('Turned on strict mode.');
    }
    return [
      'name' => $name,
      'strict' => TRUE,
      'schema' => $this->strictProperty($body, '', $changes),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function validate(array $schema): array {
    $body = $schema['schema'] ?? $schema;
    $problems = [];
    if (!is_array($body) || ($body['type'] ?? NULL) !== 'object' || !is_array($body['properties'] ?? NULL)) {
      return [(string) $this->t('The top level must be an object with fields.')];
    }
    $this->validateProperty($body, '', $problems);
    return $problems;
  }

  /**
   * {@inheritdoc}
   */
  public function describeFields(array $schema): array {
    return $this->describeObject($schema['schema'] ?? $schema, 0);
  }

  /**
   * Returns whether a property accepts null.
   *
   * Null has to pass every keyword that limits the values: the type, the list
   * of choices, the fixed value and the alternatives of anyOf or oneOf. A
   * reference is not followed, so it counts as not accepting null. A property
   * with none of these is taken as text.
   */
  protected function acceptsNull(array $property): bool {
    if (isset($property['$ref'])) {
      return FALSE;
    }
    $limited = FALSE;
    if (array_key_exists('type', $property)) {
      if (!in_array('null', (array) $property['type'], TRUE)) {
        return FALSE;
      }
      $limited = TRUE;
    }
    if (array_key_exists('enum', $property)) {
      if (!is_array($property['enum']) || !in_array(NULL, $property['enum'], TRUE)) {
        return FALSE;
      }
      $limited = TRUE;
    }
    if (array_key_exists('const', $property)) {
      if ($property['const'] !== NULL) {
        return FALSE;
      }
      $limited = TRUE;
    }
    foreach (['anyOf', 'oneOf'] as $keyword) {
      if (array_key_exists($keyword, $property)) {
        if (!$this->anyAcceptsNull($property[$keyword])) {
          return FALSE;
        }
        $limited = TRUE;
      }
    }
    return $limited;
  }

  /**
   * Returns whether one of the alternatives of anyOf or oneOf accepts null.
   */
  protected function anyAcceptsNull(mixed $alternatives): bool {
    foreach ((array) $alternatives as $alternative) {
      if (is_array($alternative) && $this->acceptsNull($alternative)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Returns whether no value can match more than one alternative.
   *
   * Only the types are compared. Every alternative needs one, and no two can
   * share one. A whole number is a number too.
   */
  protected function cannotOverlap(mixed $alternatives): bool {
    if (!is_array($alternatives) || !$alternatives) {
      return FALSE;
    }
    $seen = [];
    foreach ($alternatives as $alternative) {
      if (!is_array($alternative) || !isset($alternative['type'])) {
        return FALSE;
      }
      $types = array_map('strval', (array) $alternative['type']);
      if (array_intersect($types, ['integer', 'number'])) {
        $types = array_merge($types, ['integer', 'number']);
      }
      if (array_intersect($types, $seen)) {
        return FALSE;
      }
      $seen = array_merge($seen, $types);
    }
    return TRUE;
  }

  /**
   * Returns the alternatives of anyOf or oneOf that are not only null.
   *
   * @return array[]
   *   The alternatives, or an empty list when the property has neither.
   */
  protected function alternatives(array $property): array {
    $alternatives = (array) ($property['anyOf'] ?? $property['oneOf'] ?? []);
    return array_values(array_filter($alternatives, fn ($alternative) => is_array($alternative) && (array) ($alternative['type'] ?? NULL) !== ['null']));
  }

  /**
   * {@inheritdoc}
   */
  public function encode(array $schema): string {
    return (string) json_encode(static::withObjects($schema), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  }

  /**
   * Marks the property maps of a schema as objects.
   *
   * The schema is handled as PHP arrays, so an empty map, or one with names
   * "0", "1", ..., would encode as a JSON list. Strict structured output
   * rejects that.
   *
   * @param array $schema
   *   A schema or a part of one.
   *
   * @return array
   *   The same data, with every "properties", "$defs" and "definitions"
   *   value cast to an object.
   */
  protected static function withObjects(array $schema): array {
    foreach ($schema as $key => $value) {
      if (!is_array($value)) {
        continue;
      }
      $value = static::withObjects($value);
      $schema[$key] = in_array($key, ['properties', ...self::DEFINITION_KEYWORDS], TRUE) ? (object) $value : $value;
    }
    return $schema;
  }

  /**
   * Reads the JSON object out of a model reply.
   *
   * @param string $text
   *   The reply, maybe with a code fence or words around the JSON.
   *
   * @return array|null
   *   The decoded object, or NULL.
   */
  protected function decodeJson(string $text): ?array {
    $text = trim($text);
    if (preg_match('/```(?:json)?\s*(.*?)```/s', $text, $match)) {
      $text = trim($match[1]);
    }
    $start = strpos($text, '{');
    $end = strrpos($text, '}');
    if ($start === FALSE || $end === FALSE || $end < $start) {
      return NULL;
    }
    $data = Json::decode(substr($text, $start, $end - $start + 1));
    return is_array($data) ? $data : NULL;
  }

  /**
   * Builds the user prompt.
   *
   * @param string $description
   *   What the answer should contain.
   * @param array $context
   *   See generate().
   *
   * @return string
   *   The prompt.
   */
  protected function buildPrompt(string $description, array $context): string {
    $parts = ["The answer should contain:\n" . trim($description)];
    if (!empty($context['previous'])) {
      $parts[] = "Start from this schema you wrote before:\n" . Json::encode($context['previous']);
      if (!empty($context['change'])) {
        $parts[] = "Change it like this:\n" . trim((string) $context['change']);
      }
    }
    if (!empty($context['current_schema'])) {
      $parts[] = "Start from this existing schema and keep what still fits:\n" . trim((string) $context['current_schema']);
    }
    if (!empty($context['example'])) {
      $parts[] = "Here is an example of the answer:\n" . trim((string) $context['example']);
    }
    if (!empty($context['bundle'])) {
      $fields = $this->describeBundle((string) $context['bundle']);
      if ($fields) {
        $parts[] = "Base the fields on this content type:\n" . $fields;
      }
    }
    return implode("\n\n", $parts);
  }

  /**
   * Describes the fields of an entity bundle for the prompt.
   *
   * @param string $bundle
   *   The entity type and bundle, as "node:article".
   *
   * @return string
   *   One field per line, or an empty string.
   */
  protected function describeBundle(string $bundle): string {
    [$entity_type, $bundle_id] = array_pad(explode(':', $bundle, 2), 2, '');
    if (!$this->entityTypeManager->hasDefinition($entity_type)) {
      return '';
    }
    $lines = [];
    foreach ($this->entityFieldManager->getFieldDefinitions($entity_type, $bundle_id) as $name => $definition) {
      assert($definition instanceof FieldDefinitionInterface);
      $internal = ['uuid', 'langcode', 'default_langcode', 'revision_default', 'revision_translation_affected'];
      if ($definition->isComputed() || $definition->isReadOnly() || in_array($name, $internal, TRUE)) {
        continue;
      }
      $lines[] = sprintf('- %s: %s (%s%s)', $name, $definition->getLabel(), $definition->getType(), $definition->isRequired() ? ', required' : '');
    }
    return implode("\n", $lines);
  }

  /**
   * Sends the prompt to the default model and returns its text.
   *
   * @param string $system
   *   The system prompt.
   * @param string $prompt
   *   The user prompt.
   *
   * @return string
   *   The reply.
   */
  protected function callModel(string $system, string $prompt): string {
    $default = $this->getDefault();
    if (!$default) {
      throw new \RuntimeException('No chat model is set up to write schemas. Choose a default chat model in the AI settings.');
    }
    $provider = $this->providerManager->createInstance($default['provider_id']);
    $input = new ChatInput([new ChatMessage('user', $prompt)]);
    $input->setSystemPrompt($system);
    $output = $provider->chat($input, $default['model_id'], ['ai_json_schema_generator']);
    return $output->getNormalized()->getText();
  }

  /**
   * Returns the default provider and model for writing schemas.
   *
   * @return array|null
   *   The provider_id and model_id, or NULL.
   */
  protected function getDefault(): ?array {
    foreach (self::OPERATION_TYPES as $operation_type) {
      $default = $this->providerManager->getDefaultProviderForOperationType($operation_type);
      if (!empty($default['provider_id']) && !empty($default['model_id'])) {
        return $default;
      }
    }
    return NULL;
  }

  /**
   * Makes an object schema strict.
   *
   * @param array $object
   *   The object schema.
   * @param string $path
   *   The path of the object, empty for the top level.
   * @param array $changes
   *   Collects what was changed, for people.
   *
   * @return array
   *   The strict object schema.
   */
  protected function strictObject(array $object, string $path, array &$changes): array {
    $required = array_map('strval', array_values((array) ($object['required'] ?? [])));
    $missing = array_diff($required, array_map('strval', array_keys($object['properties'])));
    if ($missing) {
      $changes[] = (string) $this->formatPlural(count($missing), 'Removed @names from required. There is no such field.', 'Removed @names from required. There are no such fields.', [
        '@names' => implode(', ', array_map(fn ($name) => $path === '' ? $name : $path . '.' . $name, $missing)),
      ]);
    }
    $properties = [];
    foreach ((array) $object['properties'] as $name => $property) {
      $name = (string) $name;
      $child = $path === '' ? $name : $path . '.' . $name;
      if (!is_array($property)) {
        $changes[] = (string) $this->t('@path had no usable definition and is now text.', ['@path' => $child]);
        $property = ['type' => 'string'];
      }
      $property = $this->strictProperty($property, $child, $changes);
      if (!in_array($name, $required, TRUE)) {
        $nullable = $this->nullable($property);
        $changes[] = $nullable === $property
          ? (string) $this->t('@path is now listed as required. It already accepts null.', ['@path' => $child])
          : (string) $this->t('@path was optional. It is now required and accepts null.', ['@path' => $child]);
        $property = $nullable;
      }
      $properties[$name] = $property;
    }
    if (($object['additionalProperties'] ?? NULL) !== FALSE) {
      $changes[] = (string) $this->t('@path no longer allows extra fields.', ['@path' => $this->pathLabel($path)]);
    }
    $object['properties'] = $properties;
    $object['required'] = array_map('strval', array_keys($properties));
    $object['additionalProperties'] = FALSE;
    return $object;
  }

  /**
   * Makes a property schema strict, recursing into objects and arrays.
   *
   * @param array $property
   *   The property schema.
   * @param string $path
   *   The path of the property.
   * @param array $changes
   *   Collects what was changed, for people.
   *
   * @return array
   *   The strict property schema.
   */
  protected function strictProperty(array $property, string $path, array &$changes): array {
    if (array_key_exists('const', $property) && !isset($property['enum'])) {
      $changes[] = (string) $this->t('@path had one fixed value and is now a list with one choice.', ['@path' => $path]);
      $property['enum'] = [$property['const']];
      unset($property['const']);
    }
    if (!isset($property['type']) && is_array($property['properties'] ?? NULL)) {
      $changes[] = (string) $this->t('@path had no type and is now a group of fields.', ['@path' => $path]);
      $property['type'] = 'object';
    }
    elseif (!isset($property['type']) && isset($property['items'])) {
      $changes[] = (string) $this->t('@path had no type and is now a list.', ['@path' => $path]);
      $property['type'] = 'array';
    }
    foreach (self::DEFINITION_KEYWORDS as $keyword) {
      foreach ((array) ($property[$keyword] ?? []) as $name => $definition) {
        if (is_array($definition)) {
          $property[$keyword][$name] = $this->strictProperty($definition, $keyword . '.' . $name, $changes);
        }
      }
    }
    foreach (['anyOf', 'oneOf'] as $keyword) {
      foreach ((array) ($property[$keyword] ?? []) as $key => $alternative) {
        if (is_array($alternative)) {
          $property[$keyword][$key] = $this->strictProperty($alternative, $path, $changes);
        }
      }
    }
    // Strict mode only has anyOf. That accepts the same values as oneOf when
    // no value can match two alternatives. Otherwise validate() reports it.
    if (isset($property['oneOf']) && !isset($property['anyOf']) && $this->cannotOverlap($property['oneOf'])) {
      $changes[] = (string) $this->t('@path used oneOf, which strict mode does not support. Its choices cannot overlap, so it now uses anyOf.', ['@path' => $this->pathLabel($path)]);
      $keys = array_map(fn ($key) => $key === 'oneOf' ? 'anyOf' : $key, array_keys($property));
      $property = array_combine($keys, $property);
    }
    $types = (array) ($property['type'] ?? 'string');
    if (in_array('object', $types, TRUE)) {
      if (!is_array($property['properties'] ?? NULL)) {
        if (($property['additionalProperties'] ?? NULL) !== FALSE) {
          $changes[] = (string) $this->t('@path had no fields. It is now an empty group, as strict mode does not allow extra fields.', ['@path' => $this->pathLabel($path)]);
        }
        $property['properties'] = [];
        $property['additionalProperties'] = FALSE;
      }
      $property = $this->strictObject($property, $path, $changes);
    }
    if (in_array('array', $types, TRUE)) {
      if (!is_array($property['items'] ?? NULL) || $property['items'] === []) {
        $changes[] = (string) $this->t('@path had no item type and is now a list of text.', ['@path' => $path]);
        $property['items'] = ['type' => 'string'];
      }
      $property['items'] = $this->strictProperty($property['items'], $path . '[]', $changes);
    }
    return $property;
  }

  /**
   * Lets a property be null.
   *
   * Null has to pass every keyword that limits the values, so it is added to
   * each of them: the type, the list of choices and the alternatives. A
   * property that says what it accepts without a type keeps that and does not
   * get a type invented for it. A reference becomes the alternative to null,
   * as nothing can be added next to it.
   */
  protected function nullable(array $property): array {
    if ($this->acceptsNull($property)) {
      return $property;
    }
    if (isset($property['$ref'])) {
      $description = $property['description'] ?? NULL;
      unset($property['description']);
      $nullable = ['anyOf' => [$property, ['type' => 'null']]];
      if ($description !== NULL) {
        $nullable['description'] = $description;
      }
      return $nullable;
    }
    $limited = FALSE;
    if (array_key_exists('type', $property)) {
      $types = (array) $property['type'];
      if (!in_array('null', $types, TRUE)) {
        $types[] = 'null';
      }
      $property['type'] = count($types) === 1 ? reset($types) : array_values($types);
      $limited = TRUE;
    }
    if (is_array($property['enum'] ?? NULL)) {
      if (!in_array(NULL, $property['enum'], TRUE)) {
        $property['enum'][] = NULL;
      }
      $limited = TRUE;
    }
    foreach (['anyOf', 'oneOf'] as $keyword) {
      if (is_array($property[$keyword] ?? NULL)) {
        if (!$this->anyAcceptsNull($property[$keyword])) {
          $property[$keyword][] = ['type' => 'null'];
        }
        $limited = TRUE;
      }
    }
    if (!$limited) {
      $property['type'] = ['string', 'null'];
    }
    return $property;
  }

  /**
   * Checks a property against the strict rules.
   *
   * @param array $property
   *   The property schema.
   * @param string $path
   *   The path of the property, empty for the top level.
   * @param array $problems
   *   Collects the problems, for people.
   */
  protected function validateProperty(array $property, string $path, array &$problems): void {
    $label = $this->pathLabel($path);
    foreach (self::UNSUPPORTED_KEYWORDS as $keyword) {
      if (array_key_exists($keyword, $property)) {
        $problems[] = (string) $this->t('@path uses @keyword, which strict mode does not support.', [
          '@path' => $label,
          '@keyword' => $keyword,
        ]);
      }
    }
    $described_by = ['type', 'enum', 'anyOf', 'oneOf', '$ref', 'const'];
    if (!array_intersect($described_by, array_keys($property))) {
      $problems[] = (string) $this->t('@path has no type.', ['@path' => $label]);
    }
    $types = (array) ($property['type'] ?? []);
    foreach ($types as $type) {
      if (!in_array($type, self::TYPES, TRUE)) {
        $problems[] = (string) $this->t('@path has an unknown type: @type.', [
          '@path' => $label,
          '@type' => is_scalar($type) ? (string) $type : gettype($type),
        ]);
      }
    }
    if (isset($property['enum']) && (!is_array($property['enum']) || !$property['enum'])) {
      $problems[] = (string) $this->t('@path has an empty list of choices.', ['@path' => $label]);
    }
    if (in_array('object', $types, TRUE)) {
      $fields = is_array($property['properties'] ?? NULL) ? $property['properties'] : [];
      $names = array_map('strval', array_keys($fields));
      $required = array_map('strval', (array) ($property['required'] ?? []));
      if (array_diff($names, $required)) {
        $problems[] = (string) $this->t('@path must list every field as required.', ['@path' => $label]);
      }
      if ($unknown = array_diff($required, $names)) {
        $problems[] = (string) $this->t('@path lists fields as required that it does not have: @names.', [
          '@path' => $label,
          '@names' => implode(', ', $unknown),
        ]);
      }
      if (($property['additionalProperties'] ?? NULL) !== FALSE) {
        $problems[] = (string) $this->t('@path must not allow extra fields.', ['@path' => $label]);
      }
      foreach ($fields as $name => $child) {
        $child_path = $path === '' ? (string) $name : $path . '.' . $name;
        if (!is_array($child)) {
          $problems[] = (string) $this->t('@path has no usable definition.', ['@path' => $child_path]);
          continue;
        }
        $this->validateProperty($child, $child_path, $problems);
      }
    }
    if (in_array('array', $types, TRUE)) {
      if (!is_array($property['items'] ?? NULL)) {
        $problems[] = (string) $this->t('@path needs an item type.', ['@path' => $label]);
      }
      else {
        $this->validateProperty($property['items'], $path . '[]', $problems);
      }
    }
    foreach (['anyOf', 'oneOf'] as $keyword) {
      foreach ((array) ($property[$keyword] ?? []) as $alternative) {
        if (is_array($alternative)) {
          $this->validateProperty($alternative, $path, $problems);
        }
      }
    }
    foreach (self::DEFINITION_KEYWORDS as $keyword) {
      foreach ((array) ($property[$keyword] ?? []) as $name => $definition) {
        if (is_array($definition)) {
          $this->validateProperty($definition, $keyword . '.' . $name, $problems);
        }
      }
    }
  }

  /**
   * Returns a path for people, naming the top level.
   */
  protected function pathLabel(string $path): string {
    return $path === '' ? (string) $this->t('The top level') : $path;
  }

  /**
   * Describes the properties of an object schema.
   */
  protected function describeObject(array $object, int $depth): array {
    $rows = [];
    foreach ((array) ($object['properties'] ?? []) as $name => $property) {
      $property = (array) $property;
      // A field that is only one thing or null is shown as that thing.
      $alternatives = $this->alternatives($property);
      $shape = count($alternatives) === 1 ? $alternatives[0] : $property;
      $types = (array) ($shape['type'] ?? 'string');
      $rows[] = [
        'name' => (string) $name,
        'type' => $this->typeLabel($property),
        'required' => !$this->acceptsNull($property),
        'description' => (string) ($property['description'] ?? $shape['description'] ?? ''),
        'depth' => $depth,
      ];
      if (in_array('object', $types, TRUE)) {
        $rows = array_merge($rows, $this->describeObject($shape, $depth + 1));
      }
      elseif (in_array('array', $types, TRUE) && in_array('object', (array) ($shape['items']['type'] ?? []), TRUE)) {
        $rows = array_merge($rows, $this->describeObject($shape['items'], $depth + 1));
      }
    }
    return $rows;
  }

  /**
   * Returns a label for the type of a property, as safe HTML.
   *
   * Values from the schema are escaped once, by the placeholders. Labels put
   * inside other labels are already escaped, so they are marked as markup to
   * not be escaped again.
   */
  protected function typeLabel(array $property): string {
    if (!empty($property['enum'])) {
      return (string) $this->t('One of: @values', ['@values' => implode(', ', array_filter(array_map('strval', $property['enum']), 'strlen'))]);
    }
    if (isset($property['$ref']) && is_string($property['$ref'])) {
      $target = substr($property['$ref'], (int) strrpos($property['$ref'], '/') + 1);
      return in_array($target, ['', '#'], TRUE)
        ? (string) $this->t('Same as the whole answer')
        : (string) $this->t('Same as @name', ['@name' => $target]);
    }
    if (isset($property['anyOf']) || isset($property['oneOf'])) {
      $labels = array_map(fn ($alternative) => $this->typeLabel($alternative), $this->alternatives($property));
      if (count($labels) === 1) {
        return $labels[0];
      }
      return (string) $this->t('Any of: @types', ['@types' => Markup::create(implode(', ', $labels))]);
    }
    $types = array_values(array_diff((array) ($property['type'] ?? 'string'), ['null']));
    $type = $types[0] ?? 'string';
    return match ($type) {
      'integer' => (string) $this->t('Whole number'),
      'number' => (string) $this->t('Number'),
      'boolean' => (string) $this->t('Yes or no'),
      'object' => (string) $this->t('Group'),
      // Only the first letter, so values and names in the label keep theirs.
      'array' => (string) $this->t('List of @type', ['@type' => Markup::create(Unicode::lcfirst($this->typeLabel((array) ($property['items'] ?? ['type' => 'string']))))]),
      default => (string) $this->t('Text'),
    };
  }

}
