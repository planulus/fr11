<?php

declare(strict_types=1);

namespace Drupal\flowdrop_orchestration\Gate;

/**
 * Everything the confirmation gate needs to know about one node execution.
 *
 * Built by the runtime at the single node-execution chokepoint, after
 * parameter resolution and before the processor runs — deliberately, so the
 * operator's prompt can show the *resolved* arguments of the call they are
 * approving. Consent is bound to exactly this call: the gate hashes
 * $consentArgs and only a resolution recorded against the same hash is
 * honored.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class ConfirmationGateRequest {

  /**
   * Constructs a ConfirmationGateRequest.
   *
   * @param string $executionId
   *   The execution ID of the current run.
   * @param string $nodeId
   *   The node instance about to execute.
   * @param int|null $jobId
   *   The executing job's entity ID, or NULL on stateless paths. Consent is
   *   correlated per job: without a job the gate can still pause, but no
   *   resolution can be consumed (fail closed — the question is re-asked).
   * @param string $nodeLabel
   *   The node's human-readable label, for the operator prompt.
   * @param string $nodeTypeLabel
   *   The node type's human-readable label, for the operator prompt.
   * @param array<string, mixed> $consentArgs
   *   The resolved semantic arguments consent binds to. Internal parameters
   *   (names starting with "__") are excluded by the builder; everything
   *   else participates in the hash.
   * @param array<string, mixed> $promptArgs
   *   The subset of $consentArgs shown to the operator. Callers must apply
   *   the same ceiling as what a model may see for a tool call — config-only
   *   parameters are excluded and any value a secret was substituted into is
   *   replaced by '<secret>' before this DTO is built. The prompt is
   *   persisted verbatim; only $consentArgs' digest is.
   */
  public function __construct(
    public readonly string $executionId,
    public readonly string $nodeId,
    public readonly ?int $jobId,
    public readonly string $nodeLabel,
    public readonly string $nodeTypeLabel,
    public readonly array $consentArgs,
    public readonly array $promptArgs,
  ) {}

}
