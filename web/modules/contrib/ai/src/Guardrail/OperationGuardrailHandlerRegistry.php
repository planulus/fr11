<?php

declare(strict_types=1);

namespace Drupal\ai\Guardrail;

/**
 * Collects optional operation handlers without depending on their modules.
 */
final class OperationGuardrailHandlerRegistry {

  /**
   * Handlers keyed by operation ID.
   *
   * @var \Drupal\ai\Guardrail\OperationGuardrailHandlerInterface[]
   */
  private array $handlers = [];

  /**
   * Adds a tagged handler, rejecting ambiguous operation ownership.
   */
  public function addHandler(OperationGuardrailHandlerInterface $handler): void {
    $id = $handler->getOperationType();
    if ($id === '' || isset($this->handlers[$id])) {
      throw new \InvalidArgumentException(sprintf('Guardrail operation "%s" must have exactly one handler.', $id));
    }
    $this->handlers[$id] = $handler;
  }

  /**
   * Gets a handler, or NULL when the operation is not guarded.
   */
  public function get(string $operation_type): ?OperationGuardrailHandlerInterface {
    return $this->handlers[$operation_type] ?? NULL;
  }

}
