<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Event;

/**
 * The session a pipeline runs under, under its pre-2.x name.
 *
 * Kept so code written against 2.6 keeps working. It reads the same facts
 * SessionContext reads, from the new `session` execution-context key or the
 * legacy `playground` one.
 *
 * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use
 *   \Drupal\flowdrop_runtime\Event\SessionContext, and
 *   getSessionContext() on JobCompletedEvent and PipelineCompletedEvent.
 *
 * @see https://www.drupal.org/project/flowdrop/issues/3592465
 *
 * @internal
 */
final class PlaygroundContext {

  /**
   * Constructs a new PlaygroundContext.
   *
   * @param string $sessionId
   *   The session ID the pipeline runs under.
   * @param array<int, array{id: string, label: string, icon?: string}> $hierarchy
   *   Ordered list of workflow → sub-workflow items the pipeline ran under.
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
   *   Empty when the pipeline did not stamp a hierarchy.
   */
  public function getHierarchy(): array {
    return $this->hierarchy;
  }

  /**
   * Creates a PlaygroundContext from a raw pipeline execution context array.
   *
   * @param array<string, mixed> $pipelineContext
   *   The value returned by
   *   FlowDropPipelineRuntimeInterface::getExecutionContext().
   *
   * @return static|null
   *   NULL when the context carries no session ID.
   */
  public static function fromPipelineContext(array $pipelineContext): ?static {
    @trigger_error('PlaygroundContext is deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use SessionContext::fromPipelineContext(). See https://www.drupal.org/project/flowdrop/issues/3592465', E_USER_DEPRECATED);
    return self::fromSessionContext(SessionContext::fromPipelineContext($pipelineContext));
  }

  /**
   * Wraps a SessionContext in the deprecated type.
   *
   * @param \Drupal\flowdrop_runtime\Event\SessionContext|null $context
   *   The session context, or NULL.
   *
   * @return static|null
   *   The same facts under the old name, or NULL.
   */
  public static function fromSessionContext(?SessionContext $context): ?static {
    return $context === NULL ? NULL : new static($context->getSessionId(), $context->getHierarchy());
  }

}
