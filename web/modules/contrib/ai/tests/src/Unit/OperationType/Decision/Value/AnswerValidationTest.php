<?php

namespace Drupal\Tests\ai\Unit\OperationType\Decision\Value;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\DataProvider;
use Drupal\ai\OperationType\Decision\Value\AnswerFactory;
use Drupal\ai\OperationType\Decision\Value\AnswerValidation;
use Drupal\ai\OperationType\Decision\Value\BoxAnswer;
use Drupal\ai\OperationType\Decision\Value\BoxQuestion;
use Drupal\ai\OperationType\Decision\Value\ChoiceAnswer;
use Drupal\ai\OperationType\Decision\Value\ChoiceQuestion;
use Drupal\ai\OperationType\Decision\Value\NoulQuestion;
use Drupal\ai\OperationType\Decision\Value\QuestionInterface;
use Drupal\ai\OperationType\Decision\Value\RefusalAnswer;
use Drupal\ai\OperationType\Decision\Value\ScoreAnswer;
use Drupal\ai\OperationType\Decision\Value\ScoreQuestion;
use PHPUnit\Framework\TestCase;

/**
 * Rejects malformed data that previously became valid-looking judgments.
 *
 * @group ai
 */
#[Group('ai')]
class AnswerValidationTest extends TestCase {

  /**
   * Wrong types, missing fields, non-finite values and bad ranges fail closed.
   */
  public function testMalformedAnswers(): void {
    $answers = [
      ['type' => 'noul', 'noul' => NAN],
      ['type' => 'noul', 'noul' => INF],
      ['type' => 'noul', 'noul' => '0.8'],
      ['type' => 'noul', 'noul' => TRUE],
      ['type' => 'noul', 'noul' => -0.1],
      ['type' => 'choice', 'choice' => 'absent', 'probabilities' => ['a' => 1], 'confidence' => 1],
      ['type' => 'choice', 'choice' => 'a', 'probabilities' => ['a' => 'garbage'], 'confidence' => 1],
      ['type' => 'choice', 'choice' => 'a', 'probabilities' => ['a' => 1]],
      ['type' => 'choice', 'choice' => 'a', 'probabilities' => ['a' => 1], 'confidence' => 2],
      ['type' => 'score', 'score' => 99, 'legend' => ['Low', 'High'], 'probabilities' => [0.5, 0.5], 'confidence' => 0],
      [
        'type' => 'score',
        'score' => 0.5,
        'legend' => ['Low', 'High'],
        'probabilities' => ['oops' => 1],
        'confidence' => 0,
      ],
      ['type' => 'score', 'score' => 0.5, 'probabilities' => [0.5, 0.5], 'confidence' => 0],
      ['type' => 'score', 'score' => 0.5, 'legend' => ['Low', 'High'], 'probabilities' => [-1, 2], 'confidence' => 0],
    ];
    foreach ($answers as $answer) {
      try {
        AnswerFactory::fromArray($answer);
        $this->fail('Malformed answer was accepted: ' . var_export($answer, TRUE));
      }
      catch (\InvalidArgumentException $e) {
        $this->assertNotEmpty($e->getMessage());
      }
    }
  }

  /**
   * Responses must cover the exact candidates and levels requested.
   */
  public function testAnswerQuestionCorrespondence(): void {
    $pairs = [
      [new ChoiceAnswer('a', ['a' => 1], 1), ChoiceQuestion::fromOptions('Pick', ['a', 'b'])],
      [new ChoiceAnswer('b', ['a' => 0.1, 'b' => 0.9], 1), ChoiceQuestion::fromOptions('Pick', ['a', 'c'])],
      [new ScoreAnswer(0.5, ['Low', 'High'], [0.5, 0.5], 0), new ScoreQuestion('Rate', ['Low', 'Medium', 'High'])],
      [new ScoreAnswer(0.5, ['Changed', 'High'], [0.5, 0.5], 0), new ScoreQuestion('Rate', ['Low', 'High'])],
      [
        new ScoreAnswer(0.5, [['what' => 'Changed'], 'High'], [0.5, 0.5], 0),
        new ScoreQuestion('Rate', [['what' => 'Low'], 'High']),
      ],
    ];
    foreach ($pairs as [$answer, $question]) {
      try {
        AnswerValidation::forQuestion($answer, $question);
        $this->fail('Mismatched response was accepted.');
      }
      catch (\InvalidArgumentException $e) {
        $this->assertNotEmpty($e->getMessage());
      }
    }
  }

  /**
   * A box answer is valid only for a box question.
   */
  public function testBoxAnswerForQuestion(): void {
    $box = new BoxAnswer(0.25, 0.75, 0.25, 0.5, 0.9);
    AnswerValidation::forQuestion($box, new BoxQuestion('the mug in the photo'));
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('The answer type does not match its question.');
    AnswerValidation::forQuestion($box, new NoulQuestion('Is there a mug?'));
  }

  /**
   * A refusal is valid for any question type only when the model declares it.
   *
   * @dataProvider questions
   */
  #[DataProvider('questions')]
  public function testRefusalForQuestion(QuestionInterface $question): void {
    AnswerValidation::forQuestion(new RefusalAnswer(), $question, TRUE);
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('The model refused the question but does not declare Decision refusals.');
    AnswerValidation::forQuestion(new RefusalAnswer(), $question);
  }

  /**
   * One question of each type.
   */
  public static function questions(): array {
    return [
      'noul' => [new NoulQuestion('Is it urgent?')],
      'choice' => [ChoiceQuestion::fromOptions('Pick', ['a', 'b'])],
      'score' => [new ScoreQuestion('Rate', ['Low', 'High'])],
      'box' => [new BoxQuestion('the mug in the photo')],
    ];
  }

  /**
   * Candidate keys are exact identifiers, including spaces and HTML entities.
   */
  public function testExactChoiceKeys(): void {
    $question = ChoiceQuestion::fromOptions('Pick', [' A&amp;B ', '0']);
    $this->assertSame([' A&amp;B ', '0'], $question->getOptionKeys());
    AnswerValidation::forQuestion(new ChoiceAnswer(' A&amp;B ', [' A&amp;B ' => 0.9, '0' => 0.1], 0.8), $question);
  }

  /**
   * Structured legends preserve JSON content, allowing object key reordering.
   */
  public function testStructuredLegendJsonRoundTrip(): void {
    $question = new ScoreQuestion('Rate', [['what' => 'Low', 'weight' => 1.0], 'High']);
    $answer = new ScoreAnswer(0.5, [['weight' => 1, 'what' => 'Low'], 'High'], [0.5, 0.5], 0);
    AnswerValidation::forQuestion($answer, $question);
    $this->assertSame(0.5, $answer->getScore());

    $answer = new ScoreAnswer(0.5, [['what' => 'Low', 'weight' => '1'], 'High'], [0.5, 0.5], 0);
    $this->expectException(\InvalidArgumentException::class);
    AnswerValidation::forQuestion($answer, $question);
  }

  /**
   * Numerically equal identifiers remain distinct regardless of answer order.
   */
  public function testReorderedNumericChoiceKeys(): void {
    $keys = ['01', '1', '1.0', '1e0'];
    $probabilities = array_fill_keys(array_reverse($keys), 0.25);
    $answer = new ChoiceAnswer('1', $probabilities, 0);
    AnswerValidation::forQuestion($answer, ChoiceQuestion::fromOptions('Pick', $keys));
    $this->assertSame($probabilities, $answer->getProbabilities());

    $this->expectException(\InvalidArgumentException::class);
    AnswerValidation::forQuestion($answer, ChoiceQuestion::fromOptions('Pick', ['001', '1', '1.0', '1e0']));
  }

  /**
   * Invalid distributions cannot become valid-looking typed answers.
   *
   * @dataProvider inconsistentAnswers
   */
  #[DataProvider('inconsistentAnswers')]
  public function testInconsistentAnswers(array $answer): void {
    $this->expectException(\InvalidArgumentException::class);
    AnswerFactory::fromArray($answer);
  }

  /**
   * Provides totals and reported answers inconsistent with their distribution.
   */
  public static function inconsistentAnswers(): array {
    $choice = ['type' => 'choice', 'choice' => 'a', 'confidence' => 1];
    $score = ['type' => 'score', 'score' => 0.5, 'legend' => ['Low', 'High'], 'confidence' => 1];
    return [
      'choice zero total' => [$choice + ['probabilities' => ['a' => 0, 'b' => 0]]],
      'choice low total' => [$choice + ['probabilities' => ['a' => 0.6, 'b' => 0.3]]],
      'choice high total' => [$choice + ['probabilities' => ['a' => 1, 'b' => 1]]],
      'choice wrong winner' => [$choice + ['probabilities' => ['a' => 0.1, 'b' => 0.9]]],
      'score zero total' => [$score + ['probabilities' => [0, 0]]],
      'score low total' => [$score + ['probabilities' => [0.4, 0.5]]],
      'score high total' => [$score + ['probabilities' => [1, 1]]],
      'score wrong mean' => [$score + ['probabilities' => [0.1, 0.9]]],
      'choice total outside tolerance' => [$choice + ['probabilities' => ['a' => 0.5, 'b' => 0.47]]],
      'choice winner outside tolerance' => [$choice + ['probabilities' => ['a' => 0.485, 'b' => 0.515]]],
      'score total outside tolerance' => [$score + ['probabilities' => [0.5, 0.47]]],
      'score mean outside tolerance' => [$score + ['probabilities' => [0.47, 0.53]]],
      'score one-based level index' => [
        ['score' => 2, 'legend' => ['Low', 'Medium', 'High'], 'probabilities' => [0, 1, 0]] + $score,
      ],
    ];
  }

  /**
   * Ties and small rounding differences are accepted without changing values.
   */
  public function testRoundingTolerancePreservesValues(): void {
    $choice = new ChoiceAnswer('b', ['a' => 0.5, 'b' => 0.5], 0);
    $this->assertSame('b', $choice->getChoice());
    $probabilities = ['a' => 0.4999999, 'b' => 0.5];
    $choice = new ChoiceAnswer('a', $probabilities, 0);
    $this->assertSame($probabilities, $choice->getProbabilities());
    $this->assertSame('a', $choice->getChoice());

    $probabilities = [0.3333333, 0.3333333, 0.3333333];
    $score = new ScoreAnswer(1, ['Low', 'Medium', 'High'], $probabilities, 0);
    $this->assertSame($probabilities, $score->getProbabilities());
    $this->assertSame(1.0, $score->getScore());
  }

  /**
   * Values rounded to two decimals for transport are accepted as reported.
   */
  public function testTransportRoundingPreservesValues(): void {
    // Three equal options rounded independently total 0.99.
    $probabilities = ['a' => 0.33, 'b' => 0.33, 'c' => 0.33];
    $choice = new ChoiceAnswer('a', $probabilities, 0);
    $this->assertSame($probabilities, $choice->getProbabilities());

    // Rounding can put the chosen option just below another option.
    $choice = new ChoiceAnswer('a', ['a' => 0.495, 'b' => 0.505], 0);
    $this->assertSame('a', $choice->getChoice());

    // A live TypeSafe answer: the probabilities give a mean of 1.81, and the
    // score reported from the unrounded distribution is 1.8.
    $probabilities = [0.0, 0.19, 0.81, 0.0, 0.0];
    $score = new ScoreAnswer(1.8, ['Very negative', 'Negative', 'Neutral', 'Positive', 'Very positive'], $probabilities, 0.84);
    $this->assertSame(1.8, $score->getScore());
    $this->assertSame($probabilities, $score->getProbabilities());
  }

}
