<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ai_provider_metering\Unit\Cost;

use Drupal\Tests\UnitTestCase;
use Drupal\ai\Dto\TokenUsageDto;
use Drupal\ai_metering\Service\CostCalculatorInterface;
use Drupal\flowdrop_ai_provider_metering\Cost\AiMeteringCostCalculator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests how the AI Metering cost is mapped to the node cost.
 */
#[CoversClass(AiMeteringCostCalculator::class)]
#[Group('flowdrop_ai_provider_metering')]
final class AiMeteringCostCalculatorTest extends UnitTestCase {

  /**
   * A usage with every count reported.
   */
  private const USAGE = [
    'input' => 100,
    'output' => 10,
    'total' => 110,
    'reasoning' => 5,
    'cached' => 50,
    'cache_write' => 400,
  ];

  /**
   * Tests that the usage reaches AI Metering and its cost comes back in USD.
   */
  public function testPricedUsage(): void {
    $ai_metering = $this->createMock(CostCalculatorInterface::class);
    $ai_metering->expects($this->once())
      ->method('estimateCost')
      ->with('openai', 'gpt-4o', $this->callback(fn (TokenUsageDto $usage): bool => $usage->input === 100
        && $usage->output === 10
        && $usage->cached === 50
        && $usage->cachedWrite === 400))
      ->willReturn([
        'input' => 0.1,
        'output' => 0.2,
        'cached' => 0.0,
        'cache_write' => 0.3,
        'total' => 0.6,
      ]);

    $cost = (new AiMeteringCostCalculator($ai_metering))->calculate('openai', 'gpt-4o', self::USAGE);

    $this->assertSame([
      'input' => 0.1,
      'output' => 0.2,
      'cached' => 0.0,
      'cache_write' => 0.3,
      'total' => 0.6,
      'currency' => 'USD',
    ], $cost);
  }

  /**
   * Tests that a model AI Metering has no price for gets no cost.
   */
  public function testUnpricedModelHasNoCost(): void {
    $ai_metering = $this->createMock(CostCalculatorInterface::class);
    $ai_metering->method('estimateCost')->willReturn([
      'input' => NULL,
      'output' => NULL,
      'cached' => NULL,
      'cache_write' => NULL,
      'total' => NULL,
    ]);

    $this->assertNull((new AiMeteringCostCalculator($ai_metering))->calculate('ollama', 'llama3', self::USAGE));
  }

  /**
   * Tests that a usage without input and output counts is not priced.
   */
  public function testUsageWithoutCountsIsNotPriced(): void {
    $ai_metering = $this->createMock(CostCalculatorInterface::class);
    $ai_metering->expects($this->never())->method('estimateCost');

    $this->assertNull((new AiMeteringCostCalculator($ai_metering))->calculate('openai', 'gpt-4o', [
      'input' => NULL,
      'output' => NULL,
      'total' => NULL,
      'reasoning' => NULL,
      'cached' => NULL,
      'cache_write' => NULL,
    ]));
  }

}
