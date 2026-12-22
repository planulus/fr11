<?php

declare(strict_types=1);

namespace Drupal\ai\Guardrail;

use Drupal\ai\Guardrail\Result\GuardrailResultInterface;

/**
 * Shares AI-powered guardrail nesting across operations, isolated per fiber.
 */
final class GuardrailExecutionContext {

  /**
   * Nesting depth by fiber identity, or 'main' outside a fiber.
   *
   * @var array<int|string, int>
   */
  private array $depth = [];

  /**
   * Whether an AI-powered check is already running in this fiber.
   */
  public function isActive(): bool {
    return ($this->depth[$this->fiberKey()] ?? 0) > 0;
  }

  /**
   * Runs an AI-powered check and restores nesting even after failure.
   *
   * @param callable(): \Drupal\ai\Guardrail\Result\GuardrailResultInterface $check
   *   The check to run. Callers skip nested AI checks using isActive().
   *
   * @return \Drupal\ai\Guardrail\Result\GuardrailResultInterface
   *   The check result.
   */
  public function run(callable $check): GuardrailResultInterface {
    $key = $this->fiberKey();
    $this->depth[$key] = ($this->depth[$key] ?? 0) + 1;
    try {
      return $check();
    }
    finally {
      if (--$this->depth[$key] === 0) {
        unset($this->depth[$key]);
      }
    }
  }

  /**
   * Gets the current fiber's identity.
   */
  private function fiberKey(): int|string {
    $fiber = \Fiber::getCurrent();
    return $fiber === NULL ? 'main' : spl_object_id($fiber);
  }

}
