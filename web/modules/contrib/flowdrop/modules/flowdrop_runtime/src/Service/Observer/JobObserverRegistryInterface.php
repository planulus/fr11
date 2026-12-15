<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Service\Observer;

use Drupal\flowdrop_runtime\Event\JobCompletedEvent;

/**
 * Request-scoped registry of per-run job-completion observers.
 *
 * A synchronous ("wait") caller can register a callable that is invoked
 * alongside the global {@see JobCompletedEvent}::NAME event for a specific
 * pipeline run, without becoming a global event subscriber gated on request
 * state. This is the sanctioned side-channel for that need: the callable is
 * never accepted as an orchestration option, so it can never reach a
 * persisted or serialized path (queue items, snapshots, the pipeline
 * entity's `options['session']` bag).
 *
 * Implementations MUST be request-scoped (the default for a Drupal service
 * not tagged `shared: false` / `persist: true`) — a registration must not
 * outlive the request that made it.
 *
 * @internal
 */
interface JobObserverRegistryInterface {

  /**
   * Registers an observer for a pipeline run.
   *
   * Replaces any observer already registered for the same pipeline id.
   *
   * @param string $pipelineId
   *   The pipeline (execution) id to observe, matching
   *   {@see JobCompletedEvent::getExecutionId()}.
   * @param callable(\Drupal\flowdrop_runtime\Event\JobCompletedEvent): void $observer
   *   The observer, invoked once per completed job on this pipeline.
   */
  public function register(string $pipelineId, callable $observer): void;

  /**
   * Notifies the observer registered for the event's pipeline, if any.
   *
   * Called right after the global {@see JobCompletedEvent} dispatch, never
   * instead of it. An observer exception is caught and logged — it must
   * never fail the run it is merely watching.
   *
   * @param \Drupal\flowdrop_runtime\Event\JobCompletedEvent $event
   *   The event that was just dispatched globally.
   */
  public function notify(JobCompletedEvent $event): void;

  /**
   * Releases the observer registered for a pipeline run, if any.
   *
   * Callers must release in a `finally` so a failed/interrupted/paused run
   * cannot leak a stale registration for the lifetime of the request.
   *
   * @param string $pipelineId
   *   The pipeline (execution) id to stop observing.
   */
  public function release(string $pipelineId): void;

}
