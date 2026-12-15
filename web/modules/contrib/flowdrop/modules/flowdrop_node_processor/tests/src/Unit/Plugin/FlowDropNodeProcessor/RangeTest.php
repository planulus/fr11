<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use Symfony\Component\DependencyInjection\ContainerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\Range;
use PHPUnit\Framework\TestCase;

/**
 * Tests the Range node processor.
 *
 * Range throws on exactly one input: a step of zero, which the sign
 * auto-correction cannot repair and range() will not accept. That throw is a
 * \RuntimeException, so it takes the error edge (ERR-1). The normal
 * (non-zero step) paths have no error-edge contract — auto-correction
 * absorbs a mismatched sign silently.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(Range::class)]
class RangeTest extends TestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Creates a Range processor instance.
   *
   * @return \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\Range
   *   The processor instance.
   */
  private function createProcessor(): Range {
    return new Range([], 'range', ['id' => 'range']);
  }

  /**
   * Tests the static factory constructs a processor.
   */
  public function testCreateReturnsInstance(): void {
    $container = $this->createMock(ContainerInterface::class);
    $processor = Range::create($container, [], 'range', ['id' => 'range']);
    $this->assertInstanceOf(Range::class, $processor);
  }

  /**
   * Tests the all-defaults case: start=1, end=1, step=1 → a single item.
   */
  public function testDefaultsYieldSingleItemRange(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([]));

    $this->assertSame([1], $result['items']);
    $this->assertSame(1, $result['count']);
    $this->assertSame(1, $result['start']);
    $this->assertSame(1, $result['end']);
    $this->assertSame(1, $result['step']);
  }

  /**
   * Tests a straightforward ascending sequence.
   */
  public function testAscendingSequence(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag(['start' => 1, 'end' => 5, 'step' => 1]));

    $this->assertSame([1, 2, 3, 4, 5], $result['items']);
    $this->assertSame(5, $result['count']);
  }

  /**
   * Tests an ascending sequence with a step greater than one.
   */
  public function testAscendingSequenceWithLargerStep(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag(['start' => 0, 'end' => 10, 'step' => 3]));

    $this->assertSame([0, 3, 6, 9], $result['items']);
    $this->assertSame(4, $result['count']);
  }

  /**
   * Tests an explicit descending sequence (negative step, start > end).
   */
  public function testExplicitDescendingSequence(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag(['start' => 5, 'end' => 1, 'step' => -1]));

    $this->assertSame([5, 4, 3, 2, 1], $result['items']);
    $this->assertSame(-1, $result['step']);
  }

  /**
   * Tests a descending range requested with a positive step is auto-corrected.
   *
   * Start > end with step > 0 flips the step's sign before calling range(),
   * so the caller does not have to know the direction in advance.
   */
  public function testDescendingRangeWithPositiveStepIsAutoCorrected(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag(['start' => 5, 'end' => 1, 'step' => 1]));

    $this->assertSame([5, 4, 3, 2, 1], $result['items']);
    $this->assertSame(-1, $result['step']);
  }

  /**
   * Tests an ascending range requested with a negative step is auto-corrected.
   */
  public function testAscendingRangeWithNegativeStepIsAutoCorrected(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag(['start' => 1, 'end' => 5, 'step' => -1]));

    $this->assertSame([1, 2, 3, 4, 5], $result['items']);
    $this->assertSame(1, $result['step']);
  }

  /**
   * Tests negative start/end values are handled the same way.
   */
  public function testNegativeStartAndEnd(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag(['start' => -3, 'end' => -1, 'step' => 1]));

    $this->assertSame([-3, -2, -1], $result['items']);
  }

  /**
   * Tests a numeric string is coerced to an int by ParameterBag::getInt().
   */
  public function testNumericStringParametersAreCoerced(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag(['start' => '1', 'end' => '3', 'step' => '1']));

    $this->assertSame([1, 2, 3], $result['items']);
    $this->assertIsInt($result['start']);
  }

  /**
   * Tests a zero step takes the error edge instead of crashing the run.
   *
   * The auto-correct guard only flips a MISMATCHED sign, so a step of
   * exactly 0 reaches range() unchanged, and range()'s third argument must
   * be greater than 0 in PHP. Left unguarded that raised a native
   * \ValueError straight out of process() — not a \RuntimeException, so it
   * failed the whole run (ERR-3) for a config value as ordinary as a
   * mistyped step. The guard converts it to the error-edge channel.
   *
   * spec-registry: ERR-1
   */
  public function testZeroStepThrowsRuntimeExceptionForErrorEdgeRouting(): void {
    $processor = $this->createProcessor();

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessageMatches('/step must not be zero/i');
    $processor->process(new ParameterBag(['start' => 1, 'end' => 5, 'step' => 0]));
  }

  /**
   * Tests the parameter schema marks "end" as required with integer types.
   */
  public function testParameterSchemaShape(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getParameterSchema();

    $this->assertSame('object', $this->assertArrayPath($schema, 'type'));
    $this->assertSame(['end'], $schema['required'] ?? NULL);
    $this->assertSame(1, $this->assertArrayPath($schema, 'properties.start.default'));
    $this->assertSame(1, $this->assertArrayPath($schema, 'properties.step.default'));
    $this->assertSame('integer', $this->assertArrayPath($schema, 'properties.end.type'));
  }

  /**
   * Tests the output schema declares all five output keys.
   */
  public function testOutputSchemaShape(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getOutputSchema();

    $properties = $this->assertArrayPathArray($schema, 'properties');
    foreach (['items', 'count', 'start', 'end', 'step'] as $key) {
      $this->assertArrayHasKey($key, $properties);
    }
    $this->assertSame('array', $this->assertArrayPath($schema, 'properties.items.type'));
  }

}
