<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Exception;

use Drupal\flowdrop_job\FlowDropJobInterface;

/**
 * The runtime could not write its own record of a job.
 *
 * Raised when a job bookkeeping save in the orchestrator (marking the job
 * started together with its resolved input data, marking it completed) fails
 * in storage after the entity's own retry of transient lock conflicts is
 * exhausted. It is deliberately not the storage exception: that text names a
 * SQL statement and reads as a bug in the node, when the node either never
 * ran or had already finished (#3592445). The storage failure is the previous
 * exception.
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
class BookkeepingException extends RuntimeException {

  /**
   * Builds the exception for a failed job save.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job whose record could not be written.
   * @param string $step
   *   Which record: one of the STEP_* constants.
   * @param \Throwable $cause
   *   The storage failure.
   *
   * @return self
   *   The exception, with $cause as its previous.
   */
  public static function forJobSave(FlowDropJobInterface $job, string $step, \Throwable $cause): self {
    $verdict = match ($step) {
      self::STEP_COMPLETION => 'the node had finished its work; its output is not recorded',
      default => 'the node did not run',
    };
    $firstLine = strtok($cause->getMessage(), "\n");
    $message = sprintf(
      'The runtime could not record the %s of job %s (node %s) after retrying; %s. Storage said: %s: %s',
      $step,
      (string) ($job->id() ?? '?'),
      $job->getNodeId(),
      $verdict,
      get_class($cause),
      $firstLine === FALSE ? '' : $firstLine,
    );
    return new self($message, 0, $cause);
  }

  /**
   * The save that marks the job started and stores its resolved input data.
   *
   * One record since #3592449: the input data used to be a save of its own.
   */
  public const STEP_START = 'start';

  /**
   * The save that marks the job completed with its output.
   */
  public const STEP_COMPLETION = 'completion';

}
