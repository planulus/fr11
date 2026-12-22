<?php

namespace Drupal\ai\OperationType\Decision\Value;

/**
 * A typed answer returned by a Decision model.
 *
 * AI core defines the answer types. Providers construct NoulAnswer,
 * ChoiceAnswer, ScoreAnswer, BoxAnswer and RefusalAnswer (directly or through
 * AnswerFactory) and must not implement this interface themselves, because
 * methods may be added in minor releases.
 */
interface AnswerInterface {

  /**
   * Gets the answer type.
   *
   * @return string
   *   One of the QuestionInterface::TYPE_* constants, or RefusalAnswer::TYPE
   *   when the model declined the question.
   */
  public function getType(): string;

  /**
   * Gets the untouched decoded answer as returned by the API.
   *
   * @return array
   *   The raw answer.
   */
  public function getRaw(): array;

  /**
   * Returns the answer as a plain PHP array.
   *
   * @return array
   *   The normalized answer values.
   */
  public function toArray(): array;

}
