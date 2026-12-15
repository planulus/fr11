<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Kernel\Conformance;

use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Replays every conformance fixture under the StateGraph engine.
 *
 * The fixtures are the engine-independent truth table; running them against
 * a second orchestrator is what makes them one. Nothing else exercised the
 * StateGraph engine against the full set, and the one divergence doing so
 * found (#3592407) had been shipping silently.
 *
 * That divergent fixture, topology-loopback-excluded.yml, is excluded from
 * the provider rather than expected to pass: the StateGraph engine follows a
 * loopback edge whose tail completed (bounded by the loop-extent round cap),
 * where the pipeline engine never re-enters at all — and on re-entry the
 * fixture's own typing is contradictory (`loop_back` declares `object`, the
 * body feeds it a string), so the re-entry job fails parameter validation.
 * Whether the engine's plain-tail re-entry or the fixture's expectation is
 * the thing to change is the open half of #3592407.
 * testFailedLoopReEntryJobStaysAttachedToThePipeline() below pins what the
 * fixture *does* establish under this engine in the meantime.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[RunTestsInSeparateProcesses]
class StateGraphEngineConformanceTest extends ConformanceTestBase {

  /**
   * The one fixture that legitimately diverges under this engine (#3592407).
   */
  private const DIVERGENT_FIXTURE = 'topology-loopback-excluded.yml';

  /**
   * {@inheritdoc}
   */
  protected static function fixtureDirectories(): array {
    return [dirname(__DIR__, 3) . '/fixtures/conformance'];
  }

  /**
   * {@inheritdoc}
   */
  protected static function orchestratorSettings(): array {
    return ['type' => OrchestratorHelperInterface::STATEGRAPH];
  }

  /**
   * {@inheritdoc}
   */
  public static function conformanceFixtureProvider(): \Generator {
    foreach (parent::conformanceFixtureProvider() as $name => $case) {
      if ($name !== self::DIVERGENT_FIXTURE) {
        yield $name => $case;
      }
    }
  }

  /**
   * A failed loop re-entry job stays on the pipeline's job list.
   *
   * The escaping-failure path used to save the caller's STALE pipeline
   * instance, silently reverting the job_id references and detaching the
   * very job whose failure it was recording — which is why #3592407 was
   * reported as "all jobs complete yet the pipeline is failed": the failed
   * round-1 clone existed in job storage but was invisible to getJobs(),
   * the job APIs and hasUnhandledFailedJobs(). This pins that a run that
   * fails on loop re-entry keeps the failed clone attached and names the
   * real reason.
   */
  public function testFailedLoopReEntryJobStaysAttachedToThePipeline(): void {
    $fixture = ConformanceFixture::fromFile(
      dirname(__DIR__, 3) . '/fixtures/conformance/' . self::DIVERGENT_FIXTURE,
    );
    $this->registerFixtureNodeTypes($fixture);
    $workflow = $this->createWorkflow(
      $fixture->workflowId(),
      $this->buildNodes($fixture),
      $this->buildEdges($fixture),
      static::orchestratorSettings(),
    );

    $result = $this->launchAndWait($workflow, $fixture->initialData());
    $pipeline = $this->loadPipeline($result->pipelineId);
    $trail = $this->jobTrail($pipeline);

    $this->assertSame('failed', $result->status, $trail);

    $failedClones = [];
    foreach ($pipeline->getJobs() as $job) {
      if ($job->getStatus() === JobStatus::Failed->value) {
        $failedClones[] = $job;
      }
    }
    $this->assertCount(1, $failedClones, "The failed re-entry job must be on the pipeline's own job list. {$trail}");

    $clone = $failedClones[0];
    $this->assertSame('for_each', $clone->getNodeId(), $trail);
    $this->assertTrue($clone->getMetadataValue('is_loop_iteration'), $trail);
    $this->assertStringContainsString(
      "Parameter 'loop_back' expects type 'object', got 'string'",
      $clone->getErrorMessage(),
      $trail,
    );
    $this->assertSame($clone->getErrorMessage(), $pipeline->getErrorMessage(), $trail);
  }

}
