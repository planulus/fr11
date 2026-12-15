<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_orchestration\Unit\DTO\Snapshot;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests WorkflowSnapshot::terminalStatuses().
 *
 * @group flowdrop
 * @group flowdrop_orchestration
 */
#[Group('flowdrop')]
#[Group('flowdrop_orchestration')]
#[CoversClass(WorkflowSnapshot::class)]
final class WorkflowSnapshotTerminalTest extends UnitTestCase {

  /**
   * Tests the declared terminal statuses.
   */
  public function testTerminalStatuses(): void {
    $this->assertSame(
      [
        WorkflowSnapshot::STATUS_COMPLETED,
        WorkflowSnapshot::STATUS_FAILED,
        WorkflowSnapshot::STATUS_CANCELLED,
      ],
      WorkflowSnapshot::terminalStatuses(),
    );
  }

  /**
   * Tests that the static list agrees with the instance predicate.
   */
  public function testStaticListAgreesWithIsTerminal(): void {
    $all = [
      WorkflowSnapshot::STATUS_PENDING,
      WorkflowSnapshot::STATUS_RUNNING,
      WorkflowSnapshot::STATUS_COMPLETED,
      WorkflowSnapshot::STATUS_FAILED,
      WorkflowSnapshot::STATUS_PAUSED,
      WorkflowSnapshot::STATUS_CANCELLED,
      WorkflowSnapshot::STATUS_INTERRUPTED,
    ];
    $terminal = WorkflowSnapshot::terminalStatuses();
    $nonTerminal = [];

    foreach ($all as $status) {
      $snapshot = new WorkflowSnapshot(
        workflowId: 'wf',
        workflowVersion: 'v1',
        executionId: 'exec',
        status: $status,
        nodeStates: [],
        initialInput: [],
      );
      $this->assertSame(
        in_array($status, $terminal, TRUE),
        $snapshot->isTerminal(),
        sprintf('Status %s disagrees between isTerminal() and terminalStatuses().', $status),
      );
      if (!$snapshot->isTerminal()) {
        $nonTerminal[] = $status;
      }
    }

    $this->assertSame([], array_intersect($terminal, $nonTerminal));
    $union = array_merge($terminal, $nonTerminal);
    sort($union);
    sort($all);
    $this->assertSame($all, $union);
  }

}
