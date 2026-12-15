<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop\Plugin\ExpressionEvaluator\ExpressionEvaluatorInterface;
use Drupal\flowdrop\Service\ExpressionEvaluatorPluginManager;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\DataMapper;
use PHPUnit\Framework\TestCase;

/**
 * Tests the DataMapper node processor.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(DataMapper::class)]
class DataMapperTest extends TestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Creates a DataMapper processor with a mock evaluator manager.
   *
   * The mock evaluator performs simple variable substitution for testing:
   * expressions like "first_name ~ \" \" ~ last_name" are simulated by
   * looking up variable names in the context.
   *
   * @param callable|null $evaluateCallback
   *   Optional custom evaluate callback. If NULL, uses a simple string
   *   substitution that replaces variable references with context values.
   *
   * @return \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\DataMapper
   *   The processor instance.
   */
  private function createProcessor(?callable $evaluateCallback = NULL): DataMapper {
    $evaluator = $this->createMock(ExpressionEvaluatorInterface::class);

    if ($evaluateCallback !== NULL) {
      $evaluator->method("evaluate")->willReturnCallback($evaluateCallback);
    }
    else {
      // Default: simple string substitution replacing {{ var }} with values.
      $evaluator->method("evaluate")->willReturnCallback(
        function (string $expression, mixed $context): mixed {
          if (!is_array($context)) {
            return $expression;
          }
          $result = $expression;
          foreach ($context as $key => $value) {
            if (is_scalar($value) || $value === NULL) {
              $result = str_replace(
                "{{ {$key} }}",
                $value !== NULL ? (string) $value : "",
                $result
              );
            }
          }
          return $result;
        }
      );
    }

    $evaluatorManager = $this->createMock(ExpressionEvaluatorPluginManager::class);
    $evaluatorManager->method("createInstance")->willReturn($evaluator);
    $evaluatorManager->method("getDefinitions")->willReturn([
      "expression_language" => ["label" => "Expression Language"],
      "twig" => ["label" => "Twig"],
      "jsonpath" => ["label" => "JSONPath"],
      "property_path" => ["label" => "Property Path"],
    ]);

    return new DataMapper([], "data_mapper", ["id" => "data_mapper"], $evaluatorManager);
  }

  /**
   * Tests simple expression evaluation.
   */
  public function testSimpleExpression(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "dynamicInputs" => [
        ["name" => "first_name", "label" => "First Name", "dataType" => "string"],
        ["name" => "last_name", "label" => "Last Name", "dataType" => "string"],
      ],
      "dynamicOutputs" => [
        [
          "name" => "full_name",
          "label" => "Full Name",
          "dataType" => "string",
          "value" => "{{ first_name }} {{ last_name }}",
        ],
      ],
      "first_name" => "Alice",
      "last_name" => "Smith",
    ]);

    $result = $processor->process($params);

    $this->assertArrayHasKey("full_name", $result);
    $this->assertEquals("Alice Smith", $result["full_name"]);
  }

  /**
   * Tests multiple output expressions.
   */
  public function testMultipleOutputs(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "dynamicInputs" => [
        ["name" => "name", "label" => "Name", "dataType" => "string"],
        ["name" => "city", "label" => "City", "dataType" => "string"],
      ],
      "dynamicOutputs" => [
        [
          "name" => "greeting",
          "label" => "Greeting",
          "dataType" => "string",
          "value" => "Hello {{ name }}",
        ],
        [
          "name" => "location",
          "label" => "Location",
          "dataType" => "string",
          "value" => "{{ name }} lives in {{ city }}",
        ],
      ],
      "name" => "Bob",
      "city" => "Berlin",
    ]);

    $result = $processor->process($params);

    $this->assertCount(2, $result);
    $this->assertEquals("Hello Bob", $result["greeting"]);
    $this->assertEquals("Bob lives in Berlin", $result["location"]);
  }

  /**
   * Tests empty expression returns NULL.
   *
   * The short-circuit is engine-independent: DataMapper never reaches the
   * evaluator for an empty output expression, so the four evaluators'
   * divergent empty-expression polarity is invisible from this node.
   *
   * Covers spec-registry: LANG-3 (DataMapper short-circuits an empty output
   * expression to NULL, whatever the engine).
   */
  public function testEmptyExpressionReturnsNull(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "dynamicInputs" => [],
      "dynamicOutputs" => [
        ["name" => "empty_output", "label" => "Empty", "dataType" => "string", "value" => ""],
      ],
    ]);

    $result = $processor->process($params);

    $this->assertArrayHasKey("empty_output", $result);
    $this->assertNull($result["empty_output"]);
  }

  /**
   * Tests with no dynamic ports defined.
   */
  public function testNoDynamicPorts(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([]);

    $result = $processor->process($params);

    $this->assertSame([], $result);
  }

  /**
   * Tests that output definitions with empty names are skipped.
   */
  public function testEmptyNameSkipped(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "dynamicInputs" => [],
      "dynamicOutputs" => [
        ["name" => "", "label" => "No Name", "value" => "should be skipped"],
        ["name" => "valid", "label" => "Valid", "dataType" => "string", "value" => "ok"],
      ],
    ]);

    $result = $processor->process($params);

    $this->assertCount(1, $result);
    $this->assertArrayHasKey("valid", $result);
    $this->assertArrayNotHasKey("", $result);
  }

  /**
   * Tests parameterSchema includes dynamicInputs, dynamicOutputs, and engine.
   */
  public function testParameterSchemaIncludesDynamicPortsAndEngine(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getParameterSchema();

    $this->assertEquals("object", $this->assertArrayPath($schema, "type"));
    $properties = $schema["properties"];
    $this->assertArrayHasKey("dynamicInputs", $properties);
    $this->assertArrayHasKey("dynamicOutputs", $properties);
    $this->assertArrayHasKey("engine", $properties);
    $this->assertEquals("array", $this->assertArrayPath($properties, "dynamicInputs.type"));
    $this->assertEquals("array", $this->assertArrayPath($properties, "dynamicOutputs.type"));
    $this->assertEquals("string", $this->assertArrayPath($properties, "engine.type"));
    $this->assertEquals("expression_language", $this->assertArrayPath($properties, "engine.default"));

    // Output items should have a 'value' property for expressions.
    $outputItemProps = $this->assertArrayPathArray($properties, "dynamicOutputs.items.properties");
    $this->assertArrayHasKey("value", $outputItemProps);
    $this->assertEquals("template", $this->assertArrayPath($outputItemProps, "value.format"));
  }

  /**
   * Tests output schema is empty (all outputs are dynamic).
   */
  public function testOutputSchemaEmpty(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getOutputSchema();

    $this->assertArrayHasKey("type", $schema);
    $this->assertEquals("object", $schema["type"]);
    $this->assertArrayHasKey("properties", $schema);
    $this->assertEmpty($schema["properties"]);
  }

  /**
   * Tests that reserved port names are rejected.
   */
  public function testReservedNameRejected(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "dynamicInputs" => [
        ["name" => "trigger", "label" => "Trigger", "dataType" => "string"],
      ],
      "dynamicOutputs" => [],
    ]);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage("reserved");
    $processor->process($params);
  }

  /**
   * Tests that internal parameter names (__ prefix) are rejected.
   */
  public function testInternalNameRejected(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "dynamicInputs" => [
        ["name" => "dynamicInputs", "label" => "Bad", "dataType" => "string"],
      ],
      "dynamicOutputs" => [],
    ]);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage("reserved");
    $processor->process($params);
  }

  /**
   * Tests that invalid port names are rejected.
   */
  public function testInvalidNameRejected(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "dynamicInputs" => [
        ["name" => "123invalid", "label" => "Bad", "dataType" => "string"],
      ],
      "dynamicOutputs" => [],
    ]);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage("must start with a letter");
    $processor->process($params);
  }

  /**
   * Tests that duplicate port names across inputs and outputs are rejected.
   */
  public function testDuplicateNameRejected(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "dynamicInputs" => [
        ["name" => "data", "label" => "Input Data", "dataType" => "string"],
      ],
      "dynamicOutputs" => [
        ["name" => "data", "label" => "Output Data", "dataType" => "string", "value" => "{{ data }}"],
      ],
    ]);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage("Duplicate");
    $processor->process($params);
  }

  /**
   * Tests that expression errors propagate as RuntimeException.
   *
   * Covers spec-registry: LANG-21 (one bad expression aborts the node).
   */
  public function testExpressionErrorPropagates(): void {
    $processor = $this->createProcessor(function (string $expression, mixed $context): mixed {
      throw new \RuntimeException("Expression syntax error: Unexpected token");
    });

    $params = new ParameterBag([
      "dynamicInputs" => [],
      "dynamicOutputs" => [
        ["name" => "bad", "label" => "Bad", "dataType" => "string", "value" => "invalid syntax"],
      ],
    ]);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage("Expression error in dynamic output 'bad'");
    $processor->process($params);
  }

  /**
   * A non-RuntimeException throwable is wrapped naming the output port.
   *
   * DataMapper's catch now matches its siblings': DataShaper and
   * DataExtractor catch \Throwable, so anything an engine throws is
   * re-wrapped with the failing expression's identity. DataMapper does the
   * same, so an \InvalidArgumentException (or a \TypeError) from an engine
   * is re-wrapped as a \RuntimeException naming the failing output port —
   * the author learns which port failed, and since both orchestrators
   * catch only \Exception the re-wrap is what turns the failure into a
   * node failure / error-edge route at all. Mirror of
   * DataShaperTest::testEvaluatorThrowableIsWrappedAsRuntimeException.
   *
   * Covers spec-registry: LANG-21 (the failure names the output port whose
   * expression failed) and LANG-29 (an expression error fails the node and
   * routes to the error edge uniformly across every node).
   */
  public function testNonRuntimeExceptionIsWrappedNamingTheOutputPort(): void {
    $processor = $this->createProcessor(function (): mixed {
      throw new \InvalidArgumentException("engine-native failure");
    });

    $params = new ParameterBag([
      "dynamicInputs" => [],
      "dynamicOutputs" => [
        ["name" => "bad", "label" => "Bad", "dataType" => "string", "value" => "boom"],
      ],
    ]);

    try {
      $processor->process($params);
      $this->fail("Expected a RuntimeException.");
    }
    catch (\RuntimeException $e) {
      $this->assertStringContainsString("bad", $e->getMessage());
      $this->assertStringContainsString("engine-native failure", $e->getMessage());
      $this->assertInstanceOf(\InvalidArgumentException::class, $e->getPrevious());
    }
  }

  /**
   * A \TypeError (an Error, not an Exception) is also wrapped.
   *
   * The orchestrators catch only \Exception, so a bare \TypeError from an
   * engine would otherwise never become a node failure / error-edge route
   * at all. Mirror of
   * DataExtractorTest::testForeignEvaluatorThrowableIsWrapped.
   *
   * Covers spec-registry: LANG-21 and LANG-29.
   */
  public function testTypeErrorIsWrappedNamingTheOutputPort(): void {
    $processor = $this->createProcessor(function (): mixed {
      throw new \TypeError("engine-native type mismatch");
    });

    $params = new ParameterBag([
      "dynamicInputs" => [],
      "dynamicOutputs" => [
        ["name" => "bad", "label" => "Bad", "dataType" => "string", "value" => "boom"],
      ],
    ]);

    try {
      $processor->process($params);
      $this->fail("Expected a RuntimeException.");
    }
    catch (\RuntimeException $e) {
      $this->assertStringContainsString("bad", $e->getMessage());
      $this->assertStringContainsString("engine-native type mismatch", $e->getMessage());
      $this->assertInstanceOf(\TypeError::class, $e->getPrevious());
    }
  }

  /**
   * Tests that non-array port definitions are safely skipped.
   */
  public function testMalformedDefinitionsSkipped(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "dynamicInputs" => [
        "not_an_array",
        ["name" => "valid_input", "label" => "Valid", "dataType" => "string"],
      ],
      "dynamicOutputs" => [
        42,
        ["name" => "valid_output", "label" => "Valid", "dataType" => "string", "value" => "{{ valid_input }}"],
      ],
      "valid_input" => "hello",
    ]);

    $result = $processor->process($params);

    $this->assertCount(1, $result);
    $this->assertEquals("hello", $result["valid_output"]);
  }

  /**
   * Tests that engine parameter is passed from params.
   */
  public function testEngineSelectionFromParams(): void {
    $evaluator = $this->createMock(ExpressionEvaluatorInterface::class);
    $evaluator->method("evaluate")->willReturn("result");

    $evaluatorManager = $this->createMock(ExpressionEvaluatorPluginManager::class);
    $evaluatorManager->expects($this->once())
      ->method("createInstance")
      ->with("twig")
      ->willReturn($evaluator);
    $evaluatorManager->method("getDefinitions")->willReturn([
      "expression_language" => ["label" => "Expression Language"],
      "twig" => ["label" => "Twig"],
    ]);

    $processor = new DataMapper([], "data_mapper", ["id" => "data_mapper"], $evaluatorManager);

    $params = new ParameterBag([
      "engine" => "twig",
      "dynamicInputs" => [],
      "dynamicOutputs" => [
        ["name" => "out", "label" => "Out", "dataType" => "string", "value" => "{{ test }}"],
      ],
    ]);

    $result = $processor->process($params);
    $this->assertEquals("result", $result["out"]);
  }

}
