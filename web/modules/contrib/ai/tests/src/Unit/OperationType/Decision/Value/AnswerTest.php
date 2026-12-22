<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Unit\OperationType\Decision\Value;

use PHPUnit\Framework\Attributes\Group;
use Drupal\ai\OperationType\Decision\Value\AnswerFactory;
use Drupal\ai\OperationType\Decision\Value\AnswerPrecision;
use Drupal\ai\OperationType\Decision\Value\BoxAnswer;
use Drupal\ai\OperationType\Decision\Value\ChoiceAnswer;
use Drupal\ai\OperationType\Decision\Value\NoulAnswer;
use Drupal\ai\OperationType\Decision\Value\RefusalAnswer;
use Drupal\ai\OperationType\Decision\Value\ScoreAnswer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests the answer value objects.
 *
 * @group ai
 */
#[CoversClass(NoulAnswer::class)]
#[CoversClass(ChoiceAnswer::class)]
#[CoversClass(ScoreAnswer::class)]
#[CoversClass(RefusalAnswer::class)]
#[CoversClass(BoxAnswer::class)]
#[CoversClass(AnswerFactory::class)]
#[Group('ai')]
class AnswerTest extends TestCase {

  /**
   * The decoded answers from the mixed fixture.
   *
   * @var array
   */
  private array $answers;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $fixture = json_decode((string) file_get_contents(dirname(__DIR__, 5) . '/assets/decision/decision_mixed.json'), TRUE);
    $this->answers = $fixture['answers'];
  }

  /**
   * Noul answers expose the probability and a strict threshold check.
   */
  public function testNoulFromArray(): void {
    $answer = NoulAnswer::fromArray($this->answers['refund']);
    $this->assertSame('noul', $answer->getType());
    $this->assertSame(0.93, $answer->getProbability());
    $this->assertTrue($answer->isLikely());
    $this->assertTrue($answer->isLikely(0.92));
    // A tie at the threshold is not likely.
    $this->assertFalse($answer->isLikely(0.93));
    $this->assertFalse($answer->isLikely(0.95));
    $this->assertFalse((new NoulAnswer(0.5))->isLikely());
    $this->assertSame(['type' => 'noul', 'noul' => 0.93], $answer->toArray());
    $this->assertSame($this->answers['refund'], $answer->getRaw());
  }

  /**
   * Noul answers require a numeric probability.
   */
  public function testNoulRejectsMissingValue(): void {
    $this->expectException(\InvalidArgumentException::class);
    NoulAnswer::fromArray(['type' => 'noul']);
  }

  /**
   * Noul probabilities must be between 0 and 1.
   */
  public function testNoulRejectsOutOfRange(): void {
    $this->expectException(\InvalidArgumentException::class);
    new NoulAnswer(1.5);
  }

  /**
   * Choice answers expose the choice, the distribution and confidence.
   */
  public function testChoiceFromArray(): void {
    $answer = ChoiceAnswer::fromArray($this->answers['team']);
    $this->assertSame('choice', $answer->getType());
    $this->assertSame('billing', $answer->getChoice());
    $this->assertSame(['billing' => 0.88, 'support' => 0.09, 'sales' => 0.03], $answer->getProbabilities());
    $this->assertSame(0.09, $answer->getProbability('support'));
    $this->assertSame(0.0, $answer->getProbability('unknown'));
    $this->assertSame(['billing', 'support', 'sales'], array_keys($answer->getProbabilitiesSorted()));
    $this->assertSame(0.86, $answer->getConfidence());
    $this->assertTrue($answer->isConfident(0.8));
    $this->assertFalse($answer->isConfident(0.9));
  }

  /**
   * Choice answers require a choice value.
   */
  public function testChoiceRejectsMissingChoice(): void {
    $this->expectException(\InvalidArgumentException::class);
    ChoiceAnswer::fromArray(['type' => 'choice', 'probabilities' => ['a' => 1.0]]);
  }

  /**
   * Score answers expose the weighted score, legend and level helpers.
   */
  public function testScoreFromArray(): void {
    $answer = ScoreAnswer::fromArray($this->answers['urgency']);
    $this->assertSame('score', $answer->getType());
    $this->assertSame(1.35, $answer->getScore());
    $this->assertSame(1.35, $answer->getExpectedLevel());
    $this->assertSame([0 => 'Low', 1 => 'Medium', 2 => 'High'], $answer->getLegend());
    $this->assertSame([0 => 0.1, 1 => 0.45, 2 => 0.45], $answer->getProbabilities());
    $this->assertSame(3, $answer->getLevelCount());
    // Levels 1 and 2 tie; the lowest wins.
    $this->assertSame(1, $answer->getMostLikelyLevel());
    $this->assertSame('Medium', $answer->getMostLikelyLevelDescription());
    $this->assertSame(1, $answer->getRoundedLevel());
    $this->assertSame(0.675, $answer->getNormalizedScore());
    $this->assertSame(0.0, $answer->getProbability(5));
    $this->assertSame(0.41, $answer->getConfidence());
    // The threshold is inclusive.
    $this->assertTrue($answer->isConfident(0.41));
    $this->assertFalse($answer->isConfident(0.42));
  }

  /**
   * String level keys are normalized to integers and sorted.
   */
  public function testScoreNormalizesKeys(): void {
    $answer = ScoreAnswer::fromArray([
      'type' => 'score',
      'score' => 1.6,
      'legend' => ['2' => 'High', '0' => 'Low', '1' => 'Medium'],
      'probabilities' => ['2' => 0.7, '0' => 0.1, '1' => 0.2],
      'confidence' => 0.6,
    ]);
    $this->assertSame([0 => 0.1, 1 => 0.2, 2 => 0.7], $answer->getProbabilities());
    $this->assertSame([0 => 'Low', 1 => 'Medium', 2 => 'High'], $answer->getLegend());
    $this->assertSame(2, $answer->getMostLikelyLevel());
    $this->assertSame(2, $answer->getRoundedLevel());
  }

  /**
   * Structured levels come back as arrays and render as text on demand.
   */
  public function testScoreStructuredLegend(): void {
    $levels = [
      ['what' => 'Working as expected', 'examples' => ['all checks pass']],
      ['what' => 'Degraded, workaround exists'],
      ['label' => 'Blocking outage'],
      ['severity' => 'catastrophic'],
    ];
    $answer = ScoreAnswer::fromArray([
      'type' => 'score',
      'score' => 1.3,
      'legend' => ['0' => $levels[0], '1' => $levels[1], '2' => $levels[2], '3' => $levels[3]],
      'probabilities' => ['0' => 0.1, '1' => 0.6, '2' => 0.2, '3' => 0.1],
      'confidence' => 0.5,
    ]);
    $this->assertSame($levels, $answer->getLegend());
    $this->assertSame('Working as expected', $answer->getLevelDescription(0));
    $this->assertSame('Degraded, workaround exists', $answer->getMostLikelyLevelDescription());
    $this->assertSame('Blocking outage', $answer->getLevelDescription(2));
    $this->assertSame('{"severity":"catastrophic"}', $answer->getLevelDescription(3));
    $this->assertSame('', $answer->getLevelDescription(9));
    $this->assertSame($levels, $answer->toArray()['legend']);
  }

  /**
   * Empty legend entries are rejected.
   */
  public function testScoreRejectsEmptyLegendEntry(): void {
    $this->expectException(\InvalidArgumentException::class);
    ScoreAnswer::fromArray([
      'type' => 'score',
      'score' => 0.5,
      'legend' => ['0' => 'Low', '1' => []],
      'probabilities' => ['0' => 0.5, '1' => 0.5],
      'confidence' => 0.5,
    ]);
  }

  /**
   * Score answers require probabilities.
   */
  public function testScoreRejectsMissingProbabilities(): void {
    $this->expectException(\InvalidArgumentException::class);
    ScoreAnswer::fromArray(['type' => 'score', 'score' => 1.0]);
  }

  /**
   * The factory dispatches on the type key.
   */
  public function testFactoryDispatch(): void {
    $this->assertInstanceOf(NoulAnswer::class, AnswerFactory::fromArray($this->answers['refund']));
    $this->assertInstanceOf(ChoiceAnswer::class, AnswerFactory::fromArray($this->answers['team']));
    $this->assertInstanceOf(ScoreAnswer::class, AnswerFactory::fromArray($this->answers['urgency']));
  }

  /**
   * The factory rejects unknown types.
   */
  public function testFactoryRejectsUnknownType(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Unknown answer type "text". Expected "noul", "choice", "score", "box" or "refusal".');
    AnswerFactory::fromArray(['type' => 'text', 'text' => 'hello']);
  }

  /**
   * Box answers expose their edges, confidence and raw wire answer.
   */
  public function testBoxFromArray(): void {
    $raw = [
      'type' => 'box',
      'box' => ['top' => 0.25, 'bottom' => 0.82, 'left' => 0.44, 'right' => 0.84],
      'confidence' => 0.92,
      'extra' => 'kept raw',
    ];
    $answer = AnswerFactory::fromArray($raw, new AnswerPrecision(2, 2));
    $this->assertInstanceOf(BoxAnswer::class, $answer);
    $this->assertSame('box', $answer->getType());
    $this->assertSame(0.25, $answer->getTop());
    $this->assertSame(0.82, $answer->getBottom());
    $this->assertSame(0.44, $answer->getLeft());
    $this->assertSame(0.84, $answer->getRight());
    $this->assertSame(['top' => 0.25, 'bottom' => 0.82, 'left' => 0.44, 'right' => 0.84], $answer->getBox());
    $this->assertSame(0.92, $answer->getConfidence());
    $this->assertTrue($answer->isConfident(0.92));
    $this->assertFalse($answer->isConfident(0.93));
    $this->assertSame($raw, $answer->getRaw());
    $this->assertSame(['type' => 'box', 'box' => $answer->getBox(), 'confidence' => 0.92], $answer->toArray());
    $this->assertEquals($answer->toArray(), BoxAnswer::fromArray($answer->toArray())->toArray());
  }

  /**
   * Integer edges become floats, and rounding may collapse a thin box.
   */
  public function testBoxAcceptsWholeAndEqualEdges(): void {
    $whole = BoxAnswer::fromArray(['box' => ['top' => 0, 'bottom' => 1, 'left' => 0, 'right' => 1], 'confidence' => 1]);
    $this->assertSame(['top' => 0.0, 'bottom' => 1.0, 'left' => 0.0, 'right' => 1.0], $whole->getBox());
    $this->assertSame(1.0, $whole->getConfidence());
    $collapsed = new BoxAnswer(0.5, 0.5, 0.25, 0.25, 0.1);
    $this->assertSame(['top' => 0.5, 'bottom' => 0.5, 'left' => 0.25, 'right' => 0.25], $collapsed->getBox());
    $this->assertSame([], $collapsed->getRaw());
  }

  /**
   * Invalid box answers are rejected, never repaired.
   *
   * @dataProvider invalidBoxes
   */
  #[DataProvider('invalidBoxes')]
  public function testBoxRejectsInvalidAnswers(array $answer, string $message): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage($message);
    AnswerFactory::fromArray(['type' => 'box'] + $answer);
  }

  /**
   * Invalid box answers and the expected messages.
   */
  public static function invalidBoxes(): array {
    $box = ['top' => 0.25, 'bottom' => 0.75, 'left' => 0.125, 'right' => 0.875];
    $answer = static fn (array $edges, float $confidence = 0.9): array => [
      'box' => $edges + $box,
      'confidence' => $confidence,
    ];
    return [
      'missing box' => [['confidence' => 0.9], 'requires a "box" map'],
      'box not a map' => [['box' => 'top', 'confidence' => 0.9], 'requires a "box" map'],
      'missing edge' => [['box' => array_diff_key($box, ['right' => TRUE]), 'confidence' => 0.9], 'Box edge "right"'],
      'null edge' => [$answer(['top' => NULL]), 'Box edge "top" must be a finite number.'],
      'string edge' => [$answer(['left' => '0.5']), 'Box edge "left" must be a finite number.'],
      'non-finite edge' => [$answer(['bottom' => NAN]), 'Box edge "bottom" must be a finite number.'],
      'negative edge' => [$answer(['left' => -0.1]), 'Box edge "left" must be between 0 and 1.'],
      'edge above one' => [$answer(['bottom' => 1.1]), 'Box edge "bottom" must be between 0 and 1.'],
      'inverted width' => [
        $answer(['left' => 0.8, 'right' => 0.2]),
        'The left box edge must not be right of the right edge.',
      ],
      'inverted height' => [
        $answer(['top' => 0.9, 'bottom' => 0.1]),
        'The top box edge must not be below the bottom edge.',
      ],
      'missing confidence' => [['box' => $box], 'An answer value must be a finite number.'],
      'confidence above one' => [$answer([], 1.5), 'A probability or confidence must be between 0 and 1.'],
    ];
  }

  /**
   * Boxes convert to pixels for the image they refer to.
   */
  public function testBoxToPixels(): void {
    $answer = new BoxAnswer(0.25, 0.75, 0.25, 0.5, 0.9);
    $this->assertSame(['left' => 150, 'top' => 100, 'right' => 300, 'bottom' => 300], $answer->toPixels(600, 400));
    $this->assertSame(['left' => 0, 'top' => 0, 'right' => 1, 'bottom' => 1], (new BoxAnswer(0.0, 1.0, 0.0, 1.0, 0.5))->toPixels(1, 1));
    // Edges round outward, so the pixel box contains the answered box.
    $thirds = new BoxAnswer(0.333, 0.667, 0.333, 0.667, 0.5);
    $this->assertSame(['left' => 33, 'top' => 33, 'right' => 67, 'bottom' => 67], $thirds->toPixels(100, 100));
    // A thin box keeps at least one pixel; a collapsed one stays empty.
    $this->assertSame(['left' => 150, 'top' => 0, 'right' => 151, 'bottom' => 1], (new BoxAnswer(0.0, 0.001, 0.5, 0.501, 0.5))->toPixels(300, 300));
    $this->assertSame(['left' => 75, 'top' => 150, 'right' => 75, 'bottom' => 150], (new BoxAnswer(0.5, 0.5, 0.25, 0.25, 0.5))->toPixels(300, 300));
    // Floating-point noise does not add a pixel: 0.29 * 100 is 28.999… and
    // 0.07 * 100 is 7.000…1, which give 29 and 7.
    $noise = new BoxAnswer(0.29, 0.57, 0.0, 0.07, 0.5);
    $this->assertSame(['left' => 0, 'top' => 29, 'right' => 7, 'bottom' => 57], $noise->toPixels(100, 100));
    $this->expectException(\InvalidArgumentException::class);
    $answer->toPixels(0, 400);
  }

  /**
   * A refusal normalizes to its type only and keeps provider details as raw.
   */
  public function testRefusal(): void {
    $raw = ['type' => 'refusal', 'name' => 'damaged'];
    $answer = AnswerFactory::fromArray($raw);
    $this->assertInstanceOf(RefusalAnswer::class, $answer);
    $this->assertSame(RefusalAnswer::TYPE, $answer->getType());
    $this->assertSame(['type' => 'refusal'], $answer->toArray());
    $this->assertSame($raw, $answer->getRaw());
    $this->assertEquals($answer->toArray(), RefusalAnswer::fromArray($answer->toArray())->toArray());
    $this->assertSame([], (new RefusalAnswer())->getRaw());
  }

}
