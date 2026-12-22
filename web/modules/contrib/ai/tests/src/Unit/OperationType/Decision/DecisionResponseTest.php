<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Unit\OperationType\Decision;

use PHPUnit\Framework\Attributes\Group;
use Drupal\ai\Dto\TokenUsageDto;
use Drupal\ai\Exception\AiDecisionRefusedException;
use Drupal\ai\Exception\AiExceptionInterface;
use Drupal\ai\OperationType\Decision\DecisionResponse;
use Drupal\ai\OperationType\Decision\Value\AnswerFactory;
use Drupal\ai\OperationType\Decision\Value\BoxAnswer;
use Drupal\ai\OperationType\Decision\Value\RefusalAnswer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests the decision response.
 *
 * @group ai
 */
#[CoversClass(DecisionResponse::class)]
#[Group('ai')]
class DecisionResponseTest extends TestCase {

  /**
   * The decoded mixed fixture.
   *
   * @var array
   */
  private array $fixture;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->fixture = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/assets/decision/decision_mixed.json'), TRUE);
  }

  /**
   * Builds a response from the fixture.
   */
  private function createResponse(): DecisionResponse {
    $answers = array_map([AnswerFactory::class, 'fromArray'], $this->fixture['answers']);
    return new DecisionResponse($answers, $this->fixture['model'], new TokenUsageDto(312, 48, 360));
  }

  /**
   * Typed getters return the right answer objects.
   */
  public function testTypedGetters(): void {
    $response = $this->createResponse();
    $this->assertSame(0.93, $response->getNoul('refund')->getProbability());
    $this->assertSame('billing', $response->getChoice('team')->getChoice());
    $this->assertSame(1.35, $response->getScore('urgency')->getScore());
    $this->assertSame('decision-test-model', $response->getModel());
    $this->assertSame(360, $response->getUsage()->total);
    $this->assertTrue($response->hasAnswer('team'));
    $this->assertFalse($response->hasAnswer('missing'));
    $this->assertNull($response->getAnswer('missing'));
    $this->assertCount(3, $response->getAnswers());
  }

  /**
   * Asking for the wrong type throws.
   */
  public function testTypeMismatchThrows(): void {
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('is a choice answer, not a noul answer');
    $this->createResponse()->getNoul('team');
  }

  /**
   * The box getter returns box answers and rejects other types.
   */
  public function testBoxGetter(): void {
    $answers = array_map([AnswerFactory::class, 'fromArray'], $this->fixture['answers']);
    $answers['mug'] = new BoxAnswer(0.25, 0.82, 0.44, 0.84, 0.92);
    $response = new DecisionResponse($answers);
    $this->assertSame(0.44, $response->getBox('mug')->getLeft());
    $expected = [
      'type' => 'box',
      'box' => ['top' => 0.25, 'bottom' => 0.82, 'left' => 0.44, 'right' => 0.84],
      'confidence' => 0.92,
    ];
    $this->assertSame($expected, $response->toArray()['answers']['mug']);
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('Answer "team" is a choice answer, not a box answer.');
    $response->getBox('team');
  }

  /**
   * Refused questions are reported and never returned as a typed answer.
   */
  public function testRefusals(): void {
    $answers = array_map([AnswerFactory::class, 'fromArray'], $this->fixture['answers']);
    $answers['refund'] = new RefusalAnswer(['type' => 'refusal', 'name' => 'refund']);
    $answers[7] = new RefusalAnswer();
    $response = new DecisionResponse($answers);
    $this->assertTrue($response->isRefused('refund'));
    $this->assertTrue($response->isRefused('7'));
    $this->assertFalse($response->isRefused('team'));
    $this->assertFalse($response->isRefused('missing'));
    $this->assertSame(['refund', '7'], $response->getRefusals());
    $this->assertInstanceOf(RefusalAnswer::class, $response->getAnswer('refund'));
    $this->assertSame(['type' => 'refusal'], $response->toArray()['answers']['refund']);
    $this->assertSame('billing', $response->getChoice('team')->getChoice());
    foreach (['getNoul', 'getChoice', 'getScore', 'getBox'] as $getter) {
      // Existing catch blocks for the type-mismatch exception still apply.
      try {
        $response->$getter('refund');
        $this->fail("$getter returned a refused question.");
      }
      catch (\UnexpectedValueException $e) {
        $this->assertInstanceOf(AiDecisionRefusedException::class, $e);
        $this->assertInstanceOf(AiExceptionInterface::class, $e);
        $this->assertSame('refund', $e->questionId);
        $this->assertSame('The model refused to answer Decision question "refund".', $e->getMessage());
      }
    }
    $this->assertSame([], $this->createResponse()->getRefusals());
  }

  /**
   * Asking for a missing id throws.
   */
  public function testMissingAnswerThrows(): void {
    $this->expectException(\UnexpectedValueException::class);
    $this->createResponse()->getChoice('nope');
  }

  /**
   * Only answer objects are accepted.
   */
  public function testRejectsNonAnswers(): void {
    $this->expectException(\InvalidArgumentException::class);
    new DecisionResponse(['x' => 'not an answer']);
  }

  /**
   * Usage defaults to unknown counts.
   */
  public function testUsageDefaults(): void {
    $response = new DecisionResponse([]);
    $this->assertNull($response->getUsage()->input);
    $this->assertSame('', $response->getModel());
  }

}
