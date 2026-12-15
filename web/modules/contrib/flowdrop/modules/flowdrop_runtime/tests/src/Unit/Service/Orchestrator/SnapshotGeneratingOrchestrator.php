<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Orchestrator;

use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationResponse;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_runtime\Service\Orchestrator\AbstractOrchestratorBase;

/**
 * A minimal concrete orchestrator exposing generateSnapshotFromPipeline().
 *
 * A named class rather than an anonymous one so the test can declare the
 * factory's return type, and built through the real
 * AbstractOrchestratorBase constructor so the shared snapshot generation
 * every pipeline orchestrator inherits is what gets exercised.
 *
 * @see \Drupal\Tests\flowdrop_runtime\Unit\Service\Orchestrator\SnapshotFromPipelineTest
 */
final class SnapshotGeneratingOrchestrator extends AbstractOrchestratorBase {

  /**
   * Public shim over the protected method under test.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline to snapshot.
   * @param string $executionId
   *   The execution id to stamp.
   * @param string $status
   *   The snapshot status to stamp.
   *
   * @return \Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot|null
   *   The snapshot, or NULL when generation was impossible.
   */
  public function call(
    FlowDropPipelineRuntimeInterface $pipeline,
    string $executionId,
    string $status,
  ): ?WorkflowSnapshot {
    return $this->generateSnapshotFromPipeline($pipeline, $executionId, $status);
  }

  /**
   * {@inheritdoc}
   */
  public function getType(): string {
    return 'flowdrop_runtime:probe';
  }

  /**
   * {@inheritdoc}
   */
  public function orchestrate(OrchestrationRequest $request): OrchestrationResponse {
    throw new \BadMethodCallException('Not used in this test.');
  }

}
