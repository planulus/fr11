<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop\Service\EntitySerializer;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\EntityQuery;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Tests the EntityQuery node processor.
 *
 * EntityQuery's whole process() body — including entity-type resolution,
 * condition/operator validation, and query execution — sits inside a single
 * `catch (\Exception $e)` that converts every failure into an in-band
 * `success: FALSE` result. It therefore never throws out of process(): the
 * RT-ERR / ERR-1 "processor throws \RuntimeException -> error Output"
 * contract does not apply to this file, because there is no exception path
 * that escapes it. These tests pin the in-band error-result contract
 * instead (no existing spec-registry rule governs that shape today).
 *
 * Access checking IS present and configurable via the `access_check`
 * parameter (default TRUE), passed straight to
 * QueryInterface::accessCheck() — confirmed by
 * testAccessCheckDefaultsToTrueAndIsPassedToQuery() and
 * testAccessCheckCanBeDisabled().
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(EntityQuery::class)]
class EntityQueryTest extends TestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Builds an EntityQuery processor with a mocked entity type manager.
   *
   * @param \Drupal\Core\Entity\EntityStorageInterface&\PHPUnit\Framework\MockObject\MockObject $storage
   *   The storage mock returned for the given entity type.
   * @param string $entityTypeId
   *   The entity type id the storage mock is registered for.
   * @param (\Drupal\Core\Entity\EntityTypeInterface&\PHPUnit\Framework\MockObject\MockObject)|null $definition
   *   The entity type definition mock, or NULL to build a basic node-like one.
   *
   * @return array{0: EntityQuery, 1: \Drupal\Core\Entity\EntityTypeManagerInterface&\PHPUnit\Framework\MockObject\MockObject, 2: \Drupal\flowdrop\Service\EntitySerializer&\PHPUnit\Framework\MockObject\MockObject}
   *   The processor plus its entity type manager and serializer mocks.
   */
  private function createProcessor(
    EntityStorageInterface&MockObject $storage,
    string $entityTypeId = "node",
    (EntityTypeInterface&MockObject)|null $definition = NULL,
  ): array {
    $definition ??= $this->createEntityType("nid", "status", "type");

    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method("getStorage")->with($entityTypeId)->willReturn($storage);
    $entityTypeManager->method("getDefinition")->with($entityTypeId)->willReturn($definition);
    $entityTypeManager->method("getDefinitions")->willReturn([]);

    $serializer = $this->createMock(EntitySerializer::class);

    $processor = new EntityQuery([], "entity_query", ["id" => "entity_query"], $entityTypeManager, $serializer);

    return [$processor, $entityTypeManager, $serializer];
  }

  /**
   * Builds an entity type definition mock exposing the given key names.
   */
  private function createEntityType(?string $idKey, ?string $statusKey, ?string $bundleKey): EntityTypeInterface&MockObject {
    $definition = $this->createMock(EntityTypeInterface::class);
    $definition->method("getKey")->willReturnMap([
      ["id", $idKey],
      ["status", $statusKey],
      ["bundle", $bundleKey],
    ]);
    $definition->method("getGroup")->willReturn("content");
    $definition->method("getLabel")->willReturn("Content");
    return $definition;
  }

  /**
   * Builds a query mock that records condition() calls and returns $ids.
   *
   * @param list<mixed> $ids
   *   The ids execute() should return.
   */
  private function createQueryMock(array $ids = []): QueryInterface&MockObject {
    $query = $this->createMock(QueryInterface::class);
    $query->method("accessCheck")->willReturnSelf();
    $query->method("condition")->willReturnSelf();
    $query->method("sort")->willReturnSelf();
    $query->method("range")->willReturnSelf();
    $query->method("execute")->willReturn($ids);
    return $query;
  }

  /**
   * Builds a minimal loadable entity mock.
   */
  private function createEntity(string $id, string $bundle = "article"): EntityInterface&MockObject {
    $entity = $this->createMock(EntityInterface::class);
    $entity->method("id")->willReturn($id);
    $entity->method("uuid")->willReturn("uuid-" . $id);
    $entity->method("label")->willReturn("Label " . $id);
    $entity->method("bundle")->willReturn($bundle);
    return $entity;
  }

  /**
   * Type-narrows the "results" list of a process() payload.
   *
   * @param array<string, mixed> $result
   *   The process() return value.
   *
   * @return list<array<string, mixed>>
   *   The narrowed "results" rows.
   */
  private function resultsOf(array $result): array {
    $results = $result["results"];
    $this->assertIsArray($results);
    $rows = [];
    foreach ($results as $row) {
      $this->assertIsArray($row);
      $normalized = [];
      foreach ($row as $key => $value) {
        $normalized[(string) $key] = $value;
      }
      $rows[] = $normalized;
    }
    return $rows;
  }

  /**
   * Type-narrows the "error_message" of a process() payload.
   *
   * @param array<string, mixed> $result
   *   The process() return value.
   *
   * @return string
   *   The narrowed error message.
   */
  private function errorMessageOf(array $result): string {
    $message = $result["error_message"];
    $this->assertIsString($message);
    return $message;
  }

  /**
   * Tests a successful query returns IDs and basic entity info.
   */
  public function testSuccessfulQueryReturnsBasicInfo(): void {
    $query = $this->createQueryMock(["1", "2"]);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method("getQuery")->willReturn($query);
    $storage->method("loadMultiple")->with(["1", "2"])->willReturn([
      "1" => $this->createEntity("1"),
      "2" => $this->createEntity("2"),
    ]);

    [$processor] = $this->createProcessor($storage);

    $result = $processor->process(new ParameterBag([]));

    $this->assertTrue($result["success"]);
    $this->assertSame(2, $result["count"]);
    $this->assertSame("node", $result["entity_type"]);
    $this->assertSame(["1", "2"], $result["ids"]);
    $this->assertSame([], $result["entities"]);
    $this->assertFalse($result["has_more"]);
    $rows = $this->resultsOf($result);
    $this->assertCount(2, $rows);
    $this->assertSame([
      "id" => "1",
      "uuid" => "uuid-1",
      "label" => "Label 1",
      "bundle" => "article",
      "entity_type" => "node",
    ], $rows[0]);
  }

  /**
   * Tests an empty result set is shaped consistently.
   */
  public function testEmptyResultSet(): void {
    $query = $this->createQueryMock([]);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method("getQuery")->willReturn($query);
    $storage->expects($this->never())->method("loadMultiple");

    [$processor] = $this->createProcessor($storage);

    $result = $processor->process(new ParameterBag([]));

    $this->assertTrue($result["success"]);
    $this->assertSame(0, $result["count"]);
    $this->assertSame([], $result["results"]);
    $this->assertSame([], $result["ids"]);
    $this->assertSame([], $result["entities"]);
    $this->assertFalse($result["has_more"]);
  }

  /**
   * Tests load_entities=TRUE serializes full entities via EntitySerializer.
   */
  public function testLoadEntitiesTrueSerializesFullEntities(): void {
    $query = $this->createQueryMock(["7"]);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method("getQuery")->willReturn($query);
    $entity = $this->createEntity("7");
    $storage->method("loadMultiple")->with(["7"])->willReturn(["7" => $entity]);

    [$processor, , $serializer] = $this->createProcessor($storage);
    $serializer->expects($this->once())
      ->method("serialize")
      ->with($entity)
      ->willReturn(["entity_type" => "node", "id" => "7"]);

    $result = $processor->process(new ParameterBag(["load_entities" => TRUE]));

    $this->assertSame([["entity_type" => "node", "id" => "7"]], $result["entities"]);
    $rows = $this->resultsOf($result);
    $this->assertSame(["entity_type" => "node", "id" => "7"], $rows[0]["entity"]);
    $this->assertSame("7", $rows[0]["id"]);
  }

  /**
   * Tests has_more is TRUE when the result count equals the limit.
   */
  public function testHasMoreTrueWhenCountEqualsLimit(): void {
    $query = $this->createQueryMock(["1", "2"]);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method("getQuery")->willReturn($query);
    $storage->method("loadMultiple")->willReturn([
      "1" => $this->createEntity("1"),
      "2" => $this->createEntity("2"),
    ]);

    [$processor] = $this->createProcessor($storage);

    $result = $processor->process(new ParameterBag(["limit" => 2]));

    $this->assertTrue($result["has_more"]);
  }

  /**
   * Tests the bundle condition is applied only when a bundle key exists.
   */
  public function testBundleConditionAppliedWhenBundleKeyExists(): void {
    $query = $this->createQueryMock([]);
    $query->expects($this->once())->method("condition")->with("type", "article");
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method("getQuery")->willReturn($query);

    [$processor] = $this->createProcessor($storage);

    $processor->process(new ParameterBag(["bundle" => "article", "published_only" => FALSE]));
  }

  /**
   * Tests no bundle condition applies when the type has no bundle key.
   */
  public function testNoBundleConditionWhenEntityTypeHasNoBundleKey(): void {
    $definition = $this->createEntityType("id", NULL, NULL);
    $query = $this->createQueryMock([]);
    $query->expects($this->never())->method("condition");
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method("getQuery")->willReturn($query);

    [$processor] = $this->createProcessor($storage, "node", $definition);

    $result = $processor->process(new ParameterBag(["bundle" => "article", "published_only" => FALSE]));

    $this->assertTrue($result["success"]);
  }

  /**
   * Tests the published_only condition is applied via the status key.
   */
  public function testPublishedOnlyConditionAppliedWhenStatusKeyExists(): void {
    $query = $this->createQueryMock([]);
    $query->expects($this->once())->method("condition")->with("status", 1);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method("getQuery")->willReturn($query);

    [$processor] = $this->createProcessor($storage);

    $processor->process(new ParameterBag(["published_only" => TRUE]));
  }

  /**
   * Tests the changed_after condition adds a ">" comparison on "changed".
   */
  public function testChangedAfterConditionApplied(): void {
    $query = $this->createQueryMock([]);
    $query->expects($this->once())->method("condition")->with("changed", 1000, ">");
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method("getQuery")->willReturn($query);

    [$processor] = $this->createProcessor($storage);

    $processor->process(new ParameterBag(["published_only" => FALSE, "changed_after" => 1000]));
  }

  /**
   * Tests a custom condition is applied with its operator and value.
   */
  public function testCustomConditionAppliedWithOperator(): void {
    $query = $this->createQueryMock([]);
    $query->expects($this->once())->method("condition")->with("title", "Hello", "LIKE");
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method("getQuery")->willReturn($query);

    [$processor] = $this->createProcessor($storage);

    $processor->process(new ParameterBag([
      "published_only" => FALSE,
      "conditions" => [
        ["field" => "title", "value" => "Hello", "operator" => "like"],
      ],
    ]));
  }

  /**
   * Tests a float condition value is cast to a string before binding.
   */
  public function testCustomConditionFloatValueCastToString(): void {
    $query = $this->createQueryMock([]);
    $query->expects($this->once())->method("condition")->with("weight", "1.5", "=");
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method("getQuery")->willReturn($query);

    [$processor] = $this->createProcessor($storage);

    $processor->process(new ParameterBag([
      "published_only" => FALSE,
      "conditions" => [
        ["field" => "weight", "value" => 1.5],
      ],
    ]));
  }

  /**
   * Tests malformed condition entries (missing field/value) are skipped.
   */
  public function testMalformedConditionsAreSkipped(): void {
    $query = $this->createQueryMock([]);
    $query->expects($this->never())->method("condition");
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method("getQuery")->willReturn($query);

    [$processor] = $this->createProcessor($storage);

    $result = $processor->process(new ParameterBag([
      "published_only" => FALSE,
      "conditions" => [
        "not-an-array",
        ["field" => "title"],
        ["value" => "no field"],
      ],
    ]));

    $this->assertTrue($result["success"]);
  }

  /**
   * Tests an invalid operator returns an in-band failure, not an exception.
   */
  public function testInvalidOperatorReturnsInBandFailure(): void {
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method("getQuery")->willReturn($this->createQueryMock());

    [$processor] = $this->createProcessor($storage);

    $result = $processor->process(new ParameterBag([
      "published_only" => FALSE,
      "conditions" => [
        ["field" => "title", "value" => "x", "operator" => "DROP TABLE"],
      ],
    ]));

    $this->assertFalse($result["success"]);
    $this->assertSame(0, $result["count"]);
    $this->assertSame([], $result["results"]);
    $this->assertStringContainsString("Invalid query operator: DROP TABLE", $this->errorMessageOf($result));
  }

  /**
   * Tests an invalid field name returns an in-band failure.
   */
  public function testInvalidFieldNameReturnsInBandFailure(): void {
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method("getQuery")->willReturn($this->createQueryMock());

    [$processor] = $this->createProcessor($storage);

    $result = $processor->process(new ParameterBag([
      "published_only" => FALSE,
      "conditions" => [
        ["field" => "bad field!", "value" => "x"],
      ],
    ]));

    $this->assertFalse($result["success"]);
    $this->assertStringContainsString("Invalid field name: bad field!", $this->errorMessageOf($result));
  }

  /**
   * Tests a field name with a trailing newline is refused (DYN-3).
   *
   * "title\n" is otherwise a valid field name; a bare "$" anchor would
   * accept it because "$" also matches just before a trailing newline.
   */
  public function testFieldNameWithTrailingNewlineReturnsInBandFailure(): void {
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method("getQuery")->willReturn($this->createQueryMock());

    [$processor] = $this->createProcessor($storage);

    $result = $processor->process(new ParameterBag([
      "published_only" => FALSE,
      "conditions" => [
        ["field" => "title\n", "value" => "x"],
      ],
    ]));

    $this->assertFalse($result["success"]);
    $this->assertStringContainsString("Invalid field name: title", $this->errorMessageOf($result));
  }

  /**
   * Tests a non-scalar/array/bool condition value returns an in-band failure.
   */
  public function testInvalidConditionValueTypeReturnsInBandFailure(): void {
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method("getQuery")->willReturn($this->createQueryMock());

    [$processor] = $this->createProcessor($storage);

    $result = $processor->process(new ParameterBag([
      "published_only" => FALSE,
      "conditions" => [
        ["field" => "title", "value" => new \stdClass()],
      ],
    ]));

    $this->assertFalse($result["success"]);
    $this->assertStringContainsString("Invalid condition value for field title", $this->errorMessageOf($result));
  }

  /**
   * Tests an unknown entity type returns an in-band failure.
   *
   * `getStorage()` throwing (e.g. PluginNotFoundException) is inside the
   * same try/catch as everything else, so it degrades to the same
   * `success: FALSE` shape rather than propagating.
   */
  public function testUnknownEntityTypeReturnsInBandFailure(): void {
    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method("getStorage")
      ->willThrowException(new \InvalidArgumentException("The \"bogus_type\" entity type does not exist."));
    $entityTypeManager->method("getDefinitions")->willReturn([]);

    $serializer = $this->createMock(EntitySerializer::class);
    $processor = new EntityQuery([], "entity_query", ["id" => "entity_query"], $entityTypeManager, $serializer);

    $result = $processor->process(new ParameterBag(["entity_type" => "bogus_type"]));

    $this->assertFalse($result["success"]);
    $this->assertSame("bogus_type", $result["entity_type"]);
    $this->assertStringContainsString("bogus_type", $this->errorMessageOf($result));
  }

  /**
   * Tests sort() is called with the configured field and direction.
   */
  public function testSortFieldAndDirectionApplied(): void {
    $query = $this->createQueryMock([]);
    $query->expects($this->once())->method("sort")->with("title", "ASC");
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method("getQuery")->willReturn($query);

    [$processor] = $this->createProcessor($storage);

    $processor->process(new ParameterBag([
      "published_only" => FALSE,
      "sort_field" => "title",
      "sort_direction" => "asc",
    ]));
  }

  /**
   * Tests an invalid sort direction falls back to DESC.
   */
  public function testInvalidSortDirectionFallsBackToDesc(): void {
    $query = $this->createQueryMock([]);
    $query->expects($this->once())->method("sort")->with("changed", "DESC");
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method("getQuery")->willReturn($query);

    [$processor] = $this->createProcessor($storage);

    $processor->process(new ParameterBag([
      "published_only" => FALSE,
      "sort_direction" => "sideways",
    ]));
  }

  /**
   * Tests range() receives the configured offset and limit.
   */
  public function testRangeUsesOffsetAndLimit(): void {
    $query = $this->createQueryMock([]);
    $query->expects($this->once())->method("range")->with(10, 25);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method("getQuery")->willReturn($query);

    [$processor] = $this->createProcessor($storage);

    $processor->process(new ParameterBag([
      "published_only" => FALSE,
      "offset" => 10,
      "limit" => 25,
    ]));
  }

  /**
   * Tests access_check defaults to TRUE and is passed to the query.
   */
  public function testAccessCheckDefaultsToTrueAndIsPassedToQuery(): void {
    $query = $this->createQueryMock([]);
    $query->expects($this->once())->method("accessCheck")->with(TRUE);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method("getQuery")->willReturn($query);

    [$processor] = $this->createProcessor($storage);

    $processor->process(new ParameterBag(["published_only" => FALSE]));
  }

  /**
   * Tests access_check can be disabled.
   */
  public function testAccessCheckCanBeDisabled(): void {
    $query = $this->createQueryMock([]);
    $query->expects($this->once())->method("accessCheck")->with(FALSE);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method("getQuery")->willReturn($query);

    [$processor] = $this->createProcessor($storage);

    $processor->process(new ParameterBag(["published_only" => FALSE, "access_check" => FALSE]));
  }

  /**
   * Tests create() wires services from the container.
   */
  public function testCreateWiresServicesFromContainer(): void {
    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $serializer = $this->createMock(EntitySerializer::class);

    $container = $this->createMock(ContainerInterface::class);
    $container->method("get")->willReturnMap([
      ["entity_type.manager", $entityTypeManager],
      ["flowdrop.entity_serializer", $serializer],
    ]);

    $processor = EntityQuery::create($container, [], "entity_query", ["id" => "entity_query"]);

    $this->assertInstanceOf(EntityQuery::class, $processor);
  }

  /**
   * Tests getParameterSchema() shape, including entity-type oneOf options.
   */
  public function testGetParameterSchemaShape(): void {
    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $contentType = $this->createMock(EntityTypeInterface::class);
    $contentType->method("getGroup")->willReturn("content");
    $contentType->method("getLabel")->willReturn("Content");
    $configType = $this->createMock(EntityTypeInterface::class);
    $configType->method("getGroup")->willReturn("configuration");
    $configType->method("getLabel")->willReturn("Config");
    $entityTypeManager->method("getDefinitions")->willReturn([
      "node" => $contentType,
      "action" => $configType,
    ]);
    $serializer = $this->createMock(EntitySerializer::class);

    $processor = new EntityQuery([], "entity_query", ["id" => "entity_query"], $entityTypeManager, $serializer);

    $schema = $processor->getParameterSchema();

    $this->assertSame("object", $this->assertArrayPath($schema, "type"));
    $this->assertSame(["entity_type"], $this->assertArrayPath($schema, "required"));
    $properties = $this->assertArrayPathArray($schema, "properties");
    $this->assertArrayHasKey("entity_type", $properties);
    $this->assertArrayHasKey("conditions", $properties);
    $this->assertArrayHasKey("access_check", $properties);
    $this->assertTrue($this->assertArrayPath($schema, "properties.access_check.default"));

    // Only the "content" group entity type is offered.
    $oneOf = $this->assertArrayPathList($schema, "properties.entity_type.oneOf");
    $this->assertCount(1, $oneOf);
    $this->assertSame("node", $oneOf[0]["const"]);
  }

  /**
   * Tests getEntityTypeOptions() falls back to a fixed list on failure.
   *
   * @throws \ReflectionException
   */
  public function testEntityTypeOptionsFallsBackOnFailure(): void {
    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method("getDefinitions")->willThrowException(new \RuntimeException("boom"));
    $serializer = $this->createMock(EntitySerializer::class);

    $processor = new EntityQuery([], "entity_query", ["id" => "entity_query"], $entityTypeManager, $serializer);

    $schema = $processor->getParameterSchema();
    $oneOf = $this->assertArrayPathList($schema, "properties.entity_type.oneOf");
    $consts = array_column($oneOf, "const");

    $this->assertSame(["node", "taxonomy_term", "user"], $consts);
  }

  /**
   * Tests getOutputSchema() shape.
   */
  public function testGetOutputSchemaShape(): void {
    $storage = $this->createMock(EntityStorageInterface::class);
    [$processor] = $this->createProcessor($storage);

    $schema = $processor->getOutputSchema();

    $this->assertSame("object", $this->assertArrayPath($schema, "type"));
    $properties = $this->assertArrayPathArray($schema, "properties");
    foreach (["success", "count", "entity_type", "bundle", "results", "ids", "entities", "has_more", "error_message"] as $key) {
      $this->assertArrayHasKey($key, $properties);
    }
  }

}
