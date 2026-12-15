<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_orchestration\Unit\DTO;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_orchestration\DTO\Snapshot\NodeSnapshot;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the per-node snapshot key that carries a node's visual type.
 *
 * The key is `visual_type`. It used to be `node_type` — the same spelling other
 * payloads used for a node-type *entity ID* — so a reader could not tell the
 * two apart without knowing which producer wrote the payload. Snapshots
 * persisted before the rename are still read, under the legacy key.
 *
 * @group flowdrop_orchestration
 */
#[Group('flowdrop_orchestration')]
#[CoversClass(WorkflowSnapshot::class)]
#[CoversClass(NodeSnapshot::class)]
class NodeSnapshotVisualTypeKeyTest extends UnitTestCase {

  /**
   * Node initialisation writes the visual type under the canonical key only.
   *
   * Covers spec-registry: STORE-13
   */
  public function testInitialisedNodesCarryVisualTypeKey(): void {
    $snapshot = WorkflowSnapshot::create(
      workflowId: 'test_workflow',
      workflowVersion: '1.0.0',
    )->withInitializedNodes([
      ['id' => 'chat.1', 'data' => ['type' => 'terminal', 'label' => 'Chat']],
      ['id' => 'plain.1', 'data' => []],
    ]);

    $metadata = $snapshot->nodeStates['chat.1']->metadata;
    $this->assertSame('terminal', $metadata['visual_type']);
    $this->assertArrayNotHasKey('node_type', $metadata);
    $this->assertSame('Chat', $metadata['label']);

    // A node without a declared visual type still gets the canonical key.
    $this->assertSame('unknown', $snapshot->nodeStates['plain.1']->metadata['visual_type']);
  }

  /**
   * A snapshot written since the rename round-trips unchanged.
   *
   * Covers spec-registry: STORE-13
   */
  public function testCanonicalKeySurvivesRoundTrip(): void {
    $node = NodeSnapshot::fromArray([
      'nodeId' => 'chat.1',
      'metadata' => ['visual_type' => 'terminal', 'label' => 'Chat'],
    ]);

    $this->assertSame('terminal', $node->metadata['visual_type']);
    $this->assertArrayNotHasKey('node_type', $node->metadata);
    $this->assertSame(
      ['visual_type' => 'terminal', 'label' => 'Chat'],
      NodeSnapshot::fromArray($node->toArray())->metadata
    );
  }

  /**
   * A pre-rename snapshot carrying only the legacy key still reads correctly.
   *
   * Covers spec-registry: STORE-13
   */
  public function testLegacyKeyIsReadAndRenamed(): void {
    $node = NodeSnapshot::fromArray([
      'nodeId' => 'chat.1',
      'status' => NodeSnapshot::STATUS_COMPLETED,
      'executionOrder' => 3,
      'metadata' => ['node_type' => 'terminal', 'label' => 'Chat'],
    ]);

    $this->assertSame('terminal', $node->metadata['visual_type']);
    $this->assertArrayNotHasKey('node_type', $node->metadata);
    // No other field's read changed.
    $this->assertSame('chat.1', $node->nodeId);
    $this->assertSame(NodeSnapshot::STATUS_COMPLETED, $node->status);
    $this->assertSame(3, $node->executionOrder);
    $this->assertSame('Chat', $node->metadata['label']);
  }

  /**
   * When both keys are present the canonical one wins.
   *
   * Covers spec-registry: STORE-13
   */
  public function testCanonicalKeyWinsOverLegacy(): void {
    $node = NodeSnapshot::fromArray([
      'nodeId' => 'chat.1',
      'metadata' => ['visual_type' => 'canonical', 'node_type' => 'legacy'],
    ]);

    $this->assertSame('canonical', $node->metadata['visual_type']);
    $this->assertArrayNotHasKey('node_type', $node->metadata);
  }

  /**
   * A node with no metadata at all is unaffected.
   *
   * Covers spec-registry: STORE-13
   */
  public function testAbsentMetadataIsUnaffected(): void {
    $node = NodeSnapshot::fromArray(['nodeId' => 'chat.1']);

    $this->assertSame([], $node->metadata);
  }

}
