<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_stategraph\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop\DTO\LoopMap;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_stategraph\Service\StateGraphOrchestrator;

/**
 * A loop round that ends retires the body jobs still waiting on it.
 *
 * The staleness barrier (SG-19/SG-20) reads a job's `loops` stamp as the round
 * the job executes in. StateGraph mints jobs on dispatch and absorbs a dispatch
 * into any existing job for the node, so a job minted for an arm the round did
 * NOT take — the dispatch loop mints one for every target of a completed node,
 * active branch or not — sat IDLE with the old round's stamp and was reused by
 * the next round that DID take the arm. That ran round N+1's work under round
 * N's stamp; the consumer minted after it carried the right stamp, saw its only
 * in-loop source as round-behind, and failed under SG-20 with nothing upstream
 * left to wait for. Field report #3592443: a Reflexion agent whose tool branch
 * was skipped on one round and taken on the next.
 *
 * The rule (SG-21): when a loop re-enters, every IDLE or PENDING job of a node
 * in its body whose stamp is behind the new round is skipped then and there,
 * and a dispatch never absorbs into a job from an older round.
 *
 * @group flowdrop_stategraph
 */
class StateGraphSupersededRoundJobsTest extends WorkflowExecutionTestBase {

  /**
   * An arm taken, untaken, then taken again runs each time at its own round.
   *
   * ForEach over three items is the head; `if_else` sends index 1 straight
   * back to the head and every other index down the arm `probe` → `collector`
   * → head. `collector` has a single data edge and no trigger edge, which is
   * the SG-20 candidate shape. Round 1 leaves an idle round-1 `probe` job
   * behind (minted as the untaken False target of the round-1 gateway); round
   * 2 used to run inside it and fail `collector`.
   *
   * Covers spec-registry: SG-21 (re-entry retires the round's leftover body
   * jobs; no cross-round absorb), SG-20 (the verdict no longer fires on a
   * source that did run this round).
   */
  public function testAnArmSkippedOnOneRoundRunsCleanlyOnTheNext(): void {
    $workflow = $this->createStateGraphWorkflow('sg_superseded_round', [
      $this->repeatNode('seed', 'item', 3),
      // `current_index` is not exposed by default; the router reads it.
      $this->node('fe', 'foreach', [
        'ports' => ['outputs' => [['id' => 'current_index', 'exposed' => TRUE]]],
      ], ['name' => 'ForEach Loop', 'category' => 'logic']),
      $this->node('router', 'if_else', [
        'matchText' => '1',
        'operator' => 'equals',
      ], ['name' => 'If/Else', 'type' => 'gateway', 'category' => 'logic']),
      $this->loggerNode('probe', 'probing'),
      $this->loggerNode('collector', 'collecting'),
    ], [
      $this->edge('seed', 'items', 'fe', 'items'),
      $this->edge('fe', 'current_index', 'router', 'data'),
      // Every index but 1 takes the arm. Listed BEFORE the loopback so that
      // the round-1 dispatch mints the untaken arm's idle job before the same
      // dispatch re-enters the head — the order the field report had.
      $this->edge('router', 'False', 'probe', 'trigger'),
      // Index 1 re-enters directly: the arm above is NOT taken that round.
      $this->edge('router', 'True', 'fe', 'loop_back'),
      $this->edge('probe', 'message', 'collector', 'message'),
      $this->edge('collector', 'message', 'fe', 'loop_back'),
    ], [
      'stategraph' => [
        'checkpointer_type' => 'memory',
        'create_checkpoints' => TRUE,
        // ORC-10 counts scheduler passes, not rounds; three rounds of this
        // body take eleven.
        'max_iterations' => 40,
      ],
    ]);

    $result = $this->launchAndWait($workflow);
    $pipeline = $this->loadPipeline($result->pipelineId);

    $this->assertSame(PipelineStatus::Completed->value, $result->status,
      'The run must complete; the arm taken again on round 2 must not fail its consumer: '
      . $this->jobTrail($pipeline));
    $this->assertSame([], $this->nodesWithStatus($pipeline, JobStatus::Failed),
      'No job may fail: ' . $this->jobTrail($pipeline));

    $this->assertSame([0, 2], $this->completedRoundsOf($pipeline, 'probe'),
      'probe runs on rounds 0 and 2, each under its own round stamp.');
    $this->assertSame([0, 2], $this->completedRoundsOf($pipeline, 'collector'),
      'collector runs on rounds 0 and 2 — the round-2 run is the one SG-20 used to fail.');

    // The idle round-1 probe job the untaken arm left behind was retired when
    // round 2 began, not reused by it and not left for the end-of-run sweep.
    $retired = [];
    foreach ($pipeline->getJobsByStatus(JobStatus::Skipped->value) as $job) {
      if ($job->getNodeId() === 'probe') {
        $retired[] = [
          $job->getMetadataValue(LoopMap::JOB_METADATA_KEY),
          $job->getMetadataValue(StateGraphOrchestrator::SKIP_REASON_KEY),
        ];
      }
    }
    $this->assertSame(
      [[['fe' => 1], StateGraphOrchestrator::SKIP_REASON_SUPERSEDED_ROUND]],
      $retired,
      'Exactly the round-1 probe job is skipped, and it says why: ' . $this->jobTrail($pipeline),
    );
  }

  /**
   * Rounds (on the `fe` loop) of a node's completed jobs, in job order.
   *
   * @return list<int>
   *   The rounds.
   */
  private function completedRoundsOf(FlowDropPipelineRuntimeInterface $pipeline, string $nodeId): array {
    $jobs = [];
    foreach ($pipeline->getJobsByStatus(JobStatus::Completed->value) as $job) {
      if ($job->getNodeId() === $nodeId) {
        $jobs[(int) $job->id()] = $job;
      }
    }
    ksort($jobs);
    $rounds = [];
    foreach ($jobs as $job) {
      $stamp = $job->getMetadataValue(LoopMap::JOB_METADATA_KEY);
      $rounds[] = is_array($stamp) && isset($stamp['fe']) && is_int($stamp['fe']) ? $stamp['fe'] : -1;
    }
    return $rounds;
  }

  /**
   * Node ids of the jobs in one status.
   *
   * @return list<string>
   *   The node ids.
   */
  private function nodesWithStatus(FlowDropPipelineRuntimeInterface $pipeline, JobStatus $status): array {
    $ids = [];
    foreach ($pipeline->getJobsByStatus($status->value) as $job) {
      $ids[] = $job->getNodeId();
    }
    return $ids;
  }

}
