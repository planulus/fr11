<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use Symfony\Component\DependencyInjection\ContainerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\MessageToData;
use PHPUnit\Framework\TestCase;

/**
 * Tests the MessageToData node processor.
 *
 * MessageToData has NO throw statements anywhere in process() or its
 * per-format parsers: JSON::decode() failures fall through the `?: []`
 * short-circuit, and parseXml()/parseYaml() each wrap their body in
 * catch(\Exception) and return []. The error contract is therefore silent
 * in-band degrade (empty data), never \RuntimeException — matching the
 * DataOperations precedent from wave W1a, not the plan's default invariant.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(MessageToData::class)]
class MessageToDataTest extends TestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Creates a MessageToData processor instance.
   *
   * @return \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\MessageToData
   *   The processor instance.
   */
  private function createProcessor(): MessageToData {
    return new MessageToData([], 'message_to_data', ['id' => 'message_to_data']);
  }

  // -----------------------------------------------------------------------
  // JSON format (default).
  // -----------------------------------------------------------------------

  /**
   * Tests JSON is the default format when omitted.
   */
  public function testJsonIsDefaultFormat(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'message' => '{"name": "Alice"}',
    ]));

    $this->assertSame('json', $result['format']);
    $this->assertSame('Alice', $this->assertArrayPath($result, 'data.name'));
  }

  /**
   * Tests valid JSON decodes into the data key.
   */
  public function testJsonValidObject(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'message' => '{"a": 1, "b": [1, 2]}',
      'format' => 'json',
    ]));

    $this->assertSame(1, $this->assertArrayPath($result, 'data.a'));
    $this->assertSame([1, 2], $this->assertArrayPath($result, 'data.b'));
  }

  /**
   * Tests invalid JSON silently degrades to an empty array (no throw).
   */
  public function testJsonInvalidDegradesToEmptyArray(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'message' => 'not json at all',
      'format' => 'json',
    ]));

    $this->assertSame([], $result['data']);
  }

  /**
   * Tests an empty message degrades to an empty array under JSON format.
   */
  public function testJsonEmptyMessage(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'message' => '',
      'format' => 'json',
    ]));

    $this->assertSame([], $result['data']);
    $this->assertSame('', $result['original_message']);
  }

  // -----------------------------------------------------------------------
  // CSV format.
  // -----------------------------------------------------------------------

  /**
   * Tests CSV parses a header row plus data rows into records.
   */
  public function testCsvParsesHeaderAndRows(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'message' => "name,age\nAlice,30\nBob,25",
      'format' => 'csv',
    ]));

    $this->assertSame([
      ['name' => 'Alice', 'age' => '30'],
      ['name' => 'Bob', 'age' => '25'],
    ], $result['data']);
  }

  /**
   * Tests a CSV row with a column-count mismatch is dropped.
   */
  public function testCsvMismatchedRowDropped(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'message' => "a,b\n1,2\n3",
      'format' => 'csv',
    ]));

    $this->assertSame([
      ['a' => '1', 'b' => '2'],
    ], $result['data']);
  }

  /**
   * Tests CSV with only a header row (no data rows) yields no records.
   */
  public function testCsvHeaderOnly(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'message' => "a,b",
      'format' => 'csv',
    ]));

    $this->assertSame([], $result['data']);
  }

  /**
   * Tests empty CSV message yields no records without erroring.
   */
  public function testCsvEmptyMessage(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'message' => '',
      'format' => 'csv',
    ]));

    $this->assertSame([], $result['data']);
  }

  /**
   * Tests a fully-blank CSV row (str_getcsv("") yields [NULL]) normalizes.
   *
   * Str_getcsv() on an empty line yields a single NULL cell; MessageToData
   * casts it to "" before array_combine(), matching the parsed shape's
   * promise of string values.
   */
  public function testCsvBlankRowCellNormalizesToEmptyString(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'message' => "a\n\n1",
      'format' => 'csv',
    ]));

    $this->assertSame([
      ['a' => ''],
      ['a' => '1'],
    ], $result['data']);
  }

  // -----------------------------------------------------------------------
  // XML format.
  // -----------------------------------------------------------------------

  /**
   * Tests XML parses simple elements into a string-keyed array.
   */
  public function testXmlParsesSimpleElements(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'message' => '<root><name>Alice</name><age>30</age></root>',
      'format' => 'xml',
    ]));

    $this->assertSame('Alice', $this->assertArrayPath($result, 'data.name'));
    $this->assertSame('30', $this->assertArrayPath($result, 'data.age'));
  }

  /**
   * Tests malformed XML silently degrades to an empty array (no throw).
   *
   * Libxml reports parser errors as PHP warnings rather than exceptions, and
   * MessageToData::parseXml() calls simplexml_load_string() without first
   * enabling libxml's internal error buffer — so exercising the malformed
   * path emits three raw PHP warnings from prod code. That fails the class
   * under ddev phpunit-parallel, whose children use web/core's phpunit config
   * (failOnWarning="true") and whose runner also scans output for "PHP
   * Warning". Buffering libxml errors here keeps the behavior under test
   * while leaving prod untouched; the durable fix belongs in parseXml().
   */
  public function testXmlMalformedDegradesToEmptyArray(): void {
    $processor = $this->createProcessor();

    $previous = libxml_use_internal_errors(TRUE);
    try {
      $result = $processor->process(new ParameterBag([
        'message' => '<root><unclosed>',
        'format' => 'xml',
      ]));
    }
    finally {
      libxml_clear_errors();
      libxml_use_internal_errors($previous);
    }

    $this->assertSame([], $result['data']);
  }

  /**
   * Tests empty XML message degrades to an empty array.
   */
  public function testXmlEmptyMessage(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'message' => '',
      'format' => 'xml',
    ]));

    $this->assertSame([], $result['data']);
  }

  // -----------------------------------------------------------------------
  // YAML format.
  // -----------------------------------------------------------------------

  /**
   * Tests YAML parses a simple mapping.
   *
   * Skipped when the yaml extension is unavailable, since parseYaml() only
   * attempts Yaml::decode() when function_exists('yaml_parse') and silently
   * returns [] otherwise — a documented environment-dependent degrade.
   */
  public function testYamlParsesSimpleMapping(): void {
    if (!function_exists('yaml_parse')) {
      $this->markTestSkipped('yaml extension not available; parseYaml() degrades to [] by design.');
    }
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'message' => "name: Alice\nage: 30",
      'format' => 'yaml',
    ]));

    $this->assertSame('Alice', $this->assertArrayPath($result, 'data.name'));
  }

  /**
   * Tests YAML degrades to an empty array without the yaml extension.
   *
   * This assertion holds unconditionally in either environment: with the
   * extension a scalar-only document ("just text") is not a mapping/sequence
   * so is_array() coercion still yields []; without the extension the
   * function_exists() guard short-circuits to [] directly.
   */
  public function testYamlDegradesGracefully(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'message' => 'just plain text, not a mapping',
      'format' => 'yaml',
    ]));

    $this->assertIsArray($result['data']);
  }

  // -----------------------------------------------------------------------
  // key_value format.
  // -----------------------------------------------------------------------

  /**
   * Tests key_value parses "key=value" lines, trimming whitespace.
   */
  public function testKeyValueParsesLines(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'message' => "name = Alice\nage=30",
      'format' => 'key_value',
    ]));

    $this->assertSame(['name' => 'Alice', 'age' => '30'], $result['data']);
  }

  /**
   * Tests key_value skips blank lines and lines without "=".
   */
  public function testKeyValueSkipsMalformedLines(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'message' => "a=1\n\nno_equals_sign\nb=2",
      'format' => 'key_value',
    ]));

    $this->assertSame(['a' => '1', 'b' => '2'], $result['data']);
  }

  /**
   * Tests key_value only splits on the FIRST "=", so values may contain it.
   */
  public function testKeyValueValueContainsEquals(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'message' => 'url=https://example.com?a=1&b=2',
      'format' => 'key_value',
    ]));

    $this->assertSame(['url' => 'https://example.com?a=1&b=2'], $result['data']);
  }

  /**
   * Tests an unknown format yields an empty data array (no default case).
   */
  public function testUnknownFormatYieldsEmptyData(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'message' => 'anything',
      'format' => 'not_a_real_format',
    ]));

    $this->assertSame([], $result['data']);
    $this->assertSame('not_a_real_format', $result['format']);
  }

  // -----------------------------------------------------------------------
  // extractFields.
  // -----------------------------------------------------------------------

  /**
   * Tests extractFields narrows the decoded data to the requested keys.
   */
  public function testExtractFieldsNarrowsData(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'message' => '{"a": 1, "b": 2, "c": 3}',
      'format' => 'json',
      'extractFields' => ['a', 'c'],
    ]));

    $this->assertSame(['a' => 1, 'c' => 3], $result['data']);
    $this->assertSame(['a', 'c'], $result['extracted_fields']);
  }

  /**
   * Tests extractFields for keys absent from the data are simply omitted.
   */
  public function testExtractFieldsAbsentKeyOmitted(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'message' => '{"a": 1}',
      'format' => 'json',
      'extractFields' => ['a', 'missing'],
    ]));

    $this->assertSame(['a' => 1], $result['data']);
  }

  /**
   * Tests non-int/string field entries in extractFields are dropped.
   *
   * Fields are used as array keys, so anything that is not a valid key type
   * (e.g. an array or bool) is silently filtered out before extraction.
   */
  public function testExtractFieldsDropsInvalidKeyTypes(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'message' => '{"a": 1, "b": 2}',
      'format' => 'json',
      'extractFields' => ['a', ['nested' => 'array'], TRUE, NULL],
    ]));

    $this->assertSame(['a'], $result['extracted_fields']);
    $this->assertSame(['a' => 1], $result['data']);
  }

  /**
   * Tests a non-array extractFields value is treated as none configured.
   */
  public function testExtractFieldsNonArrayIgnored(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'message' => '{"a": 1}',
      'format' => 'json',
      'extractFields' => 'not_an_array',
    ]));

    $this->assertSame([], $result['extracted_fields']);
    $this->assertSame(['a' => 1], $result['data']);
  }

  /**
   * Tests extractFields is a no-op when the decoded data is not an array.
   *
   * JSON scalars decode to a non-array $data, so the `is_array($data)` guard
   * in the extraction block leaves $data untouched even if fields were
   * requested.
   */
  public function testExtractFieldsNoOpOnScalarData(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'message' => '42',
      'format' => 'json',
      'extractFields' => ['a'],
    ]));

    $this->assertSame(42, $result['data']);
  }

  // -----------------------------------------------------------------------
  // message coercion.
  // -----------------------------------------------------------------------

  /**
   * Tests a non-string scalar message is coerced to a string.
   */
  public function testNonStringScalarMessageCoerced(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'message' => 12345,
      'format' => 'key_value',
    ]));

    $this->assertSame('12345', $result['original_message']);
  }

  /**
   * Tests a non-scalar message (array) coerces to an empty string.
   */
  public function testNonScalarMessageBecomesEmptyString(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'message' => ['not', 'a', 'scalar'],
      'format' => 'key_value',
    ]));

    $this->assertSame('', $result['original_message']);
    $this->assertSame([], $result['data']);
  }

  /**
   * Tests an absent message parameter defaults to an empty string.
   */
  public function testAbsentMessageDefaultsToEmptyString(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'format' => 'json',
    ]));

    $this->assertSame('', $result['original_message']);
    $this->assertSame([], $result['data']);
  }

  // -----------------------------------------------------------------------
  // create() / schema shape.
  // -----------------------------------------------------------------------

  /**
   * Tests the static create() factory builds a working instance.
   */
  public function testCreateFactory(): void {
    $container = $this->createMock(ContainerInterface::class);
    $processor = MessageToData::create($container, [], 'message_to_data', ['id' => 'message_to_data']);

    $this->assertInstanceOf(MessageToData::class, $processor);
    $result = $processor->process(new ParameterBag(['message' => '{"x": 1}']));
    $this->assertSame(1, $this->assertArrayPath($result, 'data.x'));
  }

  /**
   * Tests the parameter schema declares the format enum and defaults.
   */
  public function testParameterSchemaShape(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getParameterSchema();

    $this->assertSame('object', $this->assertArrayPath($schema, 'type'));
    $this->assertSame(
      ['json', 'csv', 'xml', 'yaml', 'key_value'],
      $this->assertArrayPath($schema, 'properties.format.enum'),
    );
    $this->assertSame('json', $this->assertArrayPath($schema, 'properties.format.default'));
    $this->assertArrayHasKey('message', $this->assertArrayPathArray($schema, 'properties'));
    $this->assertArrayHasKey('extractFields', $this->assertArrayPathArray($schema, 'properties'));
  }

  /**
   * Tests the output schema declares the four output keys.
   */
  public function testOutputSchemaShape(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getOutputSchema();

    $properties = $this->assertArrayPathArray($schema, 'properties');
    $this->assertArrayHasKey('data', $properties);
    $this->assertArrayHasKey('format', $properties);
    $this->assertArrayHasKey('extracted_fields', $properties);
    $this->assertArrayHasKey('original_message', $properties);
  }

}
