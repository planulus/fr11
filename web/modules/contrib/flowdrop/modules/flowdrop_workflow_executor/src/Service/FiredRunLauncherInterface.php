<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow_executor\Service;

use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\flowdrop_workflow_executor\DTO\FireRequest;
use Drupal\flowdrop_workflow_executor\DTO\LaunchResult;

/**
 * Starts the run a trigger fired.
 *
 * The fire door beside the call door (WorkflowLauncherInterface::launch()):
 * the same definition check, tool plan, pipeline and dispatch, but the input
 * is the event keyed to the trigger that fired rather than the workflow's
 * declared inputs, and the orchestrator is the one the trigger asks for. A
 * firing in a synchronous orchestrator runs inline, in the request that
 * fired it, as the trigger's own events (presave, form validation) need.
 *
 * @internal Only the trigger subsystem fires runs.
 */
interface FiredRunLauncherInterface {

  /**
   * Starts a fired run.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow the trigger belongs to.
   * @param \Drupal\flowdrop_workflow_executor\DTO\FireRequest $request
   *   The firing.
   *
   * @return \Drupal\flowdrop_workflow_executor\DTO\LaunchResult
   *   The run's handle.
   *
   * @throws \Drupal\flowdrop_workflow_executor\Exception\WorkflowLaunchValidationException
   *   When the stored definition fails validation.
   * @throws \Drupal\flowdrop_workflow_executor\Exception\WorkflowLaunchException
   *   When the run cannot be created.
   */
  public function fire(WorkflowDefinitionInterface $workflow, FireRequest $request): LaunchResult;

}
