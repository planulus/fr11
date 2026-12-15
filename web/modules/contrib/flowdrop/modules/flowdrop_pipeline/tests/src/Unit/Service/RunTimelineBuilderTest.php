<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Unit\Service;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_pipeline\Service\RunTimelineBuilder;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins how the run timeline groups, nests and places a pipeline's jobs.
 *
 * The fixture copies the metadata shape of a real ReAct run (pipeline 7262 on
 * the dev site, 2026-10-04): three loop iterations, two tool calls, a skipped
 * Invoke step with a stale execution_order, and a conversation buffer that
 * runs once per iteration without `loops` metadata.
 *
 * @group flowdrop_pipeline
 *
 * @phpstan-import-type TimelineModel from \Drupal\flowdrop_pipeline\Service\RunTimelineBuilder
 * @phpstan-import-type TimelineGroup from \Drupal\flowdrop_pipeline\Service\RunTimelineBuilder
 * @phpstan-import-type TimelineRow from \Drupal\flowdrop_pipeline\Service\RunTimelineBuilder
 */
#[Group('flowdrop_pipeline')]
class RunTimelineBuilderTest extends UnitTestCase {

  private const LOOP = 'conversation_buffer.1';
  private const REASON = 'flowdrop_node_processor_reason';
  private const INVOKE = 'flowdrop_node_processor_tool_invoke';

  /**
   * A looped run gets before, three iterations and after, in that order.
   */
  public function testIterationsAndOuterGroups(): void {
    $model = $this->build();
    $this->assertTrue($model['looped']);
    $this->assertSame(
      [['before', NULL], ['iteration', 1], ['iteration', 2], ['iteration', 3], ['after', NULL]],
      array_map(static fn (array $g): array => [$g['kind'], $g['iteration']], $model['groups']),
    );
    $this->assertSame(3, $model['groups'][1]['iterations']);
    $this->assertSame([10], $this->ids($model['groups'][0]), 'The once-only user message is before the loop.');
    $this->assertSame([23], $this->ids($model['groups'][4]), 'The final message is after the loop.');
  }

  /**
   * Each tool call sits under the Invoke job of its own iteration.
   */
  public function testToolCallsNestUnderTheirInvoker(): void {
    $model = $this->build();
    $invoke_1 = $this->rowById($model, 7);
    $invoke_2 = $this->rowById($model, 15);
    $this->assertSame([19], array_column($invoke_1['children'], 'id'));
    $this->assertSame([26], array_column($invoke_2['children'], 'id'));
    $this->assertNull($this->findRow($model, 19), 'A nested tool call is not also a top-level row.');
    $this->assertSame(['HTTP Request'], $model['groups'][1]['tools']);
    $this->assertSame(['HTML to Markdown'], $model['groups'][2]['tools']);

    // The child bar starts with its parent and stays inside it.
    $child = $invoke_1['children'][0];
    $this->assertSame($invoke_1['offset'], $child['offset']);
    $this->assertLessThanOrEqual($invoke_1['offset'] + $invoke_1['width'] + 0.001, $child['offset'] + $child['width']);
  }

  /**
   * A tool call with no matching invoker stays a top-level row.
   */
  public function testOrphanToolCallIsKept(): void {
    $jobs = $this->jobs();
    $jobs[] = $this->job(40, 'Lost tool', 'http_request.9', 'http_request', 'completed', 1000, NULL, 5000, [], [
      'tool_invocation' => TRUE,
      'invoked_by' => 'no_such_node.1',
    ]);
    $model = (new RunTimelineBuilder())->build($jobs, 28000000);
    $row = $this->rowById($model, 40);
    $this->assertSame('tools', $row['kind']);
  }

  /**
   * The skipped job is last in its iteration and has no bar.
   */
  public function testSkippedJobIsLastWithNoBar(): void {
    $model = $this->build();
    $iteration_3 = $model['groups'][3]['rows'];
    $last = $iteration_3[count($iteration_3) - 1];
    $this->assertSame(25, $last['id']);
    $this->assertFalse($last['bar']);
    $this->assertSame(0.0, $last['width']);
  }

  /**
   * A buffer without `loops` is placed by loop_iteration or execution order.
   */
  public function testLooplessBufferIsPlacedByOrder(): void {
    $model = $this->build();
    $this->assertContains(17, $this->ids($model['groups'][1]), 'First run: by its execution order.');
    $this->assertContains(27, $this->ids($model['groups'][2]), 'Second run: by its loop_iteration.');
    $this->assertContains(34, $this->ids($model['groups'][3]), 'Third run: by its loop_iteration.');
  }

  /**
   * Bars never add up to more than the run, and orchestration fills the rest.
   */
  public function testPercentagesStayWithinTheRun(): void {
    $model = $this->build();
    $sum = 0.0;
    foreach ($model['groups'] as $group) {
      foreach ($group['rows'] as $row) {
        $sum += $row['width'];
        $this->assertGreaterThanOrEqual(0.0, $row['offset']);
        $this->assertLessThanOrEqual(100.0, $row['offset'] + $row['width'] + 0.001);
      }
    }
    $this->assertLessThanOrEqual(100.0, $sum + 0.001);
    $this->assertEqualsWithDelta(100.0, $sum + $model['orchestration']['width'], 0.01);
    $this->assertSame(28000000, $model['total_us']);
  }

  /**
   * The split counts model, tools and flow once each.
   *
   * Tool calls are not counted on top of their Invoke job.
   */
  public function testTimeSplit(): void {
    $model = $this->build();
    $this->assertSame(1417274 + 17615485 + 6654266, $model['split']['model']);
    $this->assertSame(504665 + 79342, $model['split']['tools']);
    $this->assertSame(28000000, array_sum($model['split']));
    $this->assertTrue($model['show_split']);
  }

  /**
   * Iteration rows drop the " #n" label suffix; other rows keep their label.
   */
  public function testLabelSuffixIsDroppedInIterationsOnly(): void {
    $model = $this->build();
    $this->assertSame('Reason', $this->rowById($model, 4)['label']);
    $this->assertSame('Final Message #1', $this->rowById($model, 23)['label']);
  }

  /**
   * A run without loops is one unnamed group with no time split.
   */
  public function testRunWithoutLoopsIsOneGroup(): void {
    $jobs = [
      $this->job(1, 'Cron', 'entity_trigger.1', 'entity_trigger', 'completed', 100, 1, 7955),
      $this->job(2, 'Prompt Template', 'prompt_template.1', 'prompt_template', 'completed', 100, 2, 6821),
      $this->job(3, 'Messenger', 'messenger.1', 'messenger', 'completed', 100, 3, 287),
    ];
    $model = (new RunTimelineBuilder())->build($jobs, 1000000);
    $this->assertFalse($model['looped']);
    $this->assertCount(1, $model['groups']);
    $this->assertSame('all', $model['groups'][0]['kind']);
    $this->assertSame([1, 2, 3], $this->ids($model['groups'][0]));
    $this->assertFalse($model['show_split']);
    $this->assertSame(0, $model['orchestration']['duration_us'], 'A gap under a second is below resolution.');
  }

  /**
   * Without any execution order, iterations still come before "after".
   *
   * A failed run can leave no job with an order; its loop jobs then create
   * their iteration groups after the "after" group exists.
   */
  public function testGroupOrderWithoutExecutionOrder(): void {
    $jobs = [
      $this->job(1, 'Step #2', 'step.1', 'x', 'failed', 100, NULL, 10, [self::LOOP => 1]),
      $this->job(2, 'Step #1', 'step.1', 'x', 'completed', 100, NULL, 10, [self::LOOP => 0]),
      $this->job(3, 'Done', 'done.1', 'x', 'pending', NULL, NULL, NULL),
    ];
    $model = (new RunTimelineBuilder())->build($jobs);
    $this->assertSame(
      [['iteration', 1], ['iteration', 2], ['after', NULL]],
      array_map(static fn (array $g): array => [$g['kind'], $g['iteration']], $model['groups']),
    );
  }

  /**
   * Jobs without an execution order follow the ordered ones.
   */
  public function testUnorderedJobsFollowOrderedOnes(): void {
    $jobs = [
      $this->job(1, 'Pending', 'b.1', 'x', 'pending', NULL, NULL, NULL),
      $this->job(2, 'Ran', 'a.1', 'x', 'completed', 100, 1, 10),
    ];
    $model = (new RunTimelineBuilder())->build($jobs);
    $this->assertSame([2, 1], $this->ids($model['groups'][0]));
    $this->assertFalse($model['groups'][0]['rows'][1]['bar']);
  }

  /**
   * Builds the model of the fixture run.
   *
   * @return TimelineModel
   *   The model.
   */
  private function build(): array {
    return (new RunTimelineBuilder())->build($this->jobs(), 28000000);
  }

  /**
   * The fixture run, ids shortened, metadata as stored.
   *
   * @return list<array<string, mixed>>
   *   The jobs.
   */
  private function jobs(): array {
    $l = static fn (int $i): array => [self::LOOP => $i];
    $it = static fn (int $i): array => ['loop_iteration' => $i, 'is_loop_iteration' => TRUE];
    $call = ['tool_invocation' => TRUE, 'invoked_by' => 'invoke.1'];
    return [
      $this->job(9, 'Conversation Buffer #1', 'conversation_buffer.1', 'conversation_buffer', 'completed', 90, 1, 31320, $l(0)),
      $this->job(10, 'User Message', 'conversation_buffer.4', 'conversation_buffer', 'completed', 90, 2, 6615),
      $this->job(11, 'Assemble Messages #1', 'message_assemble.1', 'message_assemble', 'completed', 90, 3, 704, $l(0)),
      $this->job(4, 'Reason #1', 'reason.1', self::REASON, 'completed', 90, 4, 1417274, $l(0)),
      $this->job(13, 'Boolean Gateway #1', 'boolean_gateway.1', 'boolean_gateway', 'completed', 92, 5, 1281, $l(0)),
      $this->job(7, 'Invoke tools #1', 'invoke.1', self::INVOKE, 'completed', 92, 7, 504665, $l(0)),
      $this->job(14, 'Boolean Gateway #1', 'boolean_gateway.2', 'boolean_gateway', 'completed', 92, 8, 491, $l(0)),
      $this->job(16, 'Conversation Buffer #1', 'conversation_buffer.2', 'conversation_buffer', 'completed', 92, 9, 17979, $l(0)),
      $this->job(17, 'Conversation Buffer #1', 'conversation_buffer.3', 'conversation_buffer', 'completed', 92, 6, 4382),
      $this->job(23, 'Final Message #1', 'text_output.1', 'text_output', 'completed', 118, 23, 360),
      $this->job(19, 'HTTP Request', 'http_request.1', 'http_request', 'completed', 92, NULL, 353636, [], $call),
      $this->job(20, 'Conversation Buffer #2', 'conversation_buffer.1', 'conversation_buffer', 'completed', 93, 10, 4671, $l(1), $it(1)),
      $this->job(21, 'Assemble Messages #2', 'message_assemble.1', 'message_assemble', 'completed', 93, 11, 1386, $l(1), $it(1)),
      $this->job(22, 'Reason #2', 'reason.1', self::REASON, 'completed', 93, 12, 17615485, $l(1), $it(1)),
      $this->job(24, 'Boolean Gateway #2', 'boolean_gateway.1', 'boolean_gateway', 'completed', 111, 13, 1009, $l(1), $it(1)),
      $this->job(15, 'Invoke tools #2', 'invoke.1', self::INVOKE, 'completed', 111, 15, 79342, $l(1), $it(1)),
      $this->job(27, 'Conversation Buffer #2', 'conversation_buffer.3', 'conversation_buffer', 'completed', 111, 14, 8748, [], $it(1)),
      $this->job(26, 'HTML to Markdown', 'html_to_markdown.1', 'html_to_markdown', 'completed', 111, NULL, 39064, [], $call),
      $this->job(28, 'Boolean Gateway #2', 'boolean_gateway.2', 'boolean_gateway', 'completed', 111, 16, 215, $l(1), $it(1)),
      $this->job(29, 'Conversation Buffer #2', 'conversation_buffer.2', 'conversation_buffer', 'completed', 111, 17, 5456, $l(1), $it(1)),
      $this->job(30, 'Conversation Buffer #3', 'conversation_buffer.1', 'conversation_buffer', 'completed', 111, 18, 3071, $l(2), $it(2)),
      $this->job(31, 'Assemble Messages #3', 'message_assemble.1', 'message_assemble', 'completed', 111, 19, 1209, $l(2), $it(2)),
      $this->job(32, 'Reason #3', 'reason.1', self::REASON, 'completed', 111, 20, 6654266, $l(2), $it(2)),
      $this->job(33, 'Boolean Gateway #3', 'boolean_gateway.1', 'boolean_gateway', 'completed', 118, 21, 1469, $l(2), $it(2)),
      $this->job(25, 'Invoke tools #3', 'invoke.1', self::INVOKE, 'skipped', NULL, 7, NULL, $l(2), $it(2)),
      $this->job(34, 'Conversation Buffer #3', 'conversation_buffer.3', 'conversation_buffer', 'completed', 118, 22, 15789, [], $it(2)),
    ];
  }

  /**
   * One job in the shape build() takes.
   *
   * @param int $id
   *   The job id.
   * @param string $label
   *   The label.
   * @param string $node_id
   *   The node id.
   * @param string $type
   *   The node type id.
   * @param string $status
   *   The status.
   * @param int|null $started
   *   The start time.
   * @param int|null $order
   *   The execution order.
   * @param int|null $us
   *   The execution time in microseconds.
   * @param array<string, int> $loops
   *   The `loops` metadata.
   * @param array<string, mixed> $extra
   *   More metadata.
   *
   * @return array<string, mixed>
   *   The job.
   */
  private function job(int $id, string $label, string $node_id, string $type, string $status, ?int $started, ?int $order, ?int $us, array $loops = [], array $extra = []): array {
    $metadata = ['node_id' => $node_id, 'node_type_id' => $type, 'loops' => $loops] + $extra;
    if ($order !== NULL) {
      $metadata['execution_order'] = $order;
    }
    if ($us !== NULL) {
      $metadata['execution_time_us'] = $us;
    }
    return [
      'id' => $id,
      'label' => $label,
      'node_id' => $node_id,
      'node_type_id' => $type,
      'status' => $status,
      'started' => $started,
      'completed' => NULL,
      'metadata' => $metadata,
    ];
  }

  /**
   * The ids of a group's top-level rows.
   *
   * @param TimelineGroup $group
   *   A group.
   *
   * @return list<int>
   *   The ids.
   */
  private function ids(array $group): array {
    return array_column($group['rows'], 'id');
  }

  /**
   * A top-level row by job id; the test fails when there is none.
   *
   * @param TimelineModel $model
   *   The model.
   * @param int $id
   *   The job id.
   *
   * @return TimelineRow
   *   The row.
   */
  private function rowById(array $model, int $id): array {
    $row = $this->findRow($model, $id);
    if ($row === NULL) {
      throw new \RuntimeException("No top-level row for job $id.");
    }
    return $row;
  }

  /**
   * A top-level row by job id, or NULL.
   *
   * @param TimelineModel $model
   *   The model.
   * @param int $id
   *   The job id.
   *
   * @return TimelineRow|null
   *   The row.
   */
  private function findRow(array $model, int $id): ?array {
    foreach ($model['groups'] as $group) {
      foreach ($group['rows'] as $row) {
        if ($row['id'] === $id) {
          return $row;
        }
      }
    }
    return NULL;
  }

}
