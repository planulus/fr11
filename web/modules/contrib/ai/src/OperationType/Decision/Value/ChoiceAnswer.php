<?php

namespace Drupal\ai\OperationType\Decision\Value;

/**
 * The answer to a choice question.
 *
 * Confidence summarizes how concentrated the probability distribution is; it
 * is not a statement about overall correctness. Several acceptable options
 * can legitimately share probability.
 */
final class ChoiceAnswer implements AnswerInterface {

  /**
   * The probability per option key.
   *
   * @var array
   */
  private array $probabilities = [];

  /**
   * Constructs a choice answer.
   *
   * @param string $choice
   *   The option key with the highest probability.
   * @param array $probabilities
   *   The probability per option key.
   * @param float $confidence
   *   The confidence between 0 and 1.
   * @param array $raw
   *   The raw decoded answer.
   * @param \Drupal\ai\OperationType\Decision\Value\AnswerPrecision|null $precision
   *   Adapter-declared rounding precision, or NULL for legacy tolerance.
   */
  public function __construct(
    private readonly string $choice,
    array $probabilities,
    private readonly float $confidence,
    private readonly array $raw = [],
    private readonly ?AnswerPrecision $precision = NULL,
  ) {
    AnswerValidation::probability($confidence);
    if ($probabilities === [] || !array_key_exists($choice, $probabilities)) {
      throw new \InvalidArgumentException('A choice must occur in its non-empty probability distribution.');
    }
    foreach ($probabilities as $key => $probability) {
      $this->probabilities[(string) $key] = AnswerValidation::probability($probability);
    }
    AnswerValidation::distribution($this->probabilities, $precision);
    if ($precision !== NULL) {
      $precision->validateChoice($this->probabilities, $choice);
    }
    elseif (max($this->probabilities) - $this->probabilities[$choice] > AnswerValidation::TOLERANCE) {
      throw new \InvalidArgumentException(sprintf('The chosen option must have the highest probability, allowing ties within a tolerance of %s.', AnswerValidation::TOLERANCE));
    }
  }

  /**
   * Creates a choice answer from a decoded API answer.
   *
   * @param array $answer
   *   The decoded answer with "choice", "probabilities" and "confidence".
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
    if (!isset($answer['choice']) || !is_string($answer['choice'])) {
      throw new \InvalidArgumentException('A choice answer requires a "choice" value.');
    }
    if (!isset($answer['probabilities']) || !is_array($answer['probabilities'])) {
      throw new \InvalidArgumentException('A choice answer requires a "probabilities" map.');
    }
    return new self(
      (string) $answer['choice'],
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
    return QuestionInterface::TYPE_CHOICE;
  }

  /**
   * Gets the option key with the highest probability.
   *
   * @return string
   *   The chosen option key.
   */
  public function getChoice(): string {
    return $this->choice;
  }

  /**
   * Gets the probability per option key, in API order.
   *
   * Note that PHP converts numeric-string keys to integers; use
   * getProbability() for lookups.
   *
   * @return array
   *   Option key => probability.
   */
  public function getProbabilities(): array {
    return $this->probabilities;
  }

  /**
   * Gets the probabilities sorted from most to least likely.
   *
   * @return array
   *   Option key => probability.
   */
  public function getProbabilitiesSorted(): array {
    $sorted = $this->probabilities;
    arsort($sorted, SORT_NUMERIC);
    return $sorted;
  }

  /**
   * Gets the probability of one option.
   *
   * @param string $key
   *   The option key.
   *
   * @return float
   *   The probability, or 0.0 when the option is not in the distribution.
   */
  public function getProbability(string $key): float {
    return $this->probabilities[$key] ?? 0.0;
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
      'choice' => $this->choice,
      'probabilities' => $this->probabilities,
      'confidence' => $this->confidence,
    ];
  }

}
