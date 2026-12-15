<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use Symfony\Component\DependencyInjection\ContainerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\DataToJson;
use PHPUnit\Framework\TestCase;

/**
 * Tests the DataToJson node processor.
 *
 * DataToJson never throws: a value Json::encode() cannot serialize (e.g. a
 * NAN float, or a resource) degrades in-band to the literal string "{}"
 * with success = FALSE. There is no error-edge contract to pin here.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(DataToJson::class)]
class DataToJsonTest extends TestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Creates a DataToJson processor instance.
   *
   * @return \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\DataToJson
   *   The processor instance.
   */
  private function createProcessor(): DataToJson {
    return new DataToJson([], 'data_to_json', ['id' => 'data_to_json']);
  }

  /**
   * Tests the static factory constructs a processor.
   */
  public function testCreateReturnsInstance(): void {
    $container = $this->createMock(ContainerInterface::class);
    $processor = DataToJson::create($container, [], 'data_to_json', ['id' => 'data_to_json']);
    $this->assertInstanceOf(DataToJson::class, $processor);
  }

  /**
   * Tests an array input encodes to a JSON object string.
   */
  public function testArrayInputEncodesToJsonObject(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'data' => ['name' => 'Alice', 'age' => 30],
    ]));

    $this->assertSame('{"name":"Alice","age":30}', $result['json']);
    $this->assertTrue($result['success']);
  }

  /**
   * Tests a list input encodes to a JSON array string.
   */
  public function testListInputEncodesToJsonArray(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'data' => [1, 2, 3],
    ]));

    $this->assertSame('[1,2,3]', $result['json']);
    $this->assertTrue($result['success']);
  }

  /**
   * Tests a scalar input encodes to its JSON scalar form.
   */
  public function testScalarInputEncodesToJsonScalar(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'data' => 'hello',
    ]));

    $this->assertSame('"hello"', $result['json']);
    $this->assertTrue($result['success']);
  }

  /**
   * Tests a NULL input encodes to the JSON literal "null".
   *
   * That is a non-empty string, so success is still TRUE.
   */
  public function testNullInputEncodesToJsonNullAndSucceeds(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'data' => NULL,
    ]));

    $this->assertSame('null', $result['json']);
    $this->assertTrue($result['success']);
  }

  /**
   * Tests a missing "data" parameter behaves the same as an explicit NULL.
   */
  public function testMissingDataBehavesAsNull(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([]));

    $this->assertSame('null', $result['json']);
    $this->assertTrue($result['success']);
  }

  /**
   * Tests nested structures encode correctly.
   */
  public function testNestedStructureEncodes(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'data' => ['outer' => ['inner' => [1, 2, ['deep' => TRUE]]]],
    ]));

    $json = $result['json'];
    $this->assertIsString($json);
    $decoded = json_decode($json, TRUE);
    $this->assertSame(['outer' => ['inner' => [1, 2, ['deep' => TRUE]]]], $decoded);
  }

  /**
   * Tests a value that fails Json::encode() degrades in-band, not by throwing.
   *
   * A NAN float is one such value; it degrades to the empty-object literal
   * string.
   *
   * NOTE (prod behaviour, not a test bug): "success" is computed as
   * `$result !== ""`, and the encode-failure fallback is the literal
   * string "{}" — which is never the empty string. So on an encode
   * failure "success" is still reported as TRUE; only a real encode
   * success producing the impossible bare "" would ever read FALSE. The
   * flag does not actually distinguish an encode failure from a success.
   * Pinned here as a decision-on-record, not fixed (prod code is out of
   * scope for this test wave).
   */
  public function testUnencodableValueDegradesToEmptyObjectButSuccessStaysTrue(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'data' => NAN,
    ]));

    $this->assertSame('{}', $result['json']);
    $this->assertTrue($result['success']);
  }

  /**
   * Tests the parameter schema marks "data" as required.
   */
  public function testParameterSchemaShape(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getParameterSchema();

    $this->assertSame('object', $this->assertArrayPath($schema, 'type'));
    $this->assertTrue($this->assertArrayPath($schema, 'properties.data.required'));
  }

  /**
   * Tests the output schema declares "json" and "success".
   */
  public function testOutputSchemaShape(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getOutputSchema();

    $properties = $this->assertArrayPathArray($schema, 'properties');
    $this->assertArrayHasKey('json', $properties);
    $this->assertArrayHasKey('success', $properties);
    $this->assertSame('string', $this->assertArrayPath($schema, 'properties.json.type'));
    $this->assertSame('boolean', $this->assertArrayPath($schema, 'properties.success.type'));
  }

}
