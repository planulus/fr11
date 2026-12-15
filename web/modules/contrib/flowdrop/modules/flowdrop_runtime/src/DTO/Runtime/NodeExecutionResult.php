<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\DTO\Runtime;

use Drupal\flowdrop\DTO\Output;
use Drupal\flowdrop\DTO\OutputInterface;

/**
 * Result of a single node execution.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class NodeExecutionResult {

  /**
   * The status of a node that was skipped instead of executed.
   *
   * Not an Output status: a skipped node produced no output at all. An
   * orchestrator receiving it records the node as skipped, exactly as BR-7
   * records an untaken branch, and never stores or routes an output for it.
   */
  public const STATUS_SKIPPED = 'skipped';

  /**
   * Metadata key: why a node was skipped (a SKIP_REASON_* value).
   *
   * Same key StateGraph stamps on a superseded job, so one reader finds both.
   */
  public const SKIP_REASON_KEY = 'skip_reason';

  /**
   * Metadata key: the parameter whose absence skipped the node.
   */
  public const SKIP_PARAMETER_KEY = 'skip_parameter';

  /**
   * Key for the finer reason where `skip_reason` must carry the BR-7 one.
   *
   * The snapshot's node metadata and the real-time update already use
   * `skip_reason`/`reason` for the fixed BR-7 reason, so the finer one
   * (SKIP_REASON_INPUT_MISSING) travels beside it under this key.
   */
  public const SKIP_CAUSE_KEY = 'skip_cause';

  /**
   * The reason every skip is announced with (spec BR-7, CFG-21).
   */
  public const SKIP_REASON_BRANCH_NOT_ACTIVE = 'branch_not_active';

  /**
   * Skip reason: a required `when_missing: skip` parameter had no value.
   *
   * The finer reason behind the BR-7 reason the announcements carry
   * (`branch_not_active`, CFG-21), kept in metadata only.
   */
  public const SKIP_REASON_INPUT_MISSING = 'input_missing';

  /**
   * Constructs a new NodeExecutionResult.
   *
   * @param string $nodeId
   *   The node ID.
   * @param \Drupal\flowdrop\DTO\OutputInterface $output
   *   The output data.
   * @param string $status
   *   The execution status ('success', 'warning', 'error', or
   *   STATUS_SKIPPED).
   * @param float $executionTime
   *   The execution time in seconds.
   * @param string $nodeType
   *   The node-type entity ID (serialised as `node_type_id`).
   * @param int|null $timestamp
   *   The execution timestamp (defaults to current time).
   * @param NodeExecutionContext|null $context
   *   The execution context.
   * @param array<string, mixed> $metadata
   *   Additional metadata about the execution.
   */
  public function __construct(
    private readonly string $nodeId,
    private readonly OutputInterface $output,
    private readonly string $status = 'success',
    private readonly float $executionTime = 0.0,
    private readonly string $nodeType = '',
    private readonly ?int $timestamp = NULL,
    private readonly ?NodeExecutionContext $context = NULL,
    private readonly array $metadata = [],
  ) {}

  /**
   * A result for a node skipped because a parameter had nothing to resolve.
   *
   * @param string $nodeId
   *   The node ID.
   * @param string $nodeType
   *   The node-type entity ID.
   * @param string $parameterName
   *   The required `when_missing: skip` parameter that resolved to nothing.
   * @param float $executionTime
   *   Seconds spent before the skip was decided.
   * @param NodeExecutionContext|null $context
   *   The execution context.
   *
   * @return static
   *   A result with STATUS_SKIPPED, an empty output, and the skip reason and
   *   parameter in its metadata.
   */
  public static function skipped(
    string $nodeId,
    string $nodeType,
    string $parameterName,
    float $executionTime = 0.0,
    ?NodeExecutionContext $context = NULL,
  ): static {
    return new static(
      nodeId: $nodeId,
      output: new Output(),
      status: self::STATUS_SKIPPED,
      executionTime: $executionTime,
      nodeType: $nodeType,
      timestamp: time(),
      context: $context,
      metadata: [
        self::SKIP_REASON_KEY => self::SKIP_REASON_INPUT_MISSING,
        self::SKIP_PARAMETER_KEY => $parameterName,
      ],
    );
  }

  /**
   * The skip details for a snapshot node or a real-time update.
   *
   * @return array<string, string>
   *   SKIP_CAUSE_KEY and SKIP_PARAMETER_KEY, from this result's metadata;
   *   empty when the result is not a skip.
   */
  public function skipDetails(): array {
    if (!$this->isSkipped()) {
      return [];
    }
    $cause = $this->metadata[self::SKIP_REASON_KEY] ?? NULL;
    $parameter = $this->metadata[self::SKIP_PARAMETER_KEY] ?? NULL;
    return array_filter([
      self::SKIP_CAUSE_KEY => is_string($cause) ? $cause : '',
      self::SKIP_PARAMETER_KEY => is_string($parameter) ? $parameter : '',
    ], static fn(string $value): bool => $value !== '');
  }

  /**
   * Whether the node was skipped instead of executed.
   *
   * @return bool
   *   TRUE for a skipped result: no processor ran and there is no output.
   */
  public function isSkipped(): bool {
    return $this->status === self::STATUS_SKIPPED;
  }

  /**
   * Get the node ID.
   *
   * @return string
   *   The node ID.
   */
  public function getNodeId(): string {
    return $this->nodeId;
  }

  /**
   * Get the node type.
   *
   * @return string
   *   The node type.
   */
  public function getNodeType(): string {
    return $this->nodeType;
  }

  /**
   * Get the execution status.
   *
   * @return string
   *   The execution status.
   */
  public function getStatus(): string {
    return $this->status;
  }

  /**
   * Get the node output.
   *
   * @return \Drupal\flowdrop\DTO\OutputInterface
   *   The node output.
   */
  public function getOutput(): OutputInterface {
    return $this->output;
  }

  /**
   * Get the execution time in seconds.
   *
   * @return float
   *   The execution time.
   */
  public function getExecutionTime(): float {
    return $this->executionTime;
  }

  /**
   * Get the execution timestamp.
   *
   * @return int
   *   The execution timestamp.
   */
  public function getTimestamp(): int {
    return $this->timestamp ?? time();
  }

  /**
   * Get the execution context.
   *
   * @return \Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext|null
   *   The execution context or NULL.
   */
  public function getContext(): ?NodeExecutionContext {
    return $this->context;
  }

  /**
   * Get the metadata.
   *
   * @return array<string, mixed>
   *   The metadata.
   */
  public function getMetadata(): array {
    return $this->metadata;
  }

  /**
   * Get a specific metadata value.
   *
   * @param string $key
   *   The metadata key.
   * @param mixed $default
   *   Default value if not found.
   *
   * @return mixed
   *   The metadata value.
   */
  public function getMetadataValue(string $key, mixed $default = NULL): mixed {
    return $this->metadata[$key] ?? $default;
  }

  /**
   * Check if this is an agent result.
   *
   * @return bool
   *   TRUE if this is an agent result.
   */
  public function isAgentResult(): bool {
    return (bool) ($this->metadata['is_agent'] ?? FALSE);
  }

  /**
   * Convert to array for serialization.
   *
   * The node-type key is `node_type_id`: the value is a `flowdrop_node_type`
   * config-entity ID, the same concept job metadata and node metadata carry
   * under that name. (The bare `node_type` this used to emit was ambiguous —
   * elsewhere the same spelling meant a node's *visual* type.)
   *
   * @return array<string, mixed>
   *   Array representation of the result.
   */
  public function toArray(): array {
    $result = [
      'node_id' => $this->nodeId,
      'node_type_id' => $this->nodeType,
      'status' => $this->status,
      'output' => $this->output->toArray(),
      'execution_time' => $this->executionTime,
      'timestamp' => $this->getTimestamp(),
      'metadata' => $this->metadata,
    ];

    if ($this->context !== NULL) {
      $result['context'] = [
        'workflow_id' => $this->context->getWorkflowId(),
        'pipeline_id' => $this->context->getPipelineId(),
      ];
    }

    return $result;
  }

}
