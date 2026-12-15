<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ai_provider\Unit\Service;

use Drupal\ai\Dto\TokenUsageDto;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai\OperationType\Chat\ChatOutput;
use Drupal\flowdrop_ai_provider\Cost\CostCalculatorInterface;
use Drupal\flowdrop_ai_provider\Cost\NullCostCalculator;
use Drupal\flowdrop_ai_provider\Service\TokenUsageBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests the token usage builder.
 */
#[CoversClass(TokenUsageBuilder::class)]
#[Group('flowdrop_ai_provider')]
class TokenUsageBuilderTest extends TestCase {

  /**
   * Tests that the DTO fields are mapped one to one, without a cost.
   */
  public function testFromChatOutputMapsEveryField(): void {
    $output = new ChatOutput(
      new ChatMessage('assistant', 'Hi'),
      NULL,
      NULL,
      new TokenUsageDto(10, 2, 12, 3, 4, 5, 6),
    );
    $usage = (new TokenUsageBuilder(new NullCostCalculator()))
      ->fromChatOutput($output, 'openai', 'gpt-4o');

    $this->assertSame([
      'input' => 10,
      'output' => 2,
      'total' => 12,
      'reasoning' => 3,
      'cached' => 4,
      'cache_write' => 5,
    ], $usage);
  }

  /**
   * Tests that fields the provider does not report stay NULL.
   */
  public function testUnreportedFieldsAreNull(): void {
    $usage = (new TokenUsageBuilder(new NullCostCalculator()))
      ->fromTokenUsage(new TokenUsageDto(total: 7), 'openai', 'gpt-4o');

    $this->assertSame(7, $usage['total']);
    $this->assertNull($usage['input']);
    $this->assertNull($usage['cache_write']);
    $this->assertArrayNotHasKey('cost', $usage);
  }

  /**
   * Tests that an array from the calculator is added as the cost.
   */
  public function testCostIsAddedWhenTheCalculatorReturnsOne(): void {
    $cost = [
      'input' => 0.1,
      'output' => 0.2,
      'cached' => 0.0,
      'cache_write' => 0.0,
      'total' => 0.3,
      'currency' => 'USD',
    ];
    $calculator = $this->createMock(CostCalculatorInterface::class);
    $calculator->expects($this->once())
      ->method('calculate')
      ->with('openai', 'gpt-4o', $this->callback(fn(array $usage) => $usage['input'] === 10))
      ->willReturn($cost);

    $usage = (new TokenUsageBuilder($calculator))
      ->fromTokenUsage(new TokenUsageDto(10, 2, 12), 'openai', 'gpt-4o');

    $this->assertSame($cost, $usage['cost']);
  }

  /**
   * Tests that a pricing error is logged and leaves the cost out.
   */
  public function testPricingErrorIsLoggedAndLeavesTheCostOut(): void {
    $calculator = $this->createMock(CostCalculatorInterface::class);
    $calculator->method('calculate')
      ->willThrowException(new \TypeError('Pricing failed'));

    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())
      ->method('error')
      ->with(
        $this->stringContains('Could not price the usage'),
        $this->callback(fn(array $context): bool => $context['@provider'] === 'openai'
          && $context['@model'] === 'gpt-4o'
          && $context['@message'] === 'Pricing failed'),
      );

    $usage = (new TokenUsageBuilder($calculator, $logger))
      ->fromTokenUsage(new TokenUsageDto(10, 2, 12), 'openai', 'gpt-4o');

    $this->assertSame(10, $usage['input']);
    $this->assertArrayNotHasKey('cost', $usage);
  }

  /**
   * Tests that a usage without input and output is not priced.
   */
  public function testUsageWithoutInputAndOutputIsNotPriced(): void {
    $calculator = $this->createMock(CostCalculatorInterface::class);
    $calculator->expects($this->never())->method('calculate');

    $usage = (new TokenUsageBuilder($calculator))
      ->fromTokenUsage(new TokenUsageDto(total: 7), 'openai', 'gpt-4o');

    $this->assertArrayNotHasKey('cost', $usage);
  }

}
