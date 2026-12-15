<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Entity;

use Drupal\flowdrop\Database\TransientFailureRetry;

/**
 * Gives a content entity's save() the transient-lock-conflict retry.
 *
 * Every FlowDrop content entity written during a run uses it (jobs,
 * pipelines, memory records, session messages, …): two runs saving
 * neighbouring rows in parallel transactions can deadlock, and the loser
 * should run its save again rather than fail a multi-minute run over a lock
 * held for milliseconds (#3592445). The first such deadlocks were on the
 * shared `cache_entity` table, which the runtime entity types have since
 * stopped using (#3592449); the retry stays for the entity tables themselves.
 *
 * @see \Drupal\flowdrop\Database\TransientFailureRetry
 */
trait RetriesTransientSaveFailureTrait {

  /**
   * {@inheritdoc}
   *
   * A save that loses a lock race with a parallel run (deadlock, lock-wait
   * timeout) is retried a bounded number of times before the failure
   * escapes; see TransientFailureRetry (#3592445).
   */
  public function save(): int {
    $retry = \Drupal::hasContainer() && \Drupal::hasService(TransientFailureRetry::class)
      ? \Drupal::service(TransientFailureRetry::class)
      : new TransientFailureRetry();
    assert($retry instanceof TransientFailureRetry);
    return $retry->saveEntity($this, fn(): int => parent::save());
  }

}
