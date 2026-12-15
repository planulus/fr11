<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Service\Orchestrator;

use Drupal\flowdrop_pipeline\Service\FailureRecorder;
use Drupal\flowdrop_pipeline\Service\FailureRecorderInterface;
use Drupal\flowdrop\DTO\OutputInterface;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorInterface;
use Drupal\flowdrop_runtime\Constants\ExecutionStatus;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionResult;
use Drupal\flowdrop_runtime\Event\NodeSkippedEvent;
use Drupal\flowdrop_runtime\Service\Orchestrator\Trait\PipelineCreationTrait;
use Drupal\flowdrop_runtime\Service\RealTime\RealTimeManagerInterface;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeServiceInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface;
use Drupal\flowdrop_runtime\Service\WorkflowState\WorkflowStateManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Job-free foundation shared by every orchestrator strategy.
 *
 * Carries the collaborators and plumbing every strategy needs regardless of
 * its execution model:
 * - Lazy, bundle-aware pipeline storage resolution
 *   ({@see getPipelineStorage()} / {@see getPreferredPipelineBundle()}).
 * - Pipeline creation and interrupt handling (via traits), including the
 *   trait accessor implementations.
 * - The shared error-edge payload shape
 *   ({@see buildErrorEdgePayload()}) so every strategy that routes a node
 *   failure down an error edge emits the identical `{error: {...}}` contract.
 *
 * Two families extend this class:
 * - {@see AbstractOrchestratorBase} adds the job/pipeline execution spine
 *   (executeJob, retries, error routing, signal polling, snapshots) used by
 *   the sync-pipeline, async and stategraph strategies.
 * - {@see SynchronousOrchestrator} executes the compiled graph directly,
 *   without job entities.
 *
 * @api
 */
abstract class AbstractOrchestratorCore implements OrchestratorInterface, PipelineAwareOrchestratorInterface {
  use InterruptHandlingTrait;
  use PipelineCreationTrait;

  /**
   * The pipeline storage registry.
   */
  private readonly PipelineStorageRegistryInterface $pipelineStorageRegistry;

  /**
   * The pipeline storage for the current bundle.
   *
   * Lazily initialized on first call to getPipelineStorage(). Private to
   * enforce use of getPipelineStorage() so the lazy-init invariant holds.
   */
  private PipelineStorageInterface $pipelineStorage;

  /**
   * Records job and pipeline failures so the status change survives.
   */
  protected readonly FailureRecorderInterface $failureRecorder;

  /**
   * Constructs a new AbstractOrchestratorCore.
   *
   * @param \Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface $pipelineStorageRegistry
   *   The pipeline storage registry.
   * @param \Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeServiceInterface $nodeRuntime
   *   The node runtime service.
   * @param \Symfony\Component\EventDispatcher\EventDispatcherInterface $eventDispatcher
   *   The event dispatcher.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger service.
   * @param \Drupal\flowdrop_runtime\Service\WorkflowState\WorkflowStateManagerInterface|null $workflowStateManager
   *   The workflow state manager (optional).
   * @param \Drupal\flowdrop_runtime\Service\RealTime\RealTimeManagerInterface|null $realTimeManager
   *   The real-time manager (optional).
   * @param \Drupal\flowdrop_pipeline\Service\FailureRecorderInterface|null $failureRecorder
   *   The failure recorder (optional; the default recorder logging to this
   *   orchestrator's channel is used when none is given).
   */
  public function __construct(
    PipelineStorageRegistryInterface $pipelineStorageRegistry,
    protected readonly NodeRuntimeServiceInterface $nodeRuntime,
    protected readonly EventDispatcherInterface $eventDispatcher,
    protected readonly LoggerInterface $logger,
    protected readonly ?WorkflowStateManagerInterface $workflowStateManager = NULL,
    protected readonly ?RealTimeManagerInterface $realTimeManager = NULL,
    ?FailureRecorderInterface $failureRecorder = NULL,
  ) {
    $this->pipelineStorageRegistry = $pipelineStorageRegistry;
    $this->failureRecorder = $failureRecorder ?? new FailureRecorder($logger);
  }

  /**
   * Announces a node skipped for want of an input, as BR-7 announces a skip.
   *
   * A required `when_missing: skip` parameter had nothing to resolve
   * (CFG-21): NodeRuntimeService returned a skipped result and announced
   * nothing past the start. Every strategy announces it here, once, the way
   * the direct sync path announces an untaken branch: the execution log, a
   * real-time SKIPPED update and a NodeSkippedEvent, all carrying BR-7's
   * fixed reason `branch_not_active`. The finer cause (`input_missing`) and
   * the parameter ride along on the real-time update; recording the skip in
   * the run's own state (results, jobs, snapshot) stays with the caller.
   *
   * @param string $executionId
   *   The execution ID.
   * @param string $workflowId
   *   The workflow ID.
   * @param string $nodeTypeId
   *   The node-type entity ID.
   * @param array<string, mixed> $nodeData
   *   The node's data for the event (the workflow node array where the
   *   strategy has it, else at least its id).
   * @param \Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionResult $result
   *   The skipped result.
   */
  protected function announceInputMissingSkip(
    string $executionId,
    string $workflowId,
    string $nodeTypeId,
    array $nodeData,
    NodeExecutionResult $result,
  ): void {
    $nodeId = $result->getNodeId();
    $details = $result->skipDetails();
    $parameter = $details[NodeExecutionResult::SKIP_PARAMETER_KEY] ?? '';

    $this->nodeRuntime->getExecutionLogger()->logNodeSkipped(
      $executionId,
      $nodeId,
      $nodeTypeId,
      "required input '{$parameter}' missing",
    );

    $this->realTimeManager?->updateNodeStatus(
      $executionId,
      $nodeId,
      ExecutionStatus::SKIPPED,
      [
        "node_type_id" => $nodeTypeId,
        "reason" => NodeExecutionResult::SKIP_REASON_BRANCH_NOT_ACTIVE,
      ] + $details,
    );

    $this->eventDispatcher->dispatch(
      new NodeSkippedEvent(
        nodeData: $nodeData,
        executionId: $executionId,
        workflowId: $workflowId,
        reason: NodeExecutionResult::SKIP_REASON_BRANCH_NOT_ACTIVE,
      ),
      NodeSkippedEvent::NAME
    );
  }

  /**
   * Builds the payload delivered down an error edge for a failed node.
   *
   * Every orchestrator strategy that routes a node failure down an error
   * edge must emit this exact shape on the reserved `error` output port —
   * the error-handler contract is `{message, code, node_id, retryable}`.
   * Centralised here so the shape cannot drift between execution models.
   *
   * @param \Drupal\flowdrop\DTO\OutputInterface $output
   *   The error-status output the node produced.
   * @param string $nodeId
   *   The failing node's ID.
   *
   * @return array{message: string, code: string|int|null, node_id: string, retryable: bool, details?: array<string, mixed>}
   *   The error payload for the reserved `error` output port. `details` is
   *   present only when the Output carries `error_details` metadata — a
   *   structured verdict such as the confirmation gate's decline record
   *   (`{type: confirmation_declined, reason, declined_by, declined_at,
   *   interrupt_id}`).
   */
  protected function buildErrorEdgePayload(OutputInterface $output, string $nodeId): array {
    $payload = [
      "message" => $output->getErrorMessage() ?? "Node {$nodeId} reported an error",
      "code" => $output->getErrorCode(),
      "node_id" => $nodeId,
      "retryable" => $output->getMetadata("error_retryable") === TRUE,
    ];
    $details = $output->getMetadata("error_details");
    if (is_array($details) && $details !== []) {
      $payload["details"] = self::stringKeyed($details);
    }
    return $payload;
  }

  /**
   * Re-keys an array with string keys.
   *
   * PHP canonicalizes numeric-string keys back to integers, so this is a
   * runtime no-op; it exists to state the string-keyed shape metadata
   * arrays carry.
   *
   * @param array<mixed> $values
   *   The raw array.
   *
   * @return array<string, mixed>
   *   The same array, typed with string keys.
   */
  protected static function stringKeyed(array $values): array {
    $result = [];
    foreach ($values as $key => $item) {
      $result[(string) $key] = $item;
    }
    return $result;
  }

  /**
   * Returns the real-time manager, failing when it was not injected.
   *
   * @return \Drupal\flowdrop_runtime\Service\RealTime\RealTimeManagerInterface
   *   The real-time manager service.
   *
   * @throws \RuntimeException
   *   When no real-time manager was injected.
   */
  protected function getRealTimeManager(): RealTimeManagerInterface {
    if ($this->realTimeManager === NULL) {
      throw new \RuntimeException("RealTimeManager required but not injected.");
    }
    return $this->realTimeManager;
  }

  // =========================================================================
  // Trait accessor implementations
  // =========================================================================

  /**
   * {@inheritdoc}
   */
  public function getPreferredPipelineBundle(): string {
    return PipelineStorageRegistryInterface::BUNDLE_DEFAULT;
  }

  /**
   * {@inheritdoc}
   */
  protected function getPipelineStorage(): PipelineStorageInterface {
    if (!isset($this->pipelineStorage)) {
      $this->pipelineStorage = $this->pipelineStorageRegistry->getStorage($this->getPreferredPipelineBundle());
    }
    return $this->pipelineStorage;
  }

  /**
   * {@inheritdoc}
   */
  protected function getPipelineCreationLogger(): LoggerInterface {
    return $this->logger;
  }

  /**
   * {@inheritdoc}
   */
  protected function getPipelineCreationEventDispatcher(): EventDispatcherInterface {
    return $this->eventDispatcher;
  }

  /**
   * {@inheritdoc}
   */
  protected function getInterruptRealTimeManager(): RealTimeManagerInterface {
    return $this->getRealTimeManager();
  }

  /**
   * {@inheritdoc}
   */
  protected function getInterruptEventDispatcher(): EventDispatcherInterface {
    return $this->eventDispatcher;
  }

  /**
   * {@inheritdoc}
   */
  protected function getInterruptLogger(): LoggerInterface {
    return $this->logger;
  }

}
