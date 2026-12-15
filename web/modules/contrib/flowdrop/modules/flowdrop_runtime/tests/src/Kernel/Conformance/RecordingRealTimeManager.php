<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Kernel\Conformance;

use Drupal\flowdrop_runtime\Service\RealTime\RealTimeManager;

/**
 * Records every node status update, so a test can count announcements.
 *
 * Swapped in for the real-time manager service by a kernel test's
 * register(); the broadcast still happens.
 */
class RecordingRealTimeManager extends RealTimeManager {

  /**
   * The node status updates seen, in order.
   *
   * @var list<array{node_id: string, status: string, data: array<string, mixed>}>
   */
  public static array $nodeUpdates = [];

  /**
   * Forgets every recorded update.
   */
  public static function reset(): void {
    self::$nodeUpdates = [];
  }

  /**
   * The data of every update to a status, grouped by node.
   *
   * @param string $status
   *   The status to collect.
   *
   * @return array<string, list<array<string, mixed>>>
   *   The update data, per node ID, in order.
   */
  public static function updatesWithStatus(string $status): array {
    $byNode = [];
    foreach (self::$nodeUpdates as $update) {
      if ($update['status'] === $status) {
        $byNode[$update['node_id']][] = $update['data'];
      }
    }
    return $byNode;
  }

  /**
   * {@inheritdoc}
   */
  public function updateNodeStatus(
    string $executionId,
    string $nodeId,
    string $status,
    array $data = [],
  ): void {
    self::$nodeUpdates[] = ['node_id' => $nodeId, 'status' => $status, 'data' => $data];
    parent::updateNodeStatus($executionId, $nodeId, $status, $data);
  }

}
