<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Event;

use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_workflow\Service\WorkflowSchemaResolverInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Fired when a run on a session stops, carrying what the run produced.
 *
 * The companion of SessionTurnCompletedEvent (#3592465, D7). That event
 * says that a turn ended and why, and stays as it is; this one carries the
 * results, for whoever renders or records them:
 * - the executing workflow (on a shared session that is not the session's
 *   own workflow when a sub-workflow runs there),
 * - the declared outputs of that workflow's interface, as a name → value
 *   map,
 * - the raw node-keyed results of this stop.
 *
 * It fires on EVERY stop of a run on a session, which is wider than a
 * turn:
 * - top-level turns and nested shared-session sub-workflow runs alike
 *   ($nested says which; SessionTurnCompletedEvent fires for top-level
 *   turns only);
 * - the first stop of a run and every stop after an interrupt resume
 *   ($resumed says which);
 * - success, failure, HITL pause and reasoned pause.
 *
 * It fires before the session is released (before its status leaves
 * Running), so a subscriber that writes rows lands them before a polling
 * client can see the turn as over.
 *
 * A failed stop is the only record of a failure a room-less client gets
 * besides TurnResult and the pipeline: flowdrop_session writes no row for
 * it (#3592467; the Playground posts its "Execution failed" row from this
 * event). When the turn's own run threw, $errorType names the throwable's
 * class. A turn whose stop was announced and whose bookkeeping threw
 * afterwards is announced once more, as failed, with no results.
 *
 * @internal Promoted to @api once the Playground and the reply mapping have
 *   used it unchanged for a minor.
 */
final class SessionTurnResultsEvent extends Event {

  /**
   * The event name.
   */
  public const string NAME = 'flowdrop_session.turn.results';

  /**
   * Constructs a SessionTurnResultsEvent.
   *
   * @param string $sessionId
   *   The session the run wrote to.
   * @param string|null $turnId
   *   The person's message the run answers: the turn id on a top-level
   *   turn, the parent turn's message on a nested run in its parent's
   *   session. NULL when there is none (a nested run whose caller named no
   *   message, a resumed run whose trigger row cannot be found).
   * @param string|null $pipelineId
   *   The run's pipeline, or NULL when it failed before one existed.
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow that ran.
   * @param string $status
   *   One of the SessionTurnCompletedEvent::STATUS_* values.
   * @param array<string, mixed> $outputs
   *   The workflow interface's declared outputs, name → value. Read only
   *   from a completed stop (a run that stopped early has not produced its
   *   outputs), so empty for every other status and for a workflow that
   *   declares none.
   * @param array<string, mixed> $results
   *   This stop's node-keyed results, as the orchestrator returned them
   *   (`node_id`, or `node_id:iteration` inside loops). Empty when the run
   *   failed before it returned any.
   * @param bool $nested
   *   TRUE for a sub-workflow run inside its parent's session.
   * @param bool $resumed
   *   TRUE for the stop of a run resumed after an interrupt was answered.
   * @param string|null $pausedReason
   *   The PausedReason value for STATUS_PAUSED; NULL otherwise.
   * @param string|null $errorType
   *   For a failed stop of a turn's run that threw: the class of what was
   *   thrown (diagnostic only; the message is not carried). NULL otherwise,
   *   also for a resumed run that returned a failed status.
   */
  public function __construct(
    public readonly string $sessionId,
    public readonly ?string $turnId,
    public readonly ?string $pipelineId,
    public readonly WorkflowDefinitionInterface $workflow,
    public readonly string $status,
    public readonly array $outputs = [],
    public readonly array $results = [],
    public readonly bool $nested = FALSE,
    public readonly bool $resumed = FALSE,
    public readonly ?string $pausedReason = NULL,
    public readonly ?string $errorType = NULL,
  ) {}

  /**
   * Builds the event for one stop, reading the declared outputs.
   *
   * @param \Drupal\flowdrop_workflow\Service\WorkflowSchemaResolverInterface|null $schemaResolver
   *   Reads the interface's declared outputs out of the results; without
   *   one the outputs map stays empty.
   * @param string $sessionId
   *   The session the run wrote to.
   * @param string|null $turnId
   *   The person's message the run answers, or NULL.
   * @param string|null $pipelineId
   *   The run's pipeline.
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow that ran.
   * @param string $status
   *   One of the SessionTurnCompletedEvent::STATUS_* values.
   * @param array<mixed> $results
   *   The stop's node-keyed results.
   * @param bool $nested
   *   TRUE for a sub-workflow run inside its parent's session.
   * @param bool $resumed
   *   TRUE for the stop of a resumed run.
   * @param string|null $pausedReason
   *   The PausedReason value for STATUS_PAUSED.
   * @param string|null $errorType
   *   For a failed stop that threw: the throwable's class.
   *
   * @return self
   *   The event.
   */
  public static function forStop(
    ?WorkflowSchemaResolverInterface $schemaResolver,
    string $sessionId,
    ?string $turnId,
    ?string $pipelineId,
    WorkflowDefinitionInterface $workflow,
    string $status,
    array $results,
    bool $nested = FALSE,
    bool $resumed = FALSE,
    ?string $pausedReason = NULL,
    ?string $errorType = NULL,
  ): self {
    $keyed = [];
    $nodeResults = [];
    foreach ($results as $key => $value) {
      $keyed[(string) $key] = $value;
      if (is_array($value)) {
        $ports = [];
        foreach ($value as $port => $portValue) {
          $ports[(string) $port] = $portValue;
        }
        $nodeResults[(string) $key] = $ports;
      }
    }
    // Only a completed run has produced its outputs; reading them from an
    // early stop would only log a warning per missing value.
    $outputs = $schemaResolver !== NULL && $status === SessionTurnCompletedEvent::STATUS_COMPLETED
      ? $schemaResolver->extractOutputs($workflow, $nodeResults)
      : [];
    return new self($sessionId, $turnId, $pipelineId, $workflow, $status, $outputs, $keyed, $nested, $resumed, $pausedReason, $errorType);
  }

  /**
   * The turn status for a stop, from the run's own status.
   *
   * @param string $runStatus
   *   The orchestration response status: a PipelineStatus value, or one of
   *   the legacy spellings (`interrupted`, `success`, `error`).
   * @param string|null $pausedReason
   *   The PausedReason stamped on a paused pipeline. A paused run without
   *   one is waiting for a person (HITL); with one it is a budget or signal
   *   pause.
   *
   * @return string
   *   One of the SessionTurnCompletedEvent::STATUS_* values.
   */
  public static function statusFor(string $runStatus, ?string $pausedReason = NULL): string {
    return match ($runStatus) {
      WorkflowSnapshot::STATUS_INTERRUPTED => SessionTurnCompletedEvent::STATUS_AWAITING_INPUT,
      PipelineStatus::Paused->value => $pausedReason === NULL
        ? SessionTurnCompletedEvent::STATUS_AWAITING_INPUT
        : SessionTurnCompletedEvent::STATUS_PAUSED,
      PipelineStatus::Failed->value, 'error' => SessionTurnCompletedEvent::STATUS_FAILED,
      default => SessionTurnCompletedEvent::STATUS_COMPLETED,
    };
  }

}
