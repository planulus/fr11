<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface;

/**
 * Turns a workflow snapshot into the model of the snapshot page.
 *
 * The node list is plain arrays in, plain arrays out (nodeList()), so the
 * grouping rules are unit-testable without entities. Only resolveRun() and
 * runNodes() touch storage.
 *
 * - The run: the pipeline whose `snapshot_id` is this snapshot, else the one
 *   named by `snapshot_metadata.pipeline_id` when it exists. Nothing else is
 *   read for it: a thread ID or a stored label is never parsed for an ID.
 * - Order: by `executionOrder`; states without one go last, by key.
 * - State keys: a trailing `:<digits>` marks loop iteration n+1, so
 *   `conversation_buffer.1:2` is iteration 3 of node `conversation_buffer.1`.
 *   That is the state-key format, not a label.
 * - Loop body: the node IDs that appear with such a suffix; their bare
 *   state is iteration 1. Any other state joins the iteration whose
 *   execution-order range holds it; in a gap between two ranges, the
 *   iteration before the gap; otherwise it goes before or after the loop.
 * - Labels come from the linked run's jobs by node ID, with the ` #n` suffix
 *   the job labels carry removed; without a run the node ID is shown.
 * - A job link is kept only when `metadata.job_id` names a job of the linked
 *   run.
 *
 * @phpstan-type NodeRow array{
 *   key: string,
 *   node_id: string,
 *   iteration: int|null,
 *   order: int|null,
 *   status: string,
 *   label: string,
 *   injected: bool,
 *   error: string|null,
 *   job_id: int|null,
 *   current: bool,
 * }
 * @phpstan-type NodeGroup array{
 *   key: string,
 *   kind: 'all'|'before'|'iteration'|'after',
 *   iteration: int|null,
 *   rows: list<NodeRow>,
 * }
 * @phpstan-type NodeList array{
 *   looped: bool,
 *   iterations: int,
 *   total: int,
 *   completed: int,
 *   groups: list<NodeGroup>,
 * }
 * @phpstan-type RunNodes array<string, array{label: string, job_ids: list<int>}>
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class SnapshotPresenter {

  /**
   * Seconds a running or paused snapshot may go unchanged before the age note.
   */
  public const STALE_AFTER = 86400;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * The run this snapshot records, from the two recorded links only.
   *
   * @param \Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface $snapshot
   *   The snapshot.
   *
   * @return \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface|null
   *   The pipeline whose `snapshot_id` is the snapshot (the lowest ID if
   *   several), else the one named by `snapshot_metadata.pipeline_id`, else
   *   NULL. Access is not checked here; the page decides what to link.
   */
  public function resolveRun(FlowDropWorkflowSnapshotInterface $snapshot): ?FlowDropPipelineInterface {
    $storage = $this->entityTypeManager->getStorage('flowdrop_pipeline');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('snapshot_id', $snapshot->id())
      ->sort('id')
      ->range(0, 1)
      ->execute();
    $id = $ids === [] ? NULL : reset($ids);
    if ($id === NULL) {
      $named = $snapshot->getSnapshotMetadata()['pipeline_id'] ?? NULL;
      $id = is_int($named) || (is_string($named) && ctype_digit($named)) ? (string) $named : NULL;
    }
    if ($id === NULL) {
      return NULL;
    }
    $pipeline = $storage->load($id);
    return $pipeline instanceof FlowDropPipelineInterface ? $pipeline : NULL;
  }

  /**
   * The labels and job IDs of a run, by node ID, for nodeList().
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface|null $run
   *   The linked run, or NULL.
   *
   * @return RunNodes
   *   Per node ID: the label of its first job (lowest ID), ` #n` removed,
   *   and the IDs of all its jobs in the run, ascending.
   */
  public function runNodes(?FlowDropPipelineInterface $run): array {
    if ($run === NULL) {
      return [];
    }
    $jobs = [];
    foreach ($run->getJobs() as $job) {
      $id = $job->id();
      if ($job instanceof FlowDropJobInterface && is_numeric($id)) {
        $jobs[(int) $id] = $job;
      }
    }
    // getJobs() sorts by priority; the label comes from the node's first job.
    ksort($jobs);
    $nodes = [];
    foreach ($jobs as $id => $job) {
      $node_id = $job->getNodeId();
      if ($node_id === '') {
        continue;
      }
      $nodes[$node_id] ??= [
        'label' => (string) preg_replace('/ #\d+$/', '', (string) $job->label()),
        'job_ids' => [],
      ];
      $nodes[$node_id]['job_ids'][] = $id;
    }
    return $nodes;
  }

  /**
   * Builds the grouped node list.
   *
   * @param array<array-key, mixed> $node_states
   *   The snapshot's node states, keyed by state key.
   * @param RunNodes $run_nodes
   *   The linked run's nodes (runNodes()); empty without a run.
   * @param string $current_node_id
   *   The node the snapshot stopped at, or ''.
   *
   * @return NodeList
   *   - looped: whether any state key carries an iteration suffix.
   *   - iterations: the number of loop iterations (0 without a loop).
   *   - total / completed: state counts.
   *   - groups: in display order; one 'all' group without a loop, otherwise
   *     'before', one 'iteration' group per iteration (1-based), 'after',
   *     each present only when it has rows.
   */
  public static function nodeList(array $node_states, array $run_nodes, string $current_node_id = ''): array {
    $run_jobs = [];
    foreach ($run_nodes as $node) {
      foreach ($node['job_ids'] as $job_id) {
        $run_jobs[$job_id] = TRUE;
      }
    }

    $rows = [];
    foreach ($node_states as $key => $state) {
      if (!is_array($state)) {
        continue;
      }
      $key = (string) $key;
      [$node_id, $suffix] = self::splitKey($key);
      $job_id = self::toInt(is_array($state['metadata'] ?? NULL) ? ($state['metadata']['job_id'] ?? NULL) : NULL);
      $status = $state['status'] ?? NULL;
      $rows[] = [
        'key' => $key,
        'node_id' => $node_id,
        // Resolved below, once the loop body is known.
        'iteration' => $suffix === NULL ? NULL : $suffix + 1,
        'order' => self::toInt($state['executionOrder'] ?? NULL),
        'status' => is_string($status) && $status !== '' ? $status : 'unknown',
        'label' => $run_nodes[$node_id]['label'] ?? $node_id,
        'injected' => !empty($state['injected']),
        'error' => self::errorText($state['error'] ?? NULL),
        'job_id' => $job_id !== NULL && isset($run_jobs[$job_id]) ? $job_id : NULL,
        'current' => FALSE,
      ];
    }
    usort($rows, self::compare(...));

    $body = [];
    foreach ($rows as $row) {
      if ($row['iteration'] !== NULL) {
        $body[$row['node_id']] = TRUE;
      }
    }
    foreach ($rows as &$row) {
      if ($row['iteration'] === NULL && isset($body[$row['node_id']])) {
        $row['iteration'] = 1;
      }
    }
    unset($row);

    $rows = self::markCurrent($rows, $current_node_id);
    $completed = count(array_filter($rows, static fn(array $row): bool => $row['status'] === 'completed'));

    if ($body === []) {
      return [
        'looped' => FALSE,
        'iterations' => 0,
        'total' => count($rows),
        'completed' => $completed,
        'groups' => $rows === [] ? [] : [['key' => 'all', 'kind' => 'all', 'iteration' => NULL, 'rows' => $rows]],
      ];
    }

    // The execution-order range of each iteration, from its body states.
    $ranges = [];
    foreach ($rows as $row) {
      if ($row['iteration'] === NULL || $row['order'] === NULL) {
        continue;
      }
      $range = $ranges[$row['iteration']] ?? [$row['order'], $row['order']];
      $ranges[$row['iteration']] = [min($range[0], $row['order']), max($range[1], $row['order'])];
    }
    ksort($ranges);
    $first = $ranges === [] ? NULL : $ranges[array_key_first($ranges)][0];
    $last = $ranges === [] ? NULL : max(array_column($ranges, 1));

    $before = [];
    $after = [];
    $iterations = [];
    foreach ($rows as $row) {
      if ($row['iteration'] === NULL && $row['order'] !== NULL && $first !== NULL && $row['order'] >= $first && $row['order'] <= $last) {
        // Inside the loop: the iteration whose range holds it, or, in a gap
        // between two ranges, the iteration that ran before it.
        foreach ($ranges as $iteration => [$low]) {
          if ($row['order'] >= $low) {
            $row['iteration'] = $iteration;
          }
        }
      }
      if ($row['iteration'] !== NULL) {
        $iterations[$row['iteration']][] = $row;
      }
      elseif ($row['order'] !== NULL && $first !== NULL && $row['order'] < $first) {
        $before[] = $row;
      }
      else {
        $after[] = $row;
      }
    }
    ksort($iterations);

    $groups = [];
    if ($before !== []) {
      $groups[] = ['key' => 'before', 'kind' => 'before', 'iteration' => NULL, 'rows' => $before];
    }
    foreach ($iterations as $iteration => $group_rows) {
      $groups[] = [
        'key' => 'iteration-' . $iteration,
        'kind' => 'iteration',
        'iteration' => $iteration,
        'rows' => $group_rows,
      ];
    }
    if ($after !== []) {
      $groups[] = ['key' => 'after', 'kind' => 'after', 'iteration' => NULL, 'rows' => $after];
    }

    return [
      'looped' => TRUE,
      'iterations' => $iterations === [] ? 0 : max(array_keys($iterations)),
      'total' => count($rows),
      'completed' => $completed,
      'groups' => $groups,
    ];
  }

  /**
   * The node the snapshot stopped at.
   *
   * @param \Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface $snapshot
   *   The snapshot.
   *
   * @return string
   *   `current_node_id`, else `snapshot_metadata.current_node_id`, else ''.
   */
  public static function currentNodeId(FlowDropWorkflowSnapshotInterface $snapshot): string {
    $current = $snapshot->getCurrentNodeId();
    if ($current !== '') {
      return $current;
    }
    $named = $snapshot->getSnapshotMetadata()['current_node_id'] ?? NULL;
    return is_string($named) ? $named : '';
  }

  /**
   * Whether an unfinished snapshot has gone unchanged for too long.
   *
   * @param string $status
   *   The stored snapshot status.
   * @param int $changed
   *   The snapshot's changed time.
   * @param int $now
   *   The current time.
   *
   * @return bool
   *   TRUE for a running or paused snapshot unchanged for over a day.
   */
  public static function isStale(string $status, int $changed, int $now): bool {
    return in_array($status, [WorkflowSnapshot::STATUS_RUNNING, WorkflowSnapshot::STATUS_PAUSED], TRUE)
      && $now - $changed > self::STALE_AFTER;
  }

  /**
   * Splits a state key into node ID and iteration suffix.
   *
   * @return array{0: string, 1: int|null}
   *   The node ID and the suffix number, or NULL without one.
   */
  private static function splitKey(string $key): array {
    if (preg_match('/^(.+):(\d+)$/', $key, $m) === 1) {
      return [$m[1], (int) $m[2]];
    }
    return [$key, NULL];
  }

  /**
   * Marks the state the snapshot stopped at.
   *
   * The state whose key is the current node ID, else the last state (in
   * display order) of that node.
   *
   * @param list<NodeRow> $rows
   *   Rows in display order.
   * @param string $current
   *   The current node ID, or ''.
   *
   * @return list<NodeRow>
   *   The rows, at most one marked current.
   */
  private static function markCurrent(array $rows, string $current): array {
    if ($current === '') {
      return $rows;
    }
    $index = NULL;
    foreach ($rows as $i => $row) {
      if ($row['key'] === $current) {
        $index = $i;
        break;
      }
      if ($row['node_id'] === $current) {
        $index = $i;
      }
    }
    if ($index === NULL) {
      return $rows;
    }
    $marked = [];
    foreach ($rows as $i => $row) {
      $row['current'] = $i === $index;
      $marked[] = $row;
    }
    return $marked;
  }

  /**
   * Orders rows by execution order; rows without one go last, by key.
   *
   * @param NodeRow $a
   *   A row.
   * @param NodeRow $b
   *   Another row.
   */
  private static function compare(array $a, array $b): int {
    if ($a['order'] !== NULL && $b['order'] !== NULL && $a['order'] !== $b['order']) {
      return $a['order'] <=> $b['order'];
    }
    if (($a['order'] === NULL) !== ($b['order'] === NULL)) {
      return $a['order'] === NULL ? 1 : -1;
    }
    return strnatcmp($a['key'], $b['key']);
  }

  /**
   * The error of a state as text.
   */
  private static function errorText(mixed $error): ?string {
    return match (TRUE) {
      $error === NULL, $error === '', $error === FALSE => NULL,
      is_scalar($error) => (string) $error,
      default => (string) json_encode($error, JSON_UNESCAPED_SLASHES),
    };
  }

  /**
   * An integer from an int or a digit string, else NULL.
   */
  private static function toInt(mixed $value): ?int {
    return match (TRUE) {
      is_int($value) => $value,
      is_string($value) && ctype_digit($value) => (int) $value,
      default => NULL,
    };
  }

}
