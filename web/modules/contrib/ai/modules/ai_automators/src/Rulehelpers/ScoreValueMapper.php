<?php

namespace Drupal\ai_automators\Rulehelpers;

use Drupal\ai\OperationType\Decision\Value\ScoreAnswer;

/**
 * Maps a score answer onto a numeric field value.
 *
 * Kept free of Drupal dependencies so the mapping is unit-testable.
 */
final class ScoreValueMapper {

  /**
   * Use the probability-weighted average of the level values.
   */
  public const MODE_EXPECTED = 'expected';

  /**
   * Use the value of the single most likely level.
   */
  public const MODE_MOST_LIKELY = 'most_likely';

  /**
   * Maps an answer to a value.
   *
   * @param \Drupal\ai\OperationType\Decision\Value\ScoreAnswer $answer
   *   The score answer.
   * @param array $level_values
   *   One numeric value per level, lowest level first. When the count does
   *   not match the answer's level count, the level indices are used.
   * @param string $mode
   *   One of the MODE_* constants.
   *
   * @return float
   *   The mapped value.
   */
  public static function map(ScoreAnswer $answer, array $level_values, string $mode = self::MODE_EXPECTED): float {
    $level_values = array_values(array_map('floatval', $level_values));
    $count = $answer->getLevelCount();
    if (count($level_values) !== $count) {
      $level_values = array_map('floatval', range(0, max(0, $count - 1)));
    }
    if ($mode === self::MODE_MOST_LIKELY) {
      return $level_values[$answer->getMostLikelyLevel()] ?? 0.0;
    }
    $sum = 0.0;
    foreach ($answer->getProbabilities() as $level => $probability) {
      $sum += $probability * ($level_values[$level] ?? (float) $level);
    }
    return $sum;
  }

  /**
   * Parses one non-empty trimmed line per entry.
   *
   * @param string $raw
   *   The textarea value.
   *
   * @return string[]
   *   The lines.
   */
  public static function parseLines(string $raw): array {
    $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];
    return array_values(array_filter(array_map('trim', $lines), static fn (string $line) => $line !== ''));
  }

  /**
   * Parses numeric lines, ignoring non-numeric ones.
   *
   * @param string $raw
   *   The textarea value.
   *
   * @return float[]
   *   The values.
   */
  public static function parseNumericLines(string $raw): array {
    return array_values(array_map('floatval', array_filter(self::parseLines($raw), 'is_numeric')));
  }

}
