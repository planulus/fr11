<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\CodeExample;

/**
 * Exports values as PHP literals for code examples.
 *
 * Strings are single-quoted with backslashes and quotes escaped, so any
 * input produces valid PHP. Arrays use the short syntax: lists of scalars
 * stay on one line when short, everything else gets one item per line.
 */
final class PhpExporter {

  /**
   * The longest one-line list.
   */
  private const INLINE_LIMIT = 80;

  /**
   * Exports a value as a PHP literal.
   *
   * @param mixed $value
   *   A string, number, boolean, NULL or array of those.
   * @param int $indent
   *   The indentation level of the line the value starts on.
   *
   * @return string
   *   The PHP literal.
   *
   * @throws \InvalidArgumentException
   *   When the value holds an object or a resource.
   */
  public static function export(mixed $value, int $indent = 0): string {
    return match (TRUE) {
      $value === NULL => 'NULL',
      is_bool($value) => $value ? 'TRUE' : 'FALSE',
      // The digits of PHP_INT_MIN read back as a float, so use the constant.
      is_int($value) => $value === PHP_INT_MIN ? 'PHP_INT_MIN' : (string) $value,
      is_float($value) => self::exportFloat($value),
      is_string($value) => self::exportString($value),
      is_array($value) => self::exportArray($value, $indent),
      default => throw new \InvalidArgumentException(sprintf('Cannot export a value of type %s.', get_debug_type($value))),
    };
  }

  /**
   * Exports a string as a single-quoted literal.
   */
  private static function exportString(string $value): string {
    return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
  }

  /**
   * Exports a float so it reads back as a float.
   */
  private static function exportFloat(float $value): string {
    if (is_nan($value) || is_infinite($value)) {
      throw new \InvalidArgumentException('Cannot export NAN or INF.');
    }
    // The shortest digits that read back as the same float, whatever the
    // site's serialize_precision is: with 14, 0.1 + 0.2 would read 0.3.
    $precision = ini_get('serialize_precision');
    ini_set('serialize_precision', '-1');
    try {
      $export = var_export($value, TRUE);
    }
    finally {
      ini_set('serialize_precision', (string) $precision);
    }
    return str_contains($export, '.') || str_contains($export, 'E') ? $export : $export . '.0';
  }

  /**
   * Exports an array with the short syntax.
   */
  private static function exportArray(array $value, int $indent): string {
    if ($value === []) {
      return '[]';
    }
    $is_list = array_is_list($value);
    $scalars = !array_filter($value, 'is_array');
    if ($is_list && $scalars) {
      $inline = '[' . implode(', ', array_map(fn ($item) => self::export($item), $value)) . ']';
      if (strlen($inline) <= self::INLINE_LIMIT && !str_contains($inline, "\n")) {
        return $inline;
      }
    }
    $pad = str_repeat('  ', $indent + 1);
    $lines = [];
    foreach ($value as $key => $item) {
      $prefix = $is_list ? '' : self::export($key) . ' => ';
      $lines[] = $pad . $prefix . self::export($item, $indent + 1) . ',';
    }
    return "[\n" . implode("\n", $lines) . "\n" . str_repeat('  ', $indent) . ']';
  }

}
