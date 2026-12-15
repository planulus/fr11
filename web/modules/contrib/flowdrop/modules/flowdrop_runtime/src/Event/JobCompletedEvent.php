<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Event;

use Drupal\flowdrop_job\FlowDropJobInterface;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Event dispatched immediately after a pipeline job finishes executing.
 *
 * Fired for both completed and failed jobs so subscribers can react
 * to each node's result without waiting for the full orchestration run.
 * Dispatched by AbstractOrchestratorBase::executeJob() and by any orchestrator
 * that implements its own execution loop (e.g. StateGraphOrchestrator).
 *
 * @internal
 */
class JobCompletedEvent extends Event {

  /**
   * The event name.
   */
  public const string NAME = 'flowdrop_runtime.job.completed';

  /**
   * The job entity after execution.
   */
  private readonly FlowDropJobInterface $job;

  /**
   * Session context extracted from the pipeline execution context, or NULL.
   */
  private readonly ?SessionContext $sessionContext;

  /**
   * The pipeline execution ID for this job.
   */
  private readonly string $executionId;

  /**
   * Constructs a new JobCompletedEvent.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job entity after execution (status already updated and saved).
   * @param array<string, mixed> $pipelineContext
   *   The pipeline execution context (from
   *   FlowDropPipelineRuntimeInterface::getExecutionContext()).
   * @param string $executionId
   *   The execution ID for this pipeline run.
   */
  public function __construct(FlowDropJobInterface $job, array $pipelineContext, string $executionId = '') {
    $this->job = $job;
    $this->executionId = $executionId;
    $this->sessionContext = SessionContext::fromPipelineContext($pipelineContext);
  }

  /**
   * Returns the job entity after execution.
   */
  public function getJob(): FlowDropJobInterface {
    return $this->job;
  }

  /**
   * Returns the session context, or NULL when not running under a session.
   */
  public function getSessionContext(): ?SessionContext {
    return $this->sessionContext;
  }

  /**
   * Returns the session context under its pre-2.x name.
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use
   *   getSessionContext().
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public function getPlaygroundContext(): ?PlaygroundContext {
    @trigger_error(__METHOD__ . '() is deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use getSessionContext(). See https://www.drupal.org/project/flowdrop/issues/3592465', E_USER_DEPRECATED);
    return PlaygroundContext::fromSessionContext($this->sessionContext);
  }

  /**
   * Returns the execution ID for this pipeline run.
   */
  public function getExecutionId(): string {
    return $this->executionId;
  }

}
