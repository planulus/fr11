<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop\Plugin\ExpressionEvaluator\ExpressionEvaluatorInterface;
use Drupal\flowdrop\Service\ExpressionEvaluatorPluginManager;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\DataShaper;
use Drupal\flowdrop_node_processor\Service\JsonSchemaValidator;
use PHPUnit\Framework\TestCase;

/**
 * Tests the DataShaper node processor's mapping resolution semantics.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(DataShaper::class)]
class DataShaperTest extends TestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Creates a DataShaper with a mock evaluator manager and schema validator.
   *
   * @param \Drupal\flowdrop\Plugin\ExpressionEvaluator\ExpressionEvaluatorInterface $evaluator
   *   The evaluator the mocked manager hands out.
   *
   * @return \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\DataShaper
   *   The processor instance.
   */
  private function createProcessor(ExpressionEvaluatorInterface $evaluator): DataShaper {
    $evaluatorManager = $this->createMock(ExpressionEvaluatorPluginManager::class);
    $evaluatorManager->method("createInstance")->willReturn($evaluator);
    $evaluatorManager->method("getDefinitions")->willReturn([
      "property_path" => ["label" => "Property Path"],
    ]);

    $schemaValidator = $this->createMock(JsonSchemaValidator::class);
    $schemaValidator->method("validate")->willReturn([
      "valid" => TRUE,
      "errors" => [],
    ]);

    return new DataShaper(
      [],
      "data_shaper",
      ["id" => "data_shaper"],
      $evaluatorManager,
      $schemaValidator,
    );
  }

  /**
   * Special values short-circuit: the evaluator is never consulted.
   *
   * `_NOW_`, `_LITERAL:`, `_NULL_`, `_EMPTY_ARRAY_` and `_EMPTY_OBJECT_`
   * resolve before the expression engine — a source string of that exact
   * shape can never reach the evaluator. All five are exercised here so the
   * sentinel set cannot shrink unnoticed.
   *
   * `mappedFields` counts every sentinel, `_NULL_` included:
   * resolveSpecialValue() returns the wrapper ['value' => NULL], which is
   * itself non-NULL, so the counter is bumped before the value is unwrapped.
   * (Only a NULL produced by an expression that actually reached the engine
   * goes uncounted.) Pinned as it behaves.
   *
   * Covers spec-registry: LANG-25 (special-value short-circuits bypass the
   * expression engine; every sentinel counts towards mappedFields).
   */
  public function testSpecialValuesShortCircuitTheEvaluator(): void {
    $evaluator = $this->createMock(ExpressionEvaluatorInterface::class);
    $evaluator->expects($this->never())->method("evaluate");
    $processor = $this->createProcessor($evaluator);

    $result = $processor->process(new ParameterBag([
      "data" => ["ignored" => TRUE],
      "mapping" => [
        "stamp" => "_NOW_",
        "label" => "_LITERAL:raw text",
        "empty" => "_EMPTY_ARRAY_",
        "nothing" => "_NULL_",
        "object" => "_EMPTY_OBJECT_",
      ],
    ]));

    $data = $this->assertArrayPathArray($result, "data");
    $this->assertSame("raw text", $data["label"]);
    $this->assertSame([], $data["empty"]);
    $this->assertNull($data["nothing"]);
    $object = $data["object"];
    $this->assertInstanceOf(\stdClass::class, $object);
    $this->assertSame([], (array) $object);
    // _NOW_ resolves to an ATOM-formatted timestamp.
    $stamp = $data["stamp"];
    $this->assertIsString($stamp);
    $this->assertNotFalse(
      \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $stamp),
    );
    // All five sentinels counted — _NULL_ is NOT skipped.
    $this->assertSame(5, $result["mappedFields"]);
  }

  /**
   * Any evaluator throwable is re-wrapped: the node fails.
   *
   * Same policy as DataMapper (LANG-21) and DataExtractor (LANG-22):
   * whatever the selected engine throws out of evaluate() — including
   * throwables that are not \RuntimeException — is re-wrapped as a
   * \RuntimeException naming the source expression and engine, so the
   * runtime routes the failure to the error Output.
   *
   * Covers spec-registry: LANG-25 (evaluator throwables are re-wrapped as
   * RuntimeException and fail the node) and spec-registry: LANG-29 (uniform
   * expression error policy).
   */
  public function testEvaluatorThrowableIsWrappedAsRuntimeException(): void {
    $evaluator = $this->createMock(ExpressionEvaluatorInterface::class);
    $evaluator->method("getPluginId")->willReturn("property_path");
    $evaluator->method("evaluate")->willThrowException(
      new \InvalidArgumentException("engine-native failure"),
    );
    $processor = $this->createProcessor($evaluator);

    try {
      $processor->process(new ParameterBag([
        "data" => ["a" => 1],
        "mapping" => ["target" => "some.path"],
      ]));
      $this->fail("Expected a RuntimeException.");
    }
    catch (\RuntimeException $e) {
      $this->assertStringContainsString("some.path", $e->getMessage());
      $this->assertStringContainsString("property_path", $e->getMessage());
      $this->assertStringContainsString("engine-native failure", $e->getMessage());
      $this->assertInstanceOf(\InvalidArgumentException::class, $e->getPrevious());
    }
  }

}
