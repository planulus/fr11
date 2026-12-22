<?php

namespace Drupal\ai\OperationType\Decision\Value;

/**
 * Builds answer objects from decoded API answers.
 */
final class AnswerFactory {

  /**
   * Creates an answer from a decoded API answer.
   *
   * @param array $answer
   *   The decoded answer with a "type" key.
   * @param \Drupal\ai\OperationType\Decision\Value\AnswerPrecision|null $precision
   *   Explicit adapter precision for choice and score answers. Box answers
   *   have no distribution, so it does not apply to them.
   *
   * @return \Drupal\ai\OperationType\Decision\Value\AnswerInterface
   *   The answer.
   *
   * @throws \InvalidArgumentException
   *   When the type is unknown or the answer is invalid.
   */
  public static function fromArray(array $answer, ?AnswerPrecision $precision = NULL): AnswerInterface {
    $type = $answer['type'] ?? NULL;
    return match ($type) {
      QuestionInterface::TYPE_NOUL => NoulAnswer::fromArray($answer),
      QuestionInterface::TYPE_CHOICE => ChoiceAnswer::fromArray($answer, $precision),
      QuestionInterface::TYPE_SCORE => ScoreAnswer::fromArray($answer, $precision),
      QuestionInterface::TYPE_BOX => BoxAnswer::fromArray($answer),
      RefusalAnswer::TYPE => RefusalAnswer::fromArray($answer),
      default => throw new \InvalidArgumentException(sprintf('Unknown answer type "%s". Expected "noul", "choice", "score", "box" or "refusal".', is_scalar($type) ? (string) $type : gettype($type))),
    };
  }

}
