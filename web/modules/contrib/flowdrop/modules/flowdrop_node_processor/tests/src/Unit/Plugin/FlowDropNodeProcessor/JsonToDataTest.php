<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\JsonToData;
use PHPUnit\Framework\TestCase;

/**
 * Tests the JsonToData node processor.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(JsonToData::class)]
class JsonToDataTest extends TestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Creates a JsonToData processor instance.
   *
   * @return \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\JsonToData
   *   The processor instance.
   */
  private function createProcessor(): JsonToData {
    return new JsonToData([], 'json_to_data', ['id' => 'json_to_data']);
  }

  // -----------------------------------------------------------------------
  // Strict mode tests (assert-or-fail: throws on invalid input)
  // -----------------------------------------------------------------------

  /**
   * Tests strict mode decodes a valid JSON object.
   */
  public function testStrictModeValidJsonObject(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'json' => '{"name": "Alice", "age": 30}',
      'parse_mode' => 'strict',
    ]));

    $this->assertSame('Alice', $this->assertArrayPath($result, 'data.name'));
    $this->assertSame(30, $this->assertArrayPath($result, 'data.age'));
  }

  /**
   * Tests strict mode decodes a valid JSON array.
   */
  public function testStrictModeValidJsonArray(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'json' => '[1, 2, 3]',
      'parse_mode' => 'strict',
    ]));

    $this->assertSame([1, 2, 3], $result['data']);
  }

  /**
   * Tests strict mode accepts a valid JSON scalar.
   */
  public function testStrictModeAcceptsScalar(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'json' => '123',
      'parse_mode' => 'strict',
    ]));

    $this->assertSame(123, $result['data']);
  }

  /**
   * Tests strict mode throws on invalid JSON.
   *
   * A parse failure surfaces as a \RuntimeException, which NodeRuntimeService
   * converts to an error-status output for the orchestrator to route or fail.
   */
  public function testStrictModeInvalidJsonThrows(): void {
    $processor = $this->createProcessor();
    $this->expectException(\RuntimeException::class);
    $processor->process(new ParameterBag([
      'json' => 'not valid json at all',
      'parse_mode' => 'strict',
    ]));
  }

  /**
   * Tests strict mode throws on empty string input.
   */
  public function testStrictModeEmptyStringThrows(): void {
    $processor = $this->createProcessor();
    $this->expectException(\RuntimeException::class);
    $processor->process(new ParameterBag([
      'json' => '',
      'parse_mode' => 'strict',
    ]));
  }

  /**
   * Tests strict mode throws on non-string, non-array input.
   */
  public function testStrictModeNonStringThrows(): void {
    $processor = $this->createProcessor();
    $this->expectException(\RuntimeException::class);
    $processor->process(new ParameterBag([
      'json' => 42,
      'parse_mode' => 'strict',
    ]));
  }

  /**
   * Tests strict mode passes through an already-decoded array.
   */
  public function testStrictModePassesThroughDecodedArray(): void {
    $processor = $this->createProcessor();
    $input = ['key' => 'value', 'nested' => [1, 2, 3]];
    $result = $processor->process(new ParameterBag([
      'json' => $input,
      'parse_mode' => 'strict',
    ]));

    $this->assertSame($input, $result['data']);
  }

  /**
   * Tests strict mode emits only the data key (no success/parse_source).
   */
  public function testStrictModeEmitsOnlyData(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'json' => '{"x": 1}',
      'parse_mode' => 'strict',
    ]));

    $this->assertArrayHasKey('data', $result);
    $this->assertArrayNotHasKey('success', $result);
    $this->assertArrayNotHasKey('parse_source', $result);
  }

  /**
   * Tests strict mode is the default when parse_mode is omitted.
   */
  public function testStrictModeIsDefault(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'json' => '{"default": true}',
    ]));

    $this->assertTrue($this->assertArrayPath($result, 'data.default'));
    $this->assertArrayNotHasKey('success', $result);
    $this->assertArrayNotHasKey('parse_source', $result);
  }

  // -----------------------------------------------------------------------
  // Tolerant mode tests
  // -----------------------------------------------------------------------

  /**
   * Tests tolerant mode decodes direct valid JSON.
   */
  public function testTolerantModeDirectJson(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'json' => '{"title": "Hello", "body": "World"}',
      'parse_mode' => 'tolerant',
    ]));

    $this->assertTrue($result['success']);
    $this->assertSame('Hello', $this->assertArrayPath($result, 'data.title'));
    $this->assertSame('direct', $result['parse_source']);
  }

  /**
   * Tests tolerant mode extracts JSON from a markdown ```json code fence.
   */
  public function testTolerantModeExtractsFromJsonCodeFence(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'json' => "Here is the data:\n\n```json\n{\"title\": \"Extracted\"}\n```\n",
      'parse_mode' => 'tolerant',
    ]));

    $this->assertTrue($result['success']);
    $this->assertSame('Extracted', $this->assertArrayPath($result, 'data.title'));
    $this->assertSame('code_fence', $result['parse_source']);
  }

  /**
   * Tests tolerant mode extracts JSON from a plain ``` code fence.
   */
  public function testTolerantModeExtractsFromPlainCodeFence(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'json' => "```\n{\"key\": \"value\"}\n```",
      'parse_mode' => 'tolerant',
    ]));

    $this->assertTrue($result['success']);
    $this->assertSame('value', $this->assertArrayPath($result, 'data.key'));
    $this->assertSame('code_fence', $result['parse_source']);
  }

  /**
   * Tests tolerant mode returns failure when fence contains invalid JSON.
   */
  public function testTolerantModeMalformedFenceReturnsFailure(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'json' => "```json\nnot valid json\n```",
      'parse_mode' => 'tolerant',
    ]));

    $this->assertFalse($result['success']);
    $this->assertNull($result['data']);
    $this->assertNull($result['parse_source']);
  }

  /**
   * Tests tolerant mode includes parse_source in all outputs.
   */
  public function testTolerantModeAlwaysHasParseSource(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'json' => 'not json',
      'parse_mode' => 'tolerant',
    ]));

    $this->assertArrayHasKey('parse_source', $result);
  }

  /**
   * Tests tolerant mode passes through an already-decoded array.
   */
  public function testTolerantModePassesThroughDecodedArray(): void {
    $processor = $this->createProcessor();
    $input = ['already' => 'decoded'];
    $result = $processor->process(new ParameterBag([
      'json' => $input,
      'parse_mode' => 'tolerant',
    ]));

    $this->assertTrue($result['success']);
    $this->assertSame($input, $result['data']);
    $this->assertSame('direct', $result['parse_source']);
  }

  /**
   * Tests tolerant mode with a non-string, non-array input.
   */
  public function testTolerantModeNonStringInputReturnsFailure(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'json' => 42,
      'parse_mode' => 'tolerant',
    ]));

    $this->assertFalse($result['success']);
    $this->assertNull($result['data']);
    $this->assertNull($result['parse_source']);
  }

  /**
   * Tests tolerant mode accepts the valid JSON literal null.
   *
   * The data is NULL but success is TRUE — the flag disambiguates a parsed
   * null from a parse failure.
   */
  public function testTolerantModeAcceptsLiteralNull(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'json' => 'null',
      'parse_mode' => 'tolerant',
    ]));

    $this->assertTrue($result['success']);
    $this->assertNull($result['data']);
    $this->assertSame('direct', $result['parse_source']);
  }

  /**
   * Tests tolerant mode accepts a valid JSON scalar.
   */
  public function testTolerantModeAcceptsScalar(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'json' => '"hello"',
      'parse_mode' => 'tolerant',
    ]));

    $this->assertTrue($result['success']);
    $this->assertSame('hello', $result['data']);
    $this->assertSame('direct', $result['parse_source']);
  }

  /**
   * Tests tolerant mode never reports a parse_source when success is false.
   */
  public function testTolerantModeParseSourceNullOnFailure(): void {
    $processor = $this->createProcessor();

    foreach (['not json', "```json\nbad\n```", ''] as $input) {
      $result = $processor->process(new ParameterBag([
        'json' => $input,
        'parse_mode' => 'tolerant',
      ]));
      $this->assertFalse($result['success']);
      $this->assertNull($result['parse_source']);
    }
  }

  /**
   * Tests output schema data type is an array of valid JSON Schema types.
   */
  public function testOutputSchemaDataTypeIsValid(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getOutputSchema();

    $dataType = $this->assertArrayPath($schema, 'properties.data.type');
    $this->assertIsArray($dataType);
    $this->assertContains('object', $dataType);
    $this->assertContains('array', $dataType);
    $this->assertContains('null', $dataType);
    $this->assertNotContains('mixed', $dataType);
  }

}
