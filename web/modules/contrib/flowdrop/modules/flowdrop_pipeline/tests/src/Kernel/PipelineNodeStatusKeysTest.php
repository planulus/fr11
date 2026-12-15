<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Controller\PipelineApiController;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Pins the read path of the live pipeline polling payload.
 *
 * Two claims, both consumed by the editor and neither previously tested:
 *
 * - `node_statuses` is keyed by the WORKFLOW node id — the same id the canvas
 *   holds — because the editor resolves each badge with
 *   `node_statuses[node.id]`. A key derived from anything else (the job
 *   entity id, the node-type id, an iteration-suffixed id) would silently
 *   resolve every node to "idle".
 * - The whole payload is read from PERSISTED entity state, so a status the
 *   caller never observed being written is still reported, and a fresh
 *   controller in a fresh request reports the same thing. No in-memory
 *   tracker participates.
 *
 * Covers spec-registry: PIPE-4 (node_statuses keys are the workflow node ids
 * the canvas uses)
 * Covers spec-registry: PIPE-1 (the run-status contract reads persisted
 * entity state, not in-memory tracking)
 *
 * @group flowdrop_pipeline
 */
#[Group('flowdrop_pipeline')]
#[RunTestsInSeparateProcesses]
class PipelineNodeStatusKeysTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * The controller under test, built the way the router builds it.
   */
  protected PipelineApiController $controller;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Burn uid 1 (it bypasses access), then run as a user allowed to read
    // pipelines so the controller's access gate passes like it does live.
    $this->createUser();
    $this->setCurrentUser($this->createUser(['view any flowdrop_pipeline']));

    $this->controller = $this->buildController();
  }

  /**
   * Builds the controller the way the router does.
   */
  protected function buildController(): PipelineApiController {
    $controller = $this->container->get('class_resolver')
      ->getInstanceFromDefinition(PipelineApiController::class);
    $this->assertInstanceOf(PipelineApiController::class, $controller);

    return $controller;
  }

  /**
   * Reads the full polling payload the editor fetches.
   *
   * @return array<string, mixed>
   *   The decoded `data` section.
   */
  protected function poll(string $pipelineId, ?PipelineApiController $controller = NULL): array {
    $response = ($controller ?? $this->controller)->getPipeline($pipelineId);
    $this->assertSame(200, $response->getStatusCode());
    $payload = $this->getJsonArray($response);
    $this->assertTrue($payload['success']);

    return $this->assertArrayPathArray($payload, 'data');
  }

  /**
   * Reads the lightweight status payload.
   *
   * @return array<string, mixed>
   *   The decoded `data` section.
   */
  protected function pollStatus(string $pipelineId, ?PipelineApiController $controller = NULL): array {
    $response = ($controller ?? $this->controller)->getPipelineStatus($pipelineId);
    $this->assertSame(200, $response->getStatusCode());
    $payload = $this->getJsonArray($response);

    return $this->assertArrayPathArray($payload, 'data');
  }

  /**
   * The keys are the workflow node ids, not job or node-type ids.
   */
  public function testKeysAreTheWorkflowNodeIds(): void {
    // Editor-shaped node ids: distinct from the node-type id ("logger") and
    // from any entity id, so a wrong key source cannot coincide.
    $workflow = $this->createStateGraphWorkflow('node_status_keys', [
      $this->loggerNode('dndnode_0', 'first'),
      $this->loggerNode('dndnode_1', 'second'),
    ], [
      $this->edge('dndnode_0', 'message', 'dndnode_1', 'message'),
    ]);

    $result = $this->launchAndWait($workflow);
    $data = $this->poll($result->pipelineId);
    $nodeStatuses = $this->assertArrayPathArray($data, 'node_statuses');

    $keys = array_keys($nodeStatuses);
    sort($keys);
    $this->assertSame(['dndnode_0', 'dndnode_1'], $keys);

    // Same ids the canvas holds: every key is a node id of the stored
    // workflow, and every executed node has a key.
    $nodeIds = array_map(
      static fn (array $node): string => (string) ($node['id'] ?? ''),
      $workflow->getNodes(),
    );
    sort($nodeIds);
    $this->assertSame($nodeIds, $keys);

    // Not the job entity ids, and not the node-type id.
    $pipeline = $this->loadPipeline($result->pipelineId);
    foreach ($pipeline->getJobs() as $job) {
      $this->assertArrayNotHasKey((string) $job->id(), $nodeStatuses);
      $this->assertArrayHasKey($job->getNodeId(), $nodeStatuses);
    }
    $this->assertArrayNotHasKey('logger', $nodeStatuses);

    // The `jobs` array — the editor's fallback when an entry is missing —
    // reports the very same ids under `node_id`.
    $jobNodeIds = array_values(array_unique(array_map(
      static fn (array $job): string => is_scalar($job['node_id'] ?? NULL) ? (string) $job['node_id'] : '',
      $this->assertArrayPathList($data, 'jobs'),
    )));
    sort($jobNodeIds);
    $this->assertSame($keys, $jobNodeIds);
  }

  /**
   * Loop iterations collapse onto the plain node id, never a suffixed one.
   *
   * StateGraph creates one job per iteration for the same node; the payload
   * must still expose one entry per canvas node, or the badge lookup misses.
   */
  public function testLoopIterationsCollapseOntoTheNodeId(): void {
    // ForEach's `items` is connectable-only, so `repeat` feeds the list.
    $workflow = $this->createStateGraphWorkflow('node_status_loop', [
      $this->repeatNode('seed', 'item', 2),
      $this->forEachNode('fe'),
      $this->loggerNode('body', 'iteration'),
    ], [
      [
        'id' => 'e0',
        'source' => 'seed',
        'target' => 'fe',
        'sourceHandle' => 'seed-output-items',
        'targetHandle' => 'fe-input-items',
      ],
      [
        'id' => 'e1',
        'source' => 'fe',
        'target' => 'body',
        'sourceHandle' => 'fe-output-current_item',
        'targetHandle' => 'body-input-message',
      ],
      [
        'id' => 'e2',
        'source' => 'body',
        'target' => 'fe',
        'sourceHandle' => 'body-output-message',
        'targetHandle' => 'fe-input-loop_back',
      ],
    ]);

    $result = $this->launchAndWait($workflow);
    $pipeline = $this->loadPipeline($result->pipelineId);
    // More jobs than nodes: the loop really did clone.
    $this->assertGreaterThan(3, count($pipeline->getJobs()));

    $data = $this->poll($result->pipelineId);
    $nodeStatuses = $this->assertArrayPathArray($data, 'node_statuses');
    $keys = array_keys($nodeStatuses);
    sort($keys);
    $this->assertSame(['body', 'fe', 'seed'], $keys);

    // The per-iteration picture rides inside the entry, not in the key.
    $body = $this->assertArrayPathArray($nodeStatuses, 'body');
    $this->assertGreaterThan(1, $body['executions']);
    $this->assertIsArray($body['status_counts']);
  }

  /**
   * Both endpoints report the persisted status, written out of band.
   */
  public function testStatusIsReadFromPersistedEntityState(): void {
    $workflow = $this->createStateGraphWorkflow('node_status_persisted', [
      $this->loggerNode('sink', 'ran'),
    ], []);
    $result = $this->launchAndWait($workflow);

    $this->assertSame(PipelineStatus::Completed->value, $this->poll($result->pipelineId)['status']);

    // Write a status nobody executed towards, straight onto the entity.
    $pipeline = $this->loadPipeline($result->pipelineId);
    $pipeline->setStatus(PipelineStatus::Paused->value);
    $pipeline->save();

    // A controller built from scratch — as a later request would build it —
    // reports the stored value on both the full and the lightweight route.
    $fresh = $this->buildController();
    $this->assertSame(PipelineStatus::Paused->value, $this->poll($result->pipelineId, $fresh)['status']);
    $this->assertSame(PipelineStatus::Paused->value, $this->pollStatus($result->pipelineId, $fresh)['status']);
  }

  /**
   * A node status written out of band is what the payload reports.
   */
  public function testNodeStatusesFollowPersistedJobState(): void {
    $workflow = $this->createStateGraphWorkflow('node_status_jobs', [
      $this->loggerNode('sink', 'ran'),
    ], []);
    $result = $this->launchAndWait($workflow);

    $this->assertSame(
      JobStatus::Completed->value,
      $this->assertArrayPath($this->poll($result->pipelineId), 'node_statuses.sink.status'),
    );

    $pipeline = $this->loadPipeline($result->pipelineId);
    $jobs = $pipeline->getJobs();
    $job = reset($jobs);
    $this->assertNotFalse($job);
    $job->set('status', JobStatus::Failed->value);
    $job->save();

    $data = $this->poll($result->pipelineId, $this->buildController());
    $this->assertSame(JobStatus::Failed->value, $this->assertArrayPath($data, 'node_statuses.sink.status'));
  }

  /**
   * The collapsed entry resolves per field, from different jobs.
   *
   * A node with two jobs: the original (COMPLETED, started and finished) and a
   * newer-created one that never ran (FAILED, no `started`). The payload must
   * report
   * - `status` from the NEWEST job by `created` → failed,
   * - `last_executed` / `execution_time_us` from the most recent job that
   *   actually STARTED → the original, so they are not NULL,
   * - `error` from that same started job — NOT from the newest — so the
   *   never-started job's message is not surfaced,
   * - `executions` counting only started jobs → 1,
   * - `status_counts` counting EVERY job → both.
   *
   * So a never-started iteration appears in `status_counts` but not in
   * `executions`. A lazy assertion on `status` alone would pass while the badge
   * showed the wrong iteration's timing.
   *
   * Covers spec-registry: PIPE-4 (which job supplies each collapsed field)
   */
  public function testCollapsedEntryResolvesPerFieldFromItsJobGroup(): void {
    $workflow = $this->createStateGraphWorkflow('node_status_collapse', [
      $this->loggerNode('sink', 'ran'),
    ], []);
    $result = $this->launchAndWait($workflow);

    $pipeline = $this->loadPipeline($result->pipelineId);
    $jobs = $pipeline->getJobs();
    $this->assertCount(1, $jobs);
    $original = reset($jobs);
    $this->assertNotFalse($original);
    $this->assertSame(JobStatus::Completed->value, $original->getStatus());
    $this->assertNotEmpty($original->get('started')->value);

    // A second iteration-shaped job for the same node: created later, FAILED,
    // and never started.
    $second = $original->createDuplicate();
    $second->set('status', JobStatus::Failed->value);
    $originalCreated = $original->get('created')->value;
    $this->assertIsNumeric($originalCreated);
    $second->set('created', (int) $originalCreated + 60);
    $second->set('started', NULL);
    $second->set('completed', NULL);
    $second->set('error_message', 'never ran');
    $second->save();
    $pipeline->addJob($second);
    $pipeline->save();

    $entry = $this->assertArrayPathArray(
      $this->poll($result->pipelineId, $this->buildController()),
      'node_statuses.sink',
    );

    // Status from the newest job by `created`.
    $this->assertSame(JobStatus::Failed->value, $entry['status']);
    // Timing from the most recent job that started — the original.
    $this->assertNotNull($entry['last_executed']);
    $this->assertNotNull($entry['execution_time_us']);
    // Error too: the never-started job's message must not surface.
    $this->assertNull($entry['error']);
    // Only started jobs count as executions.
    $this->assertSame(1, $entry['executions']);
    // Every job counts in status_counts, started or not.
    $statusCounts = $this->assertArrayPathArray($entry, 'status_counts');
    $this->assertSame(
      [JobStatus::Completed->value => 1, JobStatus::Failed->value => 1],
      $statusCounts,
    );
    $this->assertSame(2, array_sum($statusCounts));
    $this->assertGreaterThan($entry['executions'], array_sum($statusCounts));
  }

  /**
   * No in-memory status tracker exists to be involved in the read.
   */
  public function testNoInMemoryTrackerParticipates(): void {
    $this->assertFalse(
      $this->container->has('flowdrop_runtime.status_tracker'),
      'The in-memory status tracker surface was removed; the polling contract is entity state.',
    );
  }

}
