<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Cost;

/**
 * Prices the token usage of one AI call.
 *
 * The default implementation prices nothing. A module that knows model prices
 * replaces the flowdrop_ai_provider.cost_calculator service to add a cost to
 * the usage of the AI node outputs. A site has one calculator: a module that
 * replaces the service replaces any calculator set before it.
 *
 * @api
 */
interface CostCalculatorInterface {

  /**
   * Calculates the cost of one AI call.
   *
   * @param string $provider_id
   *   The AI provider plugin ID.
   * @param string $model_id
   *   The model ID.
   * @param array{input: ?int, output: ?int, total: ?int, reasoning: ?int, cached: ?int, cache_write: ?int} $usage
   *   The usage, with the keys input, output, total, reasoning, cached and
   *   cache_write. Every value is an integer or NULL.
   *
   * @return array{input: float, output: float, cached: float, cache_write: float, total: float, currency: string}|null
   *   The cost as an array with the keys input, output, cached, cache_write,
   *   total (floats) and currency (a string such as USD), or NULL when the
   *   cost is unknown. Whether a model without a price gives NULL or a cost
   *   of 0 depends on the implementation; see its documentation.
   */
  public function calculate(string $provider_id, string $model_id, array $usage): ?array;

}
