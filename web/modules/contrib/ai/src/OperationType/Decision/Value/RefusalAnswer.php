<?php

namespace Drupal\ai\OperationType\Decision\Value;

/**
 * A question the model declined to answer; it has no probabilities.
 *
 * Only models that declare AiModelCapability::DecisionRefusals may return it,
 * for any question type. A refusal is never a negative answer: it means the
 * question has no answer.
 */
final class RefusalAnswer implements AnswerInterface {

  /**
   * The answer type of a refusal.
   */
  public const TYPE = 'refusal';

  /**
   * Constructs a refusal.
   */
  public function __construct(
    private readonly array $raw = [],
  ) {}

  /**
   * Parses a normalized refusal, keeping any provider details as raw.
   */
  public static function fromArray(array $answer): self {
    return new self($answer);
  }

  /**
   * {@inheritdoc}
   */
  public function getType(): string {
    return self::TYPE;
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
    return ['type' => $this->getType()];
  }

}
