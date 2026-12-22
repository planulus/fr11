<?php

namespace Drupal\ai\OperationType\Decision\Value;

/**
 * Shared behavior for question value objects.
 */
abstract class QuestionBase implements QuestionInterface {

  /**
   * Constructs a question.
   *
   * @param string|array $instructions
   *   The complete question, as a string or a structured array.
   *
   * @throws \InvalidArgumentException
   *   When the instructions are empty.
   */
  public function __construct(
    protected readonly string|array $instructions,
  ) {
    if ($instructions === '' || $instructions === []) {
      throw new \InvalidArgumentException('Question instructions must not be empty.');
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getInstructions(): string|array {
    return $this->instructions;
  }

  /**
   * {@inheritdoc}
   */
  public function toArray(): array {
    $array = [
      'type' => $this->getType(),
      'instructions' => $this->instructions,
    ];
    $criteria = $this->getCriteria();
    if ($criteria !== NULL) {
      $array['criteria'] = $criteria;
    }
    return $array;
  }

  /**
   * {@inheritdoc}
   */
  public function jsonSerialize(): array {
    return $this->toArray();
  }

}
