<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\DTO\Compiler;

use Drupal\flowdrop_runtime\DTO\Compiler\NodeMapping;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the NodeMapping compiler DTO.
 *
 * @group flowdrop_runtime
 */
#[CoversClass(NodeMapping::class)]
class NodeMappingTest extends TestCase {

  /**
   * Test that NodeMapping stores the processor ID and config verbatim.
   */
  public function testProcessorIdAndConfigStored(): void {
    $nodeMapping = new NodeMapping(
      nodeId: "http_request_1",
      processorId: "flowdrop_node_processor:http_request",
      config: ["timeout" => 30],
      metadata: [],
    );

    $this->assertSame("flowdrop_node_processor:http_request", $nodeMapping->getProcessorId());
    $this->assertEquals(["timeout" => 30], $nodeMapping->getConfig());
  }

  /**
   * Test that NodeMapping exposes a node-type ID distinct from the plugin ID.
   *
   * The synchronous orchestrator must hand the runtime the node-type
   * config-entity ID (used to load the node type from storage), NOT the
   * executor plugin ID returned by getProcessorId().
   *
   * Covers spec-registry: CMP-11 (mapping carries processor and node-type
   * ids).
   */
  public function testNodeTypeIdDistinctFromProcessorId(): void {
    $nodeMapping = new NodeMapping(
      nodeId: "chat_input.1",
      processorId: "flowdrop_node_processor:chat_input",
      config: [],
      metadata: [],
      nodeTypeId: "chat_input",
    );

    $this->assertSame("flowdrop_node_processor:chat_input", $nodeMapping->getProcessorId());
    $this->assertSame("chat_input", $nodeMapping->getNodeTypeId());
  }

  /**
   * Test that getNodeTypeId() returns '' when the node carries no anchor.
   *
   * It must NOT fall back to the processor ID: plugin IDs are always
   * colon-namespaced and entity IDs never are, so the plugin ID could only
   * ever be an invalid node-type entity ID. A missing anchor must surface as
   * an empty ID (failing the entity load loudly), not be masked.
   */
  public function testNodeTypeIdEmptyWhenNoAnchor(): void {
    $nodeMapping = new NodeMapping(
      nodeId: "http_request_1",
      processorId: "flowdrop_node_processor:http_request",
      config: [],
      metadata: [],
    );

    $this->assertSame("", $nodeMapping->getNodeTypeId());
  }

}
