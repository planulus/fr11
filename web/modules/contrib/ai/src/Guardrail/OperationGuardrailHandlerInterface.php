<?php

declare(strict_types=1);

namespace Drupal\ai\Guardrail;

use Drupal\ai\Event\PostGenerateResponseEvent;
use Drupal\ai\Event\PreGenerateResponseEvent;

/**
 * Handles guardrail semantics for one operation.
 *
 * Tag services with ai.guardrail_operation_handler. Handlers run at priority
 * 10, after global sets attach and before ordinary response subscribers.
 * Operations without a handler are not guarded.
 *
 * @see \Drupal\ai\Guardrail\ChatGuardrailHandler
 */
interface OperationGuardrailHandlerInterface {

  /**
   * Gets the operation ID handled by this service.
   */
  public function getOperationType(): string;

  /**
   * Validates configured phases and applies pre-generation guardrails.
   */
  public function preGenerate(PreGenerateResponseEvent $event): void;

  /**
   * Applies post-generation guardrails to the operation's typed output.
   */
  public function postGenerate(PostGenerateResponseEvent $event): void;

}
