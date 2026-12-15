<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Cost;

/**
 * Cost calculator that never returns a cost.
 */
final class NullCostCalculator implements CostCalculatorInterface {

  /**
   * {@inheritdoc}
   */
  public function calculate(string $provider_id, string $model_id, array $usage): ?array {
    return NULL;
  }

}
