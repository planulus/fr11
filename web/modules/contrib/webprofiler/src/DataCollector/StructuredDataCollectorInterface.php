<?php

declare(strict_types=1);

namespace Drupal\webprofiler\DataCollector;

/**
 * A data collector that exposes its data as plain values.
 *
 * Callers other than the HTML dashboard, such as AI agents, read profiles
 * through this interface. Every value is a scalar, NULL, or an array of them,
 * so the data can be encoded as JSON without loss. Durations are expressed in
 * milliseconds and use keys ending in "_ms", sizes in bytes with keys ending
 * in "_bytes".
 */
interface StructuredDataCollectorInterface {

  /**
   * Returns the headline metrics of the collected data.
   *
   * @return array<string, int|float|string|bool|null>
   *   Scalar metrics keyed by name.
   */
  public function getMetrics(): array;

  /**
   * Returns the collected data.
   *
   * Lists that can grow with the size of the request are top-level values,
   * so callers can page through them.
   *
   * @return array<string, mixed>
   *   The collected data.
   */
  public function getStructuredData(): array;

}
