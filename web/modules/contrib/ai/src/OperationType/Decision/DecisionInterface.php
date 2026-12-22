<?php

namespace Drupal\ai\OperationType\Decision;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\Attribute\OperationType;
use Drupal\ai\OperationType\OperationTypeInterface;
use Drupal\ai\OperationType\Decision\Value\DecisionCapabilities;

/**
 * Interface for providers that answer typed questions over state.
 *
 * The interface name and the method name are load-bearing: the AI module's
 * ProviderProxy only wraps a method with events, tags and guardrails when this
 * type directly extends OperationTypeInterface and its short name minus
 * "Interface" equals the method name. The operation type id is the snake case
 * form of the method name: "decision".
 *
 * AI core provides this operation type; providers opt in by implementing it.
 */
#[OperationType(
  id: 'decision',
  label: new TranslatableMarkup('Decision'),
  description: new TranslatableMarkup('Typed judgments (noul true/false, choice, score) with provider-reported probabilities over application state.'),
)]
interface DecisionInterface extends OperationTypeInterface {

  /**
   * Declares supported request features and known limits for one model.
   *
   * Missing features are not supported; NULL limits are unknown, not unlimited.
   * This method must not perform inference or call filtered model discovery.
   *
   * @param string $model_id
   *   The model ID, including any supported alias.
   *
   * @return \Drupal\ai\OperationType\Decision\Value\DecisionCapabilities
   *   The model's capabilities.
   */
  public function getDecisionCapabilities(string $model_id): DecisionCapabilities;

  /**
   * Validates a request without mutating it or performing inference.
   *
   * Providers must call this before transport, including on direct calls and
   * bridges from other operations. Use DecisionRequestValidator for declared
   * features and counts, then check any provider-specific restrictions.
   *
   * @param \Drupal\ai\OperationType\Decision\DecisionInput $input
   *   The final request to validate.
   * @param string $model_id
   *   The selected model ID.
   *
   * @throws \Drupal\ai\Exception\AiMissingFeatureException
   *   When a required feature is not declared supported.
   * @throws \Drupal\ai\Exception\AiBadRequestException
   *   When a known limit is exceeded or the execution request is invalid.
   */
  public function validateDecisionInput(DecisionInput $input, string $model_id): void;

  /**
   * Asks typed questions about a state and returns typed answers.
   *
   * @param \Drupal\ai\OperationType\Decision\DecisionInput $input
   *   The typed input. Use the input factories for array or JSON definitions.
   * @param string $model_id
   *   The model id, for example "model-latest".
   * @param array $tags
   *   Tags to describe the request for logging and event subscribers.
   *
   * @return \Drupal\ai\OperationType\Decision\DecisionOutput
   *   The output holding a DecisionResponse with one answer per question id.
   */
  public function decision(DecisionInput $input, string $model_id, array $tags = []): DecisionOutput;

}
