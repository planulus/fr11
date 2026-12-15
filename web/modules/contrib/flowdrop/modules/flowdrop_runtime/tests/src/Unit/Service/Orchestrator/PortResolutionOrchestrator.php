<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Orchestrator;

use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationResponse;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_runtime\Service\Orchestrator\AbstractOrchestratorBase;

/**
 * A minimal concrete orchestrator exposing buildRuntimeInputData().
 *
 * A named class rather than an anonymous one so the test can declare the
 * factory's return type and reach the call() shim through it. Built through
 * the real AbstractOrchestratorBase constructor so the shared implementation
 * every live pipeline orchestrator uses is what gets exercised.
 *
 * @see \Drupal\Tests\flowdrop_runtime\Unit\Service\Orchestrator\MultiSourcePortResolutionTest
 */
final class PortResolutionOrchestrator extends AbstractOrchestratorBase {

  /**
   * Public shim over the protected method under test.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The target job whose inputs are being resolved.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The pipeline carrying the completed upstream jobs.
   *
   * @return array<string, mixed>
   *   The resolved runtime inputs.
   */
  public function call(FlowDropJobInterface $job, FlowDropPipelineRuntimeInterface $pipeline): array {
    return $this->buildRuntimeInputData($job, $pipeline);
  }

  /**
   * {@inheritdoc}
   */
  public function getType(): string {
    return 'test';
  }

  /**
   * {@inheritdoc}
   */
  public function orchestrate(OrchestrationRequest $request): OrchestrationResponse {
    throw new \BadMethodCallException('Not used in this test.');
  }

}
