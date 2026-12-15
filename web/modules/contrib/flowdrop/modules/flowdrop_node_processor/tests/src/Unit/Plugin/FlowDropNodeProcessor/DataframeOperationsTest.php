<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use Symfony\Component\DependencyInjection\ContainerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\DataframeOperations;
use PHPUnit\Framework\TestCase;

/**
 * Tests the DataframeOperations node processor.
 *
 * DataframeOperations never throws: an unknown/absent operation falls
 * through the switch with $result left as [], malformed dataframe/column
 * input is filtered down to something usable, and every operation is a
 * pure array transform with no I/O. The processor silently degrades rather
 * than signalling failure — there is no error-edge contract to pin here.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(DataframeOperations::class)]
class DataframeOperationsTest extends TestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Creates a DataframeOperations processor instance.
   *
   * @return \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\DataframeOperations
   *   The processor instance.
   */
  private function createProcessor(): DataframeOperations {
    return new DataframeOperations([], 'dataframe_operations', ['id' => 'dataframe_operations']);
  }

  /**
   * A small three-row dataframe fixture shared by several tests.
   *
   * @return array<string, mixed>
   *   The dataframe.
   */
  private function sampleDataframe(): array {
    return [
      'data' => [
        ['name' => 'alice', 'age' => 30],
        ['name' => 'bob', 'age' => 25],
        ['name' => 'carol', 'age' => 35],
      ],
      'columns' => ['name', 'age'],
      'index' => [0, 1, 2],
    ];
  }

  // -----------------------------------------------------------------------
  // create()
  // -----------------------------------------------------------------------

  /**
   * Tests the static factory constructs a processor.
   */
  public function testCreateReturnsInstance(): void {
    $container = $this->createMock(ContainerInterface::class);
    $processor = DataframeOperations::create($container, [], 'dataframe_operations', ['id' => 'dataframe_operations']);
    $this->assertInstanceOf(DataframeOperations::class, $processor);
  }

  // -----------------------------------------------------------------------
  // head / tail
  // -----------------------------------------------------------------------

  /**
   * Tests head returns the first N rows.
   */
  public function testHeadReturnsFirstRows(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'operation' => 'head',
      'dataframe' => $this->sampleDataframe(),
      'rows' => 2,
    ]));

    $data = $this->assertArrayPathList($result, 'result.data');
    $this->assertCount(2, $data);
    $this->assertSame('alice', $data[0]['name']);
    $this->assertSame('bob', $data[1]['name']);
    $this->assertSame(3, $result['input_rows']);
    $this->assertSame(2, $result['output_rows']);
    $this->assertSame('head', $result['operation']);
  }

  /**
   * Tests head defaults to 5 rows when rows is omitted.
   */
  public function testHeadDefaultsToFiveRows(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'operation' => 'head',
      'dataframe' => $this->sampleDataframe(),
    ]));

    $this->assertSame(5, $result['rows']);
    $this->assertSame(3, $result['output_rows']);
  }

  /**
   * Tests tail returns the last N rows.
   */
  public function testTailReturnsLastRows(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'operation' => 'tail',
      'dataframe' => $this->sampleDataframe(),
      'rows' => 2,
    ]));

    $data = $this->assertArrayPathList($result, 'result.data');
    $this->assertCount(2, $data);
    $this->assertSame('bob', $data[0]['name']);
    $this->assertSame('carol', $data[1]['name']);
  }

  /**
   * Tests a non-int, numeric-string rows value is coerced to int.
   */
  public function testRowsNumericStringCoerced(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'operation' => 'head',
      'dataframe' => $this->sampleDataframe(),
      'rows' => '1',
    ]));

    $this->assertSame(1, $result['rows']);
    $this->assertSame(1, $result['output_rows']);
  }

  /**
   * Tests a non-numeric rows value falls back to the default of 5.
   */
  public function testRowsNonNumericFallsBackToDefault(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'operation' => 'head',
      'dataframe' => $this->sampleDataframe(),
      'rows' => 'not-a-number',
    ]));

    $this->assertSame(5, $result['rows']);
  }

  // -----------------------------------------------------------------------
  // select
  // -----------------------------------------------------------------------

  /**
   * Tests select keeps only the requested columns per row.
   */
  public function testSelectFiltersColumns(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'operation' => 'select',
      'dataframe' => $this->sampleDataframe(),
      'columns' => ['name'],
    ]));

    $data = $this->assertArrayPathList($result, 'result.data');
    foreach ($data as $row) {
      $this->assertArrayHasKey('name', $row);
      $this->assertArrayNotHasKey('age', $row);
    }
    $this->assertSame(['name'], $result['columns']);
  }

  /**
   * Tests select with empty columns returns the dataframe unchanged.
   */
  public function testSelectWithNoColumnsReturnsDataframeUnchanged(): void {
    $processor = $this->createProcessor();
    $dataframe = $this->sampleDataframe();
    $result = $processor->process(new ParameterBag([
      'operation' => 'select',
      'dataframe' => $dataframe,
      'columns' => [],
    ]));

    $this->assertSame($dataframe, $result['result']);
  }

  /**
   * Tests select skips non-array rows and produces an empty filtered row.
   */
  public function testSelectSkipsNonArrayRows(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'operation' => 'select',
      'dataframe' => [
        'data' => ['not_a_row', ['name' => 'alice']],
        'columns' => ['name'],
        'index' => [0, 1],
      ],
      'columns' => ['name'],
    ]));

    $data = $this->assertArrayPathList($result, 'result.data');
    $this->assertCount(2, $data);
    $this->assertSame([], $data[0]);
    $this->assertSame(['name' => 'alice'], $data[1]);
  }

  // -----------------------------------------------------------------------
  // filter
  // -----------------------------------------------------------------------

  /**
   * Tests filter with condition "not empty" keeps only non-empty rows.
   */
  public function testFilterNotEmptyKeepsNonEmptyRows(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'operation' => 'filter',
      'dataframe' => [
        'data' => [['x' => 1], [], ['y' => 2]],
        'columns' => ['x', 'y'],
        'index' => [0, 1, 2],
      ],
      'condition' => 'not empty',
    ]));

    $data = $this->assertArrayPathList($result, 'result.data');
    $this->assertCount(2, $data);
  }

  /**
   * Tests filter with condition "empty" keeps only empty rows.
   */
  public function testFilterEmptyKeepsEmptyRows(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'operation' => 'filter',
      'dataframe' => [
        'data' => [['x' => 1], [], ['y' => 2]],
        'columns' => ['x', 'y'],
        'index' => [0, 1, 2],
      ],
      'condition' => 'empty',
    ]));

    $data = $this->assertArrayPathList($result, 'result.data');
    $this->assertCount(1, $data);
  }

  /**
   * Tests filter with an unrecognized condition keeps every row (TRUE arm).
   */
  public function testFilterUnknownConditionKeepsAllRows(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'operation' => 'filter',
      'dataframe' => $this->sampleDataframe(),
      'condition' => 'some unrecognized condition',
    ]));

    $this->assertSame(3, $result['output_rows']);
  }

  /**
   * Tests filter with an empty condition returns the dataframe unchanged.
   */
  public function testFilterWithEmptyConditionReturnsDataframeUnchanged(): void {
    $processor = $this->createProcessor();
    $dataframe = $this->sampleDataframe();
    $result = $processor->process(new ParameterBag([
      'operation' => 'filter',
      'dataframe' => $dataframe,
      'condition' => '',
    ]));

    $this->assertSame($dataframe, $result['result']);
  }

  /**
   * Tests a non-string condition is dropped to the empty-condition arm.
   */
  public function testNonStringConditionIsIgnored(): void {
    $processor = $this->createProcessor();
    $dataframe = $this->sampleDataframe();
    $result = $processor->process(new ParameterBag([
      'operation' => 'filter',
      'dataframe' => $dataframe,
      'condition' => 42,
    ]));

    $this->assertSame($dataframe, $result['result']);
  }

  // -----------------------------------------------------------------------
  // sort
  // -----------------------------------------------------------------------

  /**
   * Tests sort orders rows ascending by the given column.
   */
  public function testSortOrdersByColumn(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'operation' => 'sort',
      'dataframe' => $this->sampleDataframe(),
      'columns' => ['age'],
    ]));

    $data = $this->assertArrayPathList($result, 'result.data');
    $this->assertSame(['bob', 'alice', 'carol'], array_column($data, 'name'));
  }

  /**
   * Tests sort with no columns returns the dataframe unchanged.
   */
  public function testSortWithNoColumnsReturnsDataframeUnchanged(): void {
    $processor = $this->createProcessor();
    $dataframe = $this->sampleDataframe();
    $result = $processor->process(new ParameterBag([
      'operation' => 'sort',
      'dataframe' => $dataframe,
      'columns' => [],
    ]));

    $this->assertSame($dataframe, $result['result']);
  }

  /**
   * Tests a non-array row sorts as if every column were absent ("").
   */
  public function testSortTreatsNonArrayRowAsEmpty(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'operation' => 'sort',
      'dataframe' => [
        'data' => ['not_a_row', ['name' => 'alice']],
        'columns' => ['name'],
        'index' => [0, 1],
      ],
      'columns' => ['name'],
    ]));

    $data = $this->assertArrayPath($result, 'result.data');
    $this->assertIsArray($data);
    // The non-array row (treated as having no "name" cell, "") sorts before
    // the row with "alice"; the row itself is passed through unmodified.
    $this->assertSame('not_a_row', $data[0]);
    $this->assertSame(['name' => 'alice'], $data[1]);
  }

  // -----------------------------------------------------------------------
  // group
  // -----------------------------------------------------------------------

  /**
   * Tests group buckets rows by the given column's stringified value.
   */
  public function testGroupBucketsRowsByColumn(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'operation' => 'group',
      'dataframe' => [
        'data' => [
          ['team' => 'a', 'v' => 1],
          ['team' => 'b', 'v' => 2],
          ['team' => 'a', 'v' => 3],
        ],
        'columns' => ['team', 'v'],
        'index' => [0, 1, 2],
      ],
      'columns' => ['team'],
    ]));

    $groups = $this->assertArrayPathArray($result, 'result.data');
    $this->assertCount(2, $groups);
    $groupA = $groups['a'];
    $groupB = $groups['b'];
    $this->assertIsArray($groupA);
    $this->assertIsArray($groupB);
    $this->assertCount(2, $groupA);
    $this->assertCount(1, $groupB);
    $this->assertSame(['a', 'b'], $this->assertArrayPath($result, 'result.index'));
  }

  /**
   * Tests group with no columns returns the dataframe unchanged.
   */
  public function testGroupWithNoColumnsReturnsDataframeUnchanged(): void {
    $processor = $this->createProcessor();
    $dataframe = $this->sampleDataframe();
    $result = $processor->process(new ParameterBag([
      'operation' => 'group',
      'dataframe' => $dataframe,
      'columns' => [],
    ]));

    $this->assertSame($dataframe, $result['result']);
  }

  /**
   * Tests group falls a non-array row and a non-scalar cell to "".
   */
  public function testGroupNonScalarCellFallsToEmptySegment(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'operation' => 'group',
      'dataframe' => [
        'data' => [
          'not_a_row',
          ['team' => ['nested' => 'array']],
        ],
        'columns' => ['team'],
        'index' => [0, 1],
      ],
      'columns' => ['team'],
    ]));

    $groups = $this->assertArrayPathArray($result, 'result.data');
    // Both rows group under the empty segment.
    $this->assertArrayHasKey('', $groups);
    $emptySegment = $groups[''];
    $this->assertIsArray($emptySegment);
    $this->assertCount(2, $emptySegment);
  }

  // -----------------------------------------------------------------------
  // aggregate
  // -----------------------------------------------------------------------

  /**
   * Tests aggregate computes count/sum/avg/min/max per column.
   */
  public function testAggregateComputesStatsPerColumn(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'operation' => 'aggregate',
      'dataframe' => $this->sampleDataframe(),
      'columns' => ['age'],
    ]));

    $ageStats = $this->assertArrayPathArray($result, 'result.data.age');
    $this->assertSame(3, $ageStats['count']);
    $this->assertSame(90, $ageStats['sum']);
    // PHP's "/" returns an int when the operands divide evenly.
    $this->assertSame(30, $ageStats['avg']);
    $this->assertSame(25, $ageStats['min']);
    $this->assertSame(35, $ageStats['max']);
  }

  /**
   * Tests aggregate on an empty dataframe yields NULL min/max, 0 count/sum.
   */
  public function testAggregateOnEmptyDataYieldsNullExtremes(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'operation' => 'aggregate',
      'dataframe' => ['data' => [], 'columns' => [], 'index' => []],
      'columns' => ['age'],
    ]));

    $ageStats = $this->assertArrayPathArray($result, 'result.data.age');
    $this->assertSame(0, $ageStats['count']);
    $this->assertSame(0, $ageStats['sum']);
    $this->assertSame(0, $ageStats['avg']);
    $this->assertNull($ageStats['min']);
    $this->assertNull($ageStats['max']);
  }

  /**
   * Tests aggregate with no columns returns the dataframe unchanged.
   */
  public function testAggregateWithNoColumnsReturnsDataframeUnchanged(): void {
    $processor = $this->createProcessor();
    $dataframe = $this->sampleDataframe();
    $result = $processor->process(new ParameterBag([
      'operation' => 'aggregate',
      'dataframe' => $dataframe,
      'columns' => [],
    ]));

    $this->assertSame($dataframe, $result['result']);
  }

  // -----------------------------------------------------------------------
  // merge
  // -----------------------------------------------------------------------

  /**
   * Tests merge is a placeholder that returns the dataframe unchanged.
   */
  public function testMergeIsPassthroughPlaceholder(): void {
    $processor = $this->createProcessor();
    $dataframe = $this->sampleDataframe();
    $result = $processor->process(new ParameterBag([
      'operation' => 'merge',
      'dataframe' => $dataframe,
    ]));

    $this->assertSame($dataframe, $result['result']);
  }

  // -----------------------------------------------------------------------
  // Cross-cutting input handling / degrade contract
  // -----------------------------------------------------------------------

  /**
   * Tests an unknown operation silently degrades.
   *
   * Result stays empty, no exception, and the processor never throws.
   */
  public function testUnknownOperationDegradesToEmptyResult(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'operation' => 'not_a_real_operation',
      'dataframe' => $this->sampleDataframe(),
    ]));

    $this->assertSame([], $result['result']);
    $this->assertSame(0, $result['output_rows']);
    $this->assertSame('not_a_real_operation', $result['operation']);
  }

  /**
   * Tests the default operation is "head" when omitted entirely.
   */
  public function testDefaultOperationIsHead(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'dataframe' => $this->sampleDataframe(),
    ]));

    $this->assertSame('head', $result['operation']);
  }

  /**
   * Tests a missing dataframe input degrades to an empty dataframe.
   */
  public function testMissingDataframeDegradesToEmpty(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'operation' => 'head',
    ]));

    $this->assertSame(0, $result['input_rows']);
    $this->assertSame(0, $result['output_rows']);
  }

  /**
   * Tests a non-array dataframe value degrades to an empty dataframe.
   */
  public function testNonArrayDataframeDegradesToEmpty(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'operation' => 'head',
      'dataframe' => 'not-an-array',
    ]));

    $this->assertSame(0, $result['input_rows']);
  }

  /**
   * Tests dataframe members under non-string keys are filtered out.
   */
  public function testDataframeWithNonStringKeysIsFiltered(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'operation' => 'head',
      'dataframe' => [
        0 => 'stray-int-keyed-member',
        'data' => [['a' => 1]],
      ],
    ]));

    $this->assertSame(1, $result['input_rows']);
  }

  /**
   * Tests a non-array "columns" input degrades to an empty column list.
   */
  public function testNonArrayColumnsDegradesToEmptyList(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'operation' => 'select',
      'dataframe' => $this->sampleDataframe(),
      'columns' => 'not-an-array',
    ]));

    $this->assertSame([], $result['columns']);
  }

  /**
   * Tests columns entries that are not int/string are dropped.
   *
   * Arrays, bools, floats and NULL are dropped, while numeric-looking
   * string keys survive.
   */
  public function testColumnsFiltersInvalidEntryTypes(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'operation' => 'select',
      'dataframe' => $this->sampleDataframe(),
      'columns' => ['name', ['nested' => 'array'], TRUE, NULL, 3.14, 'age'],
    ]));

    $this->assertSame(['name', 'age'], $result['columns']);
  }

  /**
   * Tests dataframe member "data" that is not an array degrades to [].
   */
  public function testDataframeDataMemberNonArrayDegradesToEmpty(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'operation' => 'head',
      'dataframe' => ['data' => 'not-an-array', 'columns' => ['x']],
    ]));

    $this->assertSame(0, $result['input_rows']);
    // Columns member passes through untouched for head().
    $this->assertSame(['x'], $this->assertArrayPath($result, 'result.columns'));
  }

  // -----------------------------------------------------------------------
  // Schema shape
  // -----------------------------------------------------------------------

  /**
   * Tests the parameter schema declares the operation enum and defaults.
   */
  public function testParameterSchemaShape(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getParameterSchema();

    $this->assertSame('object', $this->assertArrayPath($schema, 'type'));
    $this->assertSame('head', $this->assertArrayPath($schema, 'properties.operation.default'));
    $this->assertSame(
      ['head', 'tail', 'select', 'filter', 'sort', 'group', 'aggregate', 'merge'],
      $this->assertArrayPath($schema, 'properties.operation.enum')
    );
    $this->assertSame(5, $this->assertArrayPath($schema, 'properties.rows.default'));
  }

  /**
   * Tests the output schema declares all six output keys.
   */
  public function testOutputSchemaShape(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getOutputSchema();

    $properties = $this->assertArrayPathArray($schema, 'properties');
    foreach (['result', 'operation', 'input_rows', 'output_rows', 'columns', 'rows'] as $key) {
      $this->assertArrayHasKey($key, $properties);
    }
  }

}
