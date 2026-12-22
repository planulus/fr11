<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Kernel\Service\JsonSchemaGenerator;

use Drupal\KernelTests\KernelTestBase;
use Drupal\ai\Service\JsonSchemaGenerator\JsonSchemaGenerator;
use JsonSchema\Validator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests writing JSON schemas with AI.
 */
#[Group('ai')]
#[RunTestsInSeparateProcesses]
final class JsonSchemaGeneratorTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'file', 'key', 'ai'];

  /**
   * Returns a generator whose model replies with the given text.
   */
  private function generator(string $reply, ?array &$prompts = NULL): JsonSchemaGenerator {
    $prompts = [];
    return new class(
      $this->container->get('ai.provider'),
      $this->container->get('entity_type.manager'),
      $this->container->get('entity_field.manager'),
      $reply,
      $prompts,
    ) extends JsonSchemaGenerator {

      /**
       * Keeps the reply and collects the prompts.
       */
      public function __construct($provider_manager, $entity_type_manager, $entity_field_manager, private string $reply, private array &$prompts) {
        parent::__construct($provider_manager, $entity_type_manager, $entity_field_manager);
      }

      /**
       * {@inheritdoc}
       */
      protected function callModel(string $system, string $prompt): string {
        $this->prompts[] = $prompt;
        return $this->reply;
      }

    };
  }

  /**
   * Tests that optional fields become nullable and every object is strict.
   */
  public function testNormalize(): void {
    $changes = [];
    $schema = $this->generator('')->normalize([
      'type' => 'object',
      'properties' => [
        'name' => ['type' => 'string'],
        'capacity' => ['type' => 'integer'],
        'price' => [
          'type' => 'object',
          'properties' => [
            'amount' => ['type' => 'number'],
            'currency' => ['type' => 'string'],
          ],
          'required' => ['amount'],
        ],
        'colors' => ['type' => 'array', 'items' => ['type' => 'string']],
        'size' => ['type' => 'string', 'enum' => ['s', 'm']],
        'tags' => [
          'type' => ['array', 'null'],
          'items' => [
            'type' => 'object',
            'properties' => ['label' => ['type' => 'string']],
          ],
        ],
      ],
      'required' => ['name', 'price', 'gone'],
    ], $changes);
    $this->assertSame('response', $schema['name']);
    $this->assertTrue($schema['strict']);
    $body = $schema['schema'];
    $this->assertSame(['name', 'capacity', 'price', 'colors', 'size', 'tags'], $body['required']);
    $this->assertFalse($body['additionalProperties']);
    $this->assertSame('string', $body['properties']['name']['type']);
    $this->assertSame(['integer', 'null'], $body['properties']['capacity']['type']);
    $this->assertSame(['array', 'null'], $body['properties']['colors']['type']);
    $this->assertSame(['array', 'null'], $body['properties']['tags']['type']);
    $this->assertSame(['amount', 'currency'], $body['properties']['price']['required']);
    $this->assertSame(['string', 'null'], $body['properties']['price']['properties']['currency']['type']);
    $this->assertFalse($body['properties']['price']['additionalProperties']);
    $this->assertSame(['label'], $body['properties']['tags']['items']['required']);
    $this->assertFalse($body['properties']['tags']['items']['additionalProperties']);
    // Null is a choice too, or a missing size would fail the schema.
    $this->assertSame(['s', 'm', NULL], $body['properties']['size']['enum']);

    // Every rewrite is listed for people.
    $this->assertSame([
      'Put the schema under name, strict and schema keys.',
      'Removed gone from required. There is no such field.',
      'capacity was optional. It is now required and accepts null.',
      'price.currency was optional. It is now required and accepts null.',
      'price no longer allows extra fields.',
      'colors was optional. It is now required and accepts null.',
      'size was optional. It is now required and accepts null.',
      'tags[].label was optional. It is now required and accepts null.',
      'tags[] no longer allows extra fields.',
      'tags is now listed as required. It already accepts null.',
      'The top level no longer allows extra fields.',
    ], $changes);
    $this->assertSame([], $this->generator('')->validate($schema));

    // A schema that already follows the rules is left alone.
    $this->assertSame($schema, $this->generator('')->normalize($schema, $changes));
    $this->assertSame([], $changes);
  }

  /**
   * Tests that problems normalize() cannot fix are reported.
   */
  public function testValidate(): void {
    $generator = $this->generator('');
    $problems = $generator->validate([
      'type' => 'object',
      'properties' => [
        'when' => ['type' => 'date'],
        'kind' => ['enum' => []],
        'either' => ['allOf' => [['type' => 'string']]],
        'list' => ['type' => 'array'],
        'one' => ['oneOf' => [['type' => 'string'], ['type' => 'null']]],
        'linked' => ['$ref' => '#'],
      ],
      'required' => ['when', 'gone'],
    ]);
    $this->assertSame([
      'The top level must list every field as required.',
      'The top level lists fields as required that it does not have: gone.',
      'The top level must not allow extra fields.',
      'when has an unknown type: date.',
      'kind has an empty list of choices.',
      'either uses allOf, which strict mode does not support.',
      'either has no type.',
      'list needs an item type.',
      'one uses oneOf, which strict mode does not support.',
    ], $problems);
    $this->assertSame(['The top level must be an object with fields.'], $generator->validate(['type' => 'array']));
    $this->assertSame('OpenAI strict mode', $generator->getRulesLabel());
  }

  /**
   * Tests that a schema without an object at the top is refused.
   */
  public function testNormalizeRefusesNonObjects(): void {
    $this->expectException(\RuntimeException::class);
    $this->generator('')->normalize(['type' => 'array', 'items' => ['type' => 'string']]);
  }

  /**
   * Tests generating from a reply with a code fence and words around it.
   */
  public function testGenerate(): void {
    $reply = "Here you go:\n```json\n{\"name\": \"Product Data\", \"strict\": true, \"schema\": {\"type\": \"object\", \"properties\": {\"name\": {\"type\": \"string\", \"description\": \"Product name\"}, \"price\": {\"type\": \"object\", \"properties\": {\"amount\": {\"type\": \"number\"}}, \"required\": [\"amount\"]}, \"colors\": {\"type\": \"array\", \"items\": {\"type\": \"string\"}}, \"size\": {\"type\": \"string\", \"enum\": [\"s\", \"m\"]}}, \"required\": [\"name\", \"price\"]}}\n```";
    $prompts = [];
    $generator = $this->generator($reply, $prompts);
    $changes = [];
    $schema = $generator->generate('A product', [
      'example' => '{"name": "Tent"}',
      'current_schema' => '{"type": "object"}',
    ], $changes);
    $this->assertSame('product_data', $schema['name']);
    $this->assertContains('Named the schema product_data.', $changes);
    $this->assertContains('colors was optional. It is now required and accepts null.', $changes);
    $this->assertStringContainsString("The answer should contain:\nA product", $prompts[0]);
    $this->assertStringContainsString("Here is an example of the answer:\n{\"name\": \"Tent\"}", $prompts[0]);
    $this->assertStringContainsString("Start from this existing schema", $prompts[0]);

    $fields = $generator->describeFields($schema);
    $this->assertSame([
      ['name' => 'name', 'type' => 'Text', 'required' => TRUE, 'description' => 'Product name', 'depth' => 0],
      ['name' => 'price', 'type' => 'Group', 'required' => TRUE, 'description' => '', 'depth' => 0],
      ['name' => 'amount', 'type' => 'Number', 'required' => TRUE, 'description' => '', 'depth' => 1],
      ['name' => 'colors', 'type' => 'List of text', 'required' => FALSE, 'description' => '', 'depth' => 0],
      ['name' => 'size', 'type' => 'One of: s, m', 'required' => FALSE, 'description' => '', 'depth' => 0],
    ], $fields);

    // A change request sends the previous schema along.
    $generator->generate('A product', ['previous' => $schema, 'change' => 'Add a SKU']);
    $this->assertStringContainsString('Start from this schema you wrote before', $prompts[1]);
    $this->assertStringContainsString("Change it like this:\nAdd a SKU", $prompts[1]);
  }

  /**
   * Tests that a reply without JSON is an error people can read.
   */
  public function testGenerateWithoutJson(): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('The model did not return a JSON schema.');
    $this->generator('I cannot help with that.')->generate('A product');
  }

  /**
   * Tests that without a chat model nothing is available.
   */
  public function testNoModel(): void {
    $generator = $this->container->get('ai.json_schema_generator');
    $this->assertFalse($generator->isAvailable());
    $this->assertSame('', $generator->getModelLabel());
    $this->expectException(\RuntimeException::class);
    $generator->generate('A product');
  }

  /**
   * Tests that objects without properties, or with numeric names, stay objects.
   */
  public function testEncodeKeepsObjects(): void {
    $generator = $this->generator('');
    $changes = [];
    $schema = $generator->normalize([
      'type' => 'object',
      'properties' => [
        'price' => ['type' => 'object', 'properties' => []],
        'ranks' => [
          'type' => 'object',
          'properties' => ['0' => ['type' => 'string'], '1' => ['type' => 'string']],
          'required' => ['0', '1'],
        ],
      ],
      'required' => ['price', 'ranks'],
    ], $changes);
    $json = $generator->encode($schema);

    $this->assertStringNotContainsString('"properties": []', $json);
    $this->assertStringNotContainsString('"properties": [', $json);
    $decoded = json_decode($json, FALSE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('response', $decoded->name);
    $this->assertInstanceOf(\stdClass::class, $decoded->schema->properties->price->properties);
    $this->assertSame([], get_object_vars($decoded->schema->properties->price->properties));
    $this->assertStringContainsString('"0": {', $json);
    $this->assertCount(2, get_object_vars($decoded->schema->properties->ranks->properties));
    $this->assertSame([], $generator->validate(json_decode($json, TRUE)));
    // The JSON is pretty-printed for the field and keeps non-ASCII as is.
    $this->assertStringContainsString("\n", $json);
    $this->assertStringContainsString('"additionalProperties": false', $json);
  }

  /**
   * Tests that a list of choices or alternatives does not get a type invented.
   */
  public function testNullableWithoutType(): void {
    $changes = [];
    $schema = $this->generator('')->normalize([
      'type' => 'object',
      'properties' => [
        'size' => ['enum' => ['s', 'm']],
        'count' => ['enum' => [1, 2]],
        'typed' => ['type' => 'string', 'enum' => ['a']],
        'either' => ['anyOf' => [['type' => 'string'], ['type' => 'integer']]],
        'nullable' => ['anyOf' => [['type' => 'string'], ['type' => 'null']]],
        'one' => ['oneOf' => [['type' => 'string']]],
        'linked' => ['$ref' => '#/$defs/thing'],
      ],
      'required' => [],
    ], $changes);
    $properties = $schema['schema']['properties'];

    $this->assertArrayNotHasKey('type', $properties['size']);
    $this->assertSame(['s', 'm', NULL], $properties['size']['enum']);
    $this->assertArrayNotHasKey('type', $properties['count']);
    $this->assertSame([1, 2, NULL], $properties['count']['enum']);
    $this->assertSame(['string', 'null'], $properties['typed']['type']);
    $this->assertSame(['a', NULL], $properties['typed']['enum']);
    $this->assertSame([['type' => 'string'], ['type' => 'integer'], ['type' => 'null']], $properties['either']['anyOf']);
    $this->assertSame([['type' => 'string'], ['type' => 'null']], $properties['nullable']['anyOf']);
    $this->assertSame([['type' => 'string'], ['type' => 'null']], $properties['one']['anyOf']);
    // Nothing can be added next to a reference, so it becomes an alternative.
    $this->assertSame(['anyOf' => [['$ref' => '#/$defs/thing'], ['type' => 'null']]], $properties['linked']);
    $this->assertContains('linked was optional. It is now required and accepts null.', $changes);
    $this->assertNotContains('linked is now listed as required. It already accepts null.', $changes);
    $this->assertContains('size was optional. It is now required and accepts null.', $changes);
    $this->assertContains('nullable is now listed as required. It already accepts null.', $changes);
    // The result passes the strict check.
    $this->assertSame([], $this->generator('')->validate($schema));

    // Fields that accept null without a null type can be empty.
    $fields = array_column($this->generator('')->describeFields($schema), NULL, 'name');
    foreach (['size', 'count', 'typed', 'either', 'nullable', 'one', 'linked'] as $name) {
      $this->assertFalse($fields[$name]['required'], $name);
    }
    $this->assertSame('One of: 1, 2', $fields['count']['type']);
    $this->assertSame('Any of: Text, Whole number', $fields['either']['type']);
    $this->assertSame('Text', $fields['nullable']['type']);
    $this->assertSame('Same as thing', $fields['linked']['type']);
  }

  /**
   * Tests that a required field without a null type stays required.
   */
  public function testDescribeRequiredWithoutType(): void {
    $generator = $this->generator('');
    $schema = $generator->normalize([
      'type' => 'object',
      'properties' => [
        'size' => ['enum' => ['s', 'm']],
        'either' => ['anyOf' => [['type' => 'string'], ['type' => 'integer']]],
        'linked' => ['$ref' => '#'],
        'picked' => ['type' => ['string', 'null'], 'enum' => ['a']],
      ],
      'required' => ['size', 'either', 'linked', 'picked'],
    ]);
    $fields = array_column($generator->describeFields($schema), NULL, 'name');
    $this->assertTrue($fields['size']['required']);
    // The type allows null, but the list of choices does not.
    $this->assertTrue($fields['picked']['required']);
    $this->assertTrue($fields['either']['required']);
    $this->assertTrue($fields['linked']['required']);
    $this->assertSame('Same as the whole answer', $fields['linked']['type']);
  }

  /**
   * Tests that objects inside anyOf and definitions are made strict too.
   */
  public function testStrictInsideAnyOfAndDefinitions(): void {
    $generator = $this->generator('');
    $address = [
      'type' => 'object',
      'properties' => ['street' => ['type' => 'string'], 'city' => ['type' => 'string']],
      'required' => ['street'],
    ];
    $loose = [
      'type' => 'object',
      'properties' => [
        'home' => ['anyOf' => [$address, ['type' => 'null']]],
        'work' => ['$ref' => '#/$defs/address'],
        'billing' => ['oneOf' => [$address, ['type' => 'null']]],
      ],
      'required' => ['home', 'work', 'billing'],
      'additionalProperties' => FALSE,
      '$defs' => ['address' => $address],
    ];
    // The check looks inside anyOf and definitions.
    $this->assertSame([
      'home must list every field as required.',
      'home must not allow extra fields.',
      'billing uses oneOf, which strict mode does not support.',
      'billing must list every field as required.',
      'billing must not allow extra fields.',
      '$defs.address must list every field as required.',
      '$defs.address must not allow extra fields.',
    ], $generator->validate($loose));

    $changes = [];
    $schema = $generator->normalize($loose, $changes);
    $body = $schema['schema'];
    $this->assertSame(['street', 'city'], $body['$defs']['address']['required']);
    $this->assertFalse($body['$defs']['address']['additionalProperties']);
    $this->assertSame(['street', 'city'], $body['properties']['home']['anyOf'][0]['required']);
    $this->assertFalse($body['properties']['home']['anyOf'][0]['additionalProperties']);
    $this->assertSame(['type' => 'null'], $body['properties']['home']['anyOf'][1]);
    $this->assertContains('$defs.address.city was optional. It is now required and accepts null.', $changes);
    $this->assertContains('home.city was optional. It is now required and accepts null.', $changes);
    $this->assertSame(['street', 'city'], $body['properties']['billing']['anyOf'][0]['required']);
    $this->assertFalse($body['properties']['billing']['anyOf'][0]['additionalProperties']);
    $this->assertSame([], $generator->validate($schema));

    // The nested fields of an object or null are shown under it.
    $this->assertSame([
      ['name' => 'home', 'type' => 'Group', 'required' => FALSE, 'description' => '', 'depth' => 0],
      ['name' => 'street', 'type' => 'Text', 'required' => TRUE, 'description' => '', 'depth' => 1],
      ['name' => 'city', 'type' => 'Text', 'required' => FALSE, 'description' => '', 'depth' => 1],
      ['name' => 'work', 'type' => 'Same as address', 'required' => TRUE, 'description' => '', 'depth' => 0],
      ['name' => 'billing', 'type' => 'Group', 'required' => FALSE, 'description' => '', 'depth' => 0],
      ['name' => 'street', 'type' => 'Text', 'required' => TRUE, 'description' => '', 'depth' => 1],
      ['name' => 'city', 'type' => 'Text', 'required' => FALSE, 'description' => '', 'depth' => 1],
    ], $generator->describeFields($schema));
  }

  /**
   * Tests that fields without a type get the type their keywords show.
   */
  public function testTypeFromKeywords(): void {
    $changes = [];
    $schema = $this->generator('')->normalize([
      'type' => 'object',
      'properties' => [
        'price' => ['properties' => ['amount' => ['type' => 'number']]],
        'tags' => ['items' => ['type' => 'string']],
        'kind' => ['const' => 'tent'],
        'version' => ['const' => 2],
      ],
      'required' => ['kind'],
    ], $changes);
    $properties = $schema['schema']['properties'];

    $this->assertSame(['object', 'null'], $properties['price']['type']);
    $this->assertSame(['amount'], $properties['price']['required']);
    $this->assertFalse($properties['price']['additionalProperties']);
    $this->assertSame(['array', 'null'], $properties['tags']['type']);
    $this->assertSame(['enum' => ['tent']], $properties['kind']);
    $this->assertSame(['enum' => [2, NULL]], $properties['version']);
    $this->assertContains('price had no type and is now a group of fields.', $changes);
    $this->assertContains('tags had no type and is now a list.', $changes);
    $this->assertContains('kind had one fixed value and is now a list with one choice.', $changes);
    $this->assertSame([], $this->generator('')->validate($schema));
  }

  /**
   * Tests that values from the schema are escaped once in the labels.
   */
  public function testLabelsEscapeOnce(): void {
    $generator = $this->generator('');
    $changes = [];
    $schema = $generator->normalize([
      'type' => 'object',
      'properties' => [
        'team' => ['type' => 'string', 'enum' => ['R&D', '<b>Sales</b>']],
        'teams' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['R&D']]],
        'r&d' => ['type' => 'string'],
      ],
      'required' => ['team', 'teams'],
    ], $changes);
    $fields = array_column($generator->describeFields($schema), NULL, 'name');
    $this->assertSame('One of: R&amp;D, &lt;b&gt;Sales&lt;/b&gt;', $fields['team']['type']);
    // Only the first letter of the item label is lowercased, not the values.
    $this->assertSame('List of one of: R&amp;D', $fields['teams']['type']);
    $this->assertSame('r&d', $fields['r&d']['name']);
    $this->assertContains('r&amp;d was optional. It is now required and accepts null.', $changes);
  }

  /**
   * Tests that a list without an item type becomes a list of text.
   */
  public function testEmptyItemsBecomeText(): void {
    $changes = [];
    $schema = $this->generator('')->normalize([
      'type' => 'object',
      'properties' => [
        'colors' => ['type' => 'array', 'items' => []],
        'sizes' => ['type' => 'array'],
      ],
      'required' => ['colors', 'sizes'],
    ], $changes);
    $this->assertSame(['type' => 'string'], $schema['schema']['properties']['colors']['items']);
    $this->assertSame(['type' => 'string'], $schema['schema']['properties']['sizes']['items']);
    $this->assertContains('colors had no item type and is now a list of text.', $changes);
    $this->assertContains('sizes had no item type and is now a list of text.', $changes);
    $this->assertStringNotContainsString('"items": []', $this->generator('')->encode($schema));
  }

  /**
   * Returns whether a JSON Schema validator accepts a value for a schema.
   */
  private function passes(mixed $value, array $schema): bool {
    $data = json_decode(json_encode($value, JSON_THROW_ON_ERROR), FALSE, 512, JSON_THROW_ON_ERROR);
    $schema = json_decode($this->generator('')->encode($schema), FALSE, 512, JSON_THROW_ON_ERROR);
    $validator = new Validator();
    $validator->validate($data, $schema);
    return $validator->isValid();
  }

  /**
   * Tests that optional fields really accept null, and the table says so.
   */
  public function testNullIsAccepted(): void {
    $generator = $this->generator('');
    $schema = $generator->normalize([
      'type' => 'object',
      'properties' => [
        'name' => ['type' => 'string'],
        'status' => ['type' => 'string', 'anyOf' => [['enum' => ['draft', 'published']]]],
        'size' => ['enum' => ['s', 'm']],
        'typed' => ['type' => 'string', 'enum' => ['a']],
        'either' => ['anyOf' => [['type' => 'string'], ['type' => 'integer']]],
        'one' => ['oneOf' => [['type' => 'string'], ['type' => 'integer']]],
        'kind' => ['const' => 'tent'],
        'linked' => ['$ref' => '#/$defs/address'],
        'meta' => ['type' => 'object'],
        'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
      ],
      'required' => ['name'],
      '$defs' => [
        'address' => ['type' => 'object', 'properties' => ['city' => ['type' => 'string']]],
      ],
    ]);
    $body = $schema['schema'];
    $this->assertSame([], $generator->validate($schema));

    $fields = array_column($generator->describeFields($schema), NULL, 'name');
    $answer = [];
    foreach ($body['properties'] as $name => $property) {
      $accepts = $this->passes(NULL, $property + ['$defs' => $body['$defs']]);
      $this->assertSame($name !== 'name', $accepts, $name);
      // The table shows what the schema does.
      $this->assertSame(!$accepts, $fields[$name]['required'], $name);
      $answer[$name] = NULL;
    }
    $this->assertTrue($this->passes(['name' => 'Tent'] + $answer, $body));
    $this->assertFalse($this->passes($answer, $body));
    // The choices still hold.
    $this->assertTrue($this->passes('draft', $body['properties']['status']));
    $this->assertFalse($this->passes('archived', $body['properties']['status']));
  }

  /**
   * Tests that "definitions" and objects without fields are made strict.
   */
  public function testDefinitionsAndObjectsWithoutFields(): void {
    $generator = $this->generator('');
    $loose = [
      'type' => 'object',
      'properties' => [
        'home' => ['$ref' => '#/definitions/addr'],
        'meta' => ['type' => 'object'],
        'notes' => ['type' => 'array', 'items' => ['type' => 'object']],
      ],
      'required' => ['home', 'meta', 'notes'],
      'additionalProperties' => FALSE,
      'definitions' => [
        'addr' => ['type' => 'object', 'properties' => ['c' => ['type' => 'string']]],
      ],
    ];
    $this->assertSame([
      'meta must not allow extra fields.',
      'notes[] must not allow extra fields.',
      'definitions.addr must list every field as required.',
      'definitions.addr must not allow extra fields.',
    ], $generator->validate($loose));

    $changes = [];
    $schema = $generator->normalize($loose, $changes);
    $body = $schema['schema'];
    $this->assertSame(['c'], $body['definitions']['addr']['required']);
    $this->assertFalse($body['definitions']['addr']['additionalProperties']);
    $this->assertSame(['string', 'null'], $body['definitions']['addr']['properties']['c']['type']);
    foreach ([$body['properties']['meta'], $body['properties']['notes']['items']] as $object) {
      $this->assertSame([], $object['properties']);
      $this->assertSame([], $object['required']);
      $this->assertFalse($object['additionalProperties']);
    }
    $this->assertContains('definitions.addr.c was optional. It is now required and accepts null.', $changes);
    $this->assertContains('meta had no fields. It is now an empty group, as strict mode does not allow extra fields.', $changes);
    $this->assertNotContains('meta no longer allows extra fields.', $changes);
    $this->assertSame([], $generator->validate($schema));
    $this->assertTrue($this->passes(['home' => ['c' => NULL], 'meta' => new \stdClass(), 'notes' => []], $body));
    $this->assertFalse($this->passes(['home' => ['c' => NULL, 'd' => 1], 'meta' => new \stdClass(), 'notes' => []], $body));
  }

  /**
   * Tests that empty definition maps are written as JSON objects.
   */
  public function testEncodeKeepsDefinitionsObjects(): void {
    $json = $this->generator('')->encode([
      'name' => 'response',
      'strict' => TRUE,
      'schema' => [
        'type' => 'object',
        'properties' => [],
        'required' => [],
        'additionalProperties' => FALSE,
        '$defs' => [],
        'definitions' => [],
      ],
    ]);
    $this->assertStringNotContainsString('": []', str_replace('"required": []', '', $json));
    $decoded = json_decode($json, FALSE, 512, JSON_THROW_ON_ERROR);
    $this->assertInstanceOf(\stdClass::class, $decoded->schema->{'$defs'});
    $this->assertInstanceOf(\stdClass::class, $decoded->schema->definitions);
  }

  /**
   * Tests that oneOf becomes anyOf only when its choices cannot overlap.
   */
  public function testOneOf(): void {
    $generator = $this->generator('');
    $address = ['type' => 'object', 'properties' => ['city' => ['type' => 'string']]];
    $loose = [
      'type' => 'object',
      'properties' => [
        'id' => ['oneOf' => [['type' => 'string'], ['type' => 'integer'], ['type' => 'null']]],
        'amount' => ['oneOf' => [['type' => 'integer'], ['type' => 'number']]],
        'place' => ['oneOf' => [$address, $address]],
        'mixed' => ['oneOf' => [['type' => 'string'], ['enum' => ['a']]]],
      ],
      'required' => ['id', 'amount', 'place', 'mixed'],
      'additionalProperties' => FALSE,
    ];
    $this->assertContains('id uses oneOf, which strict mode does not support.', $generator->validate($loose));

    $changes = [];
    $schema = $generator->normalize($loose, $changes);
    $properties = $schema['schema']['properties'];
    // Choices that cannot overlap accept the same values with anyOf.
    $this->assertSame(['anyOf' => [['type' => 'string'], ['type' => 'integer'], ['type' => 'null']]], $properties['id']);
    $this->assertSame(['id used oneOf, which strict mode does not support. Its choices cannot overlap, so it now uses anyOf.'], array_values(array_filter($changes, fn ($change) => str_contains($change, 'oneOf'))));
    // 1 is a whole number and a number, so oneOf rejects it and anyOf would
    // not. Such choices are left as they are and reported.
    foreach (['amount', 'place', 'mixed'] as $name) {
      $this->assertArrayHasKey('oneOf', $properties[$name], $name);
    }
    $this->assertSame([
      'amount uses oneOf, which strict mode does not support.',
      'place uses oneOf, which strict mode does not support.',
      'mixed uses oneOf, which strict mode does not support.',
    ], $generator->validate($schema));
  }

}
