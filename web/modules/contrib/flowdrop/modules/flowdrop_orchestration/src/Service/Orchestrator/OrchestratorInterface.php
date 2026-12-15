<?php

declare(strict_types=1);

namespace Drupal\flowdrop_orchestration\Service\Orchestrator;

use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationResponse;

/**
 * Interface for workflow orchestrators.
 *
 * @api
 */
interface OrchestratorInterface {

  /**
   * Get the orchestrator type.
   */
  public function getType(): string;

  /**
   * Execute a workflow using this orchestrator.
   */
  public function orchestrate(OrchestrationRequest $request): OrchestrationResponse;

}
