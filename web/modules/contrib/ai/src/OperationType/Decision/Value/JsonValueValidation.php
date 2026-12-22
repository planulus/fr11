<?php

declare(strict_types=1);

namespace Drupal\ai\OperationType\Decision\Value;

/**
 * Restricts Decision content to arrays, JSON scalars and NULL.
 */
final class JsonValueValidation {

  /**
   * Rejects values whose JSON representation cannot be inspected as plain data.
   *
   * Objects, including JsonSerializable implementations, are rejected before
   * encoding so serialization cannot introduce content hidden from guardrails.
   *
   * @throws \InvalidArgumentException
   *   When content has unsupported values, invalid JSON or excessive depth.
   */
  public static function validate(mixed $value): void {
    self::validateTypes($value, 0);
    try {
      json_encode($value, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $e) {
      throw new \InvalidArgumentException('Decision content must be valid JSON: ' . $e->getMessage(), 0, $e);
    }
  }

  /**
   * Checks types with a depth bound that also terminates recursive arrays.
   */
  private static function validateTypes(mixed $value, int $depth): void {
    if ($depth > 512) {
      throw new \InvalidArgumentException('Decision content exceeds the maximum JSON depth of 512.');
    }
    if (is_array($value)) {
      foreach ($value as $item) {
        self::validateTypes($item, $depth + 1);
      }
    }
    elseif ($value !== NULL && !is_scalar($value)) {
      throw new \InvalidArgumentException('Decision content must contain only arrays, JSON scalars and NULL; objects and resources are unsupported.');
    }
  }

}
