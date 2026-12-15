<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_stategraph\Unit\Reducer;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_stategraph\Reducer\MergeReducer;

/**
 * Tests the MergeReducer.
 *
 * Covers spec-registry: SG-1 (data merges).
 *
 * @group flowdrop_stategraph
 */
#[Group('flowdrop_stategraph')]
#[CoversClass(MergeReducer::class)]
class MergeReducerTest extends UnitTestCase {

  /**
   * The reducer under test.
   *
   * @var \Drupal\flowdrop_stategraph\Reducer\MergeReducer
   */
  private MergeReducer $reducer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->reducer = new MergeReducer();
  }

  /**
   * Tests getId returns "merge".
   */
  public function testGetId(): void {
    $this->assertEquals("merge", $this->reducer->getId());
  }

  /**
   * Tests getDefaultValue returns empty array.
   */
  public function testGetDefaultValue(): void {
    $this->assertEquals([], $this->reducer->getDefaultValue());
  }

  /**
   * Tests simple array merge.
   */
  public function testSimpleArrayMerge(): void {
    $current = ["key1" => "value1"];
    $update = ["key2" => "value2"];

    $result = $this->reducer->reduce($current, $update);

    $this->assertEquals([
      "key1" => "value1",
      "key2" => "value2",
    ], $result);
  }

  /**
   * Tests deep nested array merge.
   */
  public function testDeepNestedMerge(): void {
    $current = [
      "user" => [
        "name" => "John",
        "age" => 30,
      ],
    ];

    $update = [
      "user" => [
        "email" => "john@example.com",
      ],
    ];

    $result = $this->reducer->reduce($current, $update);

    $this->assertEquals([
      "user" => [
        "name" => "John",
        "age" => 30,
        "email" => "john@example.com",
      ],
    ], $result);
  }

  /**
   * Tests scalar value replacement within merge.
   */
  public function testScalarValueReplacement(): void {
    $current = ["key" => "old_value"];
    $update = ["key" => "new_value"];

    $result = $this->reducer->reduce($current, $update);

    $this->assertEquals(["key" => "new_value"], $result);
  }

  /**
   * Tests merge preserves current when update is null.
   */
  public function testMergeWithNullUpdatePreservesCurrent(): void {
    $current = ["key" => "value"];

    $result = $this->reducer->reduce($current, NULL);

    $this->assertEquals(["key" => "value"], $result);
  }

  /**
   * Tests merge replaces when current is not array.
   */
  public function testMergeReplacesWhenCurrentNotArray(): void {
    $current = "not_an_array";
    $update = ["new" => "data"];

    $result = $this->reducer->reduce($current, $update);

    $this->assertEquals(["new" => "data"], $result);
  }

  /**
   * Tests merge replaces when update is not array.
   */
  public function testMergeReplacesWhenUpdateNotArray(): void {
    $current = ["old" => "data"];
    $update = "not_an_array";

    $result = $this->reducer->reduce($current, $update);

    $this->assertEquals("not_an_array", $result);
  }

  /**
   * Tests numeric keys are appended, not merged by index.
   */
  public function testNumericKeysAppended(): void {
    $current = [0 => "a", 1 => "b"];
    $update = [0 => "c", 1 => "d"];

    $result = $this->reducer->reduce($current, $update);

    // Numeric keys should append, not replace by index.
    $this->assertEquals(["a", "b", "c", "d"], $result);
  }

  /**
   * Tests mixed numeric and string keys.
   */
  public function testMixedNumericAndStringKeys(): void {
    $current = [
      "name" => "John",
      0 => "first",
    ];

    $update = [
      "age" => 30,
      0 => "second",
    ];

    $result = $this->reducer->reduce($current, $update);

    $this->assertIsArray($result);
    $this->assertEquals("John", $result["name"]);
    $this->assertEquals(30, $result["age"]);
    // Numeric keys appended.
    $this->assertContains("first", $result);
    $this->assertContains("second", $result);
  }

  /**
   * Tests three-level deep merge.
   */
  public function testThreeLevelDeepMerge(): void {
    $current = [
      "level1" => [
        "level2" => [
          "level3" => ["original" => "value"],
        ],
      ],
    ];

    $update = [
      "level1" => [
        "level2" => [
          "level3" => ["added" => "new"],
        ],
      ],
    ];

    $result = $this->reducer->reduce($current, $update);

    $this->assertEquals([
      "level1" => [
        "level2" => [
          "level3" => [
            "original" => "value",
            "added" => "new",
          ],
        ],
      ],
    ], $result);
  }

  /**
   * Tests merge with empty current array.
   */
  public function testMergeWithEmptyCurrent(): void {
    $current = [];
    $update = ["key" => "value"];

    $result = $this->reducer->reduce($current, $update);

    $this->assertEquals(["key" => "value"], $result);
  }

  /**
   * Tests merge with empty update array.
   */
  public function testMergeWithEmptyUpdate(): void {
    $current = ["key" => "value"];
    $update = [];

    $result = $this->reducer->reduce($current, $update);

    $this->assertEquals(["key" => "value"], $result);
  }

  /**
   * Tests overwriting nested array with scalar.
   */
  public function testOverwriteNestedArrayWithScalar(): void {
    $current = [
      "data" => [
        "nested" => ["a" => 1, "b" => 2],
      ],
    ];

    $update = [
      "data" => [
        "nested" => "replaced_with_string",
      ],
    ];

    $result = $this->reducer->reduce($current, $update);

    $this->assertIsArray($result);
    $data = $result["data"];
    $this->assertIsArray($data);
    $this->assertEquals("replaced_with_string", $data["nested"]);
  }

  /**
   * Tests overwriting scalar with nested array.
   */
  public function testOverwriteScalarWithNestedArray(): void {
    $current = [
      "data" => [
        "value" => "simple_string",
      ],
    ];

    $update = [
      "data" => [
        "value" => ["now" => "complex"],
      ],
    ];

    $result = $this->reducer->reduce($current, $update);

    $this->assertIsArray($result);
    $data = $result["data"];
    $this->assertIsArray($data);
    $this->assertEquals(["now" => "complex"], $data["value"]);
  }

  /**
   * Tests multiple sequential merges.
   */
  public function testMultipleSequentialMerges(): void {
    $state = [];

    $state = $this->reducer->reduce($state, ["step1" => "complete"]);
    $state = $this->reducer->reduce($state, ["step2" => "complete"]);
    $state = $this->reducer->reduce($state, ["nested" => ["a" => 1]]);
    $state = $this->reducer->reduce($state, ["nested" => ["b" => 2]]);

    $this->assertEquals([
      "step1" => "complete",
      "step2" => "complete",
      "nested" => [
        "a" => 1,
        "b" => 2,
      ],
    ], $state);
  }

  /**
   * Tests merge with boolean values.
   */
  public function testMergeWithBooleanValues(): void {
    $current = ["flag" => FALSE];
    $update = ["flag" => TRUE];

    $result = $this->reducer->reduce($current, $update);

    $this->assertIsArray($result);
    $this->assertTrue($result["flag"]);
  }

  /**
   * Tests merge with null values in arrays.
   */
  public function testMergeWithNullValuesInArrays(): void {
    $current = ["key" => "value"];
    $update = ["key" => NULL, "other" => "data"];

    $result = $this->reducer->reduce($current, $update);

    $this->assertIsArray($result);
    // NULL in update replaces the value.
    $this->assertNull($result["key"]);
    $this->assertEquals("data", $result["other"]);
  }

  /**
   * Tests merge both arrays null.
   */
  public function testMergeBothNull(): void {
    $result = $this->reducer->reduce(NULL, NULL);

    $this->assertNull($result);
  }

  /**
   * Tests complex real-world scenario.
   */
  public function testComplexRealWorldScenario(): void {
    $current = [
      "config" => [
        "database" => [
          "host" => "localhost",
          "port" => 3306,
        ],
        "cache" => [
          "enabled" => TRUE,
        ],
      ],
      "users" => [
        ["name" => "admin"],
      ],
    ];

    $update = [
      "config" => [
        "database" => [
          "password" => "secret",
        ],
        "logging" => [
          "level" => "debug",
        ],
      ],
      "users" => [
        ["name" => "guest"],
      ],
    ];

    $result = $this->reducer->reduce($current, $update);

    $this->assertIsArray($result);
    $config = $result["config"];
    $this->assertIsArray($config);

    // Database config merged.
    $database = $config["database"];
    $this->assertIsArray($database);
    $this->assertEquals("localhost", $database["host"]);
    $this->assertEquals(3306, $database["port"]);
    $this->assertEquals("secret", $database["password"]);

    // New logging config added.
    $logging = $config["logging"];
    $this->assertIsArray($logging);
    $this->assertEquals("debug", $logging["level"]);

    // Cache config preserved.
    $cache = $config["cache"];
    $this->assertIsArray($cache);
    $this->assertTrue($cache["enabled"]);

    // Users appended (numeric keys).
    $users = $result["users"];
    $this->assertIsArray($users);
    $this->assertCount(2, $users);
  }

}
