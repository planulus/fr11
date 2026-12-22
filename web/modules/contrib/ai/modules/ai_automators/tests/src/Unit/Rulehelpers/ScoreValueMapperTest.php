<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_automators\Unit\Rulehelpers;

use PHPUnit\Framework\Attributes\Group;
use Drupal\ai\OperationType\Decision\Value\ScoreAnswer;
use Drupal\ai_automators\Rulehelpers\ScoreValueMapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests the score to numeric value mapping.
 *
 * @group ai_automators
 */
#[CoversClass(ScoreValueMapper::class)]
#[Group('ai_automators')]
class ScoreValueMapperTest extends TestCase {

  /**
   * Builds a three-level answer with probabilities 0.1, 0.2, 0.7.
   */
  private function answer(): ScoreAnswer {
    return new ScoreAnswer(1.6, [0 => 'Low', 1 => 'Medium', 2 => 'High'], [0 => 0.1, 1 => 0.2, 2 => 0.7], 0.6);
  }

  /**
   * Expected mode with default values equals the API score.
   */
  public function testExpectedWithDefaultValues(): void {
    $this->assertEqualsWithDelta(1.6, ScoreValueMapper::map($this->answer(), []), 0.000001);
  }

  /**
   * Expected mode weights custom level values by probability.
   */
  public function testExpectedWithCustomValues(): void {
    // 0.1 * 10 + 0.2 * 50 + 0.7 * 100 = 81.
    $this->assertEqualsWithDelta(81.0, ScoreValueMapper::map($this->answer(), [10, 50, 100]), 0.000001);
  }

  /**
   * Most likely mode picks the value of the argmax level.
   */
  public function testMostLikely(): void {
    $this->assertSame(100.0, ScoreValueMapper::map($this->answer(), [10, 50, 100], ScoreValueMapper::MODE_MOST_LIKELY));
    $this->assertSame(2.0, ScoreValueMapper::map($this->answer(), [], ScoreValueMapper::MODE_MOST_LIKELY));
  }

  /**
   * A value count that does not match the levels falls back to indices.
   */
  public function testMismatchedValueCountFallsBack(): void {
    $this->assertEqualsWithDelta(1.6, ScoreValueMapper::map($this->answer(), [1, 2]), 0.000001);
  }

  /**
   * Line parsers trim, drop blanks and filter numerics.
   */
  public function testParsers(): void {
    $this->assertSame(['Low', 'High'], ScoreValueMapper::parseLines(" Low \r\n\n High\n"));
    $this->assertSame([1.5, 3.0], ScoreValueMapper::parseNumericLines("1.5\nabc\n3"));
    $this->assertSame([], ScoreValueMapper::parseNumericLines(''));
  }

}
