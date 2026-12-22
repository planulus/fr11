<?php

namespace Drupal\ai\OperationType\Decision\Value;

/**
 * The answer to a score question.
 *
 * The score is the probability-weighted level index (0 to level count - 1).
 * Confidence summarizes how concentrated the distribution is across levels.
 * The legend echoes the level descriptions from the question, which may be
 * strings or structured arrays; getLevelDescription() renders either as text.
 */
final class ScoreAnswer implements AnswerInterface {

  /**
   * The level descriptions keyed by level index.
   *
   * @var array
   */
  private array $legend = [];

  /**
   * The probability per level index.
   *
   * @var array
   */
  private array $probabilities = [];

  /**
   * Constructs a score answer.
   *
   * @param float $score
   *   The probability-weighted level.
   * @param array $legend
   *   Level index => description, a string or a structured array as sent in
   *   the question.
   * @param array $probabilities
   *   Level index => probability.
   * @param float $confidence
   *   The confidence between 0 and 1.
   * @param array $raw
   *   The raw decoded answer.
   * @param \Drupal\ai\OperationType\Decision\Value\AnswerPrecision|null $precision
   *   Adapter-declared rounding precision, or NULL for legacy tolerance.
   *
   * @throws \InvalidArgumentException
   *   When the legend, probabilities or score are invalid or inconsistent.
   */
  public function __construct(
    private readonly float $score,
    array $legend,
    array $probabilities,
    private readonly float $confidence,
    private readonly array $raw = [],
    private readonly ?AnswerPrecision $precision = NULL,
  ) {
    AnswerValidation::number($score);
    AnswerValidation::probability($confidence);
    foreach ($legend as $level => $description) {
      if (!is_int($level) || $level < 0 || (!is_string($description) && !is_array($description)) || $description === '' || $description === []) {
        throw new \InvalidArgumentException('Score legends require nonnegative integer levels and non-empty string or array descriptions.');
      }
      $this->legend[$level] = $description;
    }
    JsonValueValidation::validate($this->legend);
    ksort($this->legend);
    foreach ($probabilities as $level => $probability) {
      if (!is_int($level) || $level < 0) {
        throw new \InvalidArgumentException('Score probabilities require nonnegative integer level keys.');
      }
      $this->probabilities[$level] = AnswerValidation::probability($probability);
    }
    ksort($this->probabilities);
    $count = count($this->probabilities);
    if ($count < 2 || array_keys($this->probabilities) !== range(0, $count - 1) || array_keys($this->legend) !== array_keys($this->probabilities)) {
      throw new \InvalidArgumentException('A score requires matching contiguous levels in its legend and probabilities.');
    }
    if ($score < 0 || $score > $count - 1) {
      throw new \InvalidArgumentException('The score must be within its level range.');
    }
    AnswerValidation::distribution($this->probabilities, $precision);
    $expected = 0.0;
    foreach ($this->probabilities as $level => $probability) {
      $expected += $level * $probability;
    }
    if ($precision !== NULL) {
      $precision->validateScore($this->probabilities, $score);
    }
    elseif (abs($score - $expected) / ($count - 1) > AnswerValidation::TOLERANCE) {
      throw new \InvalidArgumentException(sprintf('The score must match the probability-weighted level within a tolerance of %s of the scale range.', AnswerValidation::TOLERANCE));
    }
  }

  /**
   * Creates a score answer from a decoded API answer.
   *
   * @param array $answer
   *   The decoded answer with "score", "legend", "probabilities" and
   *   "confidence".
   * @param \Drupal\ai\OperationType\Decision\Value\AnswerPrecision|null $precision
   *   Adapter-declared precision; never read from the answer array.
   *
   * @return self
   *   The answer.
   *
   * @throws \InvalidArgumentException
   *   When required values are missing.
   */
  public static function fromArray(array $answer, ?AnswerPrecision $precision = NULL): self {
    if (!isset($answer['score']) || (!is_int($answer['score']) && !is_float($answer['score']))) {
      throw new \InvalidArgumentException('A score answer requires a numeric "score" value.');
    }
    if (!isset($answer['probabilities']) || !is_array($answer['probabilities'])) {
      throw new \InvalidArgumentException('A score answer requires a "probabilities" map.');
    }
    $legend = isset($answer['legend']) && is_array($answer['legend']) ? $answer['legend'] : [];
    return new self(
      (float) $answer['score'],
      $legend,
      $answer['probabilities'],
      AnswerValidation::probability($answer['confidence'] ?? NULL),
      $answer,
      $precision,
    );
  }

  /**
   * Gets the precision needed when reconstructing this answer from its array.
   */
  public function getPrecision(): ?AnswerPrecision {
    return $this->precision;
  }

  /**
   * {@inheritdoc}
   */
  public function getType(): string {
    return QuestionInterface::TYPE_SCORE;
  }

  /**
   * Gets the probability-weighted level.
   *
   * @return float
   *   A value between 0 and the level count minus one.
   */
  public function getScore(): float {
    return $this->score;
  }

  /**
   * Alias of getScore().
   *
   * @return float
   *   The expected level.
   */
  public function getExpectedLevel(): float {
    return $this->score;
  }

  /**
   * Gets the level descriptions.
   *
   * @return array<int, string|array>
   *   Level index => description, sorted by level. Structured levels are
   *   arrays, exactly as they were sent in the question.
   */
  public function getLegend(): array {
    return $this->legend;
  }

  /**
   * Gets a level description as text.
   *
   * Structured levels come back as arrays; this returns their "what", "label"
   * or "description" entry when present, otherwise compact JSON.
   *
   * @param int $level
   *   The level index.
   *
   * @return string
   *   The description, or an empty string for an unknown level.
   */
  public function getLevelDescription(int $level): string {
    $description = $this->legend[$level] ?? '';
    if (is_string($description)) {
      return $description;
    }
    foreach (['what', 'label', 'description'] as $key) {
      if (isset($description[$key]) && is_string($description[$key]) && $description[$key] !== '') {
        return $description[$key];
      }
    }
    $encoded = json_encode($description, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return $encoded === FALSE ? '' : $encoded;
  }

  /**
   * Gets the probability per level.
   *
   * @return array
   *   Level index => probability, sorted by level.
   */
  public function getProbabilities(): array {
    return $this->probabilities;
  }

  /**
   * Gets the probability of one level.
   *
   * @param int $level
   *   The level index.
   *
   * @return float
   *   The probability, or 0.0 for an unknown level.
   */
  public function getProbability(int $level): float {
    return $this->probabilities[$level] ?? 0.0;
  }

  /**
   * Gets the confidence.
   *
   * @return float
   *   A value between 0 and 1.
   */
  public function getConfidence(): float {
    return $this->confidence;
  }

  /**
   * Whether the confidence reaches a threshold.
   *
   * @param float $threshold
   *   The inclusive threshold.
   *
   * @return bool
   *   TRUE when the confidence is at or above the threshold.
   */
  public function isConfident(float $threshold): bool {
    return $this->confidence >= $threshold;
  }

  /**
   * Gets the number of levels.
   *
   * @return int
   *   The level count.
   */
  public function getLevelCount(): int {
    return count($this->probabilities);
  }

  /**
   * Gets the level with the highest probability.
   *
   * On a tie the lowest level wins.
   *
   * @return int
   *   The level index.
   */
  public function getMostLikelyLevel(): int {
    $best_level = array_key_first($this->probabilities);
    $best_probability = -1.0;
    foreach ($this->probabilities as $level => $probability) {
      if ($probability > $best_probability) {
        $best_probability = $probability;
        $best_level = $level;
      }
    }
    return (int) $best_level;
  }

  /**
   * Gets the description of the most likely level as text.
   *
   * @return string
   *   The description, see getLevelDescription().
   */
  public function getMostLikelyLevelDescription(): string {
    return $this->getLevelDescription($this->getMostLikelyLevel());
  }

  /**
   * Gets the score rounded to the nearest level.
   *
   * @return int
   *   The level index.
   */
  public function getRoundedLevel(): int {
    return (int) round($this->score);
  }

  /**
   * Gets the score scaled to 0..1.
   *
   * @return float
   *   The score divided by the highest level index.
   */
  public function getNormalizedScore(): float {
    $count = $this->getLevelCount();
    return $count > 1 ? $this->score / ($count - 1) : 0.0;
  }

  /**
   * {@inheritdoc}
   */
  public function getRaw(): array {
    return $this->raw;
  }

  /**
   * {@inheritdoc}
   */
  public function toArray(): array {
    return [
      'type' => $this->getType(),
      'score' => $this->score,
      'legend' => $this->legend,
      'probabilities' => $this->probabilities,
      'confidence' => $this->confidence,
    ];
  }

}
