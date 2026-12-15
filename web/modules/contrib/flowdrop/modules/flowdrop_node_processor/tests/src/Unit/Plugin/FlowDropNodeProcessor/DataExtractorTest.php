<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop\Plugin\ExpressionEvaluator\ExpressionEvaluatorInterface;
use Drupal\flowdrop\Service\ExpressionEvaluatorPluginManager;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\DataExtractor;
use PHPUnit\Framework\TestCase;

/**
 * Tests the DataExtractor node processor's error and success semantics.
 *
 * DataExtractor follows the uniform expression error policy (same as
 * DataMapper, LANG-21): an evaluator exception fails the node via a
 * re-wrapped \RuntimeException, so the runtime routes it to the error
 * Output. A NULL extraction is a soft-miss, not an error: the configured
 * default is substituted, `success` reports FALSE, and the node succeeds.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(DataExtractor::class)]
class DataExtractorTest extends TestCase {

  /**
   * Creates a DataExtractor whose evaluator runs the given callback.
   *
   * @param callable $evaluateCallback
   *   Callback with the ExpressionEvaluatorInterface::evaluate() signature.
   *
   * @return \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\DataExtractor
   *   The processor instance.
   */
  private function createProcessor(callable $evaluateCallback): DataExtractor {
    $evaluator = $this->createMock(ExpressionEvaluatorInterface::class);
    $evaluator->method("evaluate")->willReturnCallback($evaluateCallback);

    $evaluatorManager = $this->createMock(ExpressionEvaluatorPluginManager::class);
    $evaluatorManager->method("createInstance")->willReturn($evaluator);
    $evaluatorManager->method("getDefinitions")->willReturn([
      "jsonpath" => ["label" => "JSONPath"],
      "property_path" => ["label" => "Property Path"],
    ]);

    return new DataExtractor([], "data_extractor", ["id" => "data_extractor"], $evaluatorManager);
  }

  /**
   * An evaluator RuntimeException fails the node.
   *
   * Same policy as DataMapper (LANG-21): the exception is re-wrapped as a
   * \RuntimeException naming the path and engine, so the runtime routes it
   * to the error Output. The configured default does NOT apply on an
   * expression error — it is reserved for the soft-miss (NULL) case.
   *
   * Covers spec-registry: LANG-22 (evaluator exception re-wrapped as
   * RuntimeException — the node fails, matching DataMapper's policy).
   */
  public function testEvaluatorExceptionFailsTheNode(): void {
    $processor = $this->createProcessor(function (): mixed {
      throw new \RuntimeException("Expression syntax error: boom");
    });

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage("Expression error in Data Extractor path '\$.broken[' (engine 'jsonpath'): Expression syntax error: boom");

    $processor->process(new ParameterBag([
      "data" => ["a" => 1],
      "path" => "$.broken[",
      "default" => "fallback",
    ]));
  }

  /**
   * Any evaluator throwable is wrapped, not just RuntimeException.
   *
   * A future evaluator throwing something outside the interface contract
   * (e.g. a TypeError or an engine-native exception class) must still fail
   * the node as a \RuntimeException so error-edge routing holds.
   *
   * Covers spec-registry: LANG-22 (non-RuntimeException throwables are
   * wrapped into RuntimeException too).
   */
  public function testForeignEvaluatorThrowableIsWrapped(): void {
    $processor = $this->createProcessor(function (): mixed {
      throw new \InvalidArgumentException("engine-native failure");
    });

    try {
      $processor->process(new ParameterBag([
        "data" => ["a" => 1],
        "path" => "broken",
      ]));
      $this->fail("Expected a RuntimeException.");
    }
    catch (\RuntimeException $e) {
      $this->assertStringContainsString("engine-native failure", $e->getMessage());
      $this->assertInstanceOf(\InvalidArgumentException::class, $e->getPrevious());
    }
  }

  /**
   * The property_path engine never first-match-unwraps results.
   *
   * With engine `property_path` and a `$`-prefixed path the `is_jsonpath`
   * flag still reports the prefix sniff (a reporting hint), but the array
   * result is delivered in full: first-match unwrapping keys off the
   * ENGINE, and only jsonpath unwraps.
   *
   * Covers spec-registry: LANG-23 (unwrapping keys off the engine — a
   * property_path array result is delivered whole even for a $-path; the
   * is_jsonpath flag stays a prefix-sniff report).
   */
  public function testPropertyPathDollarPathArrayIsNotUnwrapped(): void {
    $processor = $this->createProcessor(fn (): array => ["first", "second"]);

    $result = $processor->process(new ParameterBag([
      "data" => [],
      "path" => '$.items',
      "engine" => "property_path",
    ]));

    $this->assertTrue($result["is_jsonpath"]);
    // The full array is delivered — no first-match unwrapping outside the
    // jsonpath engine.
    $this->assertSame(["first", "second"], $result["data"]);
    $this->assertSame(1, $result["match_count"]);
  }

  /**
   * The jsonpath engine's `$`-path first-match unwrap is unchanged.
   *
   * Engine jsonpath + `$`-path + array result + extract_all FALSE still
   * reduces to the first match (backward-compatible arity collapse on top
   * of LANG-15's service-level rules).
   *
   * Covers spec-registry: LANG-23 (jsonpath keeps its unwrap semantics —
   * the engine-keyed condition fires for jsonpath $-queries).
   */
  public function testJsonPathDollarPathArrayIsStillUnwrapped(): void {
    $processor = $this->createProcessor(fn (): array => ["first", "second"]);

    $result = $processor->process(new ParameterBag([
      "data" => [],
      "path" => '$.items',
      "engine" => "jsonpath",
    ]));

    $this->assertTrue($result["is_jsonpath"]);
    $this->assertSame("first", $result["data"]);
    $this->assertSame(2, $result["match_count"]);
  }

  /**
   * A non-`$` path on the jsonpath engine reports is_jsonpath FALSE.
   *
   * The jsonpath engine resolves non-`$` paths as property paths (LANG-14),
   * so no JSONPath query ran — the array result is NOT unwrapped. Pins the
   * jsonpath side byte-identical across the engine-keyed unwrap change.
   *
   * Covers spec-registry: LANG-23 (unwrap fires only when the jsonpath
   * engine ran a $-query; the property-path fallback route delivers arrays
   * whole, as before).
   */
  public function testNonDollarPathOnJsonPathEngineKeepsArray(): void {
    $processor = $this->createProcessor(fn (): array => ["first", "second"]);

    $result = $processor->process(new ParameterBag([
      "data" => [],
      "path" => "items",
      "engine" => "jsonpath",
    ]));

    $this->assertFalse($result["is_jsonpath"]);
    $this->assertSame(["first", "second"], $result["data"]);
    $this->assertSame(1, $result["match_count"]);
  }

  /**
   * A NULL extraction is a soft-miss: default substituted, node succeeds.
   *
   * Extraction engines cannot distinguish a legitimately stored NULL from a
   * no-match (LANG-8), so both take the soft-miss arm: the configured
   * default replaces the NULL and `success` reports FALSE — meaning "no
   * non-NULL match", not an error. The node does NOT fail, and no `error`
   * key appears in the result (errors throw instead, LANG-22).
   *
   * Covers spec-registry: LANG-24 (NULL yield is a soft-miss handled by the
   * default — a defined outcome, never a node failure).
   */
  public function testNullExtractionIsSoftMissWithDefault(): void {
    $processor = $this->createProcessor(fn (): mixed => NULL);

    $result = $processor->process(new ParameterBag([
      "data" => ["value" => NULL],
      "path" => "value",
      "default" => "substituted",
    ]));

    $this->assertFalse($result["success"]);
    $this->assertSame("substituted", $result["data"]);
    $this->assertSame(0, $result["match_count"]);
    $this->assertArrayNotHasKey("error", $result);
  }

  /**
   * Only NULL takes the soft-miss arm: FALSE (and other falsy) match.
   *
   * Bounds LANG-24 precisely — the match sniff is `!== NULL`, not
   * truthiness, so an extracted FALSE is delivered as a success.
   *
   * Covers spec-registry: LANG-24 (the soft-miss sniff is NULL-based; other
   * falsy values are delivered as matches).
   */
  public function testExtractedFalseIsDeliveredAsSuccess(): void {
    $processor = $this->createProcessor(fn (): bool => FALSE);

    $result = $processor->process(new ParameterBag([
      "data" => ["flag" => FALSE],
      "path" => "flag",
      "default" => "substituted",
    ]));

    $this->assertTrue($result["success"]);
    $this->assertFalse($result["data"]);
    $this->assertSame(1, $result["match_count"]);
  }

  /**
   * An empty `path` short-circuits: the input passes through, unevaluated.
   *
   * The four evaluators disagree about what an empty expression means
   * (expression_language/twig yield NULL, property_path/jsonpath return the
   * context unchanged), but no author can observe that from this node:
   * DataExtractor returns the input verbatim with success TRUE, is_jsonpath
   * FALSE and match_count 0 before evaluate() is ever reached.
   *
   * Covers spec-registry: LANG-3 (the empty-expression polarity is an
   * evaluator-API contract; DataExtractor short-circuits ahead of it).
   */
  public function testEmptyPathShortCircuitsBeforeTheEvaluator(): void {
    $evaluator = $this->createMock(ExpressionEvaluatorInterface::class);
    $evaluator->expects($this->never())->method("evaluate");

    $evaluatorManager = $this->createMock(ExpressionEvaluatorPluginManager::class);
    $evaluatorManager->method("createInstance")->willReturn($evaluator);
    $evaluatorManager->method("getDefinitions")->willReturn([
      "jsonpath" => ["label" => "JSONPath"],
    ]);

    $processor = new DataExtractor([], "data_extractor", ["id" => "data_extractor"], $evaluatorManager);

    $input = ["a" => 1];
    $result = $processor->process(new ParameterBag([
      "data" => $input,
      "path" => "",
      "default" => "never_used",
    ]));

    $this->assertTrue($result["success"]);
    $this->assertSame(0, $result["match_count"]);
    $this->assertFalse($result["is_jsonpath"]);
    $this->assertSame($input, $result["data"]);
  }

}
