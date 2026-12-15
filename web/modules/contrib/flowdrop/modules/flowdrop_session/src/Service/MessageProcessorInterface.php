<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Service;

use Drupal\flowdrop\DTO\Tool\ToolPlanBinding;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * Interface for session message processing.
 *
 * Implementations handle the execution of workflow logic triggered by
 * a user message in a session.
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
interface MessageProcessorInterface {

  /**
   * Processes a session message by executing the associated workflow.
   *
   * Resolves the workflow from the session and delegates to
   * executeWorkflowOnSession().
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface $message
   *   The message to process.
   * @param callable(\Drupal\flowdrop_runtime\Event\JobCompletedEvent): void|null $onJobCompleted
   *   Optional per-run job-completion observer (see
   *   {@see \Drupal\flowdrop_session\DTO\TurnOptions}). Registered against
   *   the request-scoped observer registry for the duration of this call
   *   only; released before returning, including on failure.
   *
   * @throws \Exception
   *   If processing fails.
   */
  public function processMessage(FlowDropSessionMessageInterface $message, ?callable $onJobCompleted = NULL): void;

  /**
   * Executes a workflow on an existing session.
   *
   * Workflow-explicit entry point that bypasses the session→workflow lookup.
   * Used by the sub-workflow path so a sub-pipeline can run inside the
   * parent's session under a different workflow.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface $message
   *   The trigger message. Its execution_id is stamped with the new
   *   pipeline id.
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session to run on. The pipeline is stamped with this session_id.
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow to execute. May differ from $session->getWorkflow().
   * @param bool $nested
   *   TRUE when invoked recursively from a parent workflow's execution on
   *   the same session. Suppresses session-status writes and the
   *   turn-started/turn-completed events — the parent owns those.
   * @param array<string, mixed> $parentContext
   *   Optional execution context inherited from a parent workflow. When
   *   `hierarchy` is present, the new pipeline's playground context
   *   appends the current workflow as the next crumb. Empty for top-level
   *   playground runs.
   * @param callable(\Drupal\flowdrop_runtime\Event\JobCompletedEvent): void|null $onJobCompleted
   *   Optional per-run job-completion observer; see processMessage().
   *
   * @throws \Exception
   *   If execution fails.
   */
  public function executeWorkflowOnSession(
    FlowDropSessionMessageInterface $message,
    FlowDropSessionInterface $session,
    WorkflowDefinitionInterface $workflow,
    bool $nested = FALSE,
    array $parentContext = [],
    ?callable $onJobCompleted = NULL,
  ): void;

  /**
   * Runs a sub-workflow inside the room of the run that called it.
   *
   * The entry point for a child that shares its parent's session (D9). No row
   * is written to start it: the pipeline is the record of the run (D17), so
   * the room shows only what the child itself writes. The child receives
   * exactly $initialData — nothing from the parent's turn is injected into
   * it — and the parent's turn stays the parent's: the session status is not
   * touched, neither SessionTurnStartedEvent nor SessionTurnCompletedEvent
   * fires (SessionTurnResultsEvent does, nested: TRUE), no turn port is
   * filled and the deprecated chat guess never runs (replies come from the
   * child's declared `reply` outputs only), and a failure is thrown for the
   * caller to report rather than written into the room. Rows the child writes
   * carry
   * its workflow id and point at the parent turn's message when
   * $parentContext names one.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $room
   *   The parent run's session. The pipeline is stamped with its id.
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The child workflow.
   * @param array<string, mixed> $initialData
   *   The child's node-keyed initial data, already resolved from its
   *   declared inputs.
   * @param array<string, mixed> $parentContext
   *   The parent's lineage: `parent_pipeline_id`, `root_pipeline_id`,
   *   `hierarchy` and `message_id` (the person's message the parent run
   *   answers).
   * @param \Drupal\flowdrop\DTO\Tool\ToolPlanBinding|null $tools
   *   An authorized tool binding for the child, or NULL. Handed over in the
   *   same request, so it is never stored.
   *
   * @return string
   *   The child pipeline's id. Its status is the outcome: completed, paused
   *   (waiting for a person, or a resumable budget/signal pause) or failed.
   *
   * @throws \Exception
   *   If the run fails.
   */
  public function runNested(
    FlowDropSessionInterface $room,
    WorkflowDefinitionInterface $workflow,
    array $initialData,
    array $parentContext = [],
    ?ToolPlanBinding $tools = NULL,
  ): string;

}
