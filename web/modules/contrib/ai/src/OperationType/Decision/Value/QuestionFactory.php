<?php

namespace Drupal\ai\OperationType\Decision\Value;

/**
 * Builds question objects from plain array definitions.
 */
final class QuestionFactory {

  /**
   * Creates a question from an array with "type", "instructions", "criteria".
   *
   * @param array $definition
   *   The question definition, in the same shape the API accepts.
   *
   * @return \Drupal\ai\OperationType\Decision\Value\QuestionInterface
   *   The question.
   *
   * @throws \InvalidArgumentException
   *   When the type is unknown or the definition is invalid.
   */
  public static function fromArray(array $definition): QuestionInterface {
    $type = $definition['type'] ?? NULL;
    $instructions = $definition['instructions'] ?? '';
    if (!is_string($instructions) && !is_array($instructions)) {
      throw new \InvalidArgumentException('Question instructions must be a string or an array.');
    }
    $criteria = $definition['criteria'] ?? NULL;
    if ($criteria !== NULL && !is_array($criteria)) {
      throw new \InvalidArgumentException('Question criteria must be an array when provided.');
    }

    return match ($type) {
      QuestionInterface::TYPE_NOUL => new NoulQuestion($instructions, $criteria),
      QuestionInterface::TYPE_CHOICE => new ChoiceQuestion($instructions, $criteria ?? []),
      QuestionInterface::TYPE_SCORE => new ScoreQuestion($instructions, $criteria ?? []),
      QuestionInterface::TYPE_BOX => $criteria === NULL ? new BoxQuestion($instructions) : throw new \InvalidArgumentException('Box questions take no criteria.'),
      default => throw new \InvalidArgumentException(sprintf('Unknown question type "%s". Expected "noul", "choice", "score" or "box".', is_scalar($type) ? (string) $type : gettype($type))),
    };
  }

}
