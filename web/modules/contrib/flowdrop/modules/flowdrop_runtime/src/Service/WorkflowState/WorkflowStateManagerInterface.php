<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Service\WorkflowState;

use Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface;
use Drupal\flowdrop_runtime\DTO\Snapshot\ValidationResult;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;

/**
 * Interface for workflow state management.
 *
 * WorkflowStateManagerInterface is the storage-agnostic seam between the
 * orchestrators and snapshot persistence. Snapshots themselves are built by
 * the engines (each orchestrator assembles the node states it just produced)
 * and handed here to be versioned, stored and read back:
 *
 * - `computeWorkflowVersion()` stamps a snapshot with the structural hash that
 *   later detects a workflow edited underneath a stored run.
 * - `save()` / `getSnapshot()` / `delete()` are the storage operations.
 * - `getSnapshotEntity()` exposes the persisted entity so other entities
 *   (a pipeline, say) can link to it.
 * - `validateSnapshot()` / `validateDependencies()` answer whether a stored
 *   snapshot is still consistent with a workflow definition.
 *
 * Example usage:
 * @code
 * $version = $stateManager->computeWorkflowVersion($workflow);
 * // ... the engine builds $snapshot with that version ...
 * $snapshot = $stateManager->save($snapshot);
 *
 * $result = $stateManager->validateSnapshot($snapshot, $workflow);
 * if ($result->isValid()) {
 *   // The snapshot still matches the workflow definition.
 * }
 * @endcode
 *
 * @see \Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot
 * @see \Drupal\flowdrop_orchestration\DTO\Snapshot\NodeSnapshot
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
interface WorkflowStateManagerInterface {

  /**
   * Gets a snapshot by execution ID.
   *
   * @param string $executionId
   *   The execution ID.
   *
   * @return \Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot|null
   *   The snapshot or NULL if not found.
   */
  public function getSnapshot(string $executionId): ?WorkflowSnapshot;

  /**
   * Persists a snapshot to storage.
   *
   * @param \Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot $snapshot
   *   The snapshot to save.
   *
   * @return \Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot
   *   The saved snapshot (may have updated timestamps).
   */
  public function save(WorkflowSnapshot $snapshot): WorkflowSnapshot;

  /**
   * Deletes a snapshot from storage.
   *
   * @param string $executionId
   *   The execution ID of the snapshot to delete.
   *
   * @return bool
   *   TRUE if deleted, FALSE if not found.
   */
  public function delete(string $executionId): bool;

  /**
   * Validates a snapshot against a workflow definition.
   *
   * Checks:
   * - Workflow version matches.
   * - All node IDs exist in the workflow definition.
   * - Completed nodes have their dependencies also completed.
   *
   * @param \Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot $snapshot
   *   The snapshot to validate.
   * @param array<string, mixed> $workflowDefinition
   *   The workflow definition to validate against.
   *
   * @return \Drupal\flowdrop_runtime\DTO\Snapshot\ValidationResult
   *   The validation result with any errors/warnings.
   */
  public function validateSnapshot(
    WorkflowSnapshot $snapshot,
    array $workflowDefinition,
  ): ValidationResult;

  /**
   * Validates dependency integrity for a snapshot.
   *
   * Ensures that if a node is marked as completed, all its upstream
   * dependencies are also completed. This prevents invalid states where
   * a node's output depends on a pending upstream node.
   *
   * @param \Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot $snapshot
   *   The snapshot to validate.
   * @param array<string, mixed> $workflowDefinition
   *   The workflow definition with edges.
   *
   * @return \Drupal\flowdrop_runtime\DTO\Snapshot\ValidationResult
   *   The validation result.
   */
  public function validateDependencies(
    WorkflowSnapshot $snapshot,
    array $workflowDefinition,
  ): ValidationResult;

  /**
   * Computes a version hash for a workflow definition.
   *
   * The version hash is used to detect workflow changes that might
   * invalidate existing snapshots.
   *
   * @param array<string, mixed> $workflowDefinition
   *   The workflow definition.
   *
   * @return string
   *   A hash representing the workflow version.
   */
  public function computeWorkflowVersion(array $workflowDefinition): string;

  /**
   * Gets the underlying snapshot entity by execution ID.
   *
   * This provides access to the persistent entity for linking with other
   * entities (e.g., Pipeline -> Snapshot relationship).
   *
   * @param string $executionId
   *   The execution ID.
   *
   * @return \Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface|null
   *   The snapshot entity, or NULL if not found or no entity storage available.
   */
  public function getSnapshotEntity(string $executionId): ?FlowDropWorkflowSnapshotInterface;

}
