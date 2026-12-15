<?php

declare(strict_types=1);

namespace Drupal\flowdrop_trigger;

use Drupal\flowdrop\Constants\ReservedName;

/**
 * Reads the event a fired run was started with from its initial data.
 *
 * A firing delivers its event on the firing trigger node's `event` input:
 * `initialData[trigger_node_id][event]` (SCH-47, DATA-6). Runs started
 * before that carry the event as the flat initial data itself; this reads
 * both, so what inspects a stored run (poll scoping, run pages) does not
 * need to know which code started it.
 */
final class TriggerEvent {

  private function __construct() {}

  /**
   * The event payload of a fired run.
   *
   * @param array<mixed> $initialData
   *   The run's initial data (a pipeline's input_data).
   *
   * @return array<string, mixed>
   *   The payload delivered to the trigger that fired, or the flat initial
   *   data of a run started before events were keyed.
   */
  public static function fromInitialData(array $initialData): array {
    $nodeId = $initialData['trigger_node_id'] ?? NULL;
    $keyed = is_string($nodeId) && $nodeId !== '' && is_array($initialData[$nodeId] ?? NULL)
      ? $initialData[$nodeId][ReservedName::PORT_EVENT] ?? NULL
      : NULL;
    $event = is_array($keyed) ? $keyed : $initialData;
    $payload = [];
    foreach ($event as $key => $value) {
      $payload[(string) $key] = $value;
    }
    return $payload;
  }

}
