<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Kernel\Expression;

use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop\Plugin\ExpressionEvaluator\ExpressionEvaluatorInterface;
use Drupal\flowdrop\Service\ExpressionEvaluatorPluginManager;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\ExpressionEvaluatorAwareTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Replays YAML expression fixtures against the expression evaluators.
 *
 * One fixture describes one semantic scenario; its `engines` map replays it
 * against each expression evaluator (expression_language, twig,
 * property_path, jsonpath, ...) and pins that engine's outcome — including
 * the deliberate per-engine disagreement about failure (throw vs blank vs
 * NULL). See tests/fixtures/expressions/README.md for the file schema.
 *
 * Engine ids resolve through the production access path
 * (ExpressionEvaluatorAwareTrait::getEvaluator()), so unknown-engine
 * fixtures pin the real boundary behavior, not a test shortcut.
 *
 * This base is deliberately extensible: point fixtureDirectories() at your
 * own fixture directory to pin the expressions your workflows depend on
 * against the same evaluators:
 *
 * @code
 * class MyExpressionConformanceTest extends ExpressionConformanceTestBase {
 *
 *   protected static function fixtureDirectories(): array {
 *     return [__DIR__ . '/../../fixtures/expressions'];
 *   }
 *
 * }
 * @endcode
 *
 * @api
 */
abstract class ExpressionConformanceTestBase extends KernelTestBase {

  /**
   * {@inheritdoc}
   *
   * The flowdrop_runtime module (jsonpath evaluator + json_path service)
   * needs its
   * dependency closure for container compilation; the other three
   * evaluators live in the flowdrop base module.
   */
  protected static $modules = [
    'system',
    'user',
    'flowdrop_ui_components',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_node_processor',
    'flowdrop_workflow',
    'flowdrop_orchestration',
    'flowdrop_pipeline',
    'flowdrop_job',
    'flowdrop_runtime',
  ];

  /**
   * Directories to glob for `*.yml` expression fixtures.
   *
   * @return array<int, string>
   *   Absolute directory paths.
   */
  abstract protected static function fixtureDirectories(): array;

  /**
   * Data provider: one case per (fixture file, engine id) pair.
   *
   * @return \Generator<string, array{string, string}>
   *   Fixture path + engine id, keyed "file :: engine".
   */
  public static function expressionFixtureProvider(): \Generator {
    $found = FALSE;
    foreach (static::fixtureDirectories() as $directory) {
      $files = glob(rtrim($directory, '/') . '/*.yml') ?: [];
      sort($files);
      foreach ($files as $file) {
        foreach (ExpressionFixture::fromFile($file)->engineIds() as $engineId) {
          $found = TRUE;
          yield basename($file) . ' :: ' . $engineId => [$file, $engineId];
        }
      }
    }
    if (!$found) {
      throw new \LogicException(static::class . '::fixtureDirectories() matched no fixture files.');
    }
  }

  /**
   * Replays one fixture case against one engine and asserts its outcome.
   */
  #[DataProvider('expressionFixtureProvider')]
  public function testExpressionConformance(string $path, string $engineId): void {
    $fixture = ExpressionFixture::fromFile($path);
    $expression = $fixture->expression($engineId);
    $context = $fixture->context($engineId);
    $throws = $fixture->expectedThrow($engineId);
    $trail = $fixture->path() . " :: {$engineId}";

    try {
      $evaluator = $this->resolveEvaluator($engineId);
    }
    catch (\Throwable $e) {
      // Unknown-engine fixtures pin the resolution boundary itself.
      if ($throws === NULL) {
        throw $e;
      }
      $this->assertThrowMatches($throws, $e, "Engine resolution failed differently than expected. {$trail}");
      return;
    }

    $validate = $fixture->expectedValidate($engineId);
    if ($validate !== NULL) {
      $this->assertSame($validate, $evaluator->validate($expression), "validate() verdict mismatch. {$trail}");
    }

    if ($throws !== NULL) {
      try {
        $evaluator->evaluate($expression, $context);
      }
      catch (\Throwable $e) {
        $this->assertThrowMatches($throws, $e, "evaluate() threw, but not as expected. {$trail}");
        return;
      }
      $this->fail("evaluate() should have thrown. {$trail}");
    }

    if ($fixture->hasExpectedResult($engineId)) {
      $this->assertSame(
        $fixture->expectedResult($engineId),
        $evaluator->evaluate($expression, $context),
        "evaluate() result mismatch. {$trail}",
      );
    }
  }

  /**
   * Resolves an engine id through the production access path.
   *
   * Node processors reach evaluators via
   * ExpressionEvaluatorAwareTrait::getEvaluator(); replaying through the
   * same trait keeps the unknown-engine contract (\RuntimeException) under
   * test instead of the raw plugin manager.
   */
  protected function resolveEvaluator(string $engineId): ExpressionEvaluatorInterface {
    $manager = $this->container->get('flowdrop.expression_evaluator_plugin_manager');
    assert($manager instanceof ExpressionEvaluatorPluginManager);
    $resolver = new class ($manager) {
      use ExpressionEvaluatorAwareTrait;

      public function __construct(
        protected readonly ExpressionEvaluatorPluginManager $evaluatorManager,
      ) {}

      /**
       * Exposes the trait's protected getEvaluator() to the harness.
       */
      public function resolve(string $engineId): ExpressionEvaluatorInterface {
        return $this->getEvaluator($engineId);
      }

    };
    return $resolver->resolve($engineId);
  }

  /**
   * Asserts a caught throwable against a fixture throw expectation.
   *
   * @param array{class?: string, message_contains?: string} $throws
   *   The normalized throw expectation.
   * @param \Throwable $e
   *   The caught throwable.
   * @param string $trail
   *   Assertion message context.
   */
  protected function assertThrowMatches(array $throws, \Throwable $e, string $trail): void {
    $class = $throws['class'] ?? \RuntimeException::class;
    if (!class_exists($class) && !interface_exists($class)) {
      throw new \InvalidArgumentException("Fixture 'throws.class' names unknown type '{$class}'. {$trail}");
    }
    $this->assertInstanceOf($class, $e, "Thrown " . $e::class . ": {$e->getMessage()}. {$trail}");
    if (isset($throws['message_contains'])) {
      $this->assertStringContainsString($throws['message_contains'], $e->getMessage(), $trail);
    }
  }

}
