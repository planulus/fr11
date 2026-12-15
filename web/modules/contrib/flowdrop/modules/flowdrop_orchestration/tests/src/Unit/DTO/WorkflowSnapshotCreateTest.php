<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_orchestration\Unit\DTO;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the content a freshly created workflow snapshot carries.
 *
 * @group flowdrop_orchestration
 */
#[Group('flowdrop_orchestration')]
#[CoversClass(WorkflowSnapshot::class)]
class WorkflowSnapshotCreateTest extends UnitTestCase {

  /**
   * A new snapshot carries the run's identity, input and pending status.
   *
   * Covers spec-registry: INT-6 (snapshot carries workflow id, version,
   * execution id, and status).
   */
  public function testCreateCarriesIdentityInputAndPendingStatus(): void {
    $snapshot = WorkflowSnapshot::create(
      workflowId: "test_workflow",
      workflowVersion: "abc123",
      initialInput: ["key" => "value"],
      threadId: "thread_001",
      metadata: ["source" => "test"],
    );

    $this->assertEquals("test_workflow", $snapshot->workflowId);
    $this->assertEquals("abc123", $snapshot->workflowVersion);
    $this->assertEquals(["key" => "value"], $snapshot->initialInput);
    $this->assertEquals("thread_001", $snapshot->threadId);
    $this->assertArrayHasKey("source", $snapshot->metadata);
    $this->assertEquals(WorkflowSnapshot::STATUS_PENDING, $snapshot->status);
    $this->assertNotEmpty($snapshot->executionId);
    $this->assertSame([], $snapshot->nodeStates);
  }

  /**
   * An omitted thread id is minted, so every snapshot belongs to a thread.
   */
  public function testCreateGeneratesThreadIdIfNotProvided(): void {
    $snapshot = WorkflowSnapshot::create(
      workflowId: "test_workflow",
      workflowVersion: "abc123",
    );

    $this->assertNotEmpty($snapshot->threadId);
    $this->assertStringStartsWith("thread_", $snapshot->threadId);
  }

}
