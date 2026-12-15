<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\MessageAssemble;
use PHPUnit\Framework\TestCase;

/**
 * Tests the Message Assemble node processor.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(MessageAssemble::class)]
class MessageAssembleTest extends TestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Creates a MessageAssemble processor.
   *
   * @return \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\MessageAssemble
   *   The processor instance.
   */
  private function createProcessor(): MessageAssemble {
    return new MessageAssemble([], "message_assemble", ["id" => "message_assemble"]);
  }

  /**
   * The declared port order is the message order.
   *
   * Covers spec-registry: MEM-4
   */
  public function testDeclaredPortOrderIsMessageOrder(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "dynamicInputs" => [
        ["name" => "history", "label" => "History", "dataType" => "messages"],
        ["name" => "latest", "label" => "Latest", "dataType" => "messages"],
      ],
      "history" => [
        ["role" => "user", "content" => "hi"],
        ["role" => "assistant", "content" => "hello"],
      ],
      "latest" => [
        ["role" => "user", "content" => "what next?"],
      ],
    ]);

    $result = $processor->process($params);

    $this->assertSame([
      ["role" => "user", "content" => "hi"],
      ["role" => "assistant", "content" => "hello"],
      ["role" => "user", "content" => "what next?"],
    ], $result["messages"]);
  }

  /**
   * If the declared port order is reversed, so is the assembled order.
   */
  public function testAssemblyFollowsPortDeclarationNotName(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "dynamicInputs" => [
        ["name" => "b", "label" => "B", "dataType" => "messages"],
        ["name" => "a", "label" => "A", "dataType" => "messages"],
      ],
      "b" => [["role" => "user", "content" => "second-declared-first"]],
      "a" => [["role" => "user", "content" => "first-declared-second"]],
    ]);

    $result = $processor->process($params);

    $messages = $this->assertArrayPathList($result, "messages");
    $this->assertSame("second-declared-first", $messages[0]["content"]);
    $this->assertSame("first-declared-second", $messages[1]["content"]);
  }

  /**
   * An unwired port contributes NOTHING — no NULL placeholder (unlike Merge).
   *
   * Covers spec-registry: MEM-4
   */
  public function testUnwiredPortContributesNothing(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "dynamicInputs" => [
        ["name" => "in_1", "label" => "First", "dataType" => "messages"],
        ["name" => "in_2", "label" => "Second", "dataType" => "messages"],
        ["name" => "in_3", "label" => "Third", "dataType" => "messages"],
      ],
      "in_1" => [["role" => "user", "content" => "a"]],
      // in_2 is unconnected.
      "in_3" => [["role" => "user", "content" => "c"]],
    ]);

    $result = $processor->process($params);

    $this->assertSame([
      ["role" => "user", "content" => "a"],
      ["role" => "user", "content" => "c"],
    ], $result["messages"]);
  }

  /**
   * A single message object (not wrapped in a list) is accepted and wrapped.
   *
   * Covers spec-registry: MEM-4
   */
  public function testSingleMessageObjectIsWrapped(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "dynamicInputs" => [
        ["name" => "in_1", "label" => "First", "dataType" => "messages"],
      ],
      "in_1" => ["role" => "user", "content" => "single"],
    ]);

    $result = $processor->process($params);

    $this->assertSame([["role" => "user", "content" => "single"]], $result["messages"]);
  }

  /**
   * No ports connected (or declared) yields an empty list.
   *
   * Covers spec-registry: MEM-4
   */
  public function testNoPortsYieldsEmptyList(): void {
    $processor = $this->createProcessor();

    $result = $processor->process(new ParameterBag([]));

    $this->assertSame([], $result["messages"]);
  }

  /**
   * A declared but entirely unconnected set of ports yields an empty list.
   */
  public function testAllPortsUnwiredYieldsEmptyList(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "dynamicInputs" => [
        ["name" => "in_1", "label" => "First", "dataType" => "messages"],
        ["name" => "in_2", "label" => "Second", "dataType" => "messages"],
      ],
    ]);

    $result = $processor->process($params);

    $this->assertSame([], $result["messages"]);
  }

  /**
   * Non-array items inside a connected port's list are skipped.
   */
  public function testNonArrayItemsInListAreSkipped(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "dynamicInputs" => [
        ["name" => "in_1", "label" => "First", "dataType" => "messages"],
      ],
      "in_1" => [["role" => "user", "content" => "kept"], "not-a-message", 42],
    ]);

    $result = $processor->process($params);

    $this->assertSame([["role" => "user", "content" => "kept"]], $result["messages"]);
  }

  /**
   * A non-array, non-NULL port value (e.g. a bare string) is dropped.
   */
  public function testNonArrayPortValueIsDropped(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "dynamicInputs" => [
        ["name" => "in_1", "label" => "First", "dataType" => "messages"],
      ],
      "in_1" => "not a message",
    ]);

    $result = $processor->process($params);

    $this->assertSame([], $result["messages"]);
  }

  /**
   * Tests non-array port definitions are safely skipped.
   */
  public function testMalformedDefinitionsSkipped(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "dynamicInputs" => [
        "not_an_array",
        ["name" => "in_1", "label" => "First", "dataType" => "messages"],
      ],
      "in_1" => [["role" => "user", "content" => "value"]],
    ]);

    $result = $processor->process($params);

    $this->assertSame([["role" => "user", "content" => "value"]], $result["messages"]);
  }

  /**
   * Tests reserved port names are rejected (delegated to DynamicPortTrait).
   */
  public function testReservedNameRejected(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "dynamicInputs" => [
        ["name" => "trigger", "label" => "Trigger", "dataType" => "messages"],
      ],
    ]);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage("reserved");
    $processor->process($params);
  }

  /**
   * Tests the parameter schema exposes dynamicInputs only (no dynamicOutputs).
   */
  public function testParameterSchema(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getParameterSchema();

    $properties = $this->assertArrayPathArray($schema, "properties");
    $this->assertArrayHasKey("dynamicInputs", $properties);
    $this->assertArrayNotHasKey("dynamicOutputs", $properties);
  }

  /**
   * Tests the output schema declares the static "messages" port.
   *
   * It carries the `messages` x-data-type.
   */
  public function testOutputSchema(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getOutputSchema();

    $properties = $this->assertArrayPathArray($schema, "properties");
    $this->assertArrayHasKey("messages", $properties);
    $this->assertSame("messages", $this->assertArrayPath($properties, "messages.x-data-type"));
  }

}
