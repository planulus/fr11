<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Service\WorkflowState;

use Drupal\flowdrop\DTO\JsApi\Edge as TransportEdge;
use Drupal\flowdrop_orchestration\DTO\Snapshot\NodeSnapshot;
use Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface;
use Drupal\flowdrop_runtime\DTO\Snapshot\ValidationResult;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Psr\Log\LoggerInterface;

/**
 * Default implementation of WorkflowStateManagerInterface.
 *
 * This implementation provides:
 * - In-memory caching of snapshots for fast access during execution.
 * - Persistent storage via EntitySnapshotStorage.
 * - Validation of snapshots against workflow definitions.
 *
 * @internal This class is not part of the public API and may change without notice.
 *
 * @see \Drupal\flowdrop_runtime\Service\WorkflowState\WorkflowStateManagerInterface
 */
class WorkflowStateManager implements WorkflowStateManagerInterface {

  /**
   * In-memory cache of snapshots by execution ID.
   *
   * @var array<string, WorkflowSnapshot>
   */
  private array $snapshots = [];

  /**
   * Constructs a new WorkflowStateManager.
   *
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger service.
   * @param \Drupal\flowdrop_runtime\Service\WorkflowState\EntitySnapshotStorage|null $entityStorage
   *   The entity storage for persistent snapshots.
   */
  public function __construct(
    private readonly LoggerInterface $logger,
    private readonly ?EntitySnapshotStorage $entityStorage = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getSnapshot(string $executionId): ?WorkflowSnapshot {
    return $this->snapshots[$executionId] ?? NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function save(WorkflowSnapshot $snapshot): WorkflowSnapshot {
    $executionId = $snapshot->executionId;

    // Update the snapshot with current timestamp.
    $now = time();
    $updatedSnapshot = new WorkflowSnapshot(
      workflowId: $snapshot->workflowId,
      workflowVersion: $snapshot->workflowVersion,
      executionId: $snapshot->executionId,
      status: $snapshot->status,
      nodeStates: $snapshot->nodeStates,
      initialInput: $snapshot->initialInput,
      messages: $snapshot->messages,
      iterator: $snapshot->iterator,
      iterationCount: $snapshot->iterationCount,
      threadId: $snapshot->threadId,
      error: $snapshot->error,
      metadata: $snapshot->metadata,
      createdAt: $snapshot->createdAt ?: $now,
      updatedAt: $now,
    );

    // Store in memory cache.
    $this->snapshots[$executionId] = $updatedSnapshot;

    // Persist to entity storage if available.
    if ($this->entityStorage !== NULL) {
      try {
        $this->entityStorage->save($updatedSnapshot);
        $this->logger->debug("Persisted workflow snapshot @exec to entity storage", [
          "@exec" => $executionId,
        ]);
      }
      catch (\Exception $e) {
        $this->logger->error("Failed to persist workflow snapshot @exec: @error", [
          "@exec" => $executionId,
          "@error" => $e->getMessage(),
        ]);
      }
    }

    $this->logger->debug("Saved workflow snapshot @exec (status: @status)", [
      "@exec" => $executionId,
      "@status" => $updatedSnapshot->status,
    ]);

    return $updatedSnapshot;
  }

  /**
   * {@inheritdoc}
   */
  public function delete(string $executionId): bool {
    if (!isset($this->snapshots[$executionId])) {
      return FALSE;
    }

    unset($this->snapshots[$executionId]);

    $this->logger->debug("Deleted workflow snapshot @exec", [
      "@exec" => $executionId,
    ]);

    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function validateSnapshot(
    WorkflowSnapshot $snapshot,
    array $workflowDefinition,
  ): ValidationResult {
    $errors = [];
    $warnings = [];

    // 1. Validate workflow version.
    $expectedVersion = $this->computeWorkflowVersion($workflowDefinition);
    if ($snapshot->workflowVersion !== "" && $snapshot->workflowVersion !== $expectedVersion) {
      $errors[] = ValidationResult::error(
        code: ValidationResult::ERROR_VERSION_MISMATCH,
        message: "Workflow version mismatch. Expected: {$expectedVersion}, got: {$snapshot->workflowVersion}",
        details: [
          "expected" => $expectedVersion,
          "actual" => $snapshot->workflowVersion,
        ],
      );
    }

    // 2. Validate all node IDs exist in workflow.
    $workflowNodeIds = $this->extractNodeIds($workflowDefinition);
    foreach ($snapshot->nodeStates as $nodeId => $nodeSnapshot) {
      if (!in_array($nodeId, $workflowNodeIds, TRUE)) {
        $errors[] = ValidationResult::error(
          code: ValidationResult::ERROR_UNKNOWN_NODE,
          message: "Node '{$nodeId}' in snapshot does not exist in workflow definition",
          nodeId: $nodeId,
        );
      }
    }

    // 3. Check for orphan nodes in workflow not in snapshot (warning only).
    foreach ($workflowNodeIds as $nodeId) {
      if (!isset($snapshot->nodeStates[$nodeId])) {
        $warnings[] = ValidationResult::warning(
          code: ValidationResult::WARNING_ORPHAN_NODE,
          message: "Node '{$nodeId}' in workflow has no state in snapshot",
          nodeId: $nodeId,
        );
      }
    }

    // 4. Validate dependencies.
    $depResult = $this->validateDependencies($snapshot, $workflowDefinition);
    if (!$depResult->isValid()) {
      $errors = array_merge($errors, $depResult->getErrors());
    }
    $warnings = array_merge($warnings, $depResult->getWarnings());

    if (!empty($errors)) {
      return ValidationResult::invalid($errors, $warnings, [
        "validated_at" => time(),
        "workflow_id" => $snapshot->workflowId,
      ]);
    }

    return ValidationResult::valid($warnings, [
      "validated_at" => time(),
      "workflow_id" => $snapshot->workflowId,
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function validateDependencies(
    WorkflowSnapshot $snapshot,
    array $workflowDefinition,
  ): ValidationResult {
    $errors = [];
    $warnings = [];

    // Build dependency map from edges.
    $edges = $workflowDefinition["edges"] ?? [];
    $dependencies = $this->buildDependencyMap(is_array($edges) ? $edges : []);

    // For each completed node, check that all its dependencies are completed.
    foreach ($snapshot->nodeStates as $nodeId => $nodeSnapshot) {
      if (!$nodeSnapshot->isCompleted()) {
        continue;
      }

      $deps = $dependencies[$nodeId] ?? [];
      foreach ($deps as $depNodeId) {
        $depSnapshot = $snapshot->getNodeState($depNodeId);

        if ($depSnapshot === NULL) {
          $errors[] = ValidationResult::error(
            code: ValidationResult::ERROR_DEPENDENCY_NOT_MET,
            message: "Node '{$nodeId}' is completed but dependency '{$depNodeId}' has no state",
            nodeId: $nodeId,
            details: ["missing_dependency" => $depNodeId],
          );
        }
        elseif (!$depSnapshot->isCompleted() && $depSnapshot->status !== NodeSnapshot::STATUS_SKIPPED) {
          $errors[] = ValidationResult::error(
            code: ValidationResult::ERROR_DEPENDENCY_NOT_MET,
            message: "Node '{$nodeId}' is completed but dependency '{$depNodeId}' is {$depSnapshot->status}",
            nodeId: $nodeId,
            details: [
              "dependency_node" => $depNodeId,
              "dependency_status" => $depSnapshot->status,
            ],
          );
        }
      }

      // Warning if injected without verifying dependencies.
      if ($nodeSnapshot->injected && !empty($deps)) {
        $warnings[] = ValidationResult::warning(
          code: ValidationResult::WARNING_INJECTED_WITHOUT_DEPENDENCY,
          message: "Injected node '{$nodeId}' has dependencies that should be verified",
          nodeId: $nodeId,
          details: ["dependencies" => $deps],
        );
      }
    }

    if (!empty($errors)) {
      return ValidationResult::invalid($errors, $warnings);
    }

    return ValidationResult::valid($warnings);
  }

  /**
   * {@inheritdoc}
   */
  public function computeWorkflowVersion(array $workflowDefinition): string {
    // Create a normalized representation for hashing. Only well-formed
    // (array) node/edge entries participate; anything else would have
    // fataled on the offset access below.
    $rawNodes = $workflowDefinition["nodes"] ?? [];
    $rawEdges = $workflowDefinition["edges"] ?? [];
    /** @var list<array<string, mixed>> $nodes */
    $nodes = is_array($rawNodes) ? array_values(array_filter($rawNodes, 'is_array')) : [];
    /** @var list<array<string, mixed>> $edges */
    $edges = is_array($rawEdges) ? array_values(array_filter($rawEdges, 'is_array')) : [];

    // Sort nodes and edges by ID for consistent hashing.
    usort($nodes, fn(array $a, array $b) => ($a["id"] ?? "") <=> ($b["id"] ?? ""));
    usort($edges, fn(array $a, array $b) => ($a["id"] ?? "") <=> ($b["id"] ?? ""));

    // Extract only structural elements (not labels/positions).
    $structural = [
      "nodes" => array_map(fn(array $n) => [
        "id" => $n["id"] ?? "",
        "type" => is_array($n["data"] ?? NULL) ? ($n["data"]["type"] ?? "") : "",
      ], $nodes),
      "edges" => array_map(function (array $e) {
        $edge = TransportEdge::fromArray($e);
        return [
          "id" => $edge->getId(),
          "source" => $edge->getSource(),
          "target" => $edge->getTarget(),
          "sourceHandle" => $edge->getSourceHandle(),
          "targetHandle" => $edge->getTargetHandle(),
        ];
      }, $edges),
    ];

    return substr(hash("sha256", json_encode($structural) ?: ""), 0, 16);
  }

  /**
   * {@inheritdoc}
   */
  public function getSnapshotEntity(string $executionId): ?FlowDropWorkflowSnapshotInterface {
    if ($this->entityStorage === NULL) {
      return NULL;
    }

    return $this->entityStorage->loadByExecutionId($executionId);
  }

  /**
   * Extracts node IDs from a workflow definition.
   *
   * @param array<string, mixed> $workflowDefinition
   *   The workflow definition.
   *
   * @return array<string>
   *   Array of node IDs.
   */
  private function extractNodeIds(array $workflowDefinition): array {
    $nodes = $workflowDefinition["nodes"] ?? [];
    if (!is_array($nodes)) {
      return [];
    }
    $ids = [];
    foreach ($nodes as $node) {
      $id = is_array($node) ? ($node["id"] ?? "") : "";
      $ids[] = is_scalar($id) ? (string) $id : "";
    }
    return $ids;
  }

  /**
   * Builds a dependency map from workflow edges.
   *
   * @param array<mixed> $edges
   *   The workflow edges. Malformed (non-array) entries and non-string
   *   endpoints are skipped.
   *
   * @return array<string, array<string>>
   *   Map of node ID to array of dependency node IDs.
   */
  private function buildDependencyMap(array $edges): array {
    $dependencies = [];

    foreach ($edges as $edge) {
      if (!is_array($edge)) {
        continue;
      }
      $source = $edge["source"] ?? "";
      $target = $edge["target"] ?? "";

      if (!is_string($source) || !is_string($target) || $source === "" || $target === "") {
        continue;
      }

      if (!isset($dependencies[$target])) {
        $dependencies[$target] = [];
      }

      if (!in_array($source, $dependencies[$target], TRUE)) {
        $dependencies[$target][] = $source;
      }
    }

    return $dependencies;
  }

}
