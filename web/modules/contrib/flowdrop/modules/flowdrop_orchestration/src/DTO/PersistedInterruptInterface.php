<?php

declare(strict_types=1);

namespace Drupal\flowdrop_orchestration\DTO;

/**
 * Contract for a persisted interrupt as orchestrators need to see it.
 *
 * Extends {@see ResolvedInterruptInterface} with the identity and
 * serialization surface orchestrators use when building interrupted
 * responses (real-time status updates, response metadata). Defined here so
 * flowdrop_runtime can handle persisted interrupts without depending on
 * flowdrop_interrupt — the concrete implementation is that module's
 * interrupt entity, which extends this interface.
 *
 * @api
 */
interface PersistedInterruptInterface extends ResolvedInterruptInterface {

  /**
   * The interrupt type machine name (e.g. "confirmation", "choice").
   */
  public function getInterruptTypeId(): string;

  /**
   * Serializes the interrupt to its API/response representation.
   *
   * @return array<string, mixed>
   *   The API-shaped payload consumers such as SessionExecutionService
   *   read from response metadata.
   */
  public function toApiArray(): array;

}
