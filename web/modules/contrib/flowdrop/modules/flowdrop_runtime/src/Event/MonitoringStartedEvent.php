<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Event;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Event dispatched when real-time monitoring of an execution starts.
 *
 * @internal
 */
class MonitoringStartedEvent extends Event {

  /**
   * The event name.
   */
  const NAME = 'flowdrop_runtime.monitoring.started';

  /**
   * Constructs a new MonitoringStartedEvent.
   *
   * @param string $executionId
   *   The execution ID being monitored.
   * @param array<string, mixed> $workflow
   *   The compiled workflow the execution runs.
   * @param int $timestamp
   *   The event timestamp.
   */
  public function __construct(
    public readonly string $executionId,
    public readonly array $workflow = [],
    public readonly int $timestamp = 0,
  ) {}

}
