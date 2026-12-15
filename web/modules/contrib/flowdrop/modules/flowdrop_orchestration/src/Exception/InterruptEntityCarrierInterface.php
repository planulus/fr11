<?php

declare(strict_types=1);

namespace Drupal\flowdrop_orchestration\Exception;

use Drupal\flowdrop_orchestration\DTO\PersistedInterruptInterface;

/**
 * An interrupt exception that may carry an already-persisted interrupt.
 *
 * Entity-shape interrupt exceptions are constructed around a persisted
 * interrupt entity; orchestrators read it to resolve interrupt identity
 * without a round-trip through job metadata. Defined here so
 * flowdrop_runtime can detect the entity shape without depending on
 * flowdrop_interrupt's concrete exception class.
 *
 * @api
 */
interface InterruptEntityCarrierInterface {

  /**
   * Returns the persisted interrupt this exception carries, if any.
   *
   * NULL for message/descriptor-shape exceptions, whose interrupt is
   * persisted later by an event subscriber.
   */
  public function getPersistedInterrupt(): ?PersistedInterruptInterface;

}
