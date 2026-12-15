<?php

declare(strict_types=1);

namespace Drupal\flowdrop_stategraph\DTO;

/**
 * Represents a checkpoint snapshot of graph state.
 *
 * Checkpoints capture the complete state at a point in execution,
 * enabling:
 * - Durable execution (resume after failures).
 * - Time-travel debugging (inspect past states).
 * - Conversation threading (group related executions).
 * - Human-in-the-loop (pause and resume with state inspection).
 *
 * Example usage:
 * @code
 * $checkpoint = new Checkpoint(
 *   id: "cp_123",
 *   threadId: "thread_abc",
 *   state: $graphState,
 *   nodeId: "process_data",
 *   createdAt: time(),
 * );
 * @endcode
 *
 * @api
 */
final class Checkpoint implements \JsonSerializable {

  /**
   * Constructs a new Checkpoint.
   *
   * @param string $id
   *   Unique checkpoint identifier.
   * @param string $threadId
   *   Thread ID for grouping related checkpoints.
   * @param \Drupal\flowdrop_stategraph\DTO\GraphState $state
   *   The full graph state snapshot.
   * @param string $nodeId
   *   The node ID where checkpoint was created.
   * @param int $createdAt
   *   Unix timestamp of checkpoint creation.
   * @param string|null $parentCheckpointId
   *   ID of the parent checkpoint (for checkpoint chains).
   * @param array<string, mixed> $metadata
   *   Additional checkpoint metadata.
   * @param int $sequence
   *   Process-local write sequence. `createdAt` is whole seconds, so several
   *   checkpoints written in one second cannot be ordered by it; this
   *   counter is strictly increasing within a PHP process and breaks that
   *   tie. It is not durable — a checkpointer that persists checkpoints
   *   orders on its own storage id instead — and is 0 on a checkpoint
   *   rebuilt from storage or an array.
   */
  public function __construct(
    public readonly string $id,
    public readonly string $threadId,
    public readonly GraphState $state,
    public readonly string $nodeId,
    public readonly int $createdAt,
    public readonly ?string $parentCheckpointId = NULL,
    public readonly array $metadata = [],
    public readonly int $sequence = 0,
  ) {}

  /**
   * The next value create() stamps onto a checkpoint's write sequence.
   */
  private static int $nextSequence = 0;

  /**
   * Creates a new Checkpoint from state.
   *
   * @param \Drupal\flowdrop_stategraph\DTO\GraphState $state
   *   The current graph state.
   * @param string $nodeId
   *   The current node ID.
   * @param string|null $parentCheckpointId
   *   Optional parent checkpoint ID.
   *
   * @return self
   *   A new Checkpoint instance.
   */
  public static function create(
    GraphState $state,
    string $nodeId,
    ?string $parentCheckpointId = NULL,
  ): self {
    return new self(
      id: self::generateId(),
      threadId: $state->threadId !== "" ? $state->threadId : self::generateThreadId(),
      state: $state,
      nodeId: $nodeId,
      createdAt: time(),
      parentCheckpointId: $parentCheckpointId,
      sequence: ++self::$nextSequence,
      metadata: [
        "iteration_count" => $state->iterationCount,
        "is_complete" => $state->isComplete,
        // The outcome the state carries, so the distinction between the
        // terminal statuses is readable without decoding the state payload.
        // NULL on a live state, and on any state restored from a payload
        // written before the field existed.
        "status" => $state->status,
      ],
    );
  }

  /**
   * Generates a unique checkpoint ID.
   *
   * @return string
   *   A unique checkpoint ID.
   */
  private static function generateId(): string {
    return "cp_" . bin2hex(random_bytes(12));
  }

  /**
   * Generates a unique thread ID.
   *
   * @return string
   *   A unique thread ID.
   */
  private static function generateThreadId(): string {
    return "thread_" . bin2hex(random_bytes(8));
  }

  /**
   * Creates a Checkpoint from an array.
   *
   * @param array<string, mixed> $data
   *   The checkpoint data.
   *
   * @return self
   *   A new Checkpoint instance.
   */
  public static function fromArray(array $data): self {
    $stateData = $data["state"] ?? [];
    $state = $stateData instanceof GraphState
      ? $stateData
      : GraphState::fromArray(self::stringKeyed($stateData));

    $id = $data["id"] ?? NULL;
    $threadId = $data["threadId"] ?? NULL;
    $nodeId = $data["nodeId"] ?? "";
    $createdAt = $data["createdAt"] ?? NULL;
    $parentCheckpointId = $data["parentCheckpointId"] ?? NULL;
    $sequence = $data["sequence"] ?? NULL;

    return new self(
      id: is_scalar($id) || $id instanceof \Stringable ? (string) $id : self::generateId(),
      threadId: is_scalar($threadId) || $threadId instanceof \Stringable ? (string) $threadId : self::generateThreadId(),
      state: $state,
      nodeId: is_scalar($nodeId) || $nodeId instanceof \Stringable ? (string) $nodeId : "",
      createdAt: is_numeric($createdAt) ? (int) $createdAt : time(),
      parentCheckpointId: isset($data["parentCheckpointId"]) && (is_scalar($parentCheckpointId) || $parentCheckpointId instanceof \Stringable)
        ? (string) $parentCheckpointId
        : NULL,
      metadata: self::stringKeyed($data["metadata"] ?? []),
      sequence: is_numeric($sequence) ? (int) $sequence : 0,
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
   * Converts the checkpoint to an array.
   *
   * @return array{id: string, threadId: string, state: array<string, mixed>, nodeId: string, createdAt: int, parentCheckpointId: string|null, metadata: array<string, mixed>, sequence: int}
   *   The checkpoint as an array.
   */
  public function toArray(): array {
    return [
      "id" => $this->id,
      "threadId" => $this->threadId,
      "state" => $this->state->toArray(),
      "nodeId" => $this->nodeId,
      "createdAt" => $this->createdAt,
      "parentCheckpointId" => $this->parentCheckpointId,
      "metadata" => $this->metadata,
      "sequence" => $this->sequence,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function jsonSerialize(): mixed {
    return $this->toArray();
  }

  /**
   * Orders two checkpoints oldest first.
   *
   * By creation second, then by write sequence: the comparison every
   * in-process checkpointer should sort on.
   *
   * @param \Drupal\flowdrop_stategraph\DTO\Checkpoint $a
   *   The first checkpoint.
   * @param \Drupal\flowdrop_stategraph\DTO\Checkpoint $b
   *   The second checkpoint.
   *
   * @return int
   *   Negative if $a is older, positive if $a is newer, 0 if equal.
   */
  public static function compare(Checkpoint $a, Checkpoint $b): int {
    return [$a->createdAt, $a->sequence] <=> [$b->createdAt, $b->sequence];
  }

}
