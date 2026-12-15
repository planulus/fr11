<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Service;

/**
 * Decides whether this module's node types have a usable AI provider.
 *
 * Shared by the node type form warning and the sidebar node list filter so both
 * surfaces agree on what "available" means.
 */
final class AiOperationAvailability {

  /**
   * Executor plugin ID prefix owned by this module.
   */
  private const PLUGIN_PREFIX = 'flowdrop_ai_provider:';

  /**
   * Maps executor plugin IDs to the Drupal AI operation type they require.
   *
   * Used when a plugin's ID does not match its Drupal AI operation type name.
   * Keys are the plugin suffix (after 'flowdrop_ai_provider:'). Values are the
   * Drupal AI operation type passed to provider availability checks.
   *
   * @var array<string, string>
   */
  private const EXECUTOR_TO_AI_OPERATION = [
    'simple_chat' => 'chat',
  ];

  public function __construct(
    protected readonly AiModelService $aiModelService,
  ) {}

  /**
   * Returns the AI operation type an executor plugin depends on.
   *
   * @param string $executorPlugin
   *   The namespaced executor plugin ID.
   *
   * @return string|null
   *   The Drupal AI operation type, or NULL when the plugin isn't ours or needs
   *   no provider of its own.
   */
  public function getOperationType(string $executorPlugin): ?string {
    if (!str_starts_with($executorPlugin, self::PLUGIN_PREFIX)) {
      return NULL;
    }

    $suffix = substr($executorPlugin, strlen(self::PLUGIN_PREFIX));
    $operationType = self::EXECUTOR_TO_AI_OPERATION[$suffix] ?? $suffix;

    // Not every node in this module wraps an AI operation type — session
    // history, guardrails and the vector-database nodes do not. Gating on
    // drupal/ai's own registry, rather than a hand-maintained exemption list,
    // is what makes this fail *open*: an unrecognised suffix means "needs no
    // provider", so a node added later stays visible until someone teaches
    // drupal/ai about its operation type.
    return $this->aiModelService->isOperationType($operationType)
      ? $operationType
      : NULL;
  }

  /**
   * Whether a node type backed by this executor plugin is usable.
   *
   * @param string $executorPlugin
   *   The namespaced executor plugin ID.
   *
   * @return bool
   *   TRUE when the plugin needs no provider or a provider is configured for
   *   its operation type.
   */
  public function isExecutorAvailable(string $executorPlugin): bool {
    $operationType = $this->getOperationType($executorPlugin);

    return $operationType === NULL
      || $this->aiModelService->hasProvidersForOperationType($operationType);
  }

}
