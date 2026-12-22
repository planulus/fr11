<?php

namespace Drupal\ai_automators\Rulehelpers;

use Drupal\ai\OperationType\Decision\Value\ChoiceQuestion;
use Drupal\ai\OperationType\Decision\Value\ScoreQuestion;
use Drupal\ai\OperationType\Decision\Value\NoulQuestion;

/**
 * Builds the same questions for configuration previews and execution.
 */
final class DecisionQuestionBuilder {

  /**
   * The initial score descriptions shown on a new rule.
   */
  public const DEFAULT_LEVELS = "Not urgent, no action needed this week.\nFollow up within the week.\nFollow up today.";

  /**
   * Builds questions for the target field's type and cardinality.
   *
   * @return \Drupal\ai\OperationType\Decision\Value\QuestionInterface[]
   *   Questions keyed by their stable response IDs.
   */
  public static function build(string $field_type, string $instructions, array $options = [], array $levels = [], int $cardinality = 1): array {
    if ($field_type === 'boolean') {
      return ['answer' => new NoulQuestion($instructions)];
    }
    if (in_array($field_type, ['integer', 'decimal', 'float'], TRUE)) {
      return ['score' => new ScoreQuestion($instructions, $levels)];
    }
    if (!in_array($field_type, ['list_string', 'list_integer'], TRUE)) {
      throw new \InvalidArgumentException('Unsupported Decision field type: ' . $field_type);
    }
    if ($cardinality === 1) {
      $criteria = [];
      foreach ($options as $key => $label) {
        $criteria[(string) $key] = (string) $label !== (string) $key ? (string) $label : NULL;
      }
      return ['choice' => new ChoiceQuestion($instructions, $criteria)];
    }
    $questions = [];
    foreach (array_values($options) as $index => $label) {
      $questions['option_' . $index] = new NoulQuestion(
        [
          'question' => $instructions,
          'option' => (string) $label,
          'focus' => 'Answer true only if this option applies to the content.',
        ],
        [
          'true' => 'This option applies to the content.',
          'false' => 'This option does not apply to the content.',
        ],
      );
    }
    return $questions;
  }

}
