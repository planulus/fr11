<?php

namespace Drupal\ai\Exception;

/**
 * A typed Decision answer was requested for a question the model refused.
 *
 * It extends the exception the typed getters throw for a type mismatch, so
 * existing catch blocks keep working.
 */
final class AiDecisionRefusedException extends \UnexpectedValueException implements AiExceptionInterface {

  /**
   * Constructs the exception for a refused question.
   */
  public function __construct(
    public readonly string $questionId,
    ?\Throwable $previous = NULL,
  ) {
    parent::__construct(sprintf('The model refused to answer Decision question "%s".', $questionId), 0, $previous);
  }

}
