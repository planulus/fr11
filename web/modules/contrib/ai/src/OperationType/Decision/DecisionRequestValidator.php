<?php

declare(strict_types=1);

namespace Drupal\ai\OperationType\Decision;

use Drupal\ai\Enum\AiModelCapability;
use Drupal\ai\Exception\AiBadRequestException;
use Drupal\ai\Exception\AiMissingFeatureException;
use Drupal\ai\OperationType\GenericType\FileBaseInterface;
use Drupal\ai\OperationType\Decision\Value\DecisionCapabilities;
use Drupal\ai\OperationType\Decision\Value\QuestionInterface;

/**
 * Derives request requirements and checks declared features and count limits.
 */
final class DecisionRequestValidator {

  /**
   * Gets the capabilities needed by this actual request.
   *
   * @return \Drupal\ai\Enum\AiModelCapability[]
   *   Unique required capabilities, in request order.
   */
  public static function getRequiredCapabilities(DecisionInput $input): array {
    $required = [];
    foreach (self::requirements($input) as [$capability]) {
      $required[$capability->value] = $capability;
    }
    return array_values($required);
  }

  /**
   * Checks a final request without mutating it or performing inference.
   *
   * @throws \Drupal\ai\Exception\AiMissingFeatureException
   *   When a required feature is not declared supported.
   * @throws \Drupal\ai\Exception\AiBadRequestException
   *   When the request is empty, has a file that is not an image, has a box
   *   question without an image file, or falls outside a known count limit.
   */
  public static function validate(DecisionInput $input, DecisionCapabilities $capabilities, string $provider_id, string $model_id): void {
    $context = sprintf('Decision provider "%s", model "%s"', $provider_id, $model_id);
    try {
      $input->validate();
    }
    catch (\InvalidArgumentException $e) {
      throw new AiBadRequestException($context . ': ' . $e->getMessage(), 0, $e);
    }
    if (!$input->hasQuestions()) {
      throw new AiBadRequestException($context . ': at least one question is required.');
    }
    foreach ($input->getFiles() as $index => $file) {
      if (!self::isImage($file)) {
        throw new AiBadRequestException(sprintf('%s: Decision requests support image files only; file %d is %s.', $context, $index + 1, $file->getMimeType()));
      }
    }
    foreach (self::requirements($input) as [$capability, $question_id]) {
      if (!$capabilities->has($capability)) {
        throw new AiMissingFeatureException(sprintf('%s%s does not declare support for %s.', $context, $question_id === NULL ? '' : sprintf(', question "%s"', $question_id), $capability->value));
      }
    }
    self::checkCount(count($input->getQuestions()), $capabilities->maxQuestions, 'questions', $context);
    self::checkCount(count($input->getFiles()), $capabilities->maxFiles, 'files', $context);
    foreach ($input->getQuestions() as $id => $question) {
      $count = count($question->getCriteria() ?? []);
      $question_context = sprintf('%s, question "%s"', $context, $id);
      if ($question->getType() === QuestionInterface::TYPE_CHOICE) {
        self::checkMinimum($count, $capabilities->minChoiceOptions, 'choice options', $question_context);
        self::checkCount($count, $capabilities->maxChoiceOptions, 'choice options', $question_context);
      }
      elseif ($question->getType() === QuestionInterface::TYPE_SCORE) {
        self::checkCount($count, $capabilities->maxScoreLevels, 'score levels', $question_context);
      }
      elseif ($question->getType() === QuestionInterface::TYPE_BOX && $input->getFiles() === []) {
        throw new AiBadRequestException($question_context . ': a box question needs at least one image file to search.');
      }
    }
  }

  /**
   * Associates each requirement with its question, or NULL for shared state.
   *
   * @return \Generator
   *   Pairs of capability and question ID.
   */
  private static function requirements(DecisionInput $input): \Generator {
    if (is_array($input->getState())) {
      yield [AiModelCapability::DecisionStructuredState, NULL];
    }
    if (count($input->getQuestions()) > 1) {
      yield [AiModelCapability::DecisionMultipleQuestions, NULL];
    }
    foreach ($input->getFiles() as $file) {
      if (self::isImage($file)) {
        yield [AiModelCapability::DecisionImageFiles, NULL];
        break;
      }
    }
    foreach ($input->getQuestions() as $id => $question) {
      $type = $question->getType();
      $capability = match ($type) {
        QuestionInterface::TYPE_NOUL => AiModelCapability::DecisionNoul,
        QuestionInterface::TYPE_CHOICE => AiModelCapability::DecisionChoice,
        QuestionInterface::TYPE_SCORE => AiModelCapability::DecisionScore,
        QuestionInterface::TYPE_BOX => AiModelCapability::DecisionBox,
        default => throw new AiBadRequestException(sprintf('Unknown Decision question type "%s" for question "%s".', $type, $id)),
      };
      yield [$capability, (string) $id];
      if (is_array($question->getInstructions())) {
        yield [AiModelCapability::DecisionStructuredInstructions, (string) $id];
      }
      $criteria = $question->getCriteria();
      if ($type === QuestionInterface::TYPE_NOUL && $criteria !== NULL) {
        yield [AiModelCapability::DecisionNoulCriteria, (string) $id];
      }
      foreach ($criteria ?? [] as $description) {
        if ($type === QuestionInterface::TYPE_CHOICE && $description !== NULL) {
          yield [AiModelCapability::DecisionChoiceDescriptions, (string) $id];
        }
        if (is_array($description)) {
          $structured_capability = match ($type) {
            QuestionInterface::TYPE_NOUL => AiModelCapability::DecisionStructuredNoulCriteria,
            QuestionInterface::TYPE_CHOICE => AiModelCapability::DecisionStructuredChoiceDescriptions,
            QuestionInterface::TYPE_SCORE => AiModelCapability::DecisionStructuredScoreLevels,
          };
          yield [$structured_capability, (string) $id];
        }
      }
    }
  }

  /**
   * Whether a file is an image, judged by its MIME type.
   */
  private static function isImage(FileBaseInterface $file): bool {
    return str_starts_with(strtolower(trim($file->getMimeType())), 'image/');
  }

  /**
   * Rejects a known count shortfall. Unknown limits remain provider-owned.
   */
  private static function checkMinimum(int $count, ?int $minimum, string $unit, string $context): void {
    if ($minimum !== NULL && $count < $minimum) {
      throw new AiBadRequestException(sprintf('%s: supplied %d %s; the minimum is %d.', $context, $count, $unit, $minimum));
    }
  }

  /**
   * Rejects a known count overflow. Unknown limits remain provider-owned.
   */
  private static function checkCount(int $count, ?int $maximum, string $unit, string $context): void {
    if ($maximum !== NULL && $count > $maximum) {
      throw new AiBadRequestException(sprintf('%s: supplied %d %s; the maximum is %d.', $context, $count, $unit, $maximum));
    }
  }

}
