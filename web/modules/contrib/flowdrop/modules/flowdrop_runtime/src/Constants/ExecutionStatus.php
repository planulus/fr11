<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Constants;

/**
 * Constants for workflow execution status tracking.
 *
 * The status vocabulary of the real-time broadcast events (RealTimeManager /
 * NodeRuntimeService reporting).
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
final class ExecutionStatus {

  public const INITIALIZED = 'initialized';
  public const IDLE = 'idle';
  public const RUNNING = 'running';
  public const COMPLETED = 'completed';
  public const FAILED = 'failed';
  public const INTERRUPTED = 'interrupted';

  /**
   * A node that will not run because its branch was not taken.
   *
   * Terminal, like COMPLETED and FAILED: a skipped node is resolved, not
   * waiting. Without it the live canvas cannot distinguish "not reached yet"
   * (IDLE) from "never running", and renders both as pending.
   */
  public const SKIPPED = 'skipped';

}
