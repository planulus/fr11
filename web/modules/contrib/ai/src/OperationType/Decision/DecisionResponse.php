<?php

namespace Drupal\ai\OperationType\Decision;

use Drupal\ai\Dto\TokenUsageDto;
use Drupal\ai\Exception\AiDecisionRefusedException;
use Drupal\ai\OperationType\Decision\Value\AnswerInterface;
use Drupal\ai\OperationType\Decision\Value\BoxAnswer;
use Drupal\ai\OperationType\Decision\Value\ChoiceAnswer;
use Drupal\ai\OperationType\Decision\Value\NoulAnswer;
use Drupal\ai\OperationType\Decision\Value\RefusalAnswer;
use Drupal\ai\OperationType\Decision\Value\ScoreAnswer;

/**
 * The normalized result of a decision request.
 *
 * Holds one typed answer per question id, the model identifier reported by the
 * provider and token usage.
 */
class DecisionResponse {

  /**
   * The answers keyed by question id.
   *
   * @var \Drupal\ai\OperationType\Decision\Value\AnswerInterface[]
   */
  private array $answers = [];

  /**
   * Constructs a decision response.
   *
   * @param array $answers
   *   The answers keyed by question id.
   * @param string $model
   *   The model that produced the answers.
   * @param \Drupal\ai\Dto\TokenUsageDto|null $usage
   *   The token usage, if known.
   *
   * @throws \InvalidArgumentException
   *   When an answer is not an AnswerInterface.
   */
  public function __construct(
    array $answers,
    private readonly string $model = '',
    private readonly ?TokenUsageDto $usage = NULL,
  ) {
    foreach ($answers as $id => $answer) {
      if (!$answer instanceof AnswerInterface) {
        throw new \InvalidArgumentException(sprintf('The answer for question "%s" must implement AnswerInterface.', $id));
      }
      $this->answers[(string) $id] = $answer;
    }
  }

  /**
   * Gets all answers keyed by question id.
   *
   * @return \Drupal\ai\OperationType\Decision\Value\AnswerInterface[]
   *   The answers.
   */
  public function getAnswers(): array {
    return $this->answers;
  }

  /**
   * Whether an answer exists for a question id.
   *
   * @param string $id
   *   The question id.
   *
   * @return bool
   *   TRUE when the answer exists.
   */
  public function hasAnswer(string $id): bool {
    return isset($this->answers[$id]);
  }

  /**
   * Gets an answer by question id.
   *
   * @param string $id
   *   The question id.
   *
   * @return \Drupal\ai\OperationType\Decision\Value\AnswerInterface|null
   *   The answer, or NULL when there is none.
   */
  public function getAnswer(string $id): ?AnswerInterface {
    return $this->answers[$id] ?? NULL;
  }

  /**
   * Whether the model refused a question.
   *
   * Only models that declare AiModelCapability::DecisionRefusals refuse. A
   * refused question has no answer; it is never a negative answer.
   *
   * @param string $id
   *   The question id.
   *
   * @return bool
   *   TRUE when the answer is a refusal; FALSE otherwise, also for unknown ids.
   */
  public function isRefused(string $id): bool {
    return ($this->answers[$id] ?? NULL) instanceof RefusalAnswer;
  }

  /**
   * Gets the ids of the refused questions.
   *
   * @return string[]
   *   The question ids, in answer order.
   */
  public function getRefusals(): array {
    return array_map('strval', array_keys(array_filter($this->answers, static fn (AnswerInterface $answer): bool => $answer instanceof RefusalAnswer)));
  }

  /**
   * Gets a noul (true/false) answer by question id.
   *
   * @param string $id
   *   The question id.
   *
   * @return \Drupal\ai\OperationType\Decision\Value\NoulAnswer
   *   The answer.
   *
   * @throws \Drupal\ai\Exception\AiDecisionRefusedException
   *   When the model refused the question.
   * @throws \UnexpectedValueException
   *   When the answer is missing or of another type.
   */
  public function getNoul(string $id): NoulAnswer {
    $answer = $this->requireAnsweredQuestion($id);
    if (!$answer instanceof NoulAnswer) {
      throw new \UnexpectedValueException(sprintf('Answer "%s" is a %s answer, not a noul answer.', $id, $answer->getType()));
    }
    return $answer;
  }

  /**
   * Gets a choice answer by question id.
   *
   * @param string $id
   *   The question id.
   *
   * @return \Drupal\ai\OperationType\Decision\Value\ChoiceAnswer
   *   The answer.
   *
   * @throws \Drupal\ai\Exception\AiDecisionRefusedException
   *   When the model refused the question.
   * @throws \UnexpectedValueException
   *   When the answer is missing or of another type.
   */
  public function getChoice(string $id): ChoiceAnswer {
    $answer = $this->requireAnsweredQuestion($id);
    if (!$answer instanceof ChoiceAnswer) {
      throw new \UnexpectedValueException(sprintf('Answer "%s" is a %s answer, not a choice answer.', $id, $answer->getType()));
    }
    return $answer;
  }

  /**
   * Gets a score answer by question id.
   *
   * @param string $id
   *   The question id.
   *
   * @return \Drupal\ai\OperationType\Decision\Value\ScoreAnswer
   *   The answer.
   *
   * @throws \Drupal\ai\Exception\AiDecisionRefusedException
   *   When the model refused the question.
   * @throws \UnexpectedValueException
   *   When the answer is missing or of another type.
   */
  public function getScore(string $id): ScoreAnswer {
    $answer = $this->requireAnsweredQuestion($id);
    if (!$answer instanceof ScoreAnswer) {
      throw new \UnexpectedValueException(sprintf('Answer "%s" is a %s answer, not a score answer.', $id, $answer->getType()));
    }
    return $answer;
  }

  /**
   * Gets a box answer by question id.
   *
   * @param string $id
   *   The question id.
   *
   * @return \Drupal\ai\OperationType\Decision\Value\BoxAnswer
   *   The answer.
   *
   * @throws \Drupal\ai\Exception\AiDecisionRefusedException
   *   When the model refused the question.
   * @throws \UnexpectedValueException
   *   When the answer is missing or of another type.
   */
  public function getBox(string $id): BoxAnswer {
    $answer = $this->requireAnsweredQuestion($id);
    if (!$answer instanceof BoxAnswer) {
      throw new \UnexpectedValueException(sprintf('Answer "%s" is a %s answer, not a box answer.', $id, $answer->getType()));
    }
    return $answer;
  }

  /**
   * Gets the model that produced the answers.
   *
   * @return string
   *   The model id, for example "model-v1".
   */
  public function getModel(): string {
    return $this->model;
  }

  /**
   * Gets the token usage.
   *
   * @return \Drupal\ai\Dto\TokenUsageDto
   *   The usage; all counts are NULL when unknown.
   */
  public function getUsage(): TokenUsageDto {
    return $this->usage ?? new TokenUsageDto();
  }

  /**
   * Returns the response as a plain PHP array.
   *
   * @return array
   *   The model, usage and answers.
   */
  public function toArray(): array {
    $usage = $this->getUsage();
    return [
      'model' => $this->model,
      'usage' => [
        'input' => $usage->input,
        'output' => $usage->output,
        'total' => $usage->total,
      ],
      'answers' => array_map(static fn (AnswerInterface $answer) => $answer->toArray(), $this->answers),
    ];
  }

  /**
   * Gets an answer or throws.
   *
   * @param string $id
   *   The question id.
   *
   * @return \Drupal\ai\OperationType\Decision\Value\AnswerInterface
   *   The answer.
   *
   * @throws \UnexpectedValueException
   *   When there is no answer for the id.
   */
  private function requireAnswer(string $id): AnswerInterface {
    if (!isset($this->answers[$id])) {
      throw new \UnexpectedValueException(sprintf('There is no answer with id "%s" in the decision response.', $id));
    }
    return $this->answers[$id];
  }

  /**
   * Gets an answer the model did not refuse, or throws.
   *
   * @param string $id
   *   The question id.
   *
   * @return \Drupal\ai\OperationType\Decision\Value\AnswerInterface
   *   The answer.
   *
   * @throws \Drupal\ai\Exception\AiDecisionRefusedException
   *   When the model refused the question.
   * @throws \UnexpectedValueException
   *   When there is no answer for the id.
   */
  private function requireAnsweredQuestion(string $id): AnswerInterface {
    $answer = $this->requireAnswer($id);
    if ($answer instanceof RefusalAnswer) {
      throw new AiDecisionRefusedException($id);
    }
    return $answer;
  }

}
