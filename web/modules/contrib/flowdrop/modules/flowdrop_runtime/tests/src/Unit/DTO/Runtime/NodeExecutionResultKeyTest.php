<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\DTO\Runtime;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop\DTO\Output;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the node-type key of the serialised node execution result.
 *
 * The value is a node-type entity ID, so the key is `node_type_id` — the same
 * spelling job metadata and node metadata use. The bare `node_type` it used to
 * emit was the spelling that elsewhere meant a node's *visual* type.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(NodeExecutionResult::class)]
class NodeExecutionResultKeyTest extends UnitTestCase {

  /**
   * The serialised result names the node type `node_type_id`.
   *
   * Covers spec-registry: STORE-13
   */
  public function testToArrayNamesTheNodeTypeEntityId(): void {
    $result = new NodeExecutionResult(
      nodeId: 'chat.1',
      output: new Output(['message' => 'hi']),
      nodeType: 'chat_output',
    );

    $array = $result->toArray();

    $this->assertSame('chat_output', $array['node_type_id']);
    $this->assertArrayNotHasKey('node_type', $array);
    // The node id it sits next to is unchanged (it is a pinned wire key).
    $this->assertSame('chat.1', $array['node_id']);
  }

}
