<?php

declare(strict_types=1);

namespace Drupal\ai\OperationType\Decision\Value;

use Drupal\ai\Enum\AiModelCapability;

/**
 * Immutable model-specific request features and known count limits.
 */
final class DecisionCapabilities {

  /**
   * Explicitly supported capabilities, indexed by backing value.
   *
   * @var \Drupal\ai\Enum\AiModelCapability[]
   */
  private readonly array $capabilities;

  /**
   * Constructs a declaration. NULL limits mean unknown, not unlimited.
   *
   * @param \Drupal\ai\Enum\AiModelCapability[] $capabilities
   *   Supported Decision capabilities. Missing features are not supported.
   * @param int|null $maxChoiceOptions
   *   Known maximum options per choice question.
   * @param int|null $maxScoreLevels
   *   Known maximum levels per score question.
   * @param int|null $maxQuestions
   *   Known maximum questions per request.
   * @param int|null $maxFiles
   *   Known maximum files per request.
   * @param int|null $minChoiceOptions
   *   Known minimum options per choice question. NULL promises that a single
   *   option is accepted, which the contract suite exercises.
   */
  public function __construct(
    array $capabilities,
    public readonly ?int $maxChoiceOptions = NULL,
    public readonly ?int $maxScoreLevels = NULL,
    public readonly ?int $maxQuestions = NULL,
    public readonly ?int $maxFiles = NULL,
    public readonly ?int $minChoiceOptions = NULL,
  ) {
    $supported = [];
    foreach ($capabilities as $capability) {
      if (!$capability instanceof AiModelCapability || $capability->getBaseOperationType() !== 'decision') {
        throw new \InvalidArgumentException('Only Decision model capabilities may be declared.');
      }
      $supported[$capability->value] = $capability;
    }
    $this->capabilities = $supported;
    // Box questions need an image, so they do not count as the question type
    // every text-only request can use.
    if (!$this->has(AiModelCapability::DecisionNoul) && !$this->has(AiModelCapability::DecisionChoice) && !$this->has(AiModelCapability::DecisionScore)) {
      throw new \InvalidArgumentException('Declare at least one supported Decision question type.');
    }
    foreach ([
      [AiModelCapability::DecisionNoulCriteria, AiModelCapability::DecisionNoul],
      [AiModelCapability::DecisionStructuredNoulCriteria, AiModelCapability::DecisionNoulCriteria],
      [AiModelCapability::DecisionChoiceDescriptions, AiModelCapability::DecisionChoice],
      [AiModelCapability::DecisionStructuredChoiceDescriptions, AiModelCapability::DecisionChoiceDescriptions],
      [AiModelCapability::DecisionStructuredScoreLevels, AiModelCapability::DecisionScore],
      [AiModelCapability::DecisionBox, AiModelCapability::DecisionImageFiles],
    ] as [$feature, $required]) {
      if ($this->has($feature) && !$this->has($required)) {
        throw new \InvalidArgumentException(sprintf('%s requires %s.', $feature->value, $required->value));
      }
    }
    if ($maxChoiceOptions !== NULL && ($maxChoiceOptions < 1 || !$this->has(AiModelCapability::DecisionChoice))) {
      throw new \InvalidArgumentException('A choice limit requires choice support and at least one option.');
    }
    if ($minChoiceOptions !== NULL && ($minChoiceOptions < 1 || !$this->has(AiModelCapability::DecisionChoice))) {
      throw new \InvalidArgumentException('A choice minimum requires choice support and at least one option.');
    }
    if ($minChoiceOptions !== NULL && $maxChoiceOptions !== NULL && $minChoiceOptions > $maxChoiceOptions) {
      throw new \InvalidArgumentException('The choice minimum must not exceed the choice maximum.');
    }
    if ($maxScoreLevels !== NULL && ($maxScoreLevels < ScoreQuestion::MIN_LEVELS || !$this->has(AiModelCapability::DecisionScore))) {
      throw new \InvalidArgumentException('A score limit requires score support and at least two levels.');
    }
    if ($maxQuestions !== NULL && ($maxQuestions < 1 || ($maxQuestions > 1) !== $this->has(AiModelCapability::DecisionMultipleQuestions))) {
      throw new \InvalidArgumentException('The question limit must be positive and agree with multiple-question support.');
    }
    if ($maxFiles !== NULL && ($maxFiles < 1 || !$this->has(AiModelCapability::DecisionImageFiles))) {
      throw new \InvalidArgumentException('A file limit requires image file support and at least one file.');
    }
  }

  /**
   * Gets the explicitly supported model capabilities.
   *
   * @return \Drupal\ai\Enum\AiModelCapability[]
   *   The supported capabilities.
   */
  public function getCapabilities(): array {
    return array_values($this->capabilities);
  }

  /**
   * Checks one feature without inferring support from other features.
   */
  public function has(AiModelCapability $capability): bool {
    return isset($this->capabilities[$capability->value]);
  }

  /**
   * Checks all requested capabilities, rejecting unknown values.
   *
   * @param array $capabilities
   *   Requested capabilities, following AI's capability-array convention.
   *
   * @return bool
   *   Whether every requested capability is explicitly supported.
   */
  public function supports(array $capabilities): bool {
    foreach ($capabilities as $capability) {
      if (!$capability instanceof AiModelCapability || !$this->has($capability)) {
        return FALSE;
      }
    }
    return TRUE;
  }

}
