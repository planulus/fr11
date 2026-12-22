<?php

namespace Drupal\ai\Exception;

use Drupal\ai\Entity\AiGuardrailModeEnum;

/**
 * A Decision was blocked without fabricating or rewriting an answer.
 */
final class AiDecisionBlockedException extends AiUnsafePromptException {

  /**
   * Constructs a blocking exception with the phase and recorded results.
   */
  public function __construct(
    string $message,
    public readonly AiGuardrailModeEnum $phase,
    public readonly array $results,
  ) {
    parent::__construct($message);
  }

}
