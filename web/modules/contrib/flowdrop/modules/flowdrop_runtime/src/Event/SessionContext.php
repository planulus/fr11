<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Event;

/**
 * The session (room) a pipeline runs under, read from its execution context.
 *
 * A run started for a session carries a bag of session facts in its
 * pipeline execution context under the `session` key: `session_id`,
 * `message_id`, `sequence_number`, `user_id` (the session owner) and
 * `hierarchy` (the workflow → sub-workflow trail). The same bag is passed to
 * the orchestrators as the `session` orchestration option.
 *
 * Until 2.x the bag was stored and passed under `playground`, which named a
 * client in the runtime. Both keys are read, the new one first; pipelines
 * stored by earlier releases keep resolving. Writers write `session` only.
 * The old key is read for one minor and then dropped.
 *
 * NULL from JobCompletedEvent::getSessionContext() or
 * PipelineCompletedEvent::getSessionContext() means the pipeline is not
 * running under a session.
 *
 * @internal
 */
final class SessionContext {

  /**
   * The execution-context key (and orchestration option) holding the bag.
   */
  public const string CONTEXT_KEY = 'session';

  /**
   * The key the bag was stored under before 2.x; read, never written.
   *
   * Read by self::bag() for one minor so pipelines stored by earlier
   * releases keep resolving; removed in 3.0. Do not read it directly.
   */
  public const string LEGACY_CONTEXT_KEY = 'playground';

  /**
   * Constructs a new SessionContext.
   *
   * @param string $sessionId
   *   The session ID the pipeline runs under.
   * @param array<int, array{id: string, label: string, icon?: string}> $hierarchy
   *   Ordered list of workflow → sub-workflow items the pipeline ran under.
   *   Display labels are pre-resolved at the point the workflow entity was
   *   loaded; downstream consumers never re-resolve.
   */
  public function __construct(
    private readonly string $sessionId,
    private readonly array $hierarchy = [],
  ) {}

  /**
   * Returns the session ID.
   */
  public function getSessionId(): string {
    return $this->sessionId;
  }

  /**
   * Returns the hierarchy trail attached to the running pipeline.
   *
   * @return array<int, array{id: string, label: string, icon?: string}>
   *   Empty when the pipeline did not stamp a hierarchy (older pipelines,
   *   runs outside a session, or top-level runs prior to seeding).
   */
  public function getHierarchy(): array {
    return $this->hierarchy;
  }

  /**
   * The raw session bag of an execution context or an options array.
   *
   * @param array<mixed> $contextOrOptions
   *   A pipeline execution context, or orchestration options.
   *
   * @return array<mixed>|null
   *   The `session` bag, else the legacy `playground` bag, else NULL.
   */
  public static function bag(array $contextOrOptions): ?array {
    $bag = $contextOrOptions[self::CONTEXT_KEY] ?? NULL;
    if (is_array($bag)) {
      return $bag;
    }
    $legacy = $contextOrOptions[self::LEGACY_CONTEXT_KEY] ?? NULL;
    return is_array($legacy) ? $legacy : NULL;
  }

  /**
   * Creates a SessionContext from a raw pipeline execution context array.
   *
   * @param array<string, mixed> $pipelineContext
   *   The value returned by
   *   FlowDropPipelineRuntimeInterface::getExecutionContext().
   *
   * @return self|null
   *   NULL when the context carries no session ID.
   */
  public static function fromPipelineContext(array $pipelineContext): ?self {
    $bag = self::bag($pipelineContext) ?? [];
    $sessionId = $bag['session_id'] ?? NULL;
    if (!is_string($sessionId) || $sessionId === '') {
      return NULL;
    }
    $rawHierarchy = $bag['hierarchy'] ?? [];
    $hierarchy = is_array($rawHierarchy) ? self::sanitizeHierarchy($rawHierarchy) : [];
    return new self($sessionId, $hierarchy);
  }

  /**
   * Drops malformed entries; preserves only items with string id and label.
   *
   * @param array<mixed> $items
   *   Raw hierarchy items as decoded from the pipeline execution context.
   *
   * @return array<int, array{id: string, label: string, icon?: string}>
   *   Cleaned items in input order.
   */
  private static function sanitizeHierarchy(array $items): array {
    $cleaned = [];
    foreach ($items as $item) {
      if (!is_array($item)) {
        continue;
      }
      $id = $item['id'] ?? NULL;
      $label = $item['label'] ?? NULL;
      if (!is_string($id) || $id === '' || !is_string($label) || $label === '') {
        continue;
      }
      $entry = ['id' => $id, 'label' => $label];
      $icon = $item['icon'] ?? NULL;
      if (is_string($icon) && $icon !== '') {
        $entry['icon'] = $icon;
      }
      $cleaned[] = $entry;
    }
    return $cleaned;
  }

}
