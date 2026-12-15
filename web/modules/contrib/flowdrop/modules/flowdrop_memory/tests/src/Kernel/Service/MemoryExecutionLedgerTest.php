<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_memory\Kernel\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop\Service\Tool\ExecutionLedgerInterface;
use Drupal\flowdrop_memory\Service\MemoryExecutionLedger;
use Drupal\flowdrop_memory\Service\MemoryManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the persisted, pipeline-scoped tool at-most-once ledger.
 *
 * This class IS the at-most-once guarantee: every claim it loses is a
 * side-effecting tool invoked a second time across a pause/resume, which is
 * the exact case it exists to prevent. So the assertions here are about the
 * storage contract rather than about ToolInvoke's use of it (covered end to
 * end by `ToolInvokeExecutionLedgerTest`): a claim round-trips its stored
 * RESULT and not merely a flag, claims in different pipeline scopes never
 * see each other, and two ids claimed in the same scope both survive — the
 * one-record-per-claim design exists precisely so that two node executions
 * claiming concurrently cannot lose each other's write.
 *
 * Covers spec-registry: RT-TOOL-9 (the `flowdrop_memory` override of
 * `flowdrop.execution_ledger`: pipeline scope, entity backend, stored
 * content + success).
 *
 * @group flowdrop
 * @group flowdrop_memory
 */
#[Group('flowdrop')]
#[Group('flowdrop_memory')]
#[CoversClass(MemoryExecutionLedger::class)]
final class MemoryExecutionLedgerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_memory',
  ];

  /**
   * The ledger under test.
   */
  private MemoryExecutionLedger $ledger;

  /**
   * The memory manager backing the ledger.
   */
  private MemoryManager $memoryManager;

  /**
   * The entity type manager, used to count stored memory records.
   */
  private EntityTypeManagerInterface $entityTypeManager;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installConfig(['flowdrop_memory']);
    $this->installEntitySchema('flowdrop_memory_record');

    $manager = $this->container->get('flowdrop_memory.manager');
    self::assertInstanceOf(MemoryManager::class, $manager);
    $this->memoryManager = $manager;

    $entityTypeManager = $this->container->get('entity_type.manager');
    self::assertInstanceOf(EntityTypeManagerInterface::class, $entityTypeManager);
    $this->entityTypeManager = $entityTypeManager;

    $this->ledger = new MemoryExecutionLedger($this->memoryManager);
  }

  /**
   * Enabling flowdrop_memory replaces core's always-allowing null ledger.
   *
   * Covers spec-registry: RT-TOOL-9 (at-most-once tool execution).
   */
  public function testServiceOverrideIsTheMemoryLedger(): void {
    $service = $this->container->get('flowdrop.execution_ledger');
    $this->assertInstanceOf(ExecutionLedgerInterface::class, $service);
    $this->assertInstanceOf(MemoryExecutionLedger::class, $service);
  }

  /**
   * An id nobody claimed reads as not executed.
   *
   * Covers spec-registry: RT-TOOL-9 (at-most-once tool execution).
   */
  public function testUnclaimedIdIsNotExecuted(): void {
    $this->assertNull($this->ledger->getExecuted('p1', 'call_a'));
  }

  /**
   * A claim stores the call's RESULT, so a repeat can re-emit it verbatim.
   *
   * A bare flag would be enough to suppress the second invocation, but not to
   * answer the model: a batch that paused mid-way never delivered the executed
   * call's tool-role message, so on the post-approval re-ask the ledger is the
   * only place that pairing still exists.
   *
   * Covers spec-registry: RT-TOOL-9 (at-most-once tool execution).
   */
  public function testClaimRoundTripsStoredResult(): void {
    $this->ledger->markExecuted('p1', 'call_a', '{"result":"done"}', TRUE);

    $this->assertSame(
      ['content' => '{"result":"done"}', 'success' => TRUE],
      $this->ledger->getExecuted('p1', 'call_a'),
    );
  }

  /**
   * A failed call is claimed too, and re-emits as the failure it was.
   *
   * Covers spec-registry: RT-TOOL-9 (at-most-once tool execution).
   */
  public function testFailedClaimRoundTripsWithSuccessFalse(): void {
    $this->ledger->markExecuted('p1', 'call_a', 'Tool exploded', FALSE);

    $this->assertSame(
      ['content' => 'Tool exploded', 'success' => FALSE],
      $this->ledger->getExecuted('p1', 'call_a'),
    );
  }

  /**
   * Re-claiming an id overwrites in place and never duplicates the record.
   *
   * Covers spec-registry: RT-TOOL-9 (at-most-once tool execution).
   */
  public function testReClaimOverwritesTheStoredResult(): void {
    $this->ledger->markExecuted('p1', 'call_a', 'first', TRUE);
    $this->ledger->markExecuted('p1', 'call_a', 'second', FALSE);

    $this->assertSame(
      ['content' => 'second', 'success' => FALSE],
      $this->ledger->getExecuted('p1', 'call_a'),
    );

    $ids = $this->entityTypeManager
      ->getStorage('flowdrop_memory_record')
      ->getQuery()
      ->accessCheck(FALSE)
      ->execute();
    $this->assertIsArray($ids);
    $this->assertCount(1, $ids);
  }

  /**
   * The scope is the pipeline: a different run starts empty.
   *
   * "pipeline" = one console turn, so the ledger survives a pause/resume of
   * the same run while a genuinely new turn can never inherit a suppression
   * from an older one.
   *
   * Covers spec-registry: RT-TOOL-9 (at-most-once tool execution).
   */
  public function testClaimsAreIsolatedPerPipelineScope(): void {
    $this->ledger->markExecuted('p1', 'call_a', 'from p1', TRUE);

    $this->assertNull($this->ledger->getExecuted('p2', 'call_a'));
    $this->assertSame(
      ['content' => 'from p1', 'success' => TRUE],
      $this->ledger->getExecuted('p1', 'call_a'),
    );
  }

  /**
   * Two ids claimed in one scope both survive — no read-modify-write.
   *
   * One record PER CLAIM, not one array per run: a claim is a single O(1)
   * write of its own key, so two node executions claiming different ids in
   * the same pipeline cannot clobber each other. Interleaving the two claims
   * is what a concurrent scheduler would do, and both must still be readable.
   *
   * Covers spec-registry: RT-TOOL-9 (at-most-once tool execution).
   */
  public function testConcurrentClaimsInOneScopeDoNotClobberEachOther(): void {
    // Interleaved, as two independently scheduled node executions would be.
    $this->ledger->markExecuted('p1', 'call_a', 'a-result', TRUE);
    $this->ledger->markExecuted('p1', 'call_b', 'b-result', FALSE);
    $this->ledger->markExecuted('p1', 'call_c', 'c-result', TRUE);

    $this->assertSame(
      ['content' => 'a-result', 'success' => TRUE],
      $this->ledger->getExecuted('p1', 'call_a'),
    );
    $this->assertSame(
      ['content' => 'b-result', 'success' => FALSE],
      $this->ledger->getExecuted('p1', 'call_b'),
    );
    $this->assertSame(
      ['content' => 'c-result', 'success' => TRUE],
      $this->ledger->getExecuted('p1', 'call_c'),
    );
  }

  /**
   * A claim is stored on the persisted backend, under its own prefixed key.
   *
   * The storage location is part of the contract, not an implementation
   * detail: an in-memory backend would drop the ledger on the pause the
   * ledger exists to survive.
   *
   * Covers spec-registry: RT-TOOL-9 (at-most-once tool execution).
   */
  public function testClaimIsPersistedUnderThePrefixedKeyOnTheEntityBackend(): void {
    $this->ledger->markExecuted('p1', 'call_a', 'stored', TRUE);

    $record = $this->memoryManager->get(
      'pipeline',
      'p1',
      'invoked_tool_calls:call_a',
      NULL,
      'entity',
    );
    $this->assertIsArray($record);
    $this->assertSame('stored', $record['content'] ?? NULL);
    $this->assertTrue($record['success'] ?? NULL);

    // Nothing was written to the default (non-persisted) static backend.
    $this->assertNull($this->memoryManager->get('pipeline', 'p1', 'invoked_tool_calls:call_a'));
  }

  /**
   * An empty scope or tool call id is unguardable: no read, no write.
   *
   * A provider that omits a tool_call_id gets no ledger entry at all rather
   * than one shared blank key every such call would collide on.
   *
   * Covers spec-registry: RT-TOOL-9 (at-most-once tool execution).
   */
  public function testBlankIdentifiersAreNeitherReadNorWritten(): void {
    $this->assertNull($this->ledger->getExecuted('', 'call_a'));
    $this->assertNull($this->ledger->getExecuted('p1', ''));

    $this->ledger->markExecuted('', 'call_a', 'nope', TRUE);
    $this->ledger->markExecuted('p1', '', 'nope', TRUE);

    $ids = $this->entityTypeManager
      ->getStorage('flowdrop_memory_record')
      ->getQuery()
      ->accessCheck(FALSE)
      ->execute();
    $this->assertIsArray($ids);
    $this->assertCount(0, $ids);
  }

  /**
   * A record that does not match the stored shape is treated as absent.
   *
   * Guessing at an unrecognised payload would mean suppressing a call while
   * re-emitting something the model never received. The shape never shipped
   * in a tagged release, so there is nothing to migrate: absent it is, and
   * the call runs again.
   *
   * Covers spec-registry: RT-TOOL-9 (at-most-once tool execution).
   */
  public function testMalformedStoredRecordReadsAsAbsent(): void {
    // Not an array at all.
    $this->memoryManager->set('pipeline', 'p1', 'invoked_tool_calls:call_a', 'yes', NULL, 'entity');
    $this->assertNull($this->ledger->getExecuted('p1', 'call_a'));

    // An array, but with no content string to re-emit.
    $this->memoryManager->set('pipeline', 'p1', 'invoked_tool_calls:call_b', ['success' => TRUE], NULL, 'entity');
    $this->assertNull($this->ledger->getExecuted('p1', 'call_b'));

    // An array whose content is the wrong type.
    $this->memoryManager->set(
      'pipeline',
      'p1',
      'invoked_tool_calls:call_c',
      ['content' => ['nested'], 'success' => TRUE],
      NULL,
      'entity',
    );
    $this->assertNull($this->ledger->getExecuted('p1', 'call_c'));
  }

  /**
   * A stored record with no success flag reads as an unsuccessful call.
   *
   * Covers spec-registry: RT-TOOL-9 (at-most-once tool execution).
   */
  public function testStoredRecordWithoutSuccessDefaultsToFalse(): void {
    $this->memoryManager->set('pipeline', 'p1', 'invoked_tool_calls:call_a', ['content' => 'partial'], NULL, 'entity');

    $this->assertSame(
      ['content' => 'partial', 'success' => FALSE],
      $this->ledger->getExecuted('p1', 'call_a'),
    );
  }

}
