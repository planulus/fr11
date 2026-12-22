<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Unit\OperationType\Decision;

use Drupal\ai\Dto\TokenUsageDto;
use Drupal\ai\OperationType\Decision\DecisionOutput;
use Drupal\ai\OperationType\Decision\DecisionResponse;
use Drupal\ai\OperationType\Decision\Value\AnswerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests the decision output.
 *
 * @group ai
 */
#[CoversClass(DecisionOutput::class)]
#[Group('ai')]
class DecisionOutputTest extends TestCase {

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
   * Builds an output from the fixture.
   */
  private function createOutput(): DecisionOutput {
    $answers = array_map([AnswerFactory::class, 'fromArray'], $this->fixture['answers']);
    $response = new DecisionResponse($answers, $this->fixture['model'], new TokenUsageDto(312, 48, 360));
    return new DecisionOutput($response, $this->fixture, ['model' => 'decision-test-model']);
  }

  /**
   * Getters return the normalized response, raw output, metadata and usage.
   */
  public function testGetters(): void {
    $output = $this->createOutput();
    $this->assertSame(0.93, $output->getNormalized()->getNoul('refund')->getProbability());
    $this->assertSame($this->fixture, $output->getRawOutput());
    $this->assertSame(['model' => 'decision-test-model'], $output->getMetadata());
    $this->assertSame(360, $output->getTokenUsage()->total);
  }

  /**
   * The output serializes the response recursively.
   */
  public function testToArray(): void {
    $output = $this->createOutput();
    $array = $output->toArray();
    $this->assertSame(0.93, $array['normalized']['answers']['refund']['noul']);
    $this->assertSame('decision-test-model', $array['normalized']['model']);
    $this->assertSame(['input' => 312, 'output' => 48, 'total' => 360], $array['normalized']['usage']);
    $this->assertSame($this->fixture, $array['rawOutput']);
    $this->assertSame(['model' => 'decision-test-model'], $array['metadata']);
    $this->assertSame($output->getNormalized()->toArray(), $array['normalized']);
  }

}
