<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Service\Runtime;

/**
 * Resolves a tool's data-wired inputs from a run's job trail.
 *
 * A tool invocation bypasses scheduling — its args come from the model — so
 * an input port an author wired from another node has to be filled from run
 * state by whoever hands the tool over. {@see ScopedToolInvoker} does that at
 * each call for a consumer that invokes its tools itself; a forwarding
 * consumer (the Run Workflow node) does it ONCE, when it runs, and pins the
 * values onto the references it forwards, because the child run has no
 * upstream to resolve them from. Both read the same trail the same way,
 * through this helper.
 *
 * The newest completed job for a node wins: within one run, job IDs are
 * assigned monotonically, so the highest ID is the latest run of that node —
 * which is what a source re-run in a loop iteration should contribute. When
 * several sources feed one port, the source that ran most recently wins,
 * matching how the orchestrator orders multi-source data parents.
 *
 * @internal
 */
final class ConnectedInputResolver {

  /**
   * Indexes a run's completed jobs to each node's latest job id and output.
   *
   * @param iterable<\Drupal\flowdrop_job\FlowDropJobInterface> $completedJobs
   *   The run's completed jobs.
   *
   * @return array<string, array{id: int, output: array<string, mixed>}>
   *   Per source node id, the newest completed job's id and port-keyed output.
   */
  public static function latestOutputsByNode(iterable $completedJobs): array {
    $latest = [];
    foreach ($completedJobs as $job) {
      $nodeId = $job->getNodeId();
      $id = (int) $job->id();
      if (!isset($latest[$nodeId]) || $id > $latest[$nodeId]['id']) {
        $latest[$nodeId] = ['id' => $id, 'output' => $job->getOutputData()];
      }
    }
    return $latest;
  }

  /**
   * Pins a tool's wired inputs from the indexed trail.
   *
   * @param array<string, list<array{node_id: string, port: string}>> $connected
   *   The tool's data-fed input ports and their sources (a ToolRef's
   *   `connected` map).
   * @param array<string, array{id: int, output: array<string, mixed>}> $latest
   *   The trail index from {@see latestOutputsByNode()}.
   *
   * @return array<string, mixed>
   *   Resolved values keyed by target port name — only ports whose source has
   *   produced a matching output this run; a source that has not run resolves
   *   to nothing, so the wire degrades to "no value" rather than a stale one.
   */
  public static function pin(array $connected, array $latest): array {
    $pinned = [];
    foreach ($connected as $targetPort => $sources) {
      $bestId = -1;
      foreach ($sources as $source) {
        $entry = $latest[$source['node_id']] ?? NULL;
        if ($entry === NULL || !array_key_exists($source['port'], $entry['output'])) {
          continue;
        }
        if ($entry['id'] > $bestId) {
          $bestId = $entry['id'];
          $pinned[$targetPort] = $entry['output'][$source['port']];
        }
      }
    }
    return $pinned;
  }

  /**
   * Convenience: index and pin in one step.
   *
   * @param array<string, list<array{node_id: string, port: string}>> $connected
   *   The tool's data-fed input ports and their sources.
   * @param iterable<\Drupal\flowdrop_job\FlowDropJobInterface> $completedJobs
   *   The run's completed jobs.
   *
   * @return array<string, mixed>
   *   Resolved values keyed by target port name.
   */
  public static function pinFromJobs(array $connected, iterable $completedJobs): array {
    return self::pin($connected, self::latestOutputsByNode($completedJobs));
  }

}
