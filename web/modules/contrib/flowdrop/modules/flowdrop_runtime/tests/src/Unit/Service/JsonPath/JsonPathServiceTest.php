<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\JsonPath;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\DataProvider;
use Drupal\flowdrop_runtime\Service\JsonPath\JsonPathService;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;

/**
 * Unit tests for JsonPathService.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(JsonPathService::class)]
class JsonPathServiceTest extends TestCase {

  use ProphecyTrait;

  /**
   * The service under test.
   *
   * @var \Drupal\flowdrop_runtime\Service\JsonPath\JsonPathService
   */
  protected JsonPathService $service;

  /**
   * Sample data for testing.
   *
   * @var array<string, mixed>
   */
  protected array $sampleData;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $logger = $this->prophesize(LoggerInterface::class);
    $this->service = new JsonPathService($logger->reveal());

    // Sample data structure for testing.
    $this->sampleData = [
      "store" => [
        "name" => "Test Store",
        "books" => [
          ["title" => "Book 1", "price" => 10, "category" => "fiction"],
          ["title" => "Book 2", "price" => 15, "category" => "non-fiction"],
          ["title" => "Book 3", "price" => 8, "category" => "fiction"],
        ],
        "electronics" => [
          ["name" => "Laptop", "price" => 1000],
          ["name" => "Phone", "price" => 500],
        ],
      ],
      "users" => [
        ["name" => "Alice", "email" => "alice@example.com", "active" => TRUE],
        ["name" => "Bob", "email" => "bob@example.com", "active" => FALSE],
        ["name" => "Charlie", "email" => "charlie@example.com", "active" => TRUE],
      ],
      "metadata" => [
        "version" => "1.0",
        "timestamp" => 1234567890,
      ],
    ];
  }

  /**
   * Tests isJsonPath().
   *
   * Covers spec-registry: LANG-14 (trimmed $ prefix means JSONPath).
   */
  public function testIsJsonPathReturnsTrueForJsonPathExpressions(): void {
    $this->assertTrue($this->service->isJsonPath("$.users"));
    $this->assertTrue($this->service->isJsonPath("$.users[*].name"));
    $this->assertTrue($this->service->isJsonPath("$..email"));
    $this->assertTrue($this->service->isJsonPath("$.store.books[0]"));
    // With leading space.
    $this->assertTrue($this->service->isJsonPath(" $.users"));
  }

  /**
   * Tests isJsonPath().
   *
   * Covers spec-registry: LANG-14 (no $ prefix means property path).
   */
  public function testIsJsonPathReturnsFalseForPropertyPaths(): void {
    $this->assertFalse($this->service->isJsonPath("users.0.name"));
    $this->assertFalse($this->service->isJsonPath("[users][0][name]"));
    $this->assertFalse($this->service->isJsonPath("store.books"));
    $this->assertFalse($this->service->isJsonPath(""));
  }

  /**
   * Tests extract().
   *
   * Covers spec-registry: LANG-15 (single match unwrapped from array).
   */
  public function testExtractWithJsonPathSingleValue(): void {
    $result = $this->service->extract($this->sampleData, "$.store.name");
    $this->assertEquals("Test Store", $result);
  }

  /**
   * Tests extract().
   *
   * Covers spec-registry: LANG-15 (multi-value [*] path stays an array).
   */
  public function testExtractWithJsonPathArray(): void {
    $result = $this->service->extract($this->sampleData, "$.users[*].name");
    $this->assertIsArray($result);
    $this->assertCount(3, $result);
    $this->assertEquals(["Alice", "Bob", "Charlie"], $result);
  }

  /**
   * Tests extract().
   *
   * Covers spec-registry: LANG-15 (multi-value .. path stays an array).
   */
  public function testExtractWithJsonPathRecursiveDescent(): void {
    $result = $this->service->extract($this->sampleData, "$..email");
    $this->assertIsArray($result);
    $this->assertCount(3, $result);
    $this->assertContains("alice@example.com", $result);
  }

  /**
   * Tests extract().
   *
   * Covers spec-registry: LANG-15 (a [?...] filter matching one item stays
   * an array).
   */
  public function testExtractWithJsonPathFilterSingleMatchStaysArray(): void {
    $result = $this->service->extract($this->sampleData, "$.store.books[?(@.price < 9)].title");
    $this->assertSame(["Book 3"], $result);
  }

  /**
   * Tests extract().
   */
  public function testExtractWithJsonPathIndex(): void {
    $result = $this->service->extract($this->sampleData, "$.store.books[0].title");
    $this->assertEquals("Book 1", $result);
  }

  /**
   * Tests extract().
   */
  public function testExtractWithJsonPathNegativeIndex(): void {
    $result = $this->service->extract($this->sampleData, "$.store.books[-1].title");
    $this->assertEquals("Book 3", $result);
  }

  /**
   * Tests extract().
   *
   * Covers spec-registry: LANG-17 (dot path resolves via normalization).
   */
  public function testExtractWithPropertyPath(): void {
    $result = $this->service->extract($this->sampleData, "store.name");
    $this->assertEquals("Test Store", $result);
  }

  /**
   * Tests extract().
   *
   * Covers spec-registry: LANG-17 (bracket form resolves identically).
   */
  public function testExtractWithBracketNotation(): void {
    $result = $this->service->extract($this->sampleData, "[store][name]");
    $this->assertEquals("Test Store", $result);
  }

  /**
   * Tests extract().
   *
   * Covers spec-registry: LANG-17 (nested dot path normalized to brackets).
   */
  public function testExtractWithNestedPropertyPath(): void {
    $result = $this->service->extract($this->sampleData, "users.0.name");
    $this->assertEquals("Alice", $result);
  }

  /**
   * Tests extract().
   */
  public function testExtractReturnsDefaultForMissingPath(): void {
    $result = $this->service->extract($this->sampleData, "$.nonexistent.path", "default_value");
    $this->assertEquals("default_value", $result);
  }

  /**
   * Tests extract().
   */
  public function testExtractWithEmptyPathReturnsEntireData(): void {
    $result = $this->service->extract($this->sampleData, "");
    $this->assertEquals($this->sampleData, $result);
  }

  /**
   * Tests extractFirst().
   */
  public function testExtractFirstReturnsSingleValue(): void {
    $result = $this->service->extractFirst($this->sampleData, "$.users[*].name");
    $this->assertEquals("Alice", $result);
  }

  /**
   * Tests extractFirst().
   */
  public function testExtractFirstReturnsDefaultWhenNoMatch(): void {
    $result = $this->service->extractFirst($this->sampleData, "$.nonexistent", "fallback");
    $this->assertEquals("fallback", $result);
  }

  /**
   * Tests extractAll().
   */
  public function testExtractAllReturnsArray(): void {
    $result = $this->service->extractAll($this->sampleData, "$.users[*].email");
    $this->assertIsArray($result);
    $this->assertCount(3, $result);
  }

  /**
   * Tests extractAll().
   *
   * Covers spec-registry: LANG-19 (property path wraps single result).
   */
  public function testExtractAllWrapsSinglePropertyPathResult(): void {
    $result = $this->service->extractAll($this->sampleData, "store.name");
    $this->assertSame(["Test Store"], $result);
  }

  /**
   * Tests extractAll().
   *
   * Covers spec-registry: LANG-19 (NULL value collapses to empty array).
   */
  public function testExtractAllCollapsesNullValueToEmptyArray(): void {
    $result = $this->service->extractAll(["key" => NULL], "key");
    $this->assertSame([], $result);
  }

  /**
   * Tests extractAll().
   *
   * Covers spec-registry: LANG-19 (no match collapses to empty array).
   */
  public function testExtractAllReturnsEmptyArrayWhenNoMatch(): void {
    $result = $this->service->extractAll($this->sampleData, "$.nonexistent");
    $this->assertIsArray($result);
    $this->assertEmpty($result);
  }

  /**
   * Tests exists().
   */
  public function testExistsReturnsTrueForExistingPath(): void {
    $this->assertTrue($this->service->exists($this->sampleData, "$.store.name"));
    $this->assertTrue($this->service->exists($this->sampleData, "store.name"));
  }

  /**
   * Tests exists().
   *
   * Covers spec-registry: LANG-20 (empty path is TRUE for any data).
   */
  public function testExistsWithEmptyPathReturnsTrue(): void {
    $this->assertTrue($this->service->exists($this->sampleData, ""));
    $this->assertTrue($this->service->exists(NULL, ""));
    $this->assertTrue($this->service->exists("scalar", ""));
  }

  /**
   * Tests exists().
   *
   * Covers spec-registry: LANG-20 (scalar plus property path is FALSE).
   */
  public function testExistsReturnsFalseForNonArrayData(): void {
    // Scalar data doesn't have property paths.
    $this->assertFalse($this->service->exists("string", "any.path"));
    $this->assertFalse($this->service->exists(123, "some.property"));
    $this->assertFalse($this->service->exists(NULL, "test"));
  }

  /**
   * Tests exists().
   */
  public function testExistsWithJsonPathForMissingData(): void {
    // JSONPath queries that return empty results.
    $emptyData = ["items" => []];
    $this->assertFalse($this->service->exists($emptyData, "$.items[0]"));
  }

  /**
   * Tests applyMappings().
   */
  public function testApplyMappingsWithJsonPath(): void {
    // Note: applyMappings uses extractFirst(), so wildcard expressions
    // return only the first match. Use extractAll() for multiple values.
    $mappings = [
      "store_name" => "$.store.name",
      "first_user" => "$.users[0].name",
    // Returns first match only.
      "first_email" => "$.users[*].email",
    ];

    $result = $this->service->applyMappings($this->sampleData, $mappings);

    $this->assertEquals("Test Store", $result["store_name"]);
    $this->assertEquals("Alice", $result["first_user"]);
    // applyMappings uses extractFirst, so wildcard returns first match.
    $this->assertEquals("alice@example.com", $result["first_email"]);
  }

  /**
   * Tests applyMappings().
   */
  public function testApplyMappingsWithPropertyPaths(): void {
    $mappings = [
      "store_name" => "store.name",
      "version" => "metadata.version",
    ];

    $result = $this->service->applyMappings($this->sampleData, $mappings);

    $this->assertEquals("Test Store", $result["store_name"]);
    $this->assertEquals("1.0", $result["version"]);
  }

  /**
   * Tests applyMappings().
   *
   * Covers spec-registry: LANG-18 (literal escapes bypass extraction).
   */
  public function testApplyMappingsWithLiteralValues(): void {
    $mappings = [
      "static_key" => "literal:my_static_value",
      "quoted_value" => '"quoted string"',
      "single_quoted" => "'single quoted'",
    ];

    $result = $this->service->applyMappings($this->sampleData, $mappings);

    $this->assertEquals("my_static_value", $result["static_key"]);
    $this->assertEquals("quoted string", $result["quoted_value"]);
    $this->assertEquals("single quoted", $result["single_quoted"]);
  }

  /**
   * Tests extract().
   *
   * Covers spec-registry: LANG-9 (broken query logs a warning, returns the
   * default, never throws).
   */
  public function testExtractLogsWarningAndReturnsDefaultForBrokenQuery(): void {
    $logger = $this->prophesize(LoggerInterface::class);
    $logger->warning("JSONPath query failed for '@path': @error", Argument::type('array'))
      ->shouldBeCalledOnce();
    $service = new JsonPathService($logger->reveal());

    $result = $service->extract($this->sampleData, '$.[invalid', 'fallback');

    $this->assertSame('fallback', $result);
  }

  /**
   * A `$`-query that compiles but matches NOTHING logs nothing at all.
   *
   * The warning is reserved for a throwable out of compile/find. A valid
   * query with an empty result set is a normal outcome: the caller's default
   * comes back silently. So the absence of a warning is NOT evidence that the
   * path was valid — the two cases are indistinguishable in the log.
   *
   * Covers spec-registry: LANG-9 (a no-match JSONPath query is silent).
   */
  public function testNoMatchJsonPathQueryLogsNothing(): void {
    $logger = $this->prophesize(LoggerInterface::class);
    $logger->warning(Argument::cetera())->shouldNotBeCalled();
    $service = new JsonPathService($logger->reveal());

    $result = $service->extract($this->sampleData, '$.store.nonexistent', 'fallback');

    $this->assertSame('fallback', $result);
  }

  /**
   * A property-path (non-`$`) miss is silent too — a different silent arm.
   *
   * Nothing on the fallback route logs a miss: AccessException and
   * UnexpectedTypeException are swallowed, and non-array/non-object data is
   * rejected before PropertyAccess is consulted at all. Only some OTHER
   * throwable produces "Property path extraction failed".
   *
   * The two misses also differ in their RETURN value, which is worth pinning:
   * with PropertyAccess configured to ignore invalid indices, a merely absent
   * array key is "readable" and yields NULL, so the caller's `default` is
   * never reached (the NULL/no-match conflation of LANG-8); the scalar-data
   * guard does return the default.
   *
   * Covers spec-registry: LANG-9 (the property-path fallback miss is silent).
   */
  public function testPropertyPathMissLogsNothing(): void {
    $logger = $this->prophesize(LoggerInterface::class);
    $logger->warning(Argument::cetera())->shouldNotBeCalled();
    $service = new JsonPathService($logger->reveal());

    // Absent key inside a readable array: NULL, not the default.
    $this->assertNull($service->extract($this->sampleData, 'store.nonexistent', 'fallback'));
    // Non-array, non-object data never reaches PropertyAccess at all.
    $this->assertSame('fallback', $service->extract('a scalar', 'store.name', 'fallback'));
  }

  /**
   * Tests isValidJsonPath().
   */
  public function testIsValidJsonPathReturnsTrueForValidExpressions(): void {
    $this->assertTrue($this->service->isValidJsonPath("$.users"));
    $this->assertTrue($this->service->isValidJsonPath("$.users[*].name"));
    $this->assertTrue($this->service->isValidJsonPath("$..email"));
  }

  /**
   * Tests isValidJsonPath().
   */
  public function testIsValidJsonPathReturnsFalseForInvalidExpressions(): void {
    // Not JSONPath (no $).
    $this->assertFalse($this->service->isValidJsonPath("users.name"));
    // Invalid syntax.
    $this->assertFalse($this->service->isValidJsonPath("$.[invalid"));
  }

  /**
   * Tests extract().
   */
  public function testExtractWithJsonString(): void {
    $jsonString = '{"name": "Test", "value": 123}';
    $result = $this->service->extract($jsonString, "$.name");
    $this->assertEquals("Test", $result);
  }

  /**
   * Tests extract().
   */
  public function testExtractWithNestedJsonPath(): void {
    $result = $this->service->extract($this->sampleData, "$.store.books[*].price");
    $this->assertIsArray($result);
    $this->assertEquals([10, 15, 8], $result);
  }

  /**
   * Tests extract with slice notation.
   *
   * Covers spec-registry: LANG-15 (multi-value [n:m] path stays an array).
   *
   * @param string $path
   *   The JSONPath expression.
   * @param array<int, mixed> $expected
   *   Expected result.
   */
  #[DataProvider('sliceNotationProvider')]
  public function testExtractWithSliceNotation(string $path, array $expected): void {
    $data = ["items" => [1, 2, 3, 4, 5]];
    $result = $this->service->extract($data, $path);
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for slice notation tests.
   *
   * @return array<string, array{0: string, 1: array<int, int>}>
   *   Test cases.
   */
  public static function sliceNotationProvider(): array {
    return [
      "first three" => ["$.items[0:3]", [1, 2, 3]],
      "last two" => ["$.items[-2:]", [4, 5]],
    ];
  }

  /**
   * Tests extract().
   */
  public function testExtractWithNullData(): void {
    $result = $this->service->extract(NULL, "$.any.path", "default");
    $this->assertEquals("default", $result);
  }

  /**
   * Tests extract().
   */
  public function testExtractWithScalarData(): void {
    $result = $this->service->extract("simple string", "$.path", "default");
    $this->assertEquals("default", $result);
  }

  /**
   * Tests applyMappings().
   *
   * Covers spec-registry: LANG-18 (literal beside path forms per mapping).
   */
  public function testApplyMappingsMixedPaths(): void {
    $mappings = [
      "jsonpath_field" => "$.store.name",
      "property_field" => "metadata.version",
      "literal_field" => "literal:static",
    ];

    $result = $this->service->applyMappings($this->sampleData, $mappings);

    $this->assertEquals("Test Store", $result["jsonpath_field"]);
    $this->assertEquals("1.0", $result["property_field"]);
    $this->assertEquals("static", $result["literal_field"]);
  }

}
