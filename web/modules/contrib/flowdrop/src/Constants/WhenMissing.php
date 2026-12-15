<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Constants;

/**
 * The values of a parameter's `when_missing` flag (spec CFG-20).
 *
 * The flag sits beside `required` in a node type's parameter configuration
 * and says what it means when a required parameter resolves to nothing: the
 * node fails (FAIL, CFG-9) or the node is skipped as an untaken branch is
 * (SKIP, CFG-21). A node type that records no value gets FAIL, so every node
 * type behaves as it did before the flag existed. The strings are stored in
 * node type config, so they are a stored contract.
 *
 * @api
 */
final class WhenMissing {

  public const KEY = 'when_missing';
  public const FAIL = 'fail';
  public const SKIP = 'skip';

  private function __construct() {}

  /**
   * The effective flag of one parameter's stored configuration.
   *
   * @param array<mixed> $parameterConfig
   *   One entry of a node type's `parameters` map.
   *
   * @return string
   *   SKIP only when the parameter is required and its flag says skip; FAIL
   *   otherwise, including for an unrecorded or unrecognised value. The flag
   *   has no effect on a parameter that is not required (CFG-20).
   */
  public static function of(array $parameterConfig): string {
    $required = (bool) ($parameterConfig['required'] ?? FALSE);
    return $required && ($parameterConfig[self::KEY] ?? NULL) === self::SKIP ? self::SKIP : self::FAIL;
  }

}
