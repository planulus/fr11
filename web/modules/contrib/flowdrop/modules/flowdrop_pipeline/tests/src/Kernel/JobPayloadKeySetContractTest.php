<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_job\Constants\Permissions;
use Drupal\flowdrop_job\Controller\JobApiController;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_job\Service\JobPayloadFormatter;
use Drupal\flowdrop_pipeline\Constants\Permissions as PipelinePermissions;
use Drupal\flowdrop_pipeline\Controller\PipelineApiController;
use Drupal\flowdrop_pipeline\Controller\PipelineJobApiController;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Pins that every surface publishing a job entry publishes the SAME key set.
 *
 * There used to be two `formatJobData()` implementations feeding one
 * documented contract, and they had silently drifted: one emitted `priority`
 * and `pipeline_id`, the other `execution_time_us`. That duplication is why
 * the PIPE-5 resolution bug survived — one copy resolved jobs correctly, the
 * other did not, and nobody compared them. `JobPayloadFormatter` is now the
 * single implementation, but nothing *structurally* stops a future change
 * reintroducing a local formatter in either controller. This test is that
 * structure.
 *
 * **How the assertion is formulated, and why it is formulated that way.** The
 * oracle is `JobPayloadFormatter::format()`'s own live output, taken from the
 * container for the very same job entity, and each surface's job entry is
 * compared against it with `assertSame()` — ordered, so a reordering fails
 * too. It is deliberately NOT a fourth hardcoded copy of the key list. A
 * hardcoded list asserts "these three surfaces each match a literal I wrote
 * down", which a copy-pasted local formatter satisfies perfectly well as long
 * as whoever wrote it also updated the literal — the exact failure mode F3
 * was. Comparing against the service's real output asserts the stronger
 * thing: each surface's entry is *the thing the shared formatter produced*.
 * The moment a surface stops going through the service, or the service gains
 * a key one surface does not carry, the sets differ and this fails —
 * including for a drift that is invisible to any literal, because the literal
 * moves with the author's intent while the service's output does not.
 *
 * The contract's actual key list and its order are pinned exactly once, in
 * `JobPayloadFormatterTest::testFullKeySetAndOrder()`, where the union shape
 * belongs. This test pins agreement, not content — the two questions are
 * separate and are asserted separately.
 *
 * Covers spec-registry: PIPE-7 (one formatter owns the job entry shape; every
 * surface that publishes a job entry publishes exactly its key set and order)
 *
 * @group flowdrop_pipeline
 */
#[Group('flowdrop_pipeline')]
#[RunTestsInSeparateProcesses]
class JobPayloadKeySetContractTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Burn uid 1 (it bypasses access), then run as a caller holding what all
    // three surfaces require, so each one actually produces a job entry
    // rather than an access-shortened payload.
    $this->createUser();
    $this->setCurrentUser($this->createUser([
      Permissions::VIEW_ANY,
      PipelinePermissions::VIEW_ANY,
    ]));
  }

  /**
   * Narrows a mixed decoded-JSON value to an array, asserting the shape.
   *
   * @param mixed $value
   *   The decoded value.
   *
   * @return array<array-key, mixed>
   *   The same value, narrowed.
   */
  private function arr(mixed $value): array {
    $this->assertIsArray($value);
    return $value;
  }

  /**
   * Returns the keys of the first job entry of a decoded `jobs` list.
   *
   * @param array<array-key, mixed> $jobs
   *   The decoded `jobs` list.
   *
   * @return list<array-key>
   *   The first entry's keys, in produced order.
   */
  private function firstJobEntryKeys(array $jobs): array {
    $this->assertNotEmpty($jobs, 'The surface published at least one job entry.');

    return array_keys($this->arr(reset($jobs)));
  }

  /**
   * Builds the single-job controller the way the router builds it.
   */
  private function jobController(): JobApiController {
    $controller = $this->container->get('class_resolver')
      ->getInstanceFromDefinition(JobApiController::class);
    $this->assertInstanceOf(JobApiController::class, $controller);

    return $controller;
  }

  /**
   * Builds the pipeline-scoped job controller the way the router builds it.
   */
  private function pipelineJobController(): PipelineJobApiController {
    $controller = $this->container->get('class_resolver')
      ->getInstanceFromDefinition(PipelineJobApiController::class);
    $this->assertInstanceOf(PipelineJobApiController::class, $controller);

    return $controller;
  }

  /**
   * Builds the pipeline API controller the way the router builds it.
   */
  private function pipelineController(): PipelineApiController {
    $controller = $this->container->get('class_resolver')
      ->getInstanceFromDefinition(PipelineApiController::class);
    $this->assertInstanceOf(PipelineApiController::class, $controller);

    return $controller;
  }

  /**
   * All three job-publishing surfaces emit the formatter's exact key order.
   *
   * Covers spec-registry: PIPE-7
   */
  public function testEveryJobPublishingSurfaceSharesTheFormattersKeySet(): void {
    $workflow = $this->createStateGraphWorkflow('job_payload_key_contract', [
      $this->loggerNode('sink', 'ran'),
    ], []);
    $pipelineId = $this->launchAndWait($workflow)->pipelineId;

    $pipeline = $this->loadPipeline($pipelineId);
    $jobs = $pipeline->getJobs();
    $job = reset($jobs);
    $this->assertInstanceOf(FlowDropJobInterface::class, $job);

    // The oracle: what the single shared formatter produces for this very
    // job, read from the container the controllers are wired from.
    $formatter = $this->container->get(JobPayloadFormatter::class);
    $this->assertInstanceOf(JobPayloadFormatter::class, $formatter);
    $expected = array_keys($formatter->format($job, $pipelineId));

    // Guards the degenerate pass: an empty or truncated oracle would make
    // every comparison below trivially true. These three keys are exactly
    // the union D3 created — `execution_time_us` came from the pipeline half,
    // `priority` and `pipeline_id` from the job half — so their presence also
    // pins that the merge was additive rather than an intersection.
    $this->assertNotEmpty($expected);
    foreach (['execution_time_us', 'priority', 'pipeline_id'] as $unionKey) {
      $this->assertContains($unionKey, $expected, 'The union shape (D3) is intact.');
    }

    // 1. flowdrop_job's single-job endpoint: the bare job shape, no envelope.
    $singleJobResponse = $this->jobController()->getJob((string) $job->id());
    $this->assertSame(200, $singleJobResponse->getStatusCode());

    // 2. flowdrop_pipeline's ported list endpoint: `jobs[]` in its own
    // `{pipeline_id, pipeline_name, jobs, count}` envelope.
    $listResponse = $this->pipelineJobController()->getPipelineJobs($pipelineId);
    $this->assertSame(200, $listResponse->getStatusCode());

    // 3. The pipeline API's own payload: `jobs[]` inside `{success, data}`.
    $pipelineResponse = $this->pipelineController()->getPipeline($pipelineId);
    $this->assertSame(200, $pipelineResponse->getStatusCode());

    $surfaces = [
      'JobApiController::getJob()' => array_keys($this->getJsonArray($singleJobResponse)),
      'PipelineJobApiController::getPipelineJobs() jobs[]' => $this->firstJobEntryKeys(
        $this->assertArrayPathArray($this->getJsonArray($listResponse), 'jobs'),
      ),
      'PipelineApiController::getPipeline() data.jobs[]' => $this->firstJobEntryKeys(
        $this->assertArrayPathArray($this->getJsonArray($pipelineResponse), 'data.jobs'),
      ),
    ];

    foreach ($surfaces as $surface => $keys) {
      $this->assertSame(
        $expected,
        $keys,
        $surface . ' must publish exactly the key set and order JobPayloadFormatter produces. A difference here means a second implementation of the job payload has appeared (finding F3), or one surface stopped routing through the shared service.',
      );
    }

    // Stated once more as the property itself: across every surface there is
    // ONE key set, not three that each happen to match a written-down list.
    $distinct = array_unique(array_map(
      static fn (array $keys): string => implode(',', $keys),
      $surfaces,
    ));
    $this->assertCount(1, $distinct, 'The job entry key set has exactly one spelling across the API.');
  }

  /**
   * The `execution_time_us` in `jobs[]` and in `node_statuses[*]` agree.
   *
   * The key-set contract above guards structure, not arithmetic. Both payloads
   * publish an `execution_time_us` for the same job, and until now each side
   * computed it from its own copy of the same nine lines — so one copy learning
   * to read an extra metadata key would make the two numbers disagree while
   * every key-set assertion stayed green. That is finding F3 again, moved from
   * structure into arithmetic. `JobPayloadFormatter::executionTimeUs()` is now
   * the single implementation and this is the assertion that keeps it single:
   * a reintroduced local copy has to keep agreeing here, forever, for every
   * value it ever produces.
   *
   * A one-node workflow is used so that the node's `node_statuses` entry and
   * the single `jobs[]` entry are unambiguously the same job — `node_statuses`
   * otherwise reports the most recent job that *started*, which for a
   * loop-orchestrated node is one of several.
   *
   * Covers spec-registry: PIPE-7
   */
  public function testExecutionTimeUsAgreesBetweenJobsAndNodeStatuses(): void {
    $workflow = $this->createStateGraphWorkflow('job_payload_exec_time_agreement', [
      $this->loggerNode('sink', 'ran'),
    ], []);
    $pipelineId = $this->launchAndWait($workflow)->pipelineId;

    $response = $this->pipelineController()->getPipeline($pipelineId);
    $this->assertSame(200, $response->getStatusCode());
    $data = $this->getJsonArray($response);

    $jobs = $this->assertArrayPathArray($data, 'data.jobs');
    $nodeStatuses = $this->assertArrayPathArray($data, 'data.node_statuses');
    $this->assertCount(1, $jobs, 'The one-node fixture produced exactly one job.');

    $job = $this->arr(reset($jobs));
    $nodeId = $job['node_id'];
    $this->assertIsString($nodeId);
    $this->assertArrayHasKey($nodeId, $nodeStatuses);
    $nodeStatus = $this->arr($nodeStatuses[$nodeId]);

    // Guards the degenerate pass: two nulls agree trivially. A completed run
    // has both a started and a completed stamp, so a real number is expected.
    $this->assertNotNull($job['execution_time_us'], 'A completed job publishes a real execution time.');

    $this->assertSame(
      $job['execution_time_us'],
      $nodeStatus['execution_time_us'],
      'jobs[].execution_time_us and node_statuses[*].execution_time_us describe the same job and must be the same number. A difference means a second execution-time implementation has appeared (finding F3, in arithmetic rather than in key sets).',
    );
  }

}
