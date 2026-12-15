<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Orchestrator;

/**
 * Counts what the doubles in the bookkeeping test were asked to do.
 *
 * Prophecy rebinds a promise closure to the double on every call, so a
 * static variable or $this inside one does not persist; a shared instance of
 * this class does.
 */
final class BookkeepingCallCounter {

  /**
   * How often the node ran.
   */
  public int $nodeExecutions = 0;

  /**
   * How many job saves were attempted.
   */
  public int $saves = 0;

  /**
   * Whether the completion save has been refused yet.
   */
  public bool $refused = FALSE;

}
