<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\WorkflowState;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_orchestration\DTO\Snapshot\NodeSnapshot;
use Drupal\flowdrop_runtime\DTO\Snapshot\ValidationResult;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_runtime\Service\WorkflowState\EntitySnapshotStorage;
use Drupal\flowdrop_runtime\Service\WorkflowState\WorkflowStateManager;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;

/**
 * Tests the WorkflowStateManager service.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(WorkflowStateManager::class)]
class WorkflowStateManagerTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The workflow state manager under test.
   *
   * @var \Drupal\flowdrop_runtime\Service\WorkflowState\WorkflowStateManager
   */
  private WorkflowStateManager $stateManager;

  /**
   * Mock logger.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Psr\Log\LoggerInterface>
   */
  private $logger;

  /**
   * Mock entity storage.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_runtime\Service\WorkflowState\EntitySnapshotStorage>
   */
  private $entityStorage;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->logger = $this->prophesize(LoggerInterface::class);
    $this->entityStorage = $this->prophesize(EntitySnapshotStorage::class);

    // Allow any logging calls (void return type, no willReturn).
    $this->logger->debug(Argument::any(), Argument::any());
    $this->logger->info(Argument::any(), Argument::any());
    $this->logger->error(Argument::any(), Argument::any());

    $this->stateManager = new WorkflowStateManager(
      $this->logger->reveal(),
      $this->entityStorage->reveal()
    );
  }

  /**
   * Tests save().
   */
  public function testSavePersistsToEntityStorage(): void {
    $snapshot = WorkflowSnapshot::create(
      workflowId: "test_workflow",
      workflowVersion: "abc123",
      initialInput: ["data" => "test"],
    );

    // Expect the entity storage to receive a save call.
    $this->entityStorage->save(Argument::type(WorkflowSnapshot::class))
      ->shouldBeCalled();

    $savedSnapshot = $this->stateManager->save($snapshot);

    $this->assertEquals($snapshot->executionId, $savedSnapshot->executionId);
    $this->assertGreaterThan(0, $savedSnapshot->updatedAt);
  }

  /**
   * Tests save().
   */
  public function testSaveUpdatesTimestamp(): void {
    $snapshot = WorkflowSnapshot::create(
      workflowId: "test_workflow",
      workflowVersion: "abc123",
    );

    $this->entityStorage->save(Argument::any())->shouldBeCalled();

    $beforeSave = time();
    $savedSnapshot = $this->stateManager->save($snapshot);
    $afterSave = time();

    $this->assertGreaterThanOrEqual($beforeSave, $savedSnapshot->updatedAt);
    $this->assertLessThanOrEqual($afterSave, $savedSnapshot->updatedAt);
  }

  /**
   * Tests getSnapshot().
   */
  public function testGetSnapshotReturnsNullForNonexistent(): void {
    $result = $this->stateManager->getSnapshot("nonexistent_exec_id");
    $this->assertNull($result);
  }

  /**
   * Tests getSnapshot().
   */
  public function testGetSnapshotReturnsSavedSnapshot(): void {
    $snapshot = WorkflowSnapshot::create(
      workflowId: "test_workflow",
      workflowVersion: "abc123",
    );

    $this->entityStorage->save(Argument::any())->shouldBeCalled();
    $this->stateManager->save($snapshot);

    $retrieved = $this->stateManager->getSnapshot($snapshot->executionId);

    $this->assertNotNull($retrieved);
    $this->assertEquals($snapshot->executionId, $retrieved->executionId);
  }

  /**
   * Tests computeWorkflowVersion().
   *
   * Covers spec-registry: INT-7 (version hashes structural data only).
   */
  public function testComputeWorkflowVersion(): void {
    $workflowDef = [
      "nodes" => [
        ["id" => "node_1", "data" => ["type" => "input"]],
        ["id" => "node_2", "data" => ["type" => "output"]],
      ],
      "edges" => [
        ["id" => "edge_1", "source" => "node_1", "target" => "node_2"],
      ],
    ];

    $version1 = $this->stateManager->computeWorkflowVersion($workflowDef);

    // Should return a non-empty string.
    $this->assertNotEmpty($version1);
    $this->assertEquals(16, strlen($version1));

    // Same definition should produce same version.
    $version2 = $this->stateManager->computeWorkflowVersion($workflowDef);
    $this->assertEquals($version1, $version2);

    // Different definition should produce different version.
    $differentDef = [
      "nodes" => [
        ["id" => "node_1", "data" => ["type" => "input"]],
        ["id" => "node_3", "data" => ["type" => "output"]],
      ],
      "edges" => [],
    ];
    $version3 = $this->stateManager->computeWorkflowVersion($differentDef);
    $this->assertNotEquals($version1, $version3);
  }

  /**
   * Tests delete().
   */
  public function testDelete(): void {
    $snapshot = WorkflowSnapshot::create(
      workflowId: "test_workflow",
      workflowVersion: "abc123",
    );

    $this->entityStorage->save(Argument::any())->shouldBeCalled();
    $this->stateManager->save($snapshot);

    $deleted = $this->stateManager->delete($snapshot->executionId);
    $this->assertTrue($deleted);

    // Should no longer be retrievable from in-memory cache.
    $retrieved = $this->stateManager->getSnapshot($snapshot->executionId);
    $this->assertNull($retrieved);
  }

  /**
   * Tests delete().
   */
  public function testDeleteReturnsFalseForNonexistent(): void {
    $deleted = $this->stateManager->delete("nonexistent_id");
    $this->assertFalse($deleted);
  }

  /**
   * Tests validateSnapshot().
   *
   * Covers spec-registry: INT-8 (version mismatch is a resume error).
   */
  public function testValidateSnapshotVersionMismatch(): void {
    $snapshot = WorkflowSnapshot::create(
      workflowId: "test_workflow",
      workflowVersion: "old_version",
    );

    $workflowDef = [
      "nodes" => [["id" => "node_1", "data" => ["type" => "input"]]],
      "edges" => [],
    ];

    $result = $this->stateManager->validateSnapshot($snapshot, $workflowDef);

    // Should have version mismatch error.
    $this->assertFalse($result->isValid());
    $this->assertTrue($result->hasErrors());
  }

  /**
   * Tests validateSnapshot().
   *
   * Covers spec-registry: INT-8 (unknown node is a resume error).
   */
  public function testValidateSnapshotUnknownNode(): void {
    $snapshot = WorkflowSnapshot::create(
      workflowId: "test_workflow",
      workflowVersion: "",
    );
    $snapshot = $snapshot->withInitializedNodes([
      ["id" => "unknown_node"],
    ]);

    $workflowDef = [
      "nodes" => [["id" => "node_1", "data" => ["type" => "input"]]],
      "edges" => [],
    ];

    $result = $this->stateManager->validateSnapshot($snapshot, $workflowDef);

    // Should have unknown node error.
    $this->assertFalse($result->isValid());
  }

  /**
   * A completed node whose dependency is skipped is a consistent state.
   *
   * Covers spec-registry: INT-8 (dependency validation before resume).
   */
  public function testValidateDependenciesSkippedDependencyIsValid(): void {
    $snapshot = WorkflowSnapshot::create(
      workflowId: "test_workflow",
      workflowVersion: "",
    );
    $snapshot = $snapshot
      ->withNodeState(NodeSnapshot::skipped("dep"))
      ->withNodeCompleted("node_1", ["result" => "ok"]);

    $workflowDef = [
      "nodes" => [["id" => "dep"], ["id" => "node_1"]],
      "edges" => [["source" => "dep", "target" => "node_1"]],
    ];

    $result = $this->stateManager->validateDependencies($snapshot, $workflowDef);

    $this->assertTrue($result->isValid());
    $this->assertFalse($result->hasErrors());
  }

  /**
   * A completed node whose dependency never ran is inconsistent.
   *
   * Covers spec-registry: INT-8 (unmet dependency is a resume error).
   */
  public function testValidateDependenciesUnmetDependencyIsError(): void {
    $snapshot = WorkflowSnapshot::create(
      workflowId: "test_workflow",
      workflowVersion: "",
    );
    $snapshot = $snapshot
      ->withNodeState(NodeSnapshot::running("dep"))
      ->withNodeCompleted("node_1", ["result" => "ok"]);

    $workflowDef = [
      "nodes" => [["id" => "dep"], ["id" => "node_1"]],
      "edges" => [["source" => "dep", "target" => "node_1"]],
    ];

    $result = $this->stateManager->validateDependencies($snapshot, $workflowDef);

    $this->assertFalse($result->isValid());
    $this->assertTrue($result->hasErrors());
  }

  /**
   * A definition node absent from the snapshot warns but stays valid.
   *
   * The asymmetry is the contract: a snapshot node the definition does not
   * know is an ERROR (the graph changed under the run), while a definition
   * node the snapshot has no state for is only a WARNING — that is simply
   * work not reached yet, which is the normal shape of a mid-run snapshot.
   * Warnings must never flip `isValid()`, or every resumable snapshot would
   * be refused.
   *
   * Covers spec-registry: INT-8 (orphan node is a warning, and warnings keep
   * the result valid)
   */
  public function testOrphanNodeIsWarningAndStillValid(): void {
    $snapshot = WorkflowSnapshot::create(
      workflowId: "test_workflow",
      workflowVersion: "",
    );
    $snapshot = $snapshot->withNodeCompleted("node_1", ["result" => "ok"]);

    $workflowDef = [
      "nodes" => [["id" => "node_1"], ["id" => "node_2"]],
      "edges" => [],
    ];

    $result = $this->stateManager->validateSnapshot($snapshot, $workflowDef);

    $this->assertTrue($result->isValid(),
      'A node the run has not reached yet must not invalidate the snapshot.');
    $this->assertFalse($result->hasErrors());
    $warnings = $result->getWarnings();
    $this->assertCount(1, $warnings);
    $this->assertSame(ValidationResult::WARNING_ORPHAN_NODE, $warnings[0]["code"]);
    $this->assertSame("node_2", $warnings[0]["nodeId"] ?? NULL);
  }

  /**
   * An empty snapshot version skips the version check entirely.
   *
   * `workflowVersion === ""` is the "version unknown" case (a snapshot built
   * for a pipeline with no workflow entity, see INT-6). It must not be
   * compared, because the computed hash of any definition is non-empty and
   * every such snapshot would fail. Three of the dependency tests above rely
   * on this bypass silently; this pins it directly.
   *
   * Covers spec-registry: INT-8 (an empty version is not a mismatch)
   */
  public function testEmptyVersionSkipsVersionCheck(): void {
    $snapshot = WorkflowSnapshot::create(
      workflowId: "test_workflow",
      workflowVersion: "",
    );

    $workflowDef = [
      "nodes" => [["id" => "node_1", "data" => ["type" => "input"]]],
      "edges" => [],
    ];

    // The definition hashes to something non-empty, so a naive comparison
    // would report a mismatch here.
    $this->assertNotSame("", $this->stateManager->computeWorkflowVersion($workflowDef));

    $result = $this->stateManager->validateSnapshot($snapshot, $workflowDef);

    $this->assertTrue($result->isValid());
    $this->assertFalse($result->hasErrors(),
      'An unknown version must be skipped, not treated as a mismatch.');
  }

}
