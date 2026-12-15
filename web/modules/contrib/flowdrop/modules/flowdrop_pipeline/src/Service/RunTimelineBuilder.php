<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Service;

use Drupal\flowdrop_job\FlowDropJobInterface;

/**
 * Turns a pipeline's jobs into the grouped run timeline of the pipeline page.
 *
 * The model is plain arrays in, plain arrays out, so it is unit-testable
 * without entities. Grouping uses job metadata and execution order only; a
 * job label is never parsed to decide where a job belongs.
 *
 * - Order: by `execution_order`; jobs without one follow, by `started` then
 *   id. Skipped jobs go last in their group: their `execution_order` can be
 *   stale (copied from the iteration that was skipped).
 * - Groups: "before the loop", one per iteration, "after the loop", from the
 *   `loops` metadata of the run's primary loop (the loop node that the most
 *   jobs carry; nested loops stay inside its iterations). A run without loops
 *   is one unnamed group.
 * - A job with empty `loops` takes its `loop_iteration` when it has one. If
 *   not, and its node ran more than once, it belongs to the iteration whose
 *   execution-order range holds it. A node that ran once goes before the loop
 *   when its order is within the first iteration's range, after it otherwise.
 * - Tool calls (`tool_invocation`) nest under the completed job whose node id
 *   is their `invoked_by`, picking the latest one that started at or before
 *   them. With no match they stay top-level rows, so none is ever lost.
 * - Bars: percentages of the run total, placed one after another in display
 *   order. They are representational, not exact: parallel jobs look
 *   sequential. Nested tool calls sit inside their parent's bar.
 *
 * @phpstan-type TimelineJob array{
 *   id: int,
 *   label: string,
 *   node_id: string,
 *   node_type_id: string,
 *   status: string,
 *   started: int|null,
 *   order: int|null,
 *   loops: array<string, int>,
 *   loop_iteration: int|null,
 *   tool_invocation: bool,
 *   invoked_by: string|null,
 *   skipped: bool,
 *   duration_us: int,
 *   bar: bool,
 * }
 * @phpstan-type TimelineCall array{
 *   id: int,
 *   label: string,
 *   node_id: string,
 *   status: string,
 *   kind: 'model'|'tools'|'flow',
 *   duration_us: int|null,
 *   bar: bool,
 *   offset: float,
 *   width: float,
 * }
 * @phpstan-type TimelineRow array{
 *   id: int,
 *   label: string,
 *   node_id: string,
 *   status: string,
 *   kind: 'model'|'tools'|'flow',
 *   duration_us: int|null,
 *   bar: bool,
 *   offset: float,
 *   width: float,
 *   children: list<TimelineCall>,
 * }
 * @phpstan-type TimelineGroup array{
 *   key: string,
 *   kind: 'all'|'before'|'iteration'|'after',
 *   iteration: int|null,
 *   iterations: int,
 *   duration_us: int,
 *   model_us: int,
 *   tools: list<string>,
 *   rows: list<TimelineRow>,
 * }
 * @phpstan-type TimelineModel array{
 *   total_us: int,
 *   looped: bool,
 *   groups: list<TimelineGroup>,
 *   orchestration: array{duration_us: int, offset: float, width: float},
 *   split: array{model: int, tools: int, flow: int, orchestration: int},
 *   show_split: bool,
 * }
 *
 * @internal
 */
final class RunTimelineBuilder {

  /**
   * The id of the timeline section on the pipeline page.
   */
  public const string TIMELINE_FRAGMENT = 'timeline';

  /**
   * The node type whose time counts as "model" in the time split.
   */
  public const MODEL_NODE_TYPE = 'flowdrop_node_processor_reason';

  /**
   * The node type whose time counts as "tools" in the time split.
   */
  public const TOOL_INVOKE_NODE_TYPE = 'flowdrop_node_processor_tool_invoke';

  /**
   * The resolution of a run's measured length, in microseconds.
   *
   * Started and completed are whole seconds, so a gap below this between the
   * run and its jobs is noise, not orchestration.
   */
  public const RUN_RESOLUTION_US = 1000000;

  /**
   * Turns job entities into the plain arrays build() takes.
   *
   * @param iterable<mixed> $jobs
   *   The pipeline's jobs.
   *
   * @return list<array<string, mixed>>
   *   One array per job, the shape build() documents.
   */
  public static function rowsFromJobs(iterable $jobs): array {
    $rows = [];
    foreach ($jobs as $job) {
      if (!$job instanceof FlowDropJobInterface) {
        continue;
      }
      $metadata = $job->getMetadata();
      $rows[] = [
        'id' => self::toInt($job->id()) ?? 0,
        'label' => self::toString($job->label()),
        'node_id' => $job->getNodeId(),
        'node_type_id' => self::toString($metadata['node_type_id'] ?? $job->get('node_type_id')->target_id),
        'status' => $job->getStatus(),
        'started' => self::toInt($job->get('started')->value),
        'completed' => self::toInt($job->get('completed')->value),
        'metadata' => $metadata,
      ];
    }
    return $rows;
  }

  /**
   * Builds the timeline model.
   *
   * @param array<array<string, mixed>> $jobs
   *   One array per job: `id` (int), `label`, `node_id`, `node_type_id`,
   *   `status`, `started` and `completed` (int|null), and `metadata` (the
   *   decoded job metadata).
   * @param int|null $run_us
   *   The run's measured length in microseconds, if known: for a finished
   *   run, (completed - started) in whole seconds. It is used only when it
   *   exceeds the summed top-level job time by at least RUN_RESOLUTION_US;
   *   otherwise the total is that sum and orchestration is zero.
   *
   * @return TimelineModel
   *   - total_us: the length the bars are percentages of.
   *   - looped: whether the run had loop iterations.
   *   - groups: in display order; `iteration` is 1-based, `tools` lists the
   *     labels of the tool calls in the group.
   *   - each row: `kind` is the time-split bucket, `offset` and `width` are
   *     percentages of total_us, `bar` is FALSE for skipped jobs and jobs
   *     with no measured time, `children` are its nested tool calls.
   *   - orchestration: the run total minus the top-level job time.
   *   - split: model, tools, flow and orchestration in microseconds.
   *   - show_split: whether the split is worth showing (loops or tool calls).
   */
  public function build(array $jobs, ?int $run_us = NULL): array {
    $normalized = [];
    foreach ($jobs as $job) {
      $normalized[] = self::normalize($job);
    }

    // Tool calls are attached to their invoker first, so the rest of the
    // model only sees top-level jobs.
    [$top, $children, $tool_call_count] = $this->nestToolCalls($normalized);

    $loop = $this->primaryLoop($top);
    $groups = $loop === NULL ? ['all' => $top] : $this->groupByIteration($top, $loop);
    foreach ($groups as $key => $rows) {
      usort($rows, self::compare(...));
      $groups[$key] = $rows;
    }

    $top_us = 0;
    foreach ($top as $job) {
      if ($job['bar']) {
        $top_us += $job['duration_us'];
      }
    }
    $total = max($top_us, 1);
    if ($run_us !== NULL && $run_us - $top_us >= self::RUN_RESOLUTION_US) {
      $total = $run_us;
    }

    $iterations = 0;
    foreach (array_keys($groups) as $key) {
      if (str_starts_with($key, 'iteration:')) {
        $iterations++;
      }
    }

    $split = ['model' => 0, 'tools' => 0, 'flow' => 0, 'orchestration' => 0];
    $cursor = 0;
    $out_groups = [];
    foreach ($groups as $key => $rows) {
      $kind = match (TRUE) {
        $key === 'all', $key === 'before', $key === 'after' => $key,
        default => 'iteration',
      };
      $duration_us = 0;
      $model_us = 0;
      $tools = [];
      $out_rows = [];
      foreach ($rows as $job) {
        $offset_us = $cursor;
        $row = $this->row($job, $offset_us, $total, $kind === 'iteration');
        if ($job['bar']) {
          $cursor += $job['duration_us'];
          $duration_us += $job['duration_us'];
          $split[$row['kind']] += $job['duration_us'];
          if ($row['kind'] === 'model') {
            $model_us += $job['duration_us'];
          }
        }
        if ($job['tool_invocation']) {
          $tools[] = $row['label'];
        }
        $calls = [];
        $call_cursor = $offset_us;
        $row_end = $offset_us + ($job['bar'] ? $job['duration_us'] : 0);
        foreach ($children[$job['id']] ?? [] as $call) {
          $call_row = $this->row($call, min($call_cursor, $row_end), $total, FALSE, $row_end);
          $call_cursor += $call['duration_us'];
          $tools[] = $call_row['label'];
          unset($call_row['children']);
          $calls[] = $call_row;
        }
        $row['children'] = $calls;
        $out_rows[] = $row;
      }
      $out_groups[] = [
        'key' => $key,
        'kind' => $kind,
        'iteration' => $kind === 'iteration' ? ((int) substr($key, 10)) + 1 : NULL,
        'iterations' => $iterations,
        'duration_us' => $duration_us,
        'model_us' => $model_us,
        'tools' => array_values(array_unique($tools)),
        'rows' => $out_rows,
      ];
    }

    $orchestration_us = $total - $top_us;
    $split['orchestration'] = $orchestration_us;
    $top_pct = self::pct($top_us, $total);

    return [
      'total_us' => $total,
      'looped' => $loop !== NULL,
      'groups' => $out_groups,
      'orchestration' => [
        'duration_us' => $orchestration_us,
        'offset' => $top_pct,
        'width' => round(100 - $top_pct, 3),
      ],
      'split' => $split,
      'show_split' => $loop !== NULL || $tool_call_count > 0,
    ];
  }

  /**
   * Pulls the fields the model needs out of one job array.
   *
   * @param array<string, mixed> $job
   *   A job as build() takes it.
   *
   * @return TimelineJob
   *   The normalized job.
   */
  private static function normalize(array $job): array {
    $m = is_array($job['metadata'] ?? NULL) ? $job['metadata'] : [];
    $started = self::toInt($job['started'] ?? NULL);
    $completed = self::toInt($job['completed'] ?? NULL);
    $us = self::toInt($m['execution_time_us'] ?? NULL);
    if ($us === NULL && $started !== NULL && $completed !== NULL) {
      $us = ($completed - $started) * 1000000;
    }
    $loops = [];
    if (is_array($m['loops'] ?? NULL)) {
      foreach ($m['loops'] as $loop => $iteration) {
        $iteration = self::toInt($iteration);
        if ($iteration !== NULL) {
          $loops[(string) $loop] = $iteration;
        }
      }
    }
    $status = self::toString($job['status'] ?? NULL);
    $invoked_by = $m['invoked_by'] ?? NULL;
    return [
      'id' => self::toInt($job['id'] ?? NULL) ?? 0,
      'label' => self::toString($job['label'] ?? NULL),
      'node_id' => self::toString($job['node_id'] ?? $m['node_id'] ?? NULL),
      'node_type_id' => self::toString($job['node_type_id'] ?? $m['node_type_id'] ?? NULL),
      'status' => $status,
      'started' => $started,
      'order' => self::toInt($m['execution_order'] ?? NULL),
      'loops' => $loops,
      'loop_iteration' => self::toInt($m['loop_iteration'] ?? NULL),
      'tool_invocation' => !empty($m['tool_invocation']),
      'invoked_by' => is_string($invoked_by) ? $invoked_by : NULL,
      'skipped' => $status === 'skipped',
      'duration_us' => max(0, $us ?? 0),
      'bar' => $status !== 'skipped' && $us !== NULL,
    ];
  }

  /**
   * Nests each tool call under the job that invoked it.
   *
   * @param list<TimelineJob> $jobs
   *   Normalized jobs.
   *
   * @return array{0: list<TimelineJob>, 1: array<int, list<TimelineJob>>, 2: int}
   *   The top-level jobs, the tool calls keyed by their parent's id, and the
   *   number of tool calls.
   */
  private function nestToolCalls(array $jobs): array {
    $by_node = [];
    foreach ($jobs as $job) {
      if (!$job['tool_invocation'] && $job['status'] === 'completed') {
        $by_node[$job['node_id']][] = $job;
      }
    }

    $top = [];
    $children = [];
    $count = 0;
    foreach ($jobs as $job) {
      if (!$job['tool_invocation']) {
        $top[] = $job;
        continue;
      }
      $count++;
      $parent = NULL;
      foreach ($by_node[$job['invoked_by'] ?? ''] ?? [] as $candidate) {
        // The latest invoker that started at or before the call. Ties on the
        // second go to the higher id, and an invoker created after the call
        // cannot have made it.
        if ($candidate['id'] > $job['id']) {
          continue;
        }
        if ($job['started'] !== NULL && $candidate['started'] !== NULL && $candidate['started'] > $job['started']) {
          continue;
        }
        if ($parent === NULL || [$candidate['started'], $candidate['id']] > [$parent['started'], $parent['id']]) {
          $parent = $candidate;
        }
      }
      if ($parent === NULL) {
        $top[] = $job;
        continue;
      }
      $children[$parent['id']][] = $job;
    }
    foreach ($children as $id => $calls) {
      usort($calls, static fn (array $a, array $b): int => ($a['started'] ?? PHP_INT_MAX) <=> ($b['started'] ?? PHP_INT_MAX)
        ?: $a['id'] <=> $b['id']);
      $children[$id] = $calls;
    }
    return [$top, $children, $count];
  }

  /**
   * The loop node most jobs carry in their `loops`, or NULL for no loops.
   *
   * @param list<TimelineJob> $jobs
   *   Normalized top-level jobs.
   *
   * @return string|null
   *   The loop node id.
   */
  private function primaryLoop(array $jobs): ?string {
    $counts = [];
    foreach ($jobs as $job) {
      foreach (array_keys($job['loops']) as $loop) {
        $counts[$loop] = ($counts[$loop] ?? 0) + 1;
      }
    }
    if ($counts === []) {
      return NULL;
    }
    arsort($counts);
    return (string) array_key_first($counts);
  }

  /**
   * Sorts top-level jobs into before, iteration and after groups.
   *
   * @param list<TimelineJob> $jobs
   *   Normalized top-level jobs.
   * @param string $loop
   *   The primary loop node.
   *
   * @return array<string, list<TimelineJob>>
   *   Groups keyed `before`, `iteration:<n>` (0-based, ascending) and
   *   `after`; an empty before or after group is left out.
   */
  private function groupByIteration(array $jobs, string $loop): array {
    // The execution-order range of each iteration, from the jobs that carry
    // the loop. Skipped jobs are left out: their order can be stale.
    $ranges = [];
    foreach ($jobs as $job) {
      if (isset($job['loops'][$loop]) && !$job['skipped'] && $job['order'] !== NULL) {
        $i = $job['loops'][$loop];
        $ranges[$i] = [
          min($ranges[$i][0] ?? PHP_INT_MAX, $job['order']),
          max($ranges[$i][1] ?? PHP_INT_MIN, $job['order']),
        ];
      }
    }
    ksort($ranges);
    $first = $ranges === [] ? NULL : reset($ranges);

    $runs = [];
    foreach ($jobs as $job) {
      $runs[$job['node_id']] = ($runs[$job['node_id']] ?? 0) + 1;
    }

    /** @var array<string, list<TimelineJob>> $groups */
    $groups = ['before' => []];
    foreach (array_keys($ranges) as $i) {
      $groups['iteration:' . $i] = [];
    }
    $groups['after'] = [];

    foreach ($jobs as $job) {
      $key = $this->iterationKey($job, $loop, $ranges, $runs[$job['node_id']] > 1);
      if ($key === NULL) {
        $in_first = $job['order'] !== NULL && $first !== NULL && $job['order'] <= $first[1];
        $key = $in_first ? 'before' : 'after';
      }
      $groups[$key][] = $job;
    }
    // A loop job without an execution order adds its iteration group only
    // now, after "after"; put every group back in display order.
    $ordered = ($groups['before'] ?? []) === [] ? [] : ['before' => $groups['before']];
    $iteration_keys = array_values(array_filter(array_keys($groups), static fn (string $key): bool => str_starts_with($key, 'iteration:')));
    usort($iteration_keys, static fn (string $a, string $b): int => (int) substr($a, 10) <=> (int) substr($b, 10));
    foreach ($iteration_keys as $key) {
      $ordered[$key] = $groups[$key];
    }
    if (($groups['after'] ?? []) !== []) {
      $ordered['after'] = $groups['after'];
    }
    return $ordered;
  }

  /**
   * The iteration group a job belongs to, or NULL when it is outside the loop.
   *
   * @param array<string, mixed> $job
   *   A normalized job.
   * @param string $loop
   *   The primary loop node.
   * @param array<int, array{0: int, 1: int}> $ranges
   *   The execution-order range of each 0-based iteration.
   * @param bool $repeated
   *   Whether the job's node ran more than once in this run.
   *
   * @phpstan-param TimelineJob $job
   *
   * @return string|null
   *   The group key, or NULL.
   */
  private function iterationKey(array $job, string $loop, array $ranges, bool $repeated): ?string {
    if (isset($job['loops'][$loop])) {
      return 'iteration:' . $job['loops'][$loop];
    }
    if ($job['loops'] !== []) {
      // It carries only another loop: a sibling loop outside the primary one.
      return NULL;
    }
    if ($job['loop_iteration'] !== NULL && isset($ranges[$job['loop_iteration']])) {
      return 'iteration:' . $job['loop_iteration'];
    }
    if ($repeated && $job['order'] !== NULL && !$job['skipped']) {
      foreach ($ranges as $i => [$min, $max]) {
        if ($job['order'] >= $min && $job['order'] <= $max) {
          return 'iteration:' . $i;
        }
      }
    }
    return NULL;
  }

  /**
   * The display order within a group.
   *
   * @param array<string, mixed> $a
   *   A normalized job.
   * @param array<string, mixed> $b
   *   Another one.
   *
   * @phpstan-param TimelineJob $a
   * @phpstan-param TimelineJob $b
   *
   * @return int
   *   The comparison.
   */
  private static function compare(array $a, array $b): int {
    return [$a['skipped'], $a['order'] === NULL, $a['order'] ?? 0, $a['started'] ?? PHP_INT_MAX, $a['id']]
      <=> [$b['skipped'], $b['order'] === NULL, $b['order'] ?? 0, $b['started'] ?? PHP_INT_MAX, $b['id']];
  }

  /**
   * One timeline row.
   *
   * @param array<string, mixed> $job
   *   A normalized job.
   * @param int $offset_us
   *   Where its bar starts, in microseconds from the run start.
   * @param int $total
   *   The run total in microseconds.
   * @param bool $in_iteration
   *   Whether the row sits in an iteration group; then a trailing " #n" in
   *   the label is dropped, since the group header says which iteration.
   * @param int|null $limit_us
   *   For a nested row, where the parent's bar ends; the bar is clipped there.
   *
   * @phpstan-param TimelineJob $job
   *
   * @return TimelineRow
   *   The row, with no children yet.
   */
  private function row(array $job, int $offset_us, int $total, bool $in_iteration, ?int $limit_us = NULL): array {
    $end = $offset_us + ($job['bar'] ? $job['duration_us'] : 0);
    if ($limit_us !== NULL) {
      $end = min($end, $limit_us);
    }
    $offset = self::pct($offset_us, $total);
    return [
      'id' => $job['id'],
      'label' => $in_iteration ? (string) preg_replace('/ #\d+$/', '', $job['label']) : $job['label'],
      'node_id' => $job['node_id'],
      'status' => $job['status'],
      'kind' => $this->kind($job),
      'duration_us' => $job['bar'] || $job['duration_us'] > 0 ? $job['duration_us'] : NULL,
      'bar' => $job['bar'],
      'offset' => $job['bar'] ? $offset : 0.0,
      'width' => $job['bar'] ? round(self::pct($end, $total) - $offset, 3) : 0.0,
      'children' => [],
    ];
  }

  /**
   * The time-split bucket of a job.
   *
   * @param array<string, mixed> $job
   *   A normalized job.
   *
   * @phpstan-param TimelineJob $job
   *
   * @return 'model'|'tools'|'flow'
   *   The bucket.
   */
  private function kind(array $job): string {
    if ($job['node_type_id'] === self::MODEL_NODE_TYPE) {
      return 'model';
    }
    if ($job['node_type_id'] === self::TOOL_INVOKE_NODE_TYPE || $job['tool_invocation']) {
      return 'tools';
    }
    return 'flow';
  }

  /**
   * A share of the total as a percentage, three decimals.
   */
  private static function pct(int $us, int $total): float {
    return round(min($us, $total) / $total * 100, 3);
  }

  /**
   * An integer from a stored scalar, or NULL.
   */
  private static function toInt(mixed $value): ?int {
    if (is_int($value)) {
      return $value;
    }
    if (is_float($value) && is_finite($value)) {
      return (int) round($value);
    }
    return is_string($value) && preg_match('/^-?\d+$/', $value) === 1 ? (int) $value : NULL;
  }

  /**
   * A string from a stored scalar; anything else becomes ''.
   */
  private static function toString(mixed $value): string {
    return is_string($value) || is_int($value) || is_float($value) || $value instanceof \Stringable ? (string) $value : '';
  }

}
