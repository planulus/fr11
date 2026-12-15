<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\WorkflowState;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshot;
use Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface;
use Drupal\flowdrop_runtime\Service\WorkflowState\EntitySnapshotStorage;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;

/**
 * Tests the EntitySnapshotStorage service.
 *
 * Covers spec-registry: INT-9 (snapshots persist as entities, keyed by
 * execution id, with cleanup).
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(EntitySnapshotStorage::class)]
class EntitySnapshotStorageTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The entity snapshot storage under test.
   *
   * @var \Drupal\flowdrop_runtime\Service\WorkflowState\EntitySnapshotStorage
   */
  private EntitySnapshotStorage $storage;

  /**
   * Mock entity type manager.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Entity\EntityTypeManagerInterface>
   */
  private $entityTypeManager;

  /**
   * Mock entity storage.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Entity\EntityStorageInterface>
   */
  private $entityStorage;

  /**
   * Mock logger.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Psr\Log\LoggerInterface>
   */
  private $logger;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->entityTypeManager = $this->prophesize(EntityTypeManagerInterface::class);
    $this->entityStorage = $this->prophesize(EntityStorageInterface::class);
    $this->logger = $this->prophesize(LoggerInterface::class);

    // Setup entity type manager to return mock storage.
    $this->entityTypeManager->getStorage("flowdrop_workflow_snapshot")
      ->willReturn($this->entityStorage->reveal());

    // Allow any logging calls (void return type).
    $this->storage = new EntitySnapshotStorage(
      $this->entityTypeManager->reveal(),
      $this->logger->reveal()
    );
  }

  /**
   * Creates a mock snapshot entity.
   *
   * @param \Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot $snapshot
   *   The snapshot DTO.
   * @param int $entityId
   *   The entity ID.
   *
   * @return \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface>
   *   The mocked entity.
   */
  private function createMockEntity(WorkflowSnapshot $snapshot, int $entityId = 1) {
    $entity = $this->prophesize(FlowDropWorkflowSnapshotInterface::class);
    $entity->id()->willReturn($entityId);
    $entity->toWorkflowSnapshot()->willReturn($snapshot);
    $entity->save()->willReturn(1);
    $entity->delete()->willReturn(NULL);
    return $entity;
  }

  /**
   * An existing row for the same execution id is overwritten in place.
   *
   * The store is keyed by execution id, not append-only: a run that snapshots
   * repeatedly (every node, plus a terminal one) must leave exactly ONE row
   * behind. If save() created a row per call, `load($executionId)` would start
   * returning whichever of several rows the storage happened to hand back
   * first, and cleanup counts would drift from the number of runs.
   *
   * Covers spec-registry: INT-9 (save() is an upsert keyed by executionId)
   */
  public function testSaveUpdatesExistingSnapshotForSameExecutionId(): void {
    $snapshot = WorkflowSnapshot::create(
      workflowId: "test_workflow",
      workflowVersion: "abc123",
    );

    $existing = $this->prophesize(FlowDropWorkflowSnapshotInterface::class);
    $existing->id()->willReturn(7);
    $existing->fromWorkflowSnapshot($snapshot)->shouldBeCalledOnce()
      ->willReturn($existing->reveal());
    $existing->save()->shouldBeCalledOnce()->willReturn(1);

    $this->entityStorage->loadByProperties(["execution_id" => $snapshot->executionId])
      ->willReturn([7 => $existing->reveal()]);
    // The create branch must NOT be taken — no second row for this execution.
    $this->entityStorage->create(Argument::any())->shouldNotBeCalled();

    $saved = $this->storage->save($snapshot);

    $this->assertSame($existing->reveal(), $saved,
      'The pre-existing entity must be returned, overwritten in place.');
  }

  /**
   * An unknown execution id creates a row instead.
   *
   * The other half of the upsert: the first snapshot of a run has nothing to
   * overwrite, so exactly one entity is created from the DTO and saved.
   *
   * Covers spec-registry: INT-9 (save() creates when nothing matches)
   */
  public function testSaveCreatesSnapshotWhenExecutionIdIsUnknown(): void {
    $snapshot = WorkflowSnapshot::create(
      workflowId: "test_workflow",
      workflowVersion: "abc123",
    );

    $this->entityStorage->loadByProperties(["execution_id" => $snapshot->executionId])
      ->willReturn([]);

    $created = $this->prophesize(FlowDropWorkflowSnapshot::class);
    $created->id()->willReturn(11);
    $created->fromWorkflowSnapshot($snapshot)->willReturn($created->reveal());
    $created->save()->shouldBeCalledOnce()->willReturn(1);

    $this->entityStorage->create([])->shouldBeCalledOnce()
      ->willReturn($created->reveal());

    $saved = $this->storage->save($snapshot);

    $this->assertSame($created->reveal(), $saved);
  }

  /**
   * Tests load().
   */
  public function testLoadReturnsSnapshotWhenFound(): void {
    $snapshot = WorkflowSnapshot::create(
      workflowId: "test_workflow",
      workflowVersion: "abc123",
    );

    $mockEntity = $this->createMockEntity($snapshot);
    $this->entityStorage->loadByProperties(["execution_id" => $snapshot->executionId])
      ->willReturn([1 => $mockEntity->reveal()]);

    $result = $this->storage->load($snapshot->executionId);

    $this->assertNotNull($result);
    $this->assertEquals($snapshot->workflowId, $result->workflowId);
  }

  /**
   * Tests load().
   */
  public function testLoadReturnsNullWhenNotFound(): void {
    $this->entityStorage->loadByProperties(["execution_id" => "nonexistent"])
      ->willReturn([]);

    $result = $this->storage->load("nonexistent");

    $this->assertNull($result);
  }

  /**
   * Tests loadByExecutionId().
   */
  public function testLoadByExecutionIdReturnsEntity(): void {
    $snapshot = WorkflowSnapshot::create(
      workflowId: "test_workflow",
      workflowVersion: "abc123",
    );

    $mockEntity = $this->createMockEntity($snapshot);
    $this->entityStorage->loadByProperties(["execution_id" => $snapshot->executionId])
      ->willReturn([1 => $mockEntity->reveal()]);

    $result = $this->storage->loadByExecutionId($snapshot->executionId);

    $this->assertInstanceOf(FlowDropWorkflowSnapshotInterface::class, $result);
  }

  /**
   * Tests loadByEntityId().
   */
  public function testLoadByEntityIdReturnsSnapshot(): void {
    $snapshot = WorkflowSnapshot::create(
      workflowId: "test_workflow",
      workflowVersion: "abc123",
    );

    $mockEntity = $this->createMockEntity($snapshot, 123);
    $this->entityStorage->load(123)->willReturn($mockEntity->reveal());

    $result = $this->storage->loadByEntityId(123);

    $this->assertNotNull($result);
    $this->assertEquals($snapshot->workflowId, $result->workflowId);
  }

  /**
   * Tests loadByEntityId().
   */
  public function testLoadByEntityIdReturnsNullWhenNotFound(): void {
    $this->entityStorage->load(999)->willReturn(NULL);

    $result = $this->storage->loadByEntityId(999);

    $this->assertNull($result);
  }

  /**
   * Tests delete().
   */
  public function testDeleteRemovesEntity(): void {
    $snapshot = WorkflowSnapshot::create(
      workflowId: "test_workflow",
      workflowVersion: "abc123",
    );

    $mockEntity = $this->createMockEntity($snapshot);
    $mockEntity->delete()->shouldBeCalled();

    $this->entityStorage->loadByProperties(["execution_id" => $snapshot->executionId])
      ->willReturn([1 => $mockEntity->reveal()]);

    $result = $this->storage->delete($snapshot->executionId);

    $this->assertTrue($result);
  }

  /**
   * Tests delete().
   */
  public function testDeleteReturnsFalseWhenNotFound(): void {
    $this->entityStorage->loadByProperties(["execution_id" => "nonexistent"])
      ->willReturn([]);

    $result = $this->storage->delete("nonexistent");

    $this->assertFalse($result);
  }

  /**
   * Tests exists().
   */
  public function testExistsReturnsTrueWhenFound(): void {
    $query = $this->prophesize(QueryInterface::class);
    $query->condition("execution_id", "test_exec")->willReturn($query);
    $query->count()->willReturn($query);
    $query->accessCheck(FALSE)->willReturn($query);
    $query->execute()->willReturn(1);

    $this->entityStorage->getQuery()->willReturn($query->reveal());

    $result = $this->storage->exists("test_exec");

    $this->assertTrue($result);
  }

  /**
   * Tests exists().
   */
  public function testExistsReturnsFalseWhenNotFound(): void {
    $query = $this->prophesize(QueryInterface::class);
    $query->condition("execution_id", "nonexistent")->willReturn($query);
    $query->count()->willReturn($query);
    $query->accessCheck(FALSE)->willReturn($query);
    $query->execute()->willReturn(0);

    $this->entityStorage->getQuery()->willReturn($query->reveal());

    $result = $this->storage->exists("nonexistent");

    $this->assertFalse($result);
  }

  /**
   * Tests loadLatestByThread().
   */
  public function testLoadLatestByThread(): void {
    $snapshot = WorkflowSnapshot::create(
      workflowId: "test_workflow",
      workflowVersion: "abc123",
      threadId: "thread_001",
    );

    $query = $this->prophesize(QueryInterface::class);
    $query->condition("thread_id", "thread_001")->willReturn($query);
    $query->sort("created", "DESC")->willReturn($query);
    $query->range(0, 1)->willReturn($query);
    $query->accessCheck(FALSE)->willReturn($query);
    $query->execute()->willReturn([42]);

    $this->entityStorage->getQuery()->willReturn($query->reveal());

    $mockEntity = $this->createMockEntity($snapshot, 42);
    $this->entityStorage->load(42)->willReturn($mockEntity->reveal());

    $result = $this->storage->loadLatestByThread("thread_001");

    $this->assertNotNull($result);
    $this->assertEquals("thread_001", $result->threadId);
  }

  /**
   * Tests loadLatestByThread().
   */
  public function testLoadLatestByThreadReturnsNullWhenEmpty(): void {
    $query = $this->prophesize(QueryInterface::class);
    $query->condition("thread_id", "thread_999")->willReturn($query);
    $query->sort("created", "DESC")->willReturn($query);
    $query->range(0, 1)->willReturn($query);
    $query->accessCheck(FALSE)->willReturn($query);
    $query->execute()->willReturn([]);

    $this->entityStorage->getQuery()->willReturn($query->reveal());

    $result = $this->storage->loadLatestByThread("thread_999");

    $this->assertNull($result);
  }

  /**
   * Tests listByWorkflow().
   */
  public function testListByWorkflow(): void {
    $snapshot1 = WorkflowSnapshot::create(
      workflowId: "my_workflow",
      workflowVersion: "v1",
    );
    $snapshot2 = WorkflowSnapshot::create(
      workflowId: "my_workflow",
      workflowVersion: "v1",
    );

    $query = $this->prophesize(QueryInterface::class);
    $query->condition("workflow_id", "my_workflow")->willReturn($query);
    $query->sort("created", "DESC")->willReturn($query);
    $query->range(0, 50)->willReturn($query);
    $query->accessCheck(FALSE)->willReturn($query);
    $query->execute()->willReturn([1, 2]);

    $this->entityStorage->getQuery()->willReturn($query->reveal());

    $mockEntity1 = $this->createMockEntity($snapshot1, 1);
    $mockEntity2 = $this->createMockEntity($snapshot2, 2);

    $this->entityStorage->loadMultiple([1, 2])
      ->willReturn([
        1 => $mockEntity1->reveal(),
        2 => $mockEntity2->reveal(),
      ]);

    $results = $this->storage->listByWorkflow("my_workflow", 50, 0);

    $this->assertCount(2, $results);
    foreach ($results as $result) {
      $this->assertEquals("my_workflow", $result->workflowId);
    }
  }

  /**
   * Tests cleanup().
   */
  public function testCleanup(): void {
    $oldTimestamp = time() - 86400 * 10;

    $query = $this->prophesize(QueryInterface::class);
    $query->condition("created", $oldTimestamp, "<")->willReturn($query);
    $query->condition("snapshot_status", ["completed", "failed"], "IN")->willReturn($query);
    $query->accessCheck(FALSE)->willReturn($query);
    $query->execute()->willReturn([1, 2, 3]);

    $this->entityStorage->getQuery()->willReturn($query->reveal());

    // Create mock entities to be deleted.
    $mockEntities = [];
    for ($i = 1; $i <= 3; $i++) {
      $entity = $this->prophesize(FlowDropWorkflowSnapshotInterface::class);
      $mockEntities[$i] = $entity->reveal();
    }

    $this->entityStorage->loadMultiple([1, 2, 3])->willReturn($mockEntities);
    $this->entityStorage->delete($mockEntities)->shouldBeCalled();

    $deleted = $this->storage->cleanup($oldTimestamp, ["completed", "failed"]);

    $this->assertEquals(3, $deleted);
  }

  /**
   * Tests cleanup().
   */
  public function testCleanupReturnsZeroWhenNothingToDelete(): void {
    $query = $this->prophesize(QueryInterface::class);
    $query->condition("created", Argument::any(), "<")->willReturn($query);
    $query->accessCheck(FALSE)->willReturn($query);
    $query->execute()->willReturn([]);

    $this->entityStorage->getQuery()->willReturn($query->reveal());

    $deleted = $this->storage->cleanup(time() - 86400);

    $this->assertEquals(0, $deleted);
  }

}
