<?php

declare(strict_types=1);

namespace Drupal\flowdrop_memory\Plugin\FlowDropNodeProcessor;

use Drupal\flowdrop\DTO\ExecutionContextDTO;
use Psr\Log\LoggerInterface;

/**
 * Provides scope ID resolution from the execution context.
 *
 * Used by the context-aware MemoryRead, MemoryWrite, MemoryDelete and
 * ConversationBuffer processors to derive the scope ID automatically from
 * the runtime execution context.
 *
 * Resolution rules:
 * - "workflow"  → $context->getWorkflowId()
 * - "pipeline"  → $context->getPipelineId()
 * - "execution" → $context->getExecutionId()
 * - "session"   → metadata 'session_id', or REFUSED (NULL)
 * - "user"      → metadata 'user_id', or REFUSED (NULL)
 * - "global"/'' → '' (no sub-scope needed)
 * - unknown     → '' (graceful fallback)
 *
 * The identity scopes — `user` and `session` — REFUSE when they cannot
 * resolve. Every other scope degrades to '' when it cannot be resolved,
 * and '' means the shared `__global__` bucket at the backend
 * (AbstractMemoryBackend). For a per-identity scope that fallback is a
 * cross-user data leak: any execution path that carries no identity (the
 * launch endpoint, the queue, cron, drush) would read and write one bucket
 * shared by everyone — a session-scoped conversation buffer on such a path
 * would splice every session's history into one shared conversation.
 * Anonymous is not an identity either — Drupal's EntityOwnerTrait reports
 * uid 0 for it, so every anonymous visitor would share bucket `user:0`.
 *
 * So a `user` scope that cannot resolve a non-empty, NON-ZERO uid, and a
 * `session` scope that cannot resolve a non-empty, non-zero session id,
 * return NULL, and each consumer honours it: reads return their
 * empty/default result, writes and deletes become no-ops, and exactly one
 * warning is logged per refusal.
 *
 * @see \Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ExecutionContextAwareInterface
 * @see \Drupal\flowdrop_memory\MemoryBackend\AbstractMemoryBackend
 *
 * @internal
 */
trait ScopeResolutionTrait {

  /**
   * The execution context injected by the runtime before process().
   *
   * @var \Drupal\flowdrop\DTO\ExecutionContextDTO|null
   */
  protected ?ExecutionContextDTO $executionContext = NULL;

  /**
   * Sets the execution context.
   *
   * @param \Drupal\flowdrop\DTO\ExecutionContextDTO $context
   *   The execution context.
   */
  public function setExecutionContext(ExecutionContextDTO $context): void {
    $this->executionContext = $context;
  }

  /**
   * Resolves the scope ID to use for a memory operation.
   *
   * Derives the scope ID from the execution context based on the scope
   * name. If no context is available, an empty string is returned — except
   * for the identity scopes, `user` and `session`, which refuse (see the
   * trait docblock).
   *
   * @param string $scope
   *   The memory scope name.
   *
   * @return string|null
   *   The resolved scope ID, or NULL when the scope REFUSES to resolve
   *   (only the `user` and `session` scopes ever do). NULL must never be
   *   passed to a memory backend — the operation is skipped instead.
   */
  protected function resolveScopeId(string $scope): ?string {
    if ($scope === 'user') {
      return $this->resolveUserScopeId();
    }
    if ($scope === 'session') {
      return $this->resolveSessionScopeId();
    }

    if ($this->executionContext === NULL) {
      return '';
    }

    return match ($scope) {
      'workflow'  => $this->executionContext->getWorkflowId(),
      'pipeline'  => $this->executionContext->getPipelineId(),
      'execution' => $this->executionContext->getExecutionId(),
      default     => '',
    };
  }

  /**
   * Resolves the `user` scope, refusing anything that is not a real uid.
   *
   * @return string|null
   *   The uid, or NULL when there is no non-empty, non-zero uid to bind to.
   */
  private function resolveUserScopeId(): ?string {
    if ($this->executionContext === NULL) {
      return NULL;
    }

    $userId = self::scopeIdString($this->executionContext->getMetadataValue('user_id', ''));
    if ($userId === '' || $userId === '0') {
      return NULL;
    }

    return $userId;
  }

  /**
   * Resolves the `session` scope, refusing without a session identity.
   *
   * Session entity ids are positive integers, so '0' is no more a session
   * than '' is — the check mirrors the `user` scope's.
   *
   * @return string|null
   *   The session id, or NULL when there is no session to bind to.
   */
  private function resolveSessionScopeId(): ?string {
    if ($this->executionContext === NULL) {
      return NULL;
    }

    $sessionId = self::scopeIdString($this->executionContext->getMetadataValue('session_id', ''));
    if ($sessionId === '' || $sessionId === '0') {
      return NULL;
    }

    return $sessionId;
  }

  /**
   * Logs the single warning a refused scope emits.
   *
   * Called by the consumer once per refused operation, with the node and
   * pipeline context needed to find the offending node on the canvas.
   *
   * @param \Psr\Log\LoggerInterface $logger
   *   The flowdrop_memory logger channel.
   * @param string $scope
   *   The refused scope name.
   * @param string $operation
   *   What was skipped, e.g. "read", "write", "delete", "buffer append".
   */
  protected function logScopeRefusal(LoggerInterface $logger, string $scope, string $operation): void {
    $logger->warning('Memory @operation skipped: the "@scope" scope has no identity to bind to (node @node, pipeline @pipeline, workflow @workflow). An anonymous or identity-less execution must not share a memory bucket with other users or sessions.', [
      '@operation' => $operation,
      '@scope' => $scope,
      '@node' => $this->executionContext?->getNodeId() ?: '(none)',
      '@pipeline' => $this->executionContext?->getPipelineId() ?: '(none)',
      '@workflow' => $this->executionContext?->getWorkflowId() ?: '(none)',
    ]);
  }

  /**
   * Narrows a metadata value to a string, mirroring a plain (string) cast.
   *
   * @param mixed $value
   *   The raw metadata value.
   *
   * @return string
   *   The narrowed value, or '' when not castable.
   */
  private static function scopeIdString(mixed $value): string {
    if (is_scalar($value) || $value instanceof \Stringable) {
      return (string) $value;
    }
    return '';
  }

}
