<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Service;

use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;

/**
 * Records the failure of a job or pipeline so that the status change lands.
 *
 * `markAsFailed()` followed by a save is the only way a pipeline or job leaves
 * `running` on the error path, and status and message travel in the same
 * write. This is the one place that write happens on the error path, so a
 * site that wants to keep more of a failure than the row can hold — the full
 * exception chain, the stack trace, a copy in an external error tracker —
 * decorates this service (`flowdrop_pipeline.failure_recorder`) rather than
 * chasing every orchestrator's catch block.
 *
 * Implementations MUST NOT throw: the caller's remaining failure handling
 * (events, snapshot update, logs) and its re-throw of the ORIGINAL exception
 * depend on control returning.
 *
 * @api
 */
interface FailureRecorderInterface {

  /**
   * Marks the entity failed and persists it, surviving a refused first save.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface|\Drupal\flowdrop_job\FlowDropJobInterface $entity
   *   The pipeline or job to fail. Any other fields the caller wants stored
   *   with the failure (execution context, metadata) are set before the call.
   * @param \Closure(): mixed $save
   *   Persists the entity. Storage differs per caller (entity storage, the
   *   runtime's pipeline storage registry, the entity's own save()), so the
   *   caller supplies the write; its return value is ignored.
   * @param string $message
   *   The failure message, as the caller would have passed to markAsFailed().
   * @param \Throwable|null $cause
   *   The exception that failed the run, when there is one. Not stored by the
   *   default implementation beyond its message; offered so a decorator can
   *   keep the whole thing.
   *
   * @return bool
   *   TRUE when the entity left `running` in storage (with the real message
   *   or a fallback), FALSE when it could not be persisted at all.
   */
  public function markFailed(
    FlowDropPipelineRuntimeInterface|FlowDropJobInterface $entity,
    \Closure $save,
    string $message,
    ?\Throwable $cause = NULL,
  ): bool;

}
