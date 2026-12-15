<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow_executor\DTO;

/**
 * What a firing hands the launcher: a run that a trigger started.
 *
 * Unlike a call, a firing does not go through the published contract: its
 * event is node-keyed initial data on the firing trigger's `event` input
 * (spec MAN-26), which no caller may supply (MAN-27). Only the trigger
 * subsystem builds one.
 *
 * - initialData       — the run's initial data, the event already keyed to
 *                       the trigger node that fired.
 * - orchestratorType  — the namespaced orchestrator the trigger config asks
 *                       for (it may differ from the workflow's own).
 * - startedBy         — provenance for the pipeline's `started_by`.
 * - pipelineSettings  — pipeline scheduling settings from the trigger config
 *                       (max_concurrent_jobs, job_priority_strategy,
 *                       retry_strategy); absent keys keep the defaults.
 *
 * @internal
 */
final class FireRequest {

  /**
   * Constructs a FireRequest.
   *
   * @param array<string, mixed> $initialData
   *   The run's initial data.
   * @param string $orchestratorType
   *   The namespaced orchestrator type.
   * @param array<string, mixed> $startedBy
   *   The run's provenance.
   * @param array<string, mixed> $pipelineSettings
   *   Pipeline scheduling settings.
   */
  public function __construct(
    public readonly array $initialData,
    public readonly string $orchestratorType,
    public readonly array $startedBy,
    public readonly array $pipelineSettings = [],
  ) {}

}
