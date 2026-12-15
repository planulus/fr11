<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\DataOperations;
use PHPUnit\Framework\TestCase;

/**
 * Tests the DataOperations node processor.
 *
 * DataOperations has NO throwing error path: every malformed input (unknown
 * operation, non-string key/condition, non-array data) degrades gracefully
 * to an empty/unchanged result instead of raising an exception. No
 * spec-registry rule governs `data_operations` today (confirmed against
 * docs/development/specification-registry.md), so these tests pin today's
 * defensive-default behaviour rather than binding to RT-ERR — there is no
 * RuntimeException path here to bind it to.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(DataOperations::class)]
class DataOperationsTest extends TestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Creates the DataOperations processor under test.
   */
  private function createProcessor(): DataOperations {
    return new DataOperations([], "data_operations", ["id" => "data_operations"]);
  }

  /**
   * Type-narrows the "result" key of a process() payload.
   *
   * @param array<string, mixed> $result
   *   The process() return value.
   *
   * @return array<int|string, mixed>
   *   The narrowed "result" value.
   */
  private function resultOf(array $result): array {
    $data = $result["result"];
    $this->assertIsArray($data);
    return $data;
  }

  /**
   * Tests the filter operation with the "equals" condition (default).
   */
  public function testFilterEquals(): void {
    $processor = $this->createProcessor();

    $result = $processor->process(new ParameterBag([
      "operation" => "filter",
      "key" => "status",
      "value" => "active",
      "data" => [
        ["id" => 1, "status" => "active"],
        ["id" => 2, "status" => "inactive"],
        ["id" => 3, "status" => "active"],
      ],
    ]));

    $this->assertSame("filter", $result["operation"]);
    $this->assertSame(3, $result["input_count"]);
    $this->assertSame(2, $result["output_count"]);
    $this->assertSame([1, 3], array_column($this->resultOf($result), "id"));
  }

  /**
   * Tests each named filter condition against representative data.
   *
   * @param string $condition
   *   The condition parameter to test.
   * @param mixed $value
   *   The value to compare against.
   * @param list<int> $expectedIds
   *   The ids expected to survive the filter.
   */
  private function assertFilterCondition(string $condition, mixed $value, array $expectedIds): void {
    $processor = $this->createProcessor();
    $data = [
      ["id" => 1, "n" => 5, "s" => "hello world"],
      ["id" => 2, "n" => 10, "s" => "goodbye"],
      ["id" => 3, "n" => NULL, "s" => ""],
    ];

    $result = $processor->process(new ParameterBag([
      "operation" => "filter",
      "key" => $condition === "contains" ? "s" : "n",
      "value" => $value,
      "condition" => $condition,
      "data" => $data,
    ]));

    $this->assertSame($expectedIds, array_column($this->resultOf($result), "id"));
  }

  /**
   * Tests "not_equals" keeps items whose value differs.
   */
  public function testFilterNotEquals(): void {
    $this->assertFilterCondition("not_equals", 5, [2, 3]);
  }

  /**
   * Tests "contains" does a substring match on scalar-cast values.
   */
  public function testFilterContains(): void {
    $this->assertFilterCondition("contains", "hello", [1]);
  }

  /**
   * Tests "greater_than".
   */
  public function testFilterGreaterThan(): void {
    $this->assertFilterCondition("greater_than", 5, [2]);
  }

  /**
   * Tests "less_than".
   */
  public function testFilterLessThan(): void {
    $this->assertFilterCondition("less_than", 10, [1, 3]);
  }

  /**
   * Tests "greater_than_or_equal".
   */
  public function testFilterGreaterThanOrEqual(): void {
    $this->assertFilterCondition("greater_than_or_equal", 5, [1, 2]);
  }

  /**
   * Tests "less_than_or_equal".
   */
  public function testFilterLessThanOrEqual(): void {
    $this->assertFilterCondition("less_than_or_equal", 5, [1, 3]);
  }

  /**
   * Tests "is_empty".
   */
  public function testFilterIsEmpty(): void {
    $this->assertFilterCondition("is_empty", NULL, [3]);
  }

  /**
   * Tests "is_not_empty".
   */
  public function testFilterIsNotEmpty(): void {
    $this->assertFilterCondition("is_not_empty", NULL, [1, 2]);
  }

  /**
   * Tests an unrecognised condition falls through to "include everything".
   */
  public function testFilterUnknownConditionIncludesAll(): void {
    $this->assertFilterCondition("bogus_condition", 5, [1, 2, 3]);
  }

  /**
   * Tests filter with an empty key returns the data unchanged.
   */
  public function testFilterEmptyKeyReturnsDataUnchanged(): void {
    $processor = $this->createProcessor();
    $data = [["id" => 1], ["id" => 2]];

    $result = $processor->process(new ParameterBag([
      "operation" => "filter",
      "key" => "",
      "data" => $data,
    ]));

    $this->assertSame($data, $result["result"]);
  }

  /**
   * Tests filtering against object items (not just arrays).
   */
  public function testFilterOnObjectItems(): void {
    $processor = $this->createProcessor();
    $a = new \stdClass();
    $a->status = "active";
    $b = new \stdClass();
    $b->status = "inactive";

    $result = $processor->process(new ParameterBag([
      "operation" => "filter",
      "key" => "status",
      "value" => "active",
      "data" => [$a, $b],
    ]));

    $this->assertCount(1, $this->resultOf($result));
  }

  /**
   * Tests sort ascending (default).
   */
  public function testSortAscending(): void {
    $processor = $this->createProcessor();

    $result = $processor->process(new ParameterBag([
      "operation" => "sort",
      "key" => "n",
      "data" => [["n" => 3], ["n" => 1], ["n" => 2]],
    ]));

    $this->assertSame([1, 2, 3], array_column($this->resultOf($result), "n"));
  }

  /**
   * Tests sort descending via value === "desc".
   */
  public function testSortDescending(): void {
    $processor = $this->createProcessor();

    $result = $processor->process(new ParameterBag([
      "operation" => "sort",
      "key" => "n",
      "value" => "desc",
      "data" => [["n" => 3], ["n" => 1], ["n" => 2]],
    ]));

    $this->assertSame([3, 2, 1], array_column($this->resultOf($result), "n"));
  }

  /**
   * Tests sort with an empty key returns the data unchanged.
   */
  public function testSortEmptyKeyReturnsDataUnchanged(): void {
    $processor = $this->createProcessor();
    $data = [["n" => 3], ["n" => 1]];

    $result = $processor->process(new ParameterBag([
      "operation" => "sort",
      "key" => "",
      "data" => $data,
    ]));

    $this->assertSame($data, $result["result"]);
  }

  /**
   * Tests group by key, including non-scalar grouped values cast to string.
   */
  public function testGroupByKey(): void {
    $processor = $this->createProcessor();

    $result = $processor->process(new ParameterBag([
      "operation" => "group",
      "key" => "type",
      "data" => [
        ["id" => 1, "type" => "a"],
        ["id" => 2, "type" => "b"],
        ["id" => 3, "type" => "a"],
      ],
    ]));

    $grouped = $this->resultOf($result);
    $groupA = $grouped["a"];
    $groupB = $grouped["b"];
    $this->assertIsArray($groupA);
    $this->assertIsArray($groupB);
    $this->assertSame([1, 3], array_column($groupA, "id"));
    $this->assertSame([2], array_column($groupB, "id"));
  }

  /**
   * Tests group with an empty key returns the data unchanged.
   */
  public function testGroupEmptyKeyReturnsDataUnchanged(): void {
    $processor = $this->createProcessor();
    $data = [["id" => 1]];

    $result = $processor->process(new ParameterBag([
      "operation" => "group",
      "key" => "",
      "data" => $data,
    ]));

    $this->assertSame($data, $result["result"]);
  }

  /**
   * Tests map sets a fixed value on every array item under the given key.
   */
  public function testMapSetsKeyOnArrayItems(): void {
    $processor = $this->createProcessor();

    $result = $processor->process(new ParameterBag([
      "operation" => "map",
      "key" => "status",
      "value" => "processed",
      "data" => [["id" => 1], ["id" => 2]],
    ]));

    $this->assertSame(["processed", "processed"], array_column($this->resultOf($result), "status"));
  }

  /**
   * Tests map with an empty key returns the data unchanged.
   */
  public function testMapEmptyKeyReturnsDataUnchanged(): void {
    $processor = $this->createProcessor();
    $data = [["id" => 1]];

    $result = $processor->process(new ParameterBag([
      "operation" => "map",
      "key" => "",
      "data" => $data,
    ]));

    $this->assertSame($data, $result["result"]);
  }

  /**
   * Tests reduce sums a numeric key starting from the given initial value.
   */
  public function testReduceSumsNumericKey(): void {
    $processor = $this->createProcessor();

    $result = $processor->process(new ParameterBag([
      "operation" => "reduce",
      "key" => "amount",
      "value" => 100,
      "data" => [["amount" => 5], ["amount" => 10]],
    ]));

    $this->assertSame(115, $result["result"]);
    // Reduce yields a scalar: output_count is fixed at 1, not counted.
    $this->assertSame(1, $result["output_count"]);
  }

  /**
   * Tests reduce treats non-numeric item values and initial value as zero.
   */
  public function testReduceNonNumericValuesTreatedAsZero(): void {
    $processor = $this->createProcessor();

    $result = $processor->process(new ParameterBag([
      "operation" => "reduce",
      "key" => "amount",
      "value" => "not-a-number",
      "data" => [["amount" => "also-not-a-number"], ["amount" => 3]],
    ]));

    $this->assertSame(3, $result["result"]);
  }

  /**
   * Tests unique without a key uses array_unique() with SORT_REGULAR.
   */
  public function testUniqueWithoutKey(): void {
    $processor = $this->createProcessor();

    $result = $processor->process(new ParameterBag([
      "operation" => "unique",
      "data" => ["a", "b", "a", "c"],
    ]));

    $this->assertSame(["a", "b", "c"], array_values($this->resultOf($result)));
  }

  /**
   * Tests unique by key keeps the first occurrence of each value.
   */
  public function testUniqueByKey(): void {
    $processor = $this->createProcessor();

    $result = $processor->process(new ParameterBag([
      "operation" => "unique",
      "key" => "type",
      "data" => [
        ["id" => 1, "type" => "a"],
        ["id" => 2, "type" => "a"],
        ["id" => 3, "type" => "b"],
      ],
    ]));

    $this->assertSame([1, 3], array_column($this->resultOf($result), "id"));
  }

  /**
   * Tests slice uses "key" as start and "value" as length.
   */
  public function testSlice(): void {
    $processor = $this->createProcessor();

    $result = $processor->process(new ParameterBag([
      "operation" => "slice",
      "key" => "1",
      "value" => "2",
      "data" => ["a", "b", "c", "d"],
    ]));

    $this->assertSame(["b", "c"], array_values($this->resultOf($result)));
  }

  /**
   * Tests slice with a non-numeric key/value casts to 0.
   */
  public function testSliceWithNonNumericKeyAndValue(): void {
    $processor = $this->createProcessor();

    $result = $processor->process(new ParameterBag([
      "operation" => "slice",
      "key" => "not-numeric",
      "value" => [],
      "data" => ["a", "b", "c"],
    ]));

    // Start = (int) "not-numeric" = 0; length = 0 (non-scalar $value).
    $this->assertSame([], array_values($this->resultOf($result)));
  }

  /**
   * Tests merge flattens array items and skips non-array items.
   */
  public function testMergeSkipsNonArrayItems(): void {
    $processor = $this->createProcessor();

    $result = $processor->process(new ParameterBag([
      "operation" => "merge",
      "data" => [["a" => 1], "not-an-array", ["b" => 2]],
    ]));

    $this->assertSame(["a" => 1, "b" => 2], $result["result"]);
  }

  /**
   * Tests an unknown operation yields an empty result, not an exception.
   */
  public function testUnknownOperationYieldsEmptyResult(): void {
    $processor = $this->createProcessor();

    $result = $processor->process(new ParameterBag([
      "operation" => "no_such_operation",
      "data" => [["id" => 1]],
    ]));

    $this->assertSame([], $result["result"]);
    $this->assertSame("no_such_operation", $result["operation"]);
    $this->assertSame(1, $result["input_count"]);
    $this->assertSame(0, $result["output_count"]);
  }

  /**
   * Tests non-array "data" is coerced to an empty array.
   */
  public function testNonArrayDataCoercedToEmptyArray(): void {
    $processor = $this->createProcessor();

    $result = $processor->process(new ParameterBag([
      "operation" => "filter",
      "key" => "x",
      "data" => "not-an-array",
    ]));

    $this->assertSame([], $result["result"]);
    $this->assertSame(0, $result["input_count"]);
  }

  /**
   * Tests a non-string "key" that is scalar is cast to a string.
   */
  public function testNonStringScalarKeyIsCastToString(): void {
    $processor = $this->createProcessor();

    $result = $processor->process(new ParameterBag([
      "operation" => "filter",
      "key" => 42,
      "value" => "match",
      "data" => [["42" => "match"], ["42" => "nope"]],
    ]));

    $this->assertCount(1, $this->resultOf($result));
  }

  /**
   * Tests a non-scalar "key" (array) degrades to "" (no key = passthrough).
   */
  public function testNonScalarKeyBecomesEmptyString(): void {
    $processor = $this->createProcessor();
    $data = [["id" => 1]];

    $result = $processor->process(new ParameterBag([
      "operation" => "group",
      "key" => ["not", "a", "scalar"],
      "data" => $data,
    ]));

    $this->assertSame($data, $result["result"]);
  }

  /**
   * Tests a non-string "condition" that is not scalar degrades to "".
   *
   * An empty condition string is not one of the named cases, so filterData()
   * falls through to its include-all default — same outcome as an unknown
   * condition string.
   */
  public function testNonScalarConditionBecomesEmptyString(): void {
    $processor = $this->createProcessor();

    $result = $processor->process(new ParameterBag([
      "operation" => "filter",
      "key" => "n",
      "condition" => ["not", "scalar"],
      "data" => [["n" => 1], ["n" => 2]],
    ]));

    $this->assertCount(2, $this->resultOf($result));
  }

  /**
   * Tests the default operation is "filter" when none is given.
   */
  public function testDefaultOperationIsFilter(): void {
    $processor = $this->createProcessor();

    $result = $processor->process(new ParameterBag([
      "key" => "n",
      "value" => 1,
      "data" => [["n" => 1], ["n" => 2]],
    ]));

    $this->assertSame("filter", $result["operation"]);
    $this->assertCount(1, $this->resultOf($result));
  }

  /**
   * Tests getParameterSchema() shape.
   */
  public function testGetParameterSchema(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getParameterSchema();

    $this->assertSame("object", $this->assertArrayPath($schema, "type"));
    $properties = $this->assertArrayPathArray($schema, "properties");
    $this->assertArrayHasKey("data", $properties);
    $this->assertArrayHasKey("operation", $properties);
    $this->assertArrayHasKey("key", $properties);
    $this->assertArrayHasKey("value", $properties);
    $this->assertArrayHasKey("condition", $properties);
    $this->assertSame("filter", $this->assertArrayPath($schema, "properties.operation.default"));
    $operationEnum = $this->assertArrayPath($schema, "properties.operation.enum");
    $this->assertIsArray($operationEnum);
    $this->assertContains("merge", $operationEnum);
    $conditionEnum = $this->assertArrayPath($schema, "properties.condition.enum");
    $this->assertIsArray($conditionEnum);
    $this->assertContains("is_not_empty", $conditionEnum);
  }

  /**
   * Tests getOutputSchema() shape.
   */
  public function testGetOutputSchema(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getOutputSchema();

    $this->assertSame("object", $this->assertArrayPath($schema, "type"));
    $properties = $this->assertArrayPathArray($schema, "properties");
    $this->assertArrayHasKey("result", $properties);
    $this->assertArrayHasKey("operation", $properties);
    $this->assertArrayHasKey("input_count", $properties);
    $this->assertArrayHasKey("output_count", $properties);
  }

}
