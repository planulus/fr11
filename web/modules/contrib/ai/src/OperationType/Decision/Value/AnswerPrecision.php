<?php

declare(strict_types=1);

namespace Drupal\ai\OperationType\Decision\Value;

/**
 * Adapter-declared decimal rounding bounds; never inferred from wire data.
 *
 * Validation asks whether an underlying normalized distribution could produce
 * the reported values. It does not normalize or otherwise change those values.
 */
final class AnswerPrecision {

  /**
   * Floating-point comparison allowance, independent of transport precision.
   */
  private const EPSILON = 1e-12;

  /**
   * Constructs a precision declaration.
   *
   * @param int $probabilityDecimals
   *   Decimal places to which probabilities may be rounded, from 0 to 15.
   * @param int|null $scoreDecimals
   *   Decimal places for the score in level-index units, or NULL for an exact
   *   score.
   */
  public function __construct(
    public readonly int $probabilityDecimals,
    public readonly ?int $scoreDecimals = NULL,
  ) {
    foreach ([$probabilityDecimals, $scoreDecimals] as $decimals) {
      if ($decimals !== NULL && ($decimals < 0 || $decimals > 15)) {
        throw new \InvalidArgumentException('Answer precision must be between 0 and 15 decimal places.');
      }
    }
  }

  /**
   * Requires a possible normalized distribution within the rounding intervals.
   */
  public function validateDistribution(array $probabilities): void {
    $this->bounds($probabilities);
  }

  /**
   * Requires a feasible distribution in which the reported choice is a winner.
   */
  public function validateChoice(array $probabilities, string $choice): void {
    [$lower, $upper] = $this->bounds($probabilities);
    if (!array_key_exists($choice, $lower)) {
      throw new \InvalidArgumentException('The chosen option must occur in its distribution.');
    }
    // Use the largest feasible chosen probability. All other probabilities
    // must fit below it and still have enough capacity to complete the total.
    $winner = min($upper[$choice], 1.0 - array_sum($lower) + $lower[$choice]);
    $capacity = $winner;
    foreach ($lower as $key => $minimum) {
      if ((string) $key === $choice) {
        continue;
      }
      if ($minimum > $winner + self::EPSILON) {
        throw new \InvalidArgumentException('The chosen option cannot have the highest probability within the declared precision.');
      }
      $capacity += min($upper[$key], $winner);
    }
    if ($capacity < 1.0 - self::EPSILON) {
      throw new \InvalidArgumentException('The chosen option cannot win a normalized distribution within the declared precision.');
    }
  }

  /**
   * Requires the score to overlap the feasible range of probability means.
   */
  public function validateScore(array $probabilities, float $score): void {
    [$lower, $upper] = $this->bounds($probabilities);
    $minimum = $this->extremeMean($lower, $upper, FALSE);
    $maximum = $this->extremeMean($lower, $upper, TRUE);
    $error = $this->scoreDecimals === NULL ? 0.0 : 0.5 * 10 ** -$this->scoreDecimals;
    if ($score + $error < $minimum - self::EPSILON || $score - $error > $maximum + self::EPSILON) {
      throw new \InvalidArgumentException('The score cannot match a probability-weighted level within the declared precision.');
    }
  }

  /**
   * Gets clipped intervals and checks that their totals can contain one.
   *
   * @return array{0: array, 1: array}
   *   Lower and upper bounds preserving the option or level keys.
   */
  private function bounds(array $probabilities): array {
    $lower = $upper = [];
    $error = 0.5 * 10 ** -$this->probabilityDecimals;
    foreach ($probabilities as $key => $probability) {
      $probability = AnswerValidation::probability($probability);
      $lower[$key] = max(0.0, $probability - $error);
      $upper[$key] = min(1.0, $probability + $error);
    }
    // Even when extremely coarse rounding could explain it, an all-zero
    // distribution is uninformative and cannot support the normalized API.
    if ($probabilities === [] || array_sum($probabilities) <= 0) {
      throw new \InvalidArgumentException('Answer probabilities must have a positive total.');
    }
    if (array_sum($lower) > 1.0 + self::EPSILON || array_sum($upper) < 1.0 - self::EPSILON) {
      throw new \InvalidArgumentException('Answer probabilities cannot sum to one within the declared precision.');
    }
    return [$lower, $upper];
  }

  /**
   * Allocates remaining mass to low or high levels to bound the weighted mean.
   */
  private function extremeMean(array $lower, array $upper, bool $highest): float {
    $remaining = max(0.0, 1.0 - array_sum($lower));
    $mean = 0.0;
    $levels = array_keys($lower);
    sort($levels, SORT_NUMERIC);
    if ($highest) {
      $levels = array_reverse($levels);
    }
    foreach ($levels as $level) {
      $extra = min($remaining, $upper[$level] - $lower[$level]);
      $mean += $level * ($lower[$level] + $extra);
      $remaining = max(0.0, $remaining - $extra);
    }
    return $mean;
  }

}
