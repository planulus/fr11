<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_runtime\Service\SnapshotPresenter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins how the snapshot page groups, labels and links a snapshot's states.
 *
 * Fixtures copy the node-state shape of two real snapshots on the dev site
 * (2026-10-04): 2764, a StateGraph ReAct run with three loop iterations and
 * no job metadata, and 2768, a synchronous cron run whose states carry
 * `metadata.job_id`. Outputs are left out; the presenter never reads them.
 *
 * @group flowdrop_runtime
 *
 * @phpstan-import-type NodeList from \Drupal\flowdrop_runtime\Service\SnapshotPresenter
 * @phpstan-import-type NodeGroup from \Drupal\flowdrop_runtime\Service\SnapshotPresenter
 */
#[Group('flowdrop_runtime')]
#[CoversClass(SnapshotPresenter::class)]
class SnapshotPresenterTest extends UnitTestCase {

  /**
   * Snapshot 2764's state keys in execution order.
   */
  private const REACT_KEYS = [
    'conversation_buffer.1', 'conversation_buffer.4', 'message_assemble.1',
    'flowdrop_node_processor_reason.1', 'boolean_gateway.1', 'conversation_buffer.3',
    'flowdrop_node_processor_tool_invoke.1', 'boolean_gateway.2', 'conversation_buffer.2',
    'conversation_buffer.1:1', 'message_assemble.1:1', 'flowdrop_node_processor_reason.1:1',
    'boolean_gateway.1:1', 'conversation_buffer.3:1', 'flowdrop_node_processor_tool_invoke.1:1',
    'boolean_gateway.2:1', 'conversation_buffer.2:1', 'conversation_buffer.1:2',
    'message_assemble.1:2', 'flowdrop_node_processor_reason.1:2', 'boolean_gateway.1:2',
    'conversation_buffer.3:2', 'text_output.1',
  ];

  /**
   * Snapshot 2764's node states.
   *
   * @return array<string, array<string, mixed>>
   *   State key => state, shuffled out of order to prove the sort.
   */
  private function reactStates(): array {
    $states = [];
    foreach (self::REACT_KEYS as $i => $key) {
      $states[$key] = [
        'nodeId' => $key,
        'status' => 'completed',
        'output' => [],
        'error' => NULL,
        'injected' => FALSE,
        'executionOrder' => $i + 1,
        'startedAt' => NULL,
        'completedAt' => NULL,
        'metadata' => [],
      ];
    }
    return array_reverse($states, TRUE);
  }

  /**
   * Snapshot 2768's node states.
   *
   * @return array<string, array<string, mixed>>
   *   State key => state.
   */
  private function cronStates(): array {
    $states = [];
    foreach (['entity_trigger.1' => '35602', 'prompt_template.1' => '35603', 'messenger.1' => '35604'] as $key => $job) {
      $states[$key] = [
        'nodeId' => $key,
        'status' => 'completed',
        'error' => NULL,
        'injected' => FALSE,
        'executionOrder' => count($states) + 1,
        'metadata' => ['job_id' => $job],
      ];
    }
    return $states;
  }

  /**
   * The state keys of a group, in display order.
   *
   * @param NodeGroup $group
   *   A group.
   *
   * @return list<string>
   *   Its state keys.
   */
  private function keys(array $group): array {
    return array_map(static fn (array $row): string => $row['key'], $group['rows']);
  }

  /**
   * Snapshot 2764 gives iterations 1–3, then the final message after the loop.
   */
  public function testIterationGroupingAndTheAfterTheLoopGroup(): void {
    $list = SnapshotPresenter::nodeList($this->reactStates(), [], 'text_output.1');

    $this->assertTrue($list['looped']);
    $this->assertSame(3, $list['iterations']);
    $this->assertSame(23, $list['total']);
    $this->assertSame(23, $list['completed']);
    $this->assertSame(
      [['iteration', 1], ['iteration', 2], ['iteration', 3], ['after', NULL]],
      array_map(static fn (array $g): array => [$g['kind'], $g['iteration']], $list['groups']),
    );
    $this->assertSame(['text_output.1'], $this->keys($list['groups'][3]));
    $this->assertSame(array_slice(self::REACT_KEYS, 9, 8), $this->keys($list['groups'][1]), 'Iteration 2 holds the :1 states, in order.');

    $second = $list['groups'][1]['rows'][0];
    $this->assertSame('conversation_buffer.1', $second['node_id'], 'The suffix is split off the node ID.');
    $this->assertSame(2, $second['iteration'], 'Suffix :1 is iteration 2.');
  }

  /**
   * A once-only state inside an iteration's order range joins that iteration.
   */
  public function testConversationBuffer4IsPlacedByOrderRange(): void {
    $list = SnapshotPresenter::nodeList($this->reactStates(), []);

    $first = $this->keys($list['groups'][0]);
    $this->assertSame(1, $list['groups'][0]['iteration']);
    $this->assertSame('conversation_buffer.4', $first[1]);
    $this->assertSame(1, $list['groups'][0]['rows'][1]['iteration']);
  }

  /**
   * A state ordered before the first iteration goes before the loop.
   */
  public function testBeforeTheLoopGroup(): void {
    $states = $this->reactStates();
    $states['entity_trigger.1'] = ['status' => 'completed', 'executionOrder' => 0];

    $list = SnapshotPresenter::nodeList($states, []);

    $this->assertSame('before', $list['groups'][0]['kind']);
    $this->assertSame(['entity_trigger.1'], $this->keys($list['groups'][0]));
  }

  /**
   * A once-only state in a gap between two iterations joins the earlier one.
   */
  public function testStateBetweenIterationsJoinsTheEarlierOne(): void {
    $list = SnapshotPresenter::nodeList([
      'loop.1' => ['status' => 'completed', 'executionOrder' => 1],
      'body.1' => ['status' => 'completed', 'executionOrder' => 2],
      'check.1' => ['status' => 'completed', 'executionOrder' => 3],
      'loop.1:1' => ['status' => 'completed', 'executionOrder' => 4],
      'body.1:1' => ['status' => 'completed', 'executionOrder' => 5],
      'end.1' => ['status' => 'completed', 'executionOrder' => 6],
    ], []);

    $this->assertSame(
      [['iteration', 1], ['iteration', 2], ['after', NULL]],
      array_map(static fn (array $g): array => [$g['kind'], $g['iteration']], $list['groups']),
    );
    $this->assertSame(['loop.1', 'body.1', 'check.1'], $this->keys($list['groups'][0]));
    $this->assertSame(['end.1'], $this->keys($list['groups'][2]));
  }

  /**
   * States without an execution order go last, by key.
   */
  public function testStatesWithoutOrderGoLastByKey(): void {
    $list = SnapshotPresenter::nodeList([
      'b' => ['status' => 'pending'],
      'z' => ['status' => 'completed', 'executionOrder' => 2],
      'a' => ['status' => 'pending'],
      'y' => ['status' => 'completed', 'executionOrder' => 1],
    ], []);

    $this->assertFalse($list['looped']);
    $this->assertCount(1, $list['groups']);
    $this->assertSame('all', $list['groups'][0]['kind']);
    $this->assertSame(['y', 'z', 'a', 'b'], $this->keys($list['groups'][0]));
    $this->assertSame(2, $list['completed']);
  }

  /**
   * Labels come from the run's jobs; without a run, the node ID is shown.
   */
  public function testLabelsFromTheRunElseTheNodeId(): void {
    $run = [
      'entity_trigger.1' => ['label' => 'Entity trigger', 'job_ids' => [35602]],
      'prompt_template.1' => ['label' => 'Prompt', 'job_ids' => [35603]],
    ];

    $rows = SnapshotPresenter::nodeList($this->cronStates(), $run)['groups'][0]['rows'];

    $this->assertSame(['Entity trigger', 'Prompt', 'messenger.1'], array_column($rows, 'label'));
    $none = SnapshotPresenter::nodeList($this->cronStates(), [])['groups'][0]['rows'];
    $this->assertSame(['entity_trigger.1', 'prompt_template.1', 'messenger.1'], array_column($none, 'label'));
  }

  /**
   * A job link is kept only for a job of the linked run.
   */
  public function testJobLinksOnlyForJobsInTheRun(): void {
    $run = [
      'entity_trigger.1' => ['label' => 'Entity trigger', 'job_ids' => [35602]],
      // Another run's job for the same node does not count.
      'prompt_template.1' => ['label' => 'Prompt', 'job_ids' => [99999]],
    ];

    $rows = SnapshotPresenter::nodeList($this->cronStates(), $run)['groups'][0]['rows'];

    $this->assertSame([35602, NULL, NULL], array_column($rows, 'job_id'));
    $none = SnapshotPresenter::nodeList($this->cronStates(), [])['groups'][0]['rows'];
    $this->assertSame([NULL, NULL, NULL], array_column($none, 'job_id'), 'Without a run nothing is linked.');
  }

  /**
   * The current node marks its exact state key, else its last state.
   */
  public function testCurrentNodeIsMarkedOnce(): void {
    $list = SnapshotPresenter::nodeList($this->reactStates(), [], 'boolean_gateway.1');
    $current = [];
    foreach ($list['groups'] as $group) {
      foreach ($group['rows'] as $row) {
        if ($row['current']) {
          $current[] = $row['key'];
        }
      }
    }
    $this->assertSame(['boolean_gateway.1'], $current, 'An exact key wins over a later iteration.');

    $list = SnapshotPresenter::nodeList($this->reactStates(), [], 'message_assemble.1:9');
    $this->assertSame([], array_filter(array_merge(...array_map(static fn (array $g): array => array_column($g['rows'], 'current'), $list['groups']))));
  }

  /**
   * Errors render as text, structured ones as JSON; injected is a flag.
   */
  public function testErrorAndInjected(): void {
    $rows = SnapshotPresenter::nodeList([
      'a' => ['status' => 'failed', 'executionOrder' => 1, 'error' => 'Boom', 'injected' => TRUE],
      'b' => ['status' => 'failed', 'executionOrder' => 2, 'error' => ['class' => 'Oops']],
      'c' => ['executionOrder' => 3, 'error' => ''],
    ], [])['groups'][0]['rows'];

    $this->assertSame(['Boom', '{"class":"Oops"}', NULL], array_column($rows, 'error'));
    $this->assertSame([TRUE, FALSE, FALSE], array_column($rows, 'injected'));
    $this->assertSame('unknown', $rows[2]['status']);
  }

  /**
   * An empty or list-shaped node_states gives no groups.
   */
  public function testEmptyStates(): void {
    $list = SnapshotPresenter::nodeList([], []);
    $this->assertSame([], $list['groups']);
    $this->assertSame(0, $list['total']);
  }

  /**
   * Only running or paused snapshots unchanged for over a day are stale.
   */
  public function testAgeNote(): void {
    $now = 1791200000;
    $this->assertTrue(SnapshotPresenter::isStale('running', $now - 86401, $now));
    $this->assertTrue(SnapshotPresenter::isStale('paused', $now - 90 * 86400, $now));
    $this->assertFalse(SnapshotPresenter::isStale('running', $now - 86400, $now));
    $this->assertFalse(SnapshotPresenter::isStale('completed', $now - 90 * 86400, $now));
    $this->assertFalse(SnapshotPresenter::isStale('failed', $now - 90 * 86400, $now));
  }

}
