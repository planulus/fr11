<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Kernel\Conformance;

use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;

/**
 * Replays the in-tree conformance fixtures under the SYNCHRONOUS setting.
 *
 * Whether a workflow that declares `orchestrator_settings.type =
 * flowdrop_runtime:synchronous` actually reaches
 * {@see \Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousOrchestrator}
 * through the real launch door (`flowdrop_workflow_executor.launcher`) is a
 * question this class answers empirically rather than by reading code:
 * {@see \Drupal\flowdrop_runtime\Service\Orchestrator\PipelineExecutorResolver}
 * treats a pipeline-entity-backed launch's SYNCHRONOUS declaration the same
 * as SYNCHRONOUS_PIPELINE (both share the in-process, non-checkpointed
 * execution model, and only the pipeline-based engine can run a pre-built
 * pipeline's jobs), so `topology-loopback-excluded.yml` is expected to keep
 * completing here exactly as it does under the default
 * {@see FixtureConformanceTest} — the loopback refusal added for
 * spec-registry OPEN-13/ORC-7 is scoped to direct, no-pipeline-entity calls
 * to `SynchronousOrchestrator::orchestrate()` (TriggerExecutor's presave/
 * form-validate door, and SessionExecutionService when explicitly
 * configured), never to this pipeline-entity launch door.
 *
 * @group flowdrop_runtime
 */
class SynchronousEngineConformanceTest extends ConformanceTestBase {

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
    return ['type' => OrchestratorHelperInterface::SYNCHRONOUS];
  }

}
