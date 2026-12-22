<?php

namespace Drupal\ai\OperationType\Decision\Value;

/**
 * The probability that a noul statement is true; it has no separate confidence.
 */
final class NoulAnswer implements AnswerInterface {

  /**
   * Constructs a noul answer.
   */
  public function __construct(
    private readonly float $probability,
    private readonly array $raw = [],
  ) {
    AnswerValidation::probability($probability);
  }

  /**
   * Parses a normalized answer without supplying missing values.
   */
  public static function fromArray(array $answer): self {
    return new self(AnswerValidation::probability($answer['noul'] ?? NULL), $answer);
  }

  /**
   * {@inheritdoc}
   */
  public function getType(): string {
    return QuestionInterface::TYPE_NOUL;
  }

  /**
   * Gets the probability that the statement is true.
   */
  public function getProbability(): float {
    return $this->probability;
  }

  /**
   * Whether the probability of true exceeds the threshold.
   *
   * The default 0.5 means more likely than not, so a tie at exactly 0.5 (an
   * undecided or unanswerable question) is not likely. Workflow policy remains
   * in calling code.
   */
  public function isLikely(float $threshold = 0.5): bool {
    return $this->probability > $threshold;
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
    return ['type' => $this->getType(), 'noul' => $this->probability];
  }

}
