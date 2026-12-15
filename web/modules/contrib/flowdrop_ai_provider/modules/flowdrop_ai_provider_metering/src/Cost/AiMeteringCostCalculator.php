<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider_metering\Cost;

use Drupal\ai\Dto\TokenUsageDto;
use Drupal\ai_metering\Service\CostCalculatorInterface as AiMeteringCostCalculatorInterface;
use Drupal\flowdrop_ai_provider\Cost\CostCalculatorInterface;

/**
 * Prices the usage of an AI call with the AI Metering price list.
 *
 * Uses the public pricing API of AI Metering, so the cost matches the one AI
 * Metering logs for the call, cache-inclusive providers and cache writes
 * included. A model AI Metering has no price for gets no cost (NULL), so a
 * cost of 0 means the model is priced as free.
 */
final class AiMeteringCostCalculator implements CostCalculatorInterface {

  public function __construct(
    protected readonly AiMeteringCostCalculatorInterface $aiMeteringCostCalculator,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function calculate(string $provider_id, string $model_id, array $usage): ?array {
    if ($usage['input'] === NULL && $usage['output'] === NULL) {
      return NULL;
    }
    $cost = $this->aiMeteringCostCalculator->estimateCost($provider_id, $model_id, new TokenUsageDto(
      input: $usage['input'],
      output: $usage['output'],
      total: $usage['total'],
      reasoning: $usage['reasoning'],
      cached: $usage['cached'],
      cachedWrite: $usage['cache_write'],
    ));
    if ($cost['total'] === NULL) {
      return NULL;
    }
    return [
      'input' => (float) $cost['input'],
      'output' => (float) $cost['output'],
      'cached' => (float) $cost['cached'],
      'cache_write' => (float) $cost['cache_write'],
      'total' => (float) $cost['total'],
      'currency' => 'USD',
    ];
  }

}
