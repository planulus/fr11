<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop\Exception\InvalidNodeConfigurationException;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\Calculator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests the Calculator node processor's operation and coercion branches.
 *
 * Calculator is a plain arithmetic node. Bad input (a non-numeric entry, a
 * wrong value count, division by zero, a non-finite result, an operation
 * outside the schema enum) throws InvalidNodeConfigurationException, which
 * extends \RuntimeException and so takes the error edge (ERR-1).
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(Calculator::class)]
class CalculatorTest extends TestCase {

  /**
   * Creates a Calculator processor instance.
   *
   * @return \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\Calculator
   *   The processor instance.
   */
  private function createProcessor(): Calculator {
    return new Calculator([], 'calculator', ['id' => 'calculator']);
  }

  /**
   * Every declared operation computes its documented arm.
   *
   * @param string $operation
   *   The operation to perform.
   * @param array<int, float|int> $values
   *   The input values.
   * @param float $expected
   *   The expected rounded result.
   */
  #[DataProvider('operationCases')]
  public function testEachOperationArm(string $operation, array $values, float $expected): void {
    $result = $this->createProcessor()->process(new ParameterBag([
      'operation' => $operation,
      'values' => $values,
    ]));

    $this->assertSame($expected, $result['result']);
    $this->assertSame($operation, $result['operation']);
    $this->assertSame($values, $result['values']);
    $this->assertSame(2, $result['precision']);
  }

  /**
   * Data provider for the operation arms.
   *
   * @return array<string, array{string, array<int, float|int>, float}>
   *   Operation, values, expected result.
   */
  public static function operationCases(): array {
    return [
      'add' => ['add', [1, 2.5], 3.5],
      'subtract chains left to right' => ['subtract', [10, 3, 2], 5.0],
      'multiply' => ['multiply', [2, 3, 4], 24.0],
      'divide chains left to right' => ['divide', [100, 4, 5], 5.0],
      'power' => ['power', [2, 10], 1024.0],
      'sqrt' => ['sqrt', [16], 4.0],
      'average rounds to precision' => ['average', [1, 2, 4], 2.33],
      'min' => ['min', [5, -2, 3], -2.0],
      'max' => ['max', [5, -2, 3], 5.0],
      'median of an odd count' => ['median', [3, 1, 2], 2.0],
      'median of an even count averages the middle pair' => ['median', [4, 1, 2, 3], 2.5],
      'mode picks the most frequent' => ['mode', [1, 2, 2, 3], 2.0],
      'mode of a tie picks the first seen' => ['mode', [2, 2, 1, 1], 2.0],
      'mode counts floats by string form' => ['mode', [1.5, 1.5, 2], 1.5],
    ];
  }

  /**
   * The default operation is "add" when none is configured.
   */
  public function testDefaultOperationIsAdd(): void {
    $result = $this->createProcessor()->process(new ParameterBag([
      'values' => [4, 6],
    ]));

    $this->assertSame(10.0, $result['result']);
    $this->assertSame('add', $result['operation']);
  }

  /**
   * Numeric strings coerce to numbers and are echoed back as numbers.
   */
  public function testNumericStringsCoerce(): void {
    $result = $this->createProcessor()->process(new ParameterBag([
      'operation' => 'add',
      'values' => ['12', '30', '8'],
    ]));

    $this->assertSame([12, 30, 8], $result['values']);
    $this->assertSame(50.0, $result['result']);
  }

  /**
   * A single number is a usable list.
   *
   * @param string $operation
   *   The operation.
   * @param float|int $expected
   *   The expected result.
   */
  #[DataProvider('singleValueCases')]
  public function testSingleValue(string $operation, float|int $expected): void {
    $result = $this->createProcessor()->process(new ParameterBag([
      'operation' => $operation,
      'values' => [7],
    ]));

    $this->assertEquals($expected, $result['result']);
  }

  /**
   * Data provider for single-value lists.
   *
   * @return array<string, array{string, float|int}>
   *   Operation and expected result.
   */
  public static function singleValueCases(): array {
    return [
      'add' => ['add', 7],
      'subtract' => ['subtract', 7],
      'multiply' => ['multiply', 7],
      'divide' => ['divide', 7],
      'average' => ['average', 7],
      'min' => ['min', 7],
      'max' => ['max', 7],
      'median' => ['median', 7],
      'mode' => ['mode', 7],
    ];
  }

  /**
   * Sqrt takes exactly one value.
   */
  public function testSqrtOfOneValue(): void {
    $result = $this->createProcessor()->process(new ParameterBag([
      'operation' => 'sqrt',
      'values' => [9],
    ]));

    $this->assertEquals(3, $result['result']);
  }

  /**
   * Bad input takes the error edge instead of returning 0 or INF.
   *
   * @param string $operation
   *   The operation.
   * @param mixed $values
   *   The values input.
   * @param string $message
   *   A fragment the message must contain.
   */
  #[DataProvider('badInputCases')]
  public function testBadInputThrows(string $operation, mixed $values, string $message): void {
    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessage($message);
    $this->createProcessor()->process(new ParameterBag([
      'operation' => $operation,
      'values' => $values,
    ]));
  }

  /**
   * Data provider for bad input.
   *
   * @return array<string, array{string, mixed, string}>
   *   Operation, values input, message fragment.
   */
  public static function badInputCases(): array {
    return [
      'non-numeric only' => ['add', ['hello'], 'position 0 is string'],
      'one bad entry among good ones' => ['add', ['12', 'abc'], 'position 1 is string'],
      'comma string' => ['add', ['12,30'], 'position 0 is string'],
      'null entry' => ['add', [3, NULL], 'position 1 is null'],
      'bool entry' => ['add', [3, TRUE], 'position 1 is bool'],
      'nested array entry' => ['add', [3, ['x']], 'position 1 is array'],
      'empty string entry' => ['add', [3, ''], 'position 1 is string'],
      'empty list' => ['add', [], 'at least 1 value'],
      'empty list for average' => ['average', [], 'at least 1 value'],
      'non-array non-numeric input' => ['add', 'not an array', 'the input is string'],
      'sqrt with two values' => ['sqrt', [9, 1], 'exactly 1'],
      'sqrt with none' => ['sqrt', [], 'exactly 1'],
      'power with one value' => ['power', [2], 'exactly 2'],
      'power with three values' => ['power', [2, 3, 4], 'exactly 2'],
      'divide by zero' => ['divide', [10, 0], 'divide by zero'],
      'divide by zero later in the chain' => ['divide', [10, 2, 0, 5], 'position 2'],
      'sqrt of a negative number' => ['sqrt', [-1], 'negative number'],
      'zero to a negative power' => ['power', [0, -1], 'negative power'],
      'power overflow' => ['power', [10, 400], 'not a finite number'],
      'multiply overflow' => ['multiply', [1.0E308, 10], 'not a finite number'],
      'power giving NAN' => ['power', [-8, 0.5], 'not a finite number'],
    ];
  }

  /**
   * A single numeric scalar becomes a one-element list.
   */
  public function testSingleScalarInputBecomesOneElementList(): void {
    $result = $this->createProcessor()->process(new ParameterBag([
      'operation' => 'add',
      'values' => '7',
    ]));

    $this->assertSame([7], $result['values']);
    $this->assertSame(7.0, $result['result']);
  }

  /**
   * A zero-valued numerator divided by a non-zero divisor stays finite.
   */
  public function testDivisionByNonZeroStaysFinite(): void {
    $result = $this->createProcessor()->process(new ParameterBag([
      'operation' => 'divide',
      'values' => [0, 5],
    ]));

    $this->assertSame(0.0, $result['result']);
  }

  /**
   * A precision that is not an int is coerced when numeric, else defaults.
   *
   * @param mixed $precision
   *   The configured precision.
   * @param float $expected
   *   The expected result of 10 / 3 at the effective precision.
   * @param int $expectedPrecision
   *   The precision echoed on the output.
   */
  #[DataProvider('precisionCases')]
  public function testPrecisionCoercion(mixed $precision, float $expected, int $expectedPrecision): void {
    $result = $this->createProcessor()->process(new ParameterBag([
      'operation' => 'divide',
      'values' => [10, 3],
      'precision' => $precision,
    ]));

    $this->assertSame($expected, $result['result']);
    $this->assertSame($expectedPrecision, $result['precision']);
  }

  /**
   * Data provider for precision coercion.
   *
   * @return array<string, array{mixed, float, int}>
   *   Precision input, expected result, expected echoed precision.
   */
  public static function precisionCases(): array {
    return [
      'int passes through' => [4, 3.3333, 4],
      'numeric string coerces' => ['4', 3.3333, 4],
      'float truncates toward zero' => [4.9, 3.3333, 4],
      'non-numeric string defaults to 2' => ['abc', 3.33, 2],
      'null defaults to 2' => [NULL, 3.33, 2],
      'array defaults to 2' => [[4], 3.33, 2],
    ];
  }

  /**
   * An operation outside the enum throws, naming the operation.
   *
   * InvalidNodeConfigurationException extends \RuntimeException, so this takes
   * the error edge (ERR-1).
   */
  public function testUnknownOperationThrows(): void {
    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessage('Unknown operation: modulo');
    $this->createProcessor()->process(new ParameterBag([
      'operation' => 'modulo',
      'values' => [4, 2],
    ]));
  }

  /**
   * An unknown operation is reported before its values are checked.
   *
   * Empty or non-numeric values would fail on their own; the operation is the
   * error to name.
   *
   * @param mixed $values
   *   Values that would fail the value checks.
   */
  #[DataProvider('badValuesForUnknownOperation')]
  public function testUnknownOperationIsReportedBeforeTheValues(mixed $values): void {
    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessage('Unknown operation: modulo');
    $this->createProcessor()->process(new ParameterBag([
      'operation' => 'modulo',
      'values' => $values,
    ]));
  }

  /**
   * Data provider: values that fail the value checks.
   *
   * @return array<string, array{mixed}>
   *   The values.
   */
  public static function badValuesForUnknownOperation(): array {
    return [
      'no values' => [[]],
      'a non-numeric entry' => [[1, 'x']],
    ];
  }

  /**
   * A non-scalar operation is named by its type, not interpolated.
   */
  public function testNonScalarOperationIsNamedByType(): void {
    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessage('Unknown operation: array');
    $this->createProcessor()->process(new ParameterBag([
      'operation' => ['add'],
      'values' => [4, 2],
    ]));
  }

}
