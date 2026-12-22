<?php

namespace Drupal\ai\OperationType\Decision\Value;

/**
 * Validates normalized numbers and answer/question correspondence.
 */
final class AnswerValidation {

  /**
   * Absolute tolerance for probability totals and normalized answer agreement.
   *
   * Providers may round probabilities and scores for transport, for example to
   * two decimal places, so a reported score can differ from the mean of the
   * rounded probabilities. The tolerance accepts that rounding while still
   * rejecting distributions that do not sum to one, a chosen option that is
   * not the most likely, and scores on another scale. Values are never
   * repaired.
   */
  public const TOLERANCE = 0.02;

  /**
   * Returns a finite JSON number without string or boolean coercion.
   */
  public static function number(mixed $value): float {
    if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)) {
      throw new \InvalidArgumentException('An answer value must be a finite number.');
    }
    return (float) $value;
  }

  /**
   * Returns a probability in the inclusive range zero to one.
   */
  public static function probability(mixed $value): float {
    $value = self::number($value);
    if ($value < 0 || $value > 1) {
      throw new \InvalidArgumentException('A probability or confidence must be between 0 and 1.');
    }
    return $value;
  }

  /**
   * Checks the total of an already validated probability distribution.
   */
  public static function distribution(array $probabilities, ?AnswerPrecision $precision = NULL): void {
    if ($precision !== NULL) {
      $precision->validateDistribution($probabilities);
      return;
    }
    if (abs(array_sum($probabilities) - 1.0) > self::TOLERANCE) {
      throw new \InvalidArgumentException(sprintf('Answer probabilities must sum to 1 within a tolerance of %s.', self::TOLERANCE));
    }
  }

  /**
   * Checks that an answer covers exactly the requested choices or levels.
   *
   * @param \Drupal\ai\OperationType\Decision\Value\AnswerInterface $answer
   *   The answer.
   * @param \Drupal\ai\OperationType\Decision\Value\QuestionInterface $question
   *   The question it answers.
   * @param bool $allow_refusal
   *   Whether a refusal is valid for any question type. Pass whether the model
   *   declares AiModelCapability::DecisionRefusals.
   */
  public static function forQuestion(AnswerInterface $answer, QuestionInterface $question, bool $allow_refusal = FALSE): void {
    if ($answer instanceof RefusalAnswer) {
      if (!$allow_refusal) {
        throw new \InvalidArgumentException('The model refused the question but does not declare Decision refusals.');
      }
      return;
    }
    if ($answer->getType() !== $question->getType()) {
      throw new \InvalidArgumentException('The answer type does not match its question.');
    }
    if ($question instanceof ChoiceQuestion && $answer instanceof ChoiceAnswer) {
      $keys = $question->getOptionKeys();
      $actual = array_map('strval', array_keys($answer->getProbabilities()));
      sort($keys, SORT_STRING);
      sort($actual, SORT_STRING);
      if ($keys !== $actual || !in_array($answer->getChoice(), $keys, TRUE)) {
        throw new \InvalidArgumentException('The choice answer must cover exactly the requested options.');
      }
    }
    if ($question instanceof ScoreQuestion && $answer instanceof ScoreAnswer) {
      $keys = range(0, $question->getLevelCount() - 1);
      if (array_keys($answer->getProbabilities()) !== $keys || array_keys($answer->getLegend()) !== $keys) {
        throw new \InvalidArgumentException('The score answer must cover exactly the requested levels.');
      }
      if (self::canonicalJson($answer->getLegend()) !== self::canonicalJson($question->getCriteria())) {
        throw new \InvalidArgumentException('The score legend must preserve the requested level descriptions.');
      }
    }
  }

  /**
   * Compares JSON content without treating object key order as a difference.
   *
   * JSON numbers 1 and 1.0 are equivalent; strings and booleans are not.
   * List order and all nested descriptions remain significant.
   */
  private static function canonicalJson(array $value): string {
    JsonValueValidation::validate($value);
    $normalize = static function (array $items) use (&$normalize): array {
      foreach ($items as &$item) {
        if (is_array($item)) {
          $item = $normalize($item);
        }
      }
      unset($item);
      if (!array_is_list($items)) {
        ksort($items, SORT_STRING);
      }
      return $items;
    };
    return json_encode($normalize($value), JSON_THROW_ON_ERROR);
  }

}
