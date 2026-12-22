<?php

declare(strict_types=1);

namespace Drupal\ai\Guardrail;

use Drupal\ai\Entity\AiGuardrailModeEnum;

/**
 * Declares which operations and phases a guardrail plugin can check.
 *
 * Operation guardrail handlers ask every configured plugin before contacting
 * the provider, so an unsupported check fails as a setup error instead of
 * passing silently. ChatGuardrailHandler does not consult this interface yet
 * and keeps running every configured plugin.
 *
 * @see \Drupal\ai\Guardrail\OperationGuardrailHandlerInterface
 */
interface OperationAwareGuardrailInterface extends AiGuardrailInterface {

  /**
   * Checks whether the plugin can check an operation in a phase.
   *
   * @param string $operation_type
   *   The operation type ID, e.g. "chat" or "decision".
   * @param \Drupal\ai\Entity\AiGuardrailModeEnum $phase
   *   The phase the plugin is configured for.
   *
   * @return bool
   *   TRUE if the plugin checks this operation in this phase.
   *
   * @throws \Drupal\ai\Exception\AiSetupFailureException
   *   When the operation and phase are supported, but the plugin's current
   *   configuration cannot be applied to them.
   */
  public function supportsOperation(string $operation_type, AiGuardrailModeEnum $phase): bool;

}
