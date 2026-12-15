<?php

declare(strict_types=1);

namespace Drupal\flowdrop_stategraph\DTO;

use Drupal\flowdrop_orchestration\DTO\Snapshot\IteratorState;
use Drupal\flowdrop_orchestration\DTO\Snapshot\Message;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_stategraph\Attribute\StateField;

/**
 * Generic graph state container for stateful workflow execution.
 *
 * This class provides a flexible, generic state structure that can be used
 * for any stategraph workflow. It includes commonly needed fields for:
 * - Message history (for chat/agent workflows).
 * - Data accumulation (for processing pipelines).
 * - Iteration tracking (for loop control).
 * - Metadata storage (for debugging and audit).
 *
 * The state is designed to be serializable to JSON for checkpointing
 * and supports reducer-based updates for each field.
 *
 * Example usage:
 * @code
 * $state = new GraphState();
 * $state = $state->withUpdate(StateUpdate::create([
 *   "messages" => [new Message("user", "Hello")],
 *   "data" => ["key" => "value"],
 * ]));
 * @endcode
 *
 * @see \Drupal\flowdrop_stategraph\Attribute\StateField
 *
 * @api
 */
final class GraphState implements \JsonSerializable {

  /**
   * Constructs a new GraphState.
   *
   * @param array<Message> $messages
   *   Message history for chat/agent workflows.
   * @param array<string, mixed> $data
   *   General data storage for workflow state.
   * @param array<string, mixed> $metadata
   *   Execution metadata (timestamps, node history, etc.).
   * @param \Drupal\flowdrop_orchestration\DTO\Snapshot\IteratorState|null $iterator
   *   Iterator state for array processing loops.
   * @param string $currentNodeId
   *   The ID of the currently executing node.
   * @param int $iterationCount
   *   Current iteration count for loop protection.
   * @param string $threadId
   *   Thread ID for grouping related checkpoints.
   * @param bool $isComplete
   *   Whether the graph execution is complete.
   * @param string|null $error
   *   Error message if execution failed.
   * @param string|null $status
   *   The terminal outcome of the run, as a WorkflowSnapshot status string
   *   ("completed", "failed" or "cancelled"), or NULL while the run is still
   *   live. NULL is also what a state deserialized from a payload written
   *   before this field existed carries — consumers must then fall back to
   *   deriving the outcome from `error` and `isComplete`.
   */
  public function __construct(
    #[StateField(reducer: "append", description: "Message history for chat/agent workflows")]
    public readonly array $messages = [],
    #[StateField(reducer: "merge", description: "General data storage for workflow state")]
    public readonly array $data = [],
    #[StateField(reducer: "merge", description: "Execution metadata")]
    public readonly array $metadata = [],
    #[StateField(reducer: "replace", description: "Iterator state for array processing")]
    public readonly ?IteratorState $iterator = NULL,
    #[StateField(reducer: "replace", description: "Current executing node ID")]
    public readonly string $currentNodeId = "",
    #[StateField(reducer: "replace", description: "Current iteration count")]
    public readonly int $iterationCount = 0,
    #[StateField(reducer: "replace", description: "Thread ID for checkpoint grouping")]
    public readonly string $threadId = "",
    #[StateField(reducer: "replace", description: "Whether execution is complete")]
    public readonly bool $isComplete = FALSE,
    #[StateField(reducer: "replace", description: "Error message if failed")]
    public readonly ?string $error = NULL,
    #[StateField(reducer: "replace", description: "Terminal outcome status, NULL while live")]
    public readonly ?string $status = NULL,
  ) {}

  /**
   * Resolves the run outcome as a WorkflowSnapshot status string.
   *
   * The persisted status wins when present. When it is absent — every state
   * deserialized from a payload written before the field existed — the
   * outcome is derived exactly as it always was: an error means failed,
   * otherwise completion means completed, otherwise the run is still running.
   * That legacy derivation cannot tell CANCELLED from COMPLETED, which is
   * precisely why the field exists.
   *
   * @return string
   *   One of the WorkflowSnapshot STATUS_* values.
   */
  public function resolveSnapshotStatus(): string {
    if ($this->status !== NULL) {
      return $this->status;
    }
    if ($this->error !== NULL) {
      return WorkflowSnapshot::STATUS_FAILED;
    }
    if ($this->isComplete) {
      return WorkflowSnapshot::STATUS_COMPLETED;
    }
    return WorkflowSnapshot::STATUS_RUNNING;
  }

  /**
   * Whether the state captures a finished run.
   *
   * @return bool
   *   TRUE when the run is complete, however it ended.
   */
  public function isTerminal(): bool {
    return $this->isComplete;
  }

  /**
   * Whether the run was cancelled.
   *
   * @return bool
   *   TRUE only when cancellation was persisted on the state.
   */
  public function isCancelled(): bool {
    return $this->status === WorkflowSnapshot::STATUS_CANCELLED;
  }

  /**
   * Creates a new GraphState with applied updates.
   *
   * This method applies a StateUpdate using the configured reducers
   * for each field, returning a new immutable state instance.
   *
   * @param \Drupal\flowdrop_stategraph\DTO\StateUpdate $update
   *   The state update to apply.
   * @param array<string, \Drupal\flowdrop_stategraph\Reducer\ReducerInterface> $reducers
   *   Map of reducer ID to reducer instance.
   *
   * @return self
   *   A new GraphState with the updates applied.
   */
  public function withUpdate(StateUpdate $update, array $reducers): self {
    $reflection = new \ReflectionClass($this);
    $newValues = [];

    foreach ($reflection->getProperties() as $property) {
      $propertyName = $property->getName();
      $currentValue = $this->{$propertyName};

      // Check if update has a value for this property.
      $updateData = $update->getData();
      if (!array_key_exists($propertyName, $updateData)) {
        $newValues[$propertyName] = $currentValue;
        continue;
      }

      // Get the StateField attribute to determine reducer.
      $attributes = $property->getAttributes(StateField::class);
      $reducerType = "replace";

      if (!empty($attributes)) {
        $stateField = $attributes[0]->newInstance();
        $reducerType = $stateField->reducer;
      }

      // Apply the reducer.
      $updateValue = $updateData[$propertyName];

      // A single message passed as a bare associative array would otherwise
      // be appended value-by-value by the append reducer; wrap it so it is
      // treated as one item.
      if ($propertyName === "messages" && is_array($updateValue) && isset($updateValue["role"])) {
        $updateValue = [$updateValue];
      }

      $reducer = $reducers[$reducerType] ?? $reducers["replace"];
      $newValues[$propertyName] = $reducer->reduce($currentValue, $updateValue);
    }

    $messages = $newValues["messages"] ?? [];
    $currentNodeId = $newValues["currentNodeId"] ?? "";
    $iterationCount = $newValues["iterationCount"] ?? 0;
    $threadId = $newValues["threadId"] ?? "";
    $error = $newValues["error"] ?? NULL;
    $status = $newValues["status"] ?? NULL;
    return new self(
      // Re-normalize after reduction: processors may append plain arrays
      // (e.g. message data that round-tripped through output serialization),
      // and consumers rely on this channel containing Message objects only —
      // the same guarantee fromArray() makes.
      messages: self::normalizeMessages(is_array($messages) ? $messages : []),
      data: self::stringKeyed($newValues["data"] ?? []),
      metadata: self::stringKeyed($newValues["metadata"] ?? []),
      iterator: self::normalizeIterator($newValues["iterator"] ?? NULL),
      currentNodeId: is_scalar($currentNodeId) || $currentNodeId instanceof \Stringable ? (string) $currentNodeId : "",
      iterationCount: is_numeric($iterationCount) ? (int) $iterationCount : 0,
      threadId: is_scalar($threadId) || $threadId instanceof \Stringable ? (string) $threadId : "",
      isComplete: (bool) ($newValues["isComplete"] ?? FALSE),
      error: is_scalar($error) || $error instanceof \Stringable ? (string) $error : NULL,
      status: is_scalar($status) || $status instanceof \Stringable ? (string) $status : NULL,
    );
  }

  /**
   * Creates a new state with incremented iteration count.
   *
   * @return self
   *   A new GraphState with iteration count incremented.
   */
  public function withIncrementedIteration(): self {
    return new self(
      messages: $this->messages,
      data: $this->data,
      metadata: $this->metadata,
      iterator: $this->iterator,
      currentNodeId: $this->currentNodeId,
      iterationCount: $this->iterationCount + 1,
      threadId: $this->threadId,
      isComplete: $this->isComplete,
      error: $this->error,
      status: $this->status,
    );
  }

  /**
   * Creates a new state marked as complete.
   *
   * @return self
   *   A new GraphState marked as complete.
   */
  public function withComplete(): self {
    return new self(
      messages: $this->messages,
      data: $this->data,
      metadata: $this->metadata,
      iterator: $this->iterator,
      currentNodeId: $this->currentNodeId,
      iterationCount: $this->iterationCount,
      threadId: $this->threadId,
      isComplete: TRUE,
      error: $this->error,
      status: WorkflowSnapshot::STATUS_COMPLETED,
    );
  }

  /**
   * Creates a new state marked as cancelled.
   *
   * Cancellation is terminal like completion, but it is a distinct outcome:
   * the run was stopped on request, it did not finish its work. Persisting it
   * on the state is what keeps the distinction alive across the checkpoint
   * round-trip — `isComplete` alone cannot carry it.
   *
   * @return self
   *   A new GraphState marked as cancelled.
   */
  public function withCancelled(): self {
    return new self(
      messages: $this->messages,
      data: $this->data,
      metadata: $this->metadata,
      iterator: $this->iterator,
      currentNodeId: $this->currentNodeId,
      iterationCount: $this->iterationCount,
      threadId: $this->threadId,
      isComplete: TRUE,
      error: $this->error,
      status: WorkflowSnapshot::STATUS_CANCELLED,
    );
  }

  /**
   * Creates a new state seeding a NEW turn from a finished one.
   *
   * Used when a finished state seeds a NEW run — thread continuity restores
   * the previous turn's final state for its accumulated conversation, not for
   * anything belonging to the run that produced it. The split is therefore
   * between what the THREAD accumulates and what a RUN owns:
   *
   * - Kept (thread-scoped): messages, data, metadata, thread id. This is the
   *   conversation state sessions depend on carrying across turns.
   * - Cleared (run-scoped): the outcome marks (`isComplete`, `error`,
   *   `status`), so the new turn reports its own result; and the execution
   *   position — `iterator`, `iterationCount`, `currentNodeId` — so the new
   *   turn starts its loops from the beginning.
   *
   * ⚠ The iterator used to be kept, classed as "accumulated". It is not: a
   * ForEach that ran to completion leaves an EXHAUSTED iterator (final index,
   * `hasMore` FALSE), and seeding the next turn with it made that turn's loop
   * emit a NULL item and fall straight through without iterating. Because the
   * non-iterating turn then wrote a fresh iterator back, turns alternated
   * between working and not — the symptom that found this. `iterationCount` is
   * the same class of bug one step further out: it feeds the maxIterations
   * budget in StateManager, so carrying it across turns spends a thread's
   * whole loop budget on the run that happens to exhaust it first.
   *
   * This is only ever reached for a TERMINAL seed. A paused or interrupted run
   * resumes through the non-terminal arm, which returns the restored state
   * untouched — so a mid-loop pause still keeps its iterator, which is the
   * property that makes clearing safe here.
   *
   * @return self
   *   A new live GraphState positioned at the start of a run.
   */
  public function withRunStateCleared(): self {
    return new self(
      messages: $this->messages,
      data: $this->data,
      metadata: $this->metadata,
      iterator: NULL,
      currentNodeId: "",
      iterationCount: 0,
      threadId: $this->threadId,
      isComplete: FALSE,
      error: NULL,
      status: NULL,
    );
  }

  /**
   * Creates a new state with the previous run's outcome cleared.
   *
   * @return self
   *   A new live GraphState positioned at the start of a run.
   *
   * @deprecated in flowdrop:2.3.0 and is removed from flowdrop:3.0.0. Use
   *   \Drupal\flowdrop_stategraph\DTO\GraphState::withRunStateCleared()
   *   instead.
   *
   * @see https://www.drupal.org/node/3617586
   *
   * ⚠ This never cleared only the outcome in the sense its name promises:
   * keeping the finished run's execution position is the defect
   * ::withRunStateCleared() fixes, so the replacement is not a pure rename and
   * this delegation deliberately carries the corrected behaviour. A caller who
   * genuinely wanted the outcome dropped while the position was kept was
   * relying on the bug — see that method for what the old shape did to a
   * ForEach that had run to completion.
   *
   * No runtime deprecation notice: the one production caller is the
   * thread-continuity seed, which runs once per turn, and the BC policy asks
   * for documented rather than triggered deprecations on paths that would
   * flood a site's log.
   */
  public function withOutcomeCleared(): self {
    return $this->withRunStateCleared();
  }

  /**
   * Creates a new state with an error.
   *
   * @param string $errorMessage
   *   The error message.
   *
   * @return self
   *   A new GraphState with the error set.
   */
  public function withError(string $errorMessage): self {
    return new self(
      messages: $this->messages,
      data: $this->data,
      metadata: $this->metadata,
      iterator: $this->iterator,
      currentNodeId: $this->currentNodeId,
      iterationCount: $this->iterationCount,
      threadId: $this->threadId,
      isComplete: TRUE,
      error: $errorMessage,
      status: WorkflowSnapshot::STATUS_FAILED,
    );
  }

  /**
   * Creates a GraphState from an array (e.g., from JSON).
   *
   * This method handles type normalization for:
   * - Messages: Converts arrays to Message objects.
   * - Iterator: Converts arrays to IteratorState objects.
   *
   * @param array<string, mixed> $data
   *   The state data array.
   *
   * @return self
   *   A new GraphState instance.
   */
  public static function fromArray(array $data): self {
    $messages = $data["messages"] ?? [];
    $currentNodeId = $data["currentNodeId"] ?? "";
    $iterationCount = $data["iterationCount"] ?? 0;
    $threadId = $data["threadId"] ?? "";
    $error = $data["error"] ?? NULL;
    $status = $data["status"] ?? NULL;
    return new self(
      messages: self::normalizeMessages(is_array($messages) ? $messages : []),
      data: self::stringKeyed($data["data"] ?? []),
      metadata: self::stringKeyed($data["metadata"] ?? []),
      iterator: self::normalizeIterator($data["iterator"] ?? NULL),
      currentNodeId: is_scalar($currentNodeId) || $currentNodeId instanceof \Stringable ? (string) $currentNodeId : "",
      iterationCount: is_numeric($iterationCount) ? (int) $iterationCount : 0,
      threadId: is_scalar($threadId) || $threadId instanceof \Stringable ? (string) $threadId : "",
      isComplete: (bool) ($data["isComplete"] ?? FALSE),
      error: isset($data["error"]) && (is_scalar($error) || $error instanceof \Stringable)
        ? (string) $error
        : NULL,
      // Dual read: payloads written before the status field existed simply
      // have no key here, and stay on the legacy derivation
      // (@see self::resolveSnapshotStatus()). No migration is performed.
      status: isset($data["status"]) && $data["status"] !== "" && (is_scalar($status) || $status instanceof \Stringable)
        ? (string) $status
        : NULL,
    );
  }

  /**
   * Narrows a decoded value to a string-keyed array.
   *
   * Byte-identical copy for well-formed input (numeric string keys are ints
   * in PHP either way); non-array input narrows to []. Local narrowing
   * helper — consolidate into the shared JsonHelper once it exists (level-9
   * plan, S1).
   *
   * @param mixed $value
   *   The value to narrow.
   *
   * @return array<string, mixed>
   *   The string-keyed array, or [] when not an array.
   */
  private static function stringKeyed(mixed $value): array {
    if (!is_array($value)) {
      return [];
    }
    $result = [];
    foreach ($value as $key => $item) {
      $result[(string) $key] = $item;
    }
    return $result;
  }

  /**
   * Creates a GraphState from a WorkflowSnapshot.
   *
   * This factory method maps WorkflowSnapshot properties to GraphState
   * properties, handling type conversions:
   * - initialInput → data
   * - status (string) → isComplete (bool) + status (terminal statuses only)
   * - iterator (array) → iterator (IteratorState)
   * - messages (array<array>) → messages (array<Message>)
   *
   * @param \Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot $snapshot
   *   The WorkflowSnapshot to convert.
   * @param string|null $threadIdOverride
   *   Optional thread ID to use instead of the snapshot's value.
   *
   * @return self
   *   A new GraphState instance.
   */
  public static function fromWorkflowSnapshot(WorkflowSnapshot $snapshot, ?string $threadIdOverride = NULL): self {
    // Map WorkflowSnapshot status to GraphState isComplete.
    $isComplete = in_array($snapshot->status, [
      WorkflowSnapshot::STATUS_COMPLETED,
      WorkflowSnapshot::STATUS_FAILED,
      WorkflowSnapshot::STATUS_CANCELLED,
    ], TRUE);

    // Get currentNodeId from metadata if available.
    $currentNodeId = $snapshot->metadata["current_node_id"] ?? "";
    if (!is_scalar($currentNodeId) && !$currentNodeId instanceof \Stringable) {
      $currentNodeId = "";
    }

    return new self(
      messages: self::normalizeMessages($snapshot->messages),
      data: $snapshot->initialInput,
      metadata: $snapshot->metadata,
      iterator: self::normalizeIterator($snapshot->iterator),
      currentNodeId: (string) $currentNodeId,
      iterationCount: $snapshot->iterationCount,
      threadId: $threadIdOverride ?? $snapshot->threadId,
      isComplete: $isComplete,
      error: $snapshot->error,
      // Only a terminal status is an outcome; a live snapshot leaves the
      // field NULL so the state keeps deriving its status as it progresses.
      status: $isComplete ? $snapshot->status : NULL,
    );
  }

  /**
   * Converts GraphState data for WorkflowSnapshot compatibility.
   *
   * Returns an array with data formatted for WorkflowSnapshot construction.
   * This maps GraphState properties to WorkflowSnapshot naming conventions
   * and converts DTO objects to arrays.
   *
   * @return array{messages: array<array<string, mixed>>, iterator: array<string, mixed>|null, iterationCount: int, threadId: string, error: string|null, initialInput: array<string, mixed>, metadata: array<string, mixed>}
   *   Data array compatible with WorkflowSnapshot construction.
   */
  public function toSnapshotData(): array {
    return [
      "messages" => self::serializeMessages($this->messages),
      "iterator" => $this->iterator?->toArray(),
      "iterationCount" => $this->iterationCount,
      "threadId" => $this->threadId,
      "error" => $this->error,
      "initialInput" => $this->data,
      "metadata" => array_merge($this->metadata, [
        "current_node_id" => $this->currentNodeId,
      ]),
    ];
  }

  /**
   * Normalizes messages from mixed input to Message objects.
   *
   * @param array<mixed> $messages
   *   Array of Message objects or arrays.
   *
   * @return array<Message>
   *   Array of Message objects.
   */
  public static function normalizeMessages(array $messages): array {
    $normalized = [];
    foreach ($messages as $messageData) {
      if ($messageData instanceof Message) {
        $normalized[] = $messageData;
      }
      elseif (is_array($messageData)) {
        $normalized[] = Message::fromArray(self::stringKeyed($messageData));
      }
    }
    return $normalized;
  }

  /**
   * Serializes Message objects to arrays.
   *
   * @param array<Message> $messages
   *   Array of Message objects.
   *
   * @return array<array<string, mixed>>
   *   Array of message arrays.
   */
  public static function serializeMessages(array $messages): array {
    return array_map(
      static fn(Message $message): array => $message->toArray(),
      $messages
    );
  }

  /**
   * Normalizes iterator from mixed input to IteratorState or NULL.
   *
   * @param mixed $iterator
   *   IteratorState object, array, or NULL.
   *
   * @return \Drupal\flowdrop_orchestration\DTO\Snapshot\IteratorState|null
   *   IteratorState object or NULL.
   */
  public static function normalizeIterator(mixed $iterator): ?IteratorState {
    if ($iterator instanceof IteratorState) {
      return $iterator;
    }
    if (is_array($iterator)) {
      return IteratorState::fromArray(self::stringKeyed($iterator));
    }
    return NULL;
  }

  /**
   * Converts the state to an array.
   *
   * @return array{messages: array<array<string, mixed>>, data: array<string, mixed>, metadata: array<string, mixed>, iterator: array<string, mixed>|null, currentNodeId: string, iterationCount: int, threadId: string, isComplete: bool, error: string|null, status: string|null}
   *   The state as an associative array.
   */
  public function toArray(): array {
    return [
      "messages" => array_map(
        fn(Message $m) => $m->toArray(),
        $this->messages
      ),
      "data" => $this->data,
      "metadata" => $this->metadata,
      "iterator" => $this->iterator?->toArray(),
      "currentNodeId" => $this->currentNodeId,
      "iterationCount" => $this->iterationCount,
      "threadId" => $this->threadId,
      "isComplete" => $this->isComplete,
      "error" => $this->error,
      "status" => $this->status,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function jsonSerialize(): mixed {
    return $this->toArray();
  }

}
