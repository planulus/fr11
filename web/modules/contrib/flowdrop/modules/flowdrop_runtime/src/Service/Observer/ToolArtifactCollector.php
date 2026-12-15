<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Service\Observer;

use Drupal\flowdrop\Service\Tool\ToolArtifactCollectorInterface;
use Psr\Log\LoggerInterface;

/**
 * Default {@see ToolArtifactCollectorInterface} implementation.
 *
 * A plain in-memory map, opt-in per run: a pipeline id holds entries only
 * between the drain owner's expect() and its release(). Ordinary Drupal
 * service sharing gives one instance per container — which is per *process*,
 * not per request, in a queue worker or a long-running drush command, so
 * the expectation is what keeps a never-draining path (triggers, playground
 * direct runs, drush, queued asynchronous jobs) from accumulating payloads
 * for the life of that process. Not persisted, not serialized, never
 * touches storage.
 *
 * Caps are enforced here, at collection — the single enforcement point for
 * the whole lifecycle, so nothing over the cap ever reaches memory, the
 * drain, or the persisted metadata, on any path.
 *
 * @internal
 */
final class ToolArtifactCollector implements ToolArtifactCollectorInterface {

  /**
   * Maximum encoded size, in bytes, of a single artifact's payload.
   *
   * An artifact payload is untrusted tool/model output and is persisted
   * verbatim into a message's metadata blob. 512 KB is far above any
   * legitimate structured artifact (a citation list, a record reference)
   * and far below what would bloat a session message row.
   */
  public const MAX_PAYLOAD_BYTES = 524288;

  /**
   * Maximum number of artifacts retained for one pipeline run.
   *
   * All of a run's artifacts land on a single assistant message, so this is
   * equally the per-message cap. An agent loop that produced more than 50
   * artifacts in one turn is pathological, not a use case.
   */
  public const MAX_ARTIFACTS_PER_RUN = 50;

  /**
   * Maximum aggregate encoded payload bytes retained between two drains.
   *
   * The per-artifact cap alone still admits ~25 MB per run (50 artifacts of
   * 512 KB each) — held in process memory and then handed to the persist
   * path as one message-metadata blob, past what a DB row comfortably
   * carries. Aligned with the pause-chain stash ceiling in flowdrop_session,
   * the other bound on the same persisted list. The budget resets at each
   * drain, because a drain empties what a single message will carry.
   */
  public const MAX_TOTAL_PAYLOAD_BYTES = 2097152;

  /**
   * Collected artifacts, keyed by pipeline id.
   *
   * A key is present only for an expected run; the value is that run's
   * artifacts in collection order (an expected run that collected nothing
   * holds an empty list).
   *
   * @var array<string, list<array{type: string, payload: array<string, mixed>, tool_call_id: string}>>
   */
  private array $artifacts = [];

  /**
   * Aggregate encoded payload bytes held per pipeline id.
   *
   * Kept in lockstep with $artifacts: a key exists exactly when the run is
   * expected.
   *
   * @var array<string, int>
   */
  private array $payloadBytes = [];

  /**
   * Constructs a ToolArtifactCollector.
   *
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger, used to report artifacts dropped for exceeding a cap.
   */
  public function __construct(
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function expect(string $pipelineId): void {
    if ($pipelineId === '' || isset($this->artifacts[$pipelineId])) {
      return;
    }
    $this->artifacts[$pipelineId] = [];
    $this->payloadBytes[$pipelineId] = 0;
  }

  /**
   * {@inheritdoc}
   */
  public function collect(string $pipelineId, array $artifact, ?string $toolName = NULL): void {
    // Un-expected run: no drain owner, so keeping this would be a leak.
    if ($pipelineId === '' || !isset($this->artifacts[$pipelineId])) {
      return;
    }

    if (count($this->artifacts[$pipelineId]) >= self::MAX_ARTIFACTS_PER_RUN) {
      $this->logDrop('run already holds the maximum of ' . self::MAX_ARTIFACTS_PER_RUN . ' artifacts', $pipelineId, $artifact, $toolName);
      return;
    }

    $size = $this->payloadSize($artifact['payload']);
    if ($size === NULL || $size > self::MAX_PAYLOAD_BYTES) {
      $reason = $size === NULL
        ? 'payload is not encodable'
        : sprintf('payload is %d bytes, over the %d byte cap', $size, self::MAX_PAYLOAD_BYTES);
      $this->logDrop($reason, $pipelineId, $artifact, $toolName);
      return;
    }

    if ($this->payloadBytes[$pipelineId] + $size > self::MAX_TOTAL_PAYLOAD_BYTES) {
      $this->logDrop(sprintf('payload is %d bytes and the run already holds %d of its %d byte budget', $size, $this->payloadBytes[$pipelineId], self::MAX_TOTAL_PAYLOAD_BYTES), $pipelineId, $artifact, $toolName);
      return;
    }

    $this->payloadBytes[$pipelineId] += $size;
    $this->artifacts[$pipelineId][] = $artifact;
  }

  /**
   * {@inheritdoc}
   */
  public function drain(string $pipelineId): array {
    if ($pipelineId === '' || !isset($this->artifacts[$pipelineId])) {
      return [];
    }
    $collected = $this->artifacts[$pipelineId];
    // The run stays expected — a tool call after the drain still collects,
    // and release() is what ends the expectation. The byte budget resets
    // with the list: it bounds what one message will carry, and the drain
    // is what moves the held payloads onto a message.
    $this->artifacts[$pipelineId] = [];
    $this->payloadBytes[$pipelineId] = 0;
    return $collected;
  }

  /**
   * {@inheritdoc}
   */
  public function release(string $pipelineId): void {
    unset($this->artifacts[$pipelineId], $this->payloadBytes[$pipelineId]);
  }

  /**
   * Measures a payload's encoded size in bytes.
   *
   * @param array<string, mixed> $payload
   *   The artifact payload.
   *
   * @return int|null
   *   The encoded byte length, or NULL when the payload cannot be encoded
   *   (a resource, a non-backed object, invalid UTF-8) — which is itself a
   *   reason to drop it, since it could not be persisted either.
   */
  private function payloadSize(array $payload): ?int {
    try {
      return strlen(json_encode($payload, JSON_THROW_ON_ERROR));
    }
    catch (\JsonException) {
      return NULL;
    }
  }

  /**
   * Logs one dropped artifact.
   *
   * @param string $reason
   *   Why it was dropped.
   * @param string $pipelineId
   *   The pipeline (execution) id the tool call ran under.
   * @param array{type: string, payload: array<string, mixed>, tool_call_id: string} $artifact
   *   The dropped artifact.
   * @param string|null $toolName
   *   The producing tool's name, when the caller supplied one.
   */
  private function logDrop(string $reason, string $pipelineId, array $artifact, ?string $toolName): void {
    $this->logger->warning('Dropped a "@type" tool artifact from tool @tool on pipeline @pipeline (call @call): @reason.', [
      '@type' => $artifact['type'],
      '@tool' => $toolName ?? '(unnamed)',
      '@pipeline' => $pipelineId,
      '@call' => $artifact['tool_call_id'] !== '' ? $artifact['tool_call_id'] : '(none)',
      '@reason' => $reason,
    ]);
  }

}
