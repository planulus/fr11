<?php

namespace Drupal\ai\Utility;

/**
 * Utility class for provider configuration constraint options.
 */
class ConstraintOptionsUtility {

  /**
   * Normalizes provider configuration constraint options.
   *
   * Providers can define 'constraints.options' in two formats:
   * - A list, where each value is both the stored value and the label, for
   *   example ['alloy', 'ash'].
   * - An associative array, where the keys are the stored values and the
   *   values are the labels, for example ['edmund_32' => 'Edmund'].
   *
   * @param array $options
   *   The constraint options as defined by the provider.
   *
   * @return array
   *   The options keyed by stored value, with the label as value.
   */
  public static function normalizeConstraintOptions(array $options): array {
    if (array_is_list($options)) {
      return array_combine($options, $options);
    }
    return $options;
  }

  /**
   * Gets the allowed stored values from provider constraint options.
   *
   * @param array $options
   *   The constraint options as defined by the provider.
   * @param string|null $type
   *   The configuration type, used to cast keyed option values. PHP casts
   *   numeric string array keys to integers, so these are cast back to string
   *   for string configuration.
   *
   * @return array
   *   The list of allowed stored values.
   */
  public static function getAllowedValues(array $options, ?string $type = NULL): array {
    if (array_is_list($options)) {
      return $options;
    }
    $allowed_values = array_keys($options);
    if ($type === NULL || $type === '' || $type === 'string') {
      $allowed_values = array_map('strval', $allowed_values);
    }
    return $allowed_values;
  }

}
