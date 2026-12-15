<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\DTO;

/**
 * Options for the chat-turn verb.
 *
 * Consumed by executeTurn() on
 * {@see \Drupal\flowdrop_session\Service\SessionTurnServiceInterface}.
 *
 * - wait           — block until the pipeline reaches a stop and return the
 *                     final turn status. PHP callers only (drush, tests,
 *                     queue workers); HTTP callers must not wait — the
 *                     session turn events are the completion signal. Same
 *                     caveat as LaunchOptions::wait.
 * - inputs         — extra named workflow inputs merged with the message.
 *                     Resolved through the workflow's declared input ports
 *                     (same path as message metadata inputs).
 * - onJobCompleted — optional per-run job-completion observer, invoked
 *                     alongside (never instead of) the global
 *                     `flowdrop_runtime.job.completed` event, right after
 *                     it, with the same JobCompletedEvent instance.
 *                     Registered against the request-scoped
 *                     JobObserverRegistryInterface, never against a
 *                     persisted option — it does not reach the pipeline
 *                     entity, its execution context, a job, a checkpoint,
 *                     a queue item or a snapshot.
 *                     Delivery rule: it is called for every job of this
 *                     turn's own pipeline that completes INSIDE the
 *                     executeTurn() call, in completion order (tool-plane
 *                     jobs included); a job completed later, in another
 *                     request or process, is never delivered. Concretely:
 *                     without `wait` it is ignored (the turn is deferred or
 *                     queued, so nothing completes inside the call); with
 *                     `wait` on the StateGraph or synchronous-pipeline
 *                     engine every job is delivered up to the stop; the
 *                     asynchronous engine hands the run to the queue and
 *                     completes nothing in-request, and the direct
 *                     synchronous engine creates no jobs, so neither
 *                     delivers anything. The jobs of a resumed run (after a
 *                     HITL or budget pause) and of a nested sub-workflow
 *                     run (its own pipeline id) are not delivered.
 *                     An observer exception is caught and logged as a
 *                     warning naming the pipeline and job; it never fails
 *                     the turn, and later jobs are still delivered.
 *
 * @api
 */
final class TurnOptions {

  /**
   * Constructs turn options.
   *
   * @param bool $wait
   *   Whether to process the turn inline and wait for a stop.
   * @param array<string, mixed> $inputs
   *   Additional named workflow inputs.
   * @param callable(\Drupal\flowdrop_runtime\Event\JobCompletedEvent): void|null $onJobCompleted
   *   Optional per-run job-completion observer (wait path only; see above).
   *   Typed `mixed` only because PHP cannot type a promoted property
   *   `callable`; the constructor validates it, so the property is either
   *   NULL or callable. Read it through {@see self::getOnJobCompleted()}.
   *
   * @throws \InvalidArgumentException
   *   When $onJobCompleted is neither NULL nor callable. Rejected here
   *   rather than at the registration site: a bad value would otherwise be
   *   silently ignored mid-run, long after the caller could tell why its
   *   observer never fired.
   */
  public function __construct(
    public readonly bool $wait = FALSE,
    public readonly array $inputs = [],
    public readonly mixed $onJobCompleted = NULL,
  ) {
    if ($onJobCompleted !== NULL && !is_callable($onJobCompleted)) {
      throw new \InvalidArgumentException('TurnOptions::$onJobCompleted must be callable or NULL.');
    }
  }

  /**
   * The job-completion observer, correctly typed.
   *
   * @return (callable(\Drupal\flowdrop_runtime\Event\JobCompletedEvent): void)|null
   *   The observer, or NULL when none was given.
   */
  public function getOnJobCompleted(): ?callable {
    // Constructor-validated; the is_callable() call is the narrowing, not a
    // second guard.
    return is_callable($this->onJobCompleted) ? $this->onJobCompleted : NULL;
  }

}
