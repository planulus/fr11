<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Unit\OperationType\Decision\Value;

use PHPUnit\Framework\Attributes\Group;
use Drupal\ai\OperationType\Decision\Value\BoxQuestion;
use Drupal\ai\OperationType\Decision\Value\ChoiceQuestion;
use Drupal\ai\OperationType\Decision\Value\NoulQuestion;
use Drupal\ai\OperationType\Decision\Value\QuestionFactory;
use Drupal\ai\OperationType\Decision\Value\ScoreQuestion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests the question value objects and their wire serialization.
 *
 * @group ai
 */
#[CoversClass(NoulQuestion::class)]
#[CoversClass(ChoiceQuestion::class)]
#[CoversClass(ScoreQuestion::class)]
#[CoversClass(BoxQuestion::class)]
#[CoversClass(QuestionFactory::class)]
#[Group('ai')]
class QuestionTest extends TestCase {

  /**
   * A noul question without criteria serializes to type and instructions.
   */
  public function testNoulWithoutCriteria(): void {
    $question = new NoulQuestion('Is the message urgent?');
    $this->assertSame('noul', $question->getType());
    $this->assertNull($question->getCriteria());
    $expected = ['type' => 'noul', 'instructions' => 'Is the message urgent?'];
    $this->assertSame($expected, $question->toArray());
    $this->assertSame($expected, $question->jsonSerialize());
    $this->assertSame('{"type":"noul","instructions":"Is the message urgent?"}', json_encode($question));
  }

  /**
   * Noul criteria encode as a JSON object with true and false keys.
   */
  public function testNoulCriteriaEncodeAsObject(): void {
    $question = new NoulQuestion(['question' => 'Does it ask for a password?'], [
      'true' => ['what' => 'Asks for the password itself'],
      'false' => 'Does not ask for a credential',
    ]);
    $json = json_encode($question);
    $this->assertStringContainsString('"criteria":{"true":{"what":"Asks for the password itself"},"false":"Does not ask for a credential"}', $json);
    $this->assertStringContainsString('"instructions":{"question":"Does it ask for a password?"}', $json);
  }

  /**
   * Noul criteria must use exactly the keys true and false.
   */
  public function testNoulRejectsWrongCriteriaKeys(): void {
    $this->expectException(\InvalidArgumentException::class);
    new NoulQuestion('Question', ['yes' => 'a', 'no' => 'b']);
  }

  /**
   * Choice criteria with sequential integer keys still encode as an object.
   */
  public function testChoiceNumericKeysEncodeAsObject(): void {
    $question = new ChoiceQuestion('Pick one', [0 => 'zero', 1 => 'one', 2 => 'two']);
    $this->assertSame('{"type":"choice","instructions":"Pick one","criteria":{"0":"zero","1":"one","2":"two"}}', json_encode($question));
    $this->assertSame(['0', '1', '2'], $question->getOptionKeys());
  }

  /**
   * Choice questions can be built from bare option keys.
   */
  public function testChoiceFromOptions(): void {
    $question = ChoiceQuestion::fromOptions('Which team?', ['billing', 'support']);
    $this->assertSame(['billing' => NULL, 'support' => NULL], $question->getCriteria());
    $this->assertSame(['billing', 'support'], $question->getOptionKeys());
    $this->assertStringContainsString('"criteria":{"billing":null,"support":null}', json_encode($question));
  }

  /**
   * Choice descriptions may be structured arrays.
   */
  public function testChoiceStructuredDescriptions(): void {
    $question = new ChoiceQuestion('Which team?', [
      'billing' => ['what' => 'Charges and refunds', 'examples' => ['I was charged twice']],
      'support' => NULL,
    ]);
    $array = $question->toArray();
    $this->assertSame(['what' => 'Charges and refunds', 'examples' => ['I was charged twice']], $array['criteria']['billing']);
  }

  /**
   * Choice questions need at least one option.
   */
  public function testChoiceRejectsEmptyCriteria(): void {
    $this->expectException(\InvalidArgumentException::class);
    new ChoiceQuestion('Pick one', []);
  }

  /**
   * Choice structure has no provider-specific maximum.
   */
  public function testChoiceAllowsLargeOptionSets(): void {
    $options = array_map(static fn (int $i) => 'option_' . $i, range(1, 256));
    $question = ChoiceQuestion::fromOptions('Pick one', $options);
    $this->assertCount(256, QuestionFactory::fromArray($question->toArray())->getCriteria());
  }

  /**
   * Choice option keys must not be empty strings.
   */
  public function testChoiceRejectsEmptyKey(): void {
    $this->expectException(\InvalidArgumentException::class);
    new ChoiceQuestion('Pick one', ['' => 'blank']);
  }

  /**
   * Score levels are re-indexed and encode as a JSON list.
   */
  public function testScoreLevels(): void {
    $question = new ScoreQuestion('How urgent?', ['low' => 'Low', 'high' => ['what' => 'High']]);
    $this->assertSame(['Low', ['what' => 'High']], $question->getCriteria());
    $this->assertSame(2, $question->getLevelCount());
    $this->assertSame('{"type":"score","instructions":"How urgent?","criteria":["Low",{"what":"High"}]}', json_encode($question));
  }

  /**
   * Score questions need at least two levels.
   */
  public function testScoreRejectsSingleLevel(): void {
    $this->expectException(\InvalidArgumentException::class);
    new ScoreQuestion('How urgent?', ['Only one']);
  }

  /**
   * Score structure has no provider-specific maximum.
   */
  public function testScoreAllowsLargeScales(): void {
    $question = new ScoreQuestion('How urgent?', array_fill(0, 11, 'level'));
    $this->assertCount(11, QuestionFactory::fromArray($question->toArray())->getCriteria());
  }

  /**
   * Empty instructions are rejected for every type.
   */
  public function testEmptyInstructionsRejected(): void {
    $this->expectException(\InvalidArgumentException::class);
    new NoulQuestion('');
  }

  /**
   * The factory dispatches on the type key.
   */
  public function testFactoryDispatch(): void {
    $this->assertInstanceOf(NoulQuestion::class, QuestionFactory::fromArray([
      'type' => 'noul',
      'instructions' => 'q',
    ]));
    $this->assertInstanceOf(ChoiceQuestion::class, QuestionFactory::fromArray([
      'type' => 'choice',
      'instructions' => 'q',
      'criteria' => ['a' => NULL],
    ]));
    $this->assertInstanceOf(ScoreQuestion::class, QuestionFactory::fromArray([
      'type' => 'score',
      'instructions' => 'q',
      'criteria' => ['Low', 'High'],
    ]));
  }

  /**
   * A box question serializes to type and instructions and has no criteria.
   */
  public function testBox(): void {
    $question = new BoxQuestion('the coffee mug in `photo`');
    $this->assertSame('box', $question->getType());
    $this->assertNull($question->getCriteria());
    $this->assertSame(['type' => 'box', 'instructions' => 'the coffee mug in `photo`'], $question->toArray());
    $this->assertSame('{"type":"box","instructions":"the coffee mug in `photo`"}', json_encode($question));
    $structured = QuestionFactory::fromArray([
      'type' => 'box',
      'instructions' => ['target' => 'mug', 'image' => '`photo`'],
      'criteria' => NULL,
    ]);
    $this->assertInstanceOf(BoxQuestion::class, $structured);
    $this->assertSame(['target' => 'mug', 'image' => '`photo`'], $structured->getInstructions());
  }

  /**
   * Box questions take no criteria, not even an empty list.
   */
  public function testBoxRejectsCriteria(): void {
    foreach ([[], ['a' => 'b']] as $criteria) {
      try {
        QuestionFactory::fromArray(['type' => 'box', 'instructions' => 'q', 'criteria' => $criteria]);
        $this->fail('Box criteria must be rejected.');
      }
      catch (\InvalidArgumentException $e) {
        $this->assertSame('Box questions take no criteria.', $e->getMessage());
      }
    }
    $this->expectException(\InvalidArgumentException::class);
    new BoxQuestion('');
  }

  /**
   * The factory rejects unknown types.
   */
  public function testFactoryRejectsUnknownType(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Unknown question type "essay". Expected "noul", "choice", "score" or "box".');
    QuestionFactory::fromArray(['type' => 'essay', 'instructions' => 'q']);
  }

}
