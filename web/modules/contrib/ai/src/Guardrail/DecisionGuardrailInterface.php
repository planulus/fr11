<?php

namespace Drupal\ai\Guardrail;

use Drupal\ai\Guardrail\Result\GuardrailResultInterface;
use Drupal\ai\OperationType\Decision\DecisionInput;
use Drupal\ai\OperationType\Decision\DecisionOutput;

/**
 * Opts an AI guardrail plugin into typed Decision allow/block processing.
 *
 * Declare supported phases through supportsOperation('decision', $phase).
 * Implementations must return PassResult or StopResult and must not mutate
 * input or output. Rewrites are unsupported and rejected by the runner.
 */
interface DecisionGuardrailInterface extends OperationAwareGuardrailInterface {

  /**
   * Checks a typed input.
   */
  public function processDecisionInput(DecisionInput $input): GuardrailResultInterface;

  /**
   * Checks a typed output.
   */
  public function processDecisionOutput(DecisionOutput $output): GuardrailResultInterface;

}
