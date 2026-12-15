<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Service\Tool;

/**
 * The default execution ledger when no memory backend is installed.
 *
 * Always-allows: `getExecuted()` is always NULL and `markExecuted()` never
 * persists anything, so a `tool_invoke` node behaves exactly as it did before
 * the at-most-once guarantee existed. Keeps core self-contained — installing
 * `flowdrop_memory` overrides the `flowdrop.execution_ledger` service with a
 * pipeline-scoped, persisted implementation that actually suppresses a
 * repeat. Mirrors {@see \Drupal\flowdrop\Service\Reasoning\NullChatReasoner}.
 *
 * @internal
 */
final class NullExecutionLedger implements ExecutionLedgerInterface {

  /**
   * {@inheritdoc}
   */
  public function getExecuted(string $scopeId, string $toolCallId): ?array {
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function markExecuted(string $scopeId, string $toolCallId, string $content, bool $success): void {
    // No-op: nothing to guard against without a persisted ledger.
  }

}
