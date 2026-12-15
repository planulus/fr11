<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use Symfony\Component\DependencyInjection\ContainerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\DataToDataframe;
use PHPUnit\Framework\TestCase;

/**
 * Tests the DataToDataframe node processor.
 *
 * DataToDataframe never throws: a non-array "data" input degrades to [],
 * an unrecognized "orient" falls to the default arm (pass the data through
 * verbatim), and every helper is a pure array transform. There is no
 * error-edge contract to pin here — the processor silently degrades rather
 * than signalling failure.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(DataToDataframe::class)]
class DataToDataframeTest extends TestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Creates a DataToDataframe processor instance.
   *
   * @return \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\DataToDataframe
   *   The processor instance.
   */
  private function createProcessor(): DataToDataframe {
    return new DataToDataframe([], 'data_to_dataframe', ['id' => 'data_to_dataframe']);
  }

  // -----------------------------------------------------------------------
  // create()
  // -----------------------------------------------------------------------

  /**
   * Tests the static factory constructs a processor.
   */
  public function testCreateReturnsInstance(): void {
    $container = $this->createMock(ContainerInterface::class);
    $processor = DataToDataframe::create($container, [], 'data_to_dataframe', ['id' => 'data_to_dataframe']);
    $this->assertInstanceOf(DataToDataframe::class, $processor);
  }

  // -----------------------------------------------------------------------
  // records orient (default)
  // -----------------------------------------------------------------------

  /**
   * Tests records orient (the default) passes rows through unchanged.
   *
   * It also derives columns from the first item's keys.
   */
  public function testRecordsOrientDefault(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'data' => [
        ['name' => 'alice', 'age' => 30],
        ['name' => 'bob', 'age' => 25],
      ],
    ]));

    $dataframe = $this->assertArrayPathArray($result, 'dataframe');
    $this->assertSame([
      ['name' => 'alice', 'age' => 30],
      ['name' => 'bob', 'age' => 25],
    ], $dataframe['data']);
    $this->assertSame(['name', 'age'], $dataframe['columns']);
    $this->assertSame([], $dataframe['index']);
    $this->assertSame('records', $result['orient']);
    $this->assertSame(2, $result['rows_count']);
    $this->assertSame(2, $result['columns_count']);
    $this->assertFalse($result['include_index']);
    $this->assertSame('json', $result['format']);
  }

  /**
   * Tests explicit orient "records" behaves the same as the default.
   */
  public function testRecordsOrientExplicit(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'data' => [['a' => 1]],
      'orient' => 'records',
    ]));

    $this->assertSame([['a' => 1]], $this->assertArrayPath($result, 'dataframe.data'));
  }

  /**
   * Tests includeIndex populates the index with the input's keys.
   */
  public function testIncludeIndexPopulatesIndex(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'data' => ['x' => ['a' => 1], 'y' => ['a' => 2]],
      'includeIndex' => TRUE,
    ]));

    $this->assertSame(['x', 'y'], $this->assertArrayPath($result, 'dataframe.index'));
    $this->assertTrue($result['include_index']);
  }

  // -----------------------------------------------------------------------
  // index orient
  // -----------------------------------------------------------------------

  /**
   * Tests index orient re-numbers the rows via array_values.
   */
  public function testIndexOrientReindexesRows(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'data' => ['x' => ['a' => 1], 'y' => ['a' => 2]],
      'orient' => 'index',
    ]));

    $this->assertSame([['a' => 1], ['a' => 2]], $this->assertArrayPath($result, 'dataframe.data'));
  }

  // -----------------------------------------------------------------------
  // columns orient
  // -----------------------------------------------------------------------

  /**
   * Tests columns orient transposes rows into column arrays.
   */
  public function testColumnsOrientTransposesData(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'data' => [
        ['name' => 'alice', 'age' => 30],
        ['name' => 'bob', 'age' => 25],
      ],
      'orient' => 'columns',
    ]));

    $data = $this->assertArrayPathArray($result, 'dataframe.data');
    $this->assertSame(['alice', 'bob'], $data['name']);
    $this->assertSame([30, 25], $data['age']);
  }

  /**
   * Tests columns orient with a non-array first item yields an empty result.
   *
   * There are no columns to derive.
   */
  public function testColumnsOrientNonArrayFirstItemYieldsEmpty(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'data' => ['scalar-one', 'scalar-two'],
      'orient' => 'columns',
    ]));

    $this->assertSame([], $this->assertArrayPath($result, 'dataframe.data'));
  }

  // -----------------------------------------------------------------------
  // split orient
  // -----------------------------------------------------------------------

  /**
   * Tests split orient produces a nested data/index/columns triple.
   *
   * That triple is the dataframe's "data" member. Note the nesting:
   * createDataframe() wraps splitData()'s whole return value (itself a
   * data/index/columns triple) under the outer "data" key, while the outer
   * "columns"/"index" keys keep following the generic rule (columns from
   * the first item's own keys, index only when includeIndex is set) — so
   * the split triple's columns (stringified) and the outer columns (raw
   * first-item keys) can diverge.
   */
  public function testSplitOrientProducesTriple(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'data' => [
        'r1' => ['a' => 1, 'b' => 2],
        'r2' => ['a' => 3, 'b' => 4],
      ],
      'orient' => 'split',
    ]));

    $triple = $this->assertArrayPathArray($result, 'dataframe.data');
    $this->assertSame([['a' => 1, 'b' => 2], ['a' => 3, 'b' => 4]], $triple['data']);
    $this->assertSame(['r1', 'r2'], $triple['index']);
    $this->assertSame(['a', 'b'], $triple['columns']);
    // Outer columns come from the generic rule, not from splitData().
    $this->assertSame(['a', 'b'], $this->assertArrayPath($result, 'dataframe.columns'));
    $this->assertSame([], $this->assertArrayPath($result, 'dataframe.index'));
  }

  /**
   * Tests split orient with a non-array first item keeps the original keys.
   *
   * They are kept in the nested triple's "data", which reports empty
   * index/columns.
   */
  public function testSplitOrientNonArrayFirstItemKeepsOriginalKeys(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'data' => ['k' => 'scalar-value'],
      'orient' => 'split',
    ]));

    $triple = $this->assertArrayPathArray($result, 'dataframe.data');
    $this->assertSame(['k' => 'scalar-value'], $triple['data']);
    $this->assertSame([], $triple['index']);
    $this->assertSame([], $triple['columns']);
  }

  /**
   * Tests split orient's numeric-looking column names are stringified.
   *
   * That happens only inside the nested triple; the outer "columns" key is
   * unaffected, since it is derived separately and keeps the raw int keys.
   */
  public function testSplitOrientStringifiesNumericColumnNames(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'data' => [[0 => 'first', 1 => 'second']],
      'orient' => 'split',
    ]));

    $triple = $this->assertArrayPathArray($result, 'dataframe.data');
    $this->assertSame(['0', '1'], $triple['columns']);
    $this->assertSame([0, 1], $this->assertArrayPath($result, 'dataframe.columns'));
  }

  // -----------------------------------------------------------------------
  // Unknown orient / empty / malformed input
  // -----------------------------------------------------------------------

  /**
   * Tests an unrecognized orient value falls to the default arm.
   *
   * Data passes through untouched, no exception is raised.
   */
  public function testUnknownOrientFallsBackToPassthrough(): void {
    $processor = $this->createProcessor();
    $input = [['a' => 1], ['a' => 2]];
    $result = $processor->process(new ParameterBag([
      'data' => $input,
      'orient' => 'not_a_real_orient',
    ]));

    $this->assertSame($input, $this->assertArrayPath($result, 'dataframe.data'));
    $this->assertSame('not_a_real_orient', $result['orient']);
  }

  /**
   * Tests empty data degrades to an empty dataframe with zero counts.
   */
  public function testEmptyDataDegradesToEmptyDataframe(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'data' => [],
    ]));

    $dataframe = $this->assertArrayPathArray($result, 'dataframe');
    $this->assertSame([], $dataframe['data']);
    $this->assertSame([], $dataframe['columns']);
    $this->assertSame([], $dataframe['index']);
    $this->assertSame(0, $result['rows_count']);
    $this->assertSame(0, $result['columns_count']);
  }

  /**
   * Tests a missing "data" parameter degrades to an empty dataframe.
   */
  public function testMissingDataDegradesToEmpty(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([]));

    $this->assertSame(0, $result['rows_count']);
  }

  /**
   * Tests a non-array "data" value degrades to an empty dataframe.
   */
  public function testNonArrayDataDegradesToEmpty(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'data' => 'not-an-array',
    ]));

    $this->assertSame(0, $result['rows_count']);
    $this->assertSame(0, $result['columns_count']);
  }

  /**
   * Tests columns default to [] when the first item is a scalar.
   *
   * Records orient, no array item to derive keys from.
   */
  public function testColumnsEmptyWhenFirstItemIsScalar(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'data' => ['scalar-one', 'scalar-two'],
    ]));

    $this->assertSame([], $this->assertArrayPath($result, 'dataframe.columns'));
    $this->assertSame(0, $result['columns_count']);
    $this->assertSame(2, $result['rows_count']);
  }

  // -----------------------------------------------------------------------
  // getBool/getString coercion paths on the "format" param
  // -----------------------------------------------------------------------

  /**
   * Tests the "format" parameter is echoed back verbatim.
   *
   * Whatever its value — it is not validated against the enum at the
   * processor level.
   */
  public function testFormatIsEchoedVerbatim(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'data' => [['a' => 1]],
      'format' => 'csv',
    ]));

    $this->assertSame('csv', $result['format']);
  }

  // -----------------------------------------------------------------------
  // Schema shape
  // -----------------------------------------------------------------------

  /**
   * Tests the parameter schema declares the orient/format enums.
   */
  public function testParameterSchemaShape(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getParameterSchema();

    $this->assertSame('object', $this->assertArrayPath($schema, 'type'));
    $this->assertSame(
      ['json', 'csv', 'parquet'],
      $this->assertArrayPath($schema, 'properties.format.enum')
    );
    $this->assertSame(
      ['records', 'index', 'columns', 'split'],
      $this->assertArrayPath($schema, 'properties.orient.enum')
    );
    $this->assertFalse($this->assertArrayPath($schema, 'properties.includeIndex.default'));
  }

  /**
   * Tests the output schema declares all six output keys.
   */
  public function testOutputSchemaShape(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getOutputSchema();

    $properties = $this->assertArrayPathArray($schema, 'properties');
    foreach (['dataframe', 'format', 'rows_count', 'columns_count', 'include_index', 'orient'] as $key) {
      $this->assertArrayHasKey($key, $properties);
    }
  }

}
