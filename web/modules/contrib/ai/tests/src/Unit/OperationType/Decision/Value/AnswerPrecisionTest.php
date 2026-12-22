<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Unit\OperationType\Decision\Value;

use Drupal\ai\OperationType\Decision\Value\AnswerFactory;
use Drupal\ai\OperationType\Decision\Value\AnswerPrecision;
use Drupal\ai\OperationType\Decision\Value\ChoiceAnswer;
use Drupal\ai\OperationType\Decision\Value\ScoreAnswer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests distributions rounded from valid underlying probabilities.
 *
 * @group ai
 */
#[Group('ai')]
class AnswerPrecisionTest extends TestCase {

  /**
   * Diffuse rounding can exceed the old fixed tolerance without losing values.
   */
  public function testDiffuseScore(): void {
    // Nine probabilities of .0966 and one of .1306 sum to one. Their mean
    // is 4.653; rounding gives a 1.03 total and a reported score of 4.65.
    $raw = [
      'type' => 'score',
      'probabilities' => [...array_fill(0, 9, 0.10), 0.13],
      'legend' => array_map('strval', range(0, 9)),
      'score' => 4.65,
      'confidence' => 0.25,
    ];
    $precision = new AnswerPrecision(2, 2);
    $answer = AnswerFactory::fromArray($raw, $precision);
    $this->assertInstanceOf(ScoreAnswer::class, $answer);
    $this->assertSame($raw, $answer->getRaw());
    $this->assertEquals($raw, $answer->toArray());
    $this->assertSame($precision, $answer->getPrecision());
    $this->assertEquals($answer->toArray(), AnswerFactory::fromArray($answer->toArray(), $answer->getPrecision())->toArray());
  }

  /**
   * A 255-choice response may round many small probabilities to zero.
   */
  public function testDiffuseChoice(): void {
    // 200 * .0005 + 55 * (.9 / 55) = 1; rounded values total 1.10.
    $probabilities = [...array_fill(0, 200, 0.0), ...array_fill(0, 55, 0.02)];
    $answer = new ChoiceAnswer('200', $probabilities, 0.1, precision: new AnswerPrecision(2));
    $this->assertSame($probabilities, $answer->getProbabilities());
    $this->assertSame('200', $answer->getChoice());
  }

  /**
   * Boundary totals and winner ties use floating-point comparison allowances.
   */
  public function testBoundaries(): void {
    $precision = new AnswerPrecision(2, 2);
    new ChoiceAnswer('a', ['a' => 0.50, 'b' => 0.50], 0, precision: $precision);
    $score = new ScoreAnswer(0.50, ['low', 'high'], [0.50, 0.51], 0, precision: $precision);
    $this->assertSame(0.50, $score->getScore());
    // Rounding at zero and one is clipped to valid probabilities.
    $precision->validateDistribution([0.0, 1.0]);
    $this->assertNull((new ChoiceAnswer('a', ['a' => 1.0], 0))->getPrecision());
  }

  /**
   * Explicit bounds still reject inconsistent or unusable answers.
   */
  #[DataProvider('invalidAnswers')]
  public function testInvalidAnswer(array $raw): void {
    $this->expectException(\InvalidArgumentException::class);
    AnswerFactory::fromArray($raw, new AnswerPrecision(2, 2));
  }

  /**
   * Supplies impossible distributions, winners and means.
   */
  public static function invalidAnswers(): array {
    $choice = ['type' => 'choice', 'choice' => 'a', 'confidence' => 0.5];
    $score = ['type' => 'score', 'legend' => ['low', 'high'], 'score' => 0.5, 'confidence' => 0.5];
    return [
      'low total' => [$choice + ['probabilities' => ['a' => 0.4, 'b' => 0.4]]],
      'high total' => [$choice + ['probabilities' => ['a' => 0.6, 'b' => 0.6]]],
      'zero total even at large cardinality' => [$choice + ['probabilities' => ['a' => 0.0] + array_fill(0, 254, 0.0)]],
      'wrong winner' => [$choice + ['probabilities' => ['a' => 0.49, 'b' => 0.51]]],
      'winner incompatible with normalization' => [$choice + ['probabilities' => ['a' => 0.49, 'b' => 0.50]]],
      'missing winner' => [$choice + ['probabilities' => ['b' => 1.0]]],
      'nonfinite' => [$choice + ['probabilities' => ['a' => INF]]],
      'negative' => [$choice + ['probabilities' => ['a' => -0.01, 'b' => 1.0]]],
      'outside range' => [$choice + ['probabilities' => ['a' => 1.01]]],
      'numeric string' => [$choice + ['probabilities' => ['a' => '1.0']]],
      'impossible mean' => [$score + ['probabilities' => [0.1, 0.9]]],
      'missing level' => [$score + ['probabilities' => [1.0]]],
      'score outside range' => [array_replace($score, ['score' => 2.0, 'probabilities' => [0.5, 0.5]])],
    ];
  }

  /**
   * Precision declarations are bounded and cannot be supplied by wire data.
   */
  public function testUntrustedPrecision(): void {
    $this->expectException(\InvalidArgumentException::class);
    AnswerFactory::fromArray([
      'type' => 'choice',
      'choice' => 'a',
      'confidence' => 1,
      'probabilities' => ['a' => 0.4, 'b' => 0.4],
      'precision' => ['probabilityDecimals' => 0],
    ]);
  }

  /**
   * Invalid decimal declarations fail at construction.
   */
  #[DataProvider('invalidPrecisions')]
  public function testInvalidPrecision(int $probability, ?int $score): void {
    $this->expectException(\InvalidArgumentException::class);
    new AnswerPrecision($probability, $score);
  }

  /**
   * Supplies out-of-range declarations for either quantity.
   */
  public static function invalidPrecisions(): array {
    return [[-1, NULL], [16, NULL], [2, -1], [2, 16]];
  }

}
