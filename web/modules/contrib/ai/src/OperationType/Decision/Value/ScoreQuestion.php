<?php

namespace Drupal\ai\OperationType\Decision\Value;

/**
 * A question answered with a position on an ordered scale.
 *
 * Levels are indexed from 0. The answer carries a probability-weighted score,
 * a probability per level, a legend and a confidence value.
 */
final class ScoreQuestion extends QuestionBase {

  /**
   * The minimum number of levels defining an ordered scale.
   */
  public const MIN_LEVELS = 2;

  /**
   * The ordered level descriptions.
   *
   * @var array
   */
  private array $criteria;

  /**
   * Constructs a score question.
   *
   * @param string|array $instructions
   *   The complete question.
   * @param array $criteria
   *   The ordered level descriptions, lowest first. Each entry is a string or
   *   a structured array describing a concrete situation.
   *
   * @throws \InvalidArgumentException
   *   When the instructions or levels are invalid.
   */
  public function __construct(string|array $instructions, array $criteria) {
    parent::__construct($instructions);
    $levels = array_values($criteria);
    $count = count($levels);
    if ($count < self::MIN_LEVELS) {
      throw new \InvalidArgumentException(sprintf('Score criteria must contain at least %d levels, %d given.', self::MIN_LEVELS, $count));
    }
    foreach ($levels as $index => $level) {
      if ((!is_string($level) && !is_array($level)) || $level === '' || $level === []) {
        throw new \InvalidArgumentException(sprintf('Score level %d must be a non-empty string or array.', $index));
      }
    }
    $this->criteria = $levels;
  }

  /**
   * {@inheritdoc}
   */
  public function getType(): string {
    return self::TYPE_SCORE;
  }

  /**
   * {@inheritdoc}
   */
  public function getCriteria(): array {
    return $this->criteria;
  }

  /**
   * Gets the number of levels.
   *
   * @return int
   *   The level count.
   */
  public function getLevelCount(): int {
    return count($this->criteria);
  }

}
