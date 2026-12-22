<?php

declare(strict_types=1);

namespace Drupal\ai\Plugin\Validation\Constraint;

/**
 * Distinguishes omitted constraint values from explicitly supplied NULL values.
 *
 * @internal
 */
enum ConstraintValue {

  case NotProvided;

}
