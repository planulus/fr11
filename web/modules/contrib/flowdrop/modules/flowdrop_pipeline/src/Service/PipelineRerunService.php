<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * Creates a new pipeline run from a finished (terminal) source pipeline.
 *
 * A pipeline in a terminal state (completed, failed, cancelled) is never
 * resurrected: the orchestrators refuse to re-enter it, because restarting
 * a finished run would re-fire side-effecting nodes and make cancellation
 * non-durable. "Re-run" therefore always means a NEW pipeline for the same
 * workflow, seeded with the source run's input data and stamped with a
 * `rerun_of` lineage marker. This service is the single implementation of
 * that operation, shared by the operator-facing rerun/restart forms.
 *
 * The new pipeline is returned in PENDING state with its jobs generated;
 * starting it (mark-as-started + queue, or direct synchronous execution)
 * is the caller's choice.
 *
 * @internal
 */
final class PipelineRerunService {

  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly JobGenerationService $jobGenerationService,
  ) {}

  /**
   * Creates a new pending pipeline as a re-run of a terminal source run.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $source
   *   The finished pipeline to re-run. Must be in a terminal state.
   *
   * @return \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface
   *   The new pipeline: PENDING, jobs generated, input data copied from the
   *   source, execution context carrying `rerun_of` = the source's id.
   *
   * @throws \RuntimeException
   *   When the source pipeline is not in a terminal state (an active run is
   *   resumed, not re-run), or when its workflow no longer exists.
   */
  public function createRerun(FlowDropPipelineInterface $source): FlowDropPipelineInterface {
    if (!in_array($source->getStatus(), PipelineStatus::terminalStatuses(), TRUE)) {
      throw new \RuntimeException(sprintf(
        'Pipeline %s cannot be re-run because it is still active (status: %s). Only finished runs can be re-run.',
        (string) $source->id(),
        $source->getStatus(),
      ));
    }

    $workflowId = $source->getWorkflowId();
    $workflow = $this->entityTypeManager->getStorage('flowdrop_workflow')->load($workflowId);
    if (!$workflow instanceof WorkflowDefinitionInterface) {
      throw new \RuntimeException(sprintf(
        'Cannot re-run pipeline %s: workflow %s no longer exists.',
        (string) $source->id(),
        $workflowId,
      ));
    }

    $pipelineStorage = $this->entityTypeManager->getStorage('flowdrop_pipeline');

    /** @var \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $newPipeline */
    $newPipeline = $pipelineStorage->create([
      'bundle' => 'default',
      'label' => $workflow->label() . ' Pipeline (re-run)',
      'workflow_id' => ['target_id' => $workflowId],
    ]);
    $newPipeline->setInputData($source->getInputData());
    $newPipeline->setExecutionContext(['rerun_of' => (int) $source->id()]);
    $newPipeline->save();

    $this->jobGenerationService->generateJobs($newPipeline);

    return $newPipeline;
  }

}
