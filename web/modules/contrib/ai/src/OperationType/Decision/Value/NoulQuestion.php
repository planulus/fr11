<?php

namespace Drupal\ai\OperationType\Decision\Value;

/**
 * A noul (true/false) question.
 *
 * The answer is the probability that the statement is true. "Noul" is the
 * SystemOne protocol name for this question type.
 */
final class NoulQuestion extends QuestionBase {

  /**
   * The optional criteria describing what counts as "true" and "false".
   *
   * @var array|null
   */
  private ?array $criteria;

  /**
   * Constructs a noul question.
   *
   * @param string|array $instructions
   *   The complete question.
   * @param array|null $criteria
   *   Optional criteria with exactly the keys "true" and "false". Each value
   *   is a string or a structured array clarifying that outcome.
   *
   * @throws \InvalidArgumentException
   *   When the instructions are empty or the criteria keys are wrong.
   */
  public function __construct(string|array $instructions, ?array $criteria = NULL) {
    parent::__construct($instructions);
    if ($criteria !== NULL) {
      $keys = array_map('strval', array_keys($criteria));
      sort($keys);
      if ($keys !== ['false', 'true']) {
        throw new \InvalidArgumentException('Noul criteria must contain exactly the keys "true" and "false".');
      }
      foreach ($criteria as $value) {
        if (!is_string($value) && !is_array($value)) {
          throw new \InvalidArgumentException('Noul criteria values must be strings or arrays.');
        }
      }
    }
    $this->criteria = $criteria;
  }

  /**
   * {@inheritdoc}
   */
  public function getType(): string {
    return self::TYPE_NOUL;
  }

  /**
   * {@inheritdoc}
   */
  public function getCriteria(): ?array {
    return $this->criteria;
  }

  /**
   * {@inheritdoc}
   */
  public function jsonSerialize(): array {
    $array = $this->toArray();
    if (isset($array['criteria'])) {
      $array['criteria'] = (object) $array['criteria'];
    }
    return $array;
  }

}
