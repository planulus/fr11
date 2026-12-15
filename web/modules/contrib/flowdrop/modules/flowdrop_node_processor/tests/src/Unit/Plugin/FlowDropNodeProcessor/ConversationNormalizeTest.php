<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\ConversationNormalize;
use PHPUnit\Framework\TestCase;

/**
 * Tests the Conversation Normalize node processor.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(ConversationNormalize::class)]
class ConversationNormalizeTest extends TestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Creates a ConversationNormalize processor.
   *
   * @return \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\ConversationNormalize
   *   The processor instance.
   */
  private function createProcessor(): ConversationNormalize {
    return new ConversationNormalize([], "conversation_normalize", ["id" => "conversation_normalize"]);
  }

  // ---------------------------------------------------------------------------
  // Rule 1 — shape coercion (spec-registry: MEM-5)
  // ---------------------------------------------------------------------------

  /**
   * A buffer-shaped row is coerced to the flat shape.
   *
   * ({role, content, metadata}) becomes {role, content}; empty metadata
   * contributes nothing.
   *
   * Covers spec-registry: MEM-5
   */
  public function testCoercesBufferShapedMessageToFlatShape(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "messages" => [
        ["role" => "user", "content" => "hi", "metadata" => []],
      ],
    ]);

    $result = $processor->process($params);

    $this->assertSame([["role" => "user", "content" => "hi"]], $result["messages"]);
    $this->assertSame(0, $result["dropped"]);
  }

  /**
   * A buffer-shaped tool_calls/tool_call_id pair is lifted to the flat shape.
   *
   * Metadata-nested ids are left untouched — already well paired.
   */
  public function testCoercesBufferShapedToolPairToFlatShape(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "messages" => [
        [
          "role" => "assistant",
          "content" => "",
          "metadata" => ["tool_calls" => [["tool_call_id" => "c1", "name" => "search"]]],
        ],
        ["role" => "tool", "content" => "found", "metadata" => ["tool_call_id" => "c1"]],
      ],
    ]);

    $result = $processor->process($params);

    $this->assertSame([
      ["role" => "assistant", "content" => "", "tool_calls" => [["tool_call_id" => "c1", "name" => "search"]]],
      ["role" => "tool", "content" => "found", "tool_call_id" => "c1"],
    ], $result["messages"]);
    $this->assertSame(0, $result["dropped"]);
  }

  /**
   * An already flat-shaped, already-paired conversation passes through.
   *
   * It is left unchanged.
   */
  public function testAcceptsFlatShapedMessages(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "messages" => [
        ["role" => "user", "content" => "hi"],
        ["role" => "assistant", "content" => "hello"],
      ],
    ]);

    $result = $processor->process($params);

    $this->assertSame([
      ["role" => "user", "content" => "hi"],
      ["role" => "assistant", "content" => "hello"],
    ], $result["messages"]);
    $this->assertSame(0, $result["dropped"]);
  }

  /**
   * A non-array entry is dropped and counted.
   */
  public function testDropsNonArrayEntries(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "messages" => [
        ["role" => "user", "content" => "kept"],
        "not-a-message",
        42,
      ],
    ]);

    $result = $processor->process($params);

    $this->assertSame([["role" => "user", "content" => "kept"]], $result["messages"]);
    $this->assertSame(2, $result["dropped"]);
  }

  /**
   * A roleless entry is dropped and counted.
   */
  public function testDropsRolelessEntries(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "messages" => [
        ["content" => "no role here"],
        ["role" => "user", "content" => "kept"],
      ],
    ]);

    $result = $processor->process($params);

    $this->assertSame([["role" => "user", "content" => "kept"]], $result["messages"]);
    $this->assertSame(1, $result["dropped"]);
  }

  /**
   * Parts-style multimodal content is JSON-serialized, not blanked.
   *
   * OpenAI/Anthropic payloads carry `content` as a list of parts. It cannot
   * stay an array (ReasonMessage carries prose, and would itself flatten it to
   * ''), so it is serialized — the turn keeps its payload instead of silently
   * becoming empty, and the serialized string survives the ReasonMessage
   * round-trip in the pairing pass.
   */
  public function testSerializesPartsStyleContentInsteadOfBlankingIt(): void {
    $processor = $this->createProcessor();

    $parts = [
      ["type" => "text", "text" => "what is this?"],
      ["type" => "image_url", "image_url" => ["url" => "https://example.com/a.png"]],
    ];
    $params = new ParameterBag([
      "messages" => [
        ["role" => "user", "content" => $parts],
      ],
    ]);

    $result = $processor->process($params);

    $messages = $this->assertArrayPathList($result, "messages");
    $this->assertCount(1, $messages);
    $content = $messages[0]["content"];
    $this->assertIsString($content);
    $this->assertSame($parts, json_decode($content, TRUE));
    $this->assertSame(0, $result["dropped"]);
  }

  /**
   * An empty input yields an empty output with zero drops.
   */
  public function testEmptyInputYieldsEmptyOutput(): void {
    $processor = $this->createProcessor();

    $result = $processor->process(new ParameterBag([]));

    $this->assertSame([], $result["messages"]);
    $this->assertSame(0, $result["dropped"]);
  }

  // ---------------------------------------------------------------------------
  // Rule 3 — tool pairing (spec-registry: MEM-5)
  // ---------------------------------------------------------------------------

  /**
   * A dangling assistant tool_calls entry gets a synthesized result.
   *
   * Same repair as ConversationBuffer's open-tail healing / ToolPairing.
   */
  public function testHealsDanglingAssistantToolCallsWithSyntheticResult(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "messages" => [
        [
          "role" => "assistant",
          "content" => "",
          "tool_calls" => [["tool_call_id" => "c1", "name" => "search"]],
        ],
      ],
    ]);

    $result = $processor->process($params);

    $messages = $this->assertArrayPathList($result, "messages");
    $this->assertCount(2, $messages);
    $this->assertSame("assistant", $messages[0]["role"]);
    $this->assertSame("tool", $messages[1]["role"]);
    $this->assertSame("c1", $messages[1]["tool_call_id"]);
    $this->assertIsString($messages[1]["content"]);
    $this->assertStringContainsString("interrupted", $messages[1]["content"]);
    $this->assertSame(0, $result["dropped"]);
  }

  /**
   * An orphan tool result is dropped and counted.
   *
   * No declaring assistant tool_calls anywhere in the list.
   */
  public function testDropsOrphanToolResult(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "messages" => [
        ["role" => "tool", "content" => "orphan", "tool_call_id" => "c1"],
      ],
    ]);

    $result = $processor->process($params);

    $this->assertSame([], $result["messages"]);
    $this->assertSame(1, $result["dropped"]);
  }

  /**
   * A duplicate tool result has its second occurrence dropped and counted.
   *
   * Same tool_call_id answered twice.
   */
  public function testDropsDuplicateToolResult(): void {
    $processor = $this->createProcessor();

    $expectedAssistant = [
      "role" => "assistant",
      "content" => "",
      "tool_calls" => [["tool_call_id" => "c1", "name" => "search"]],
    ];
    $params = new ParameterBag([
      "messages" => [
        $expectedAssistant,
        ["role" => "tool", "content" => "first", "tool_call_id" => "c1"],
        ["role" => "tool", "content" => "second", "tool_call_id" => "c1"],
      ],
    ]);

    $result = $processor->process($params);

    $this->assertSame([
      $expectedAssistant,
      ["role" => "tool", "content" => "first", "tool_call_id" => "c1"],
    ], $result["messages"]);
    $this->assertSame(1, $result["dropped"]);
  }

  /**
   * The reported drop count agrees with the healed output on a falsy id.
   *
   * `"0"` is a legal tool_call_id string but a falsy PHP value, and
   * ToolPairing treats it as unusable. The count therefore has to come from
   * the repair pass itself: the drop rules used to be mirrored here, and the
   * mirror disagreed on exactly this input — reporting zero drops for a
   * conversation the repair had emptied.
   */
  public function testReportsDropsConsistentlyForFalsyToolCallId(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "messages" => [
        [
          "role" => "assistant",
          "content" => "",
          "tool_calls" => [["tool_call_id" => "0", "name" => "search"]],
        ],
        ["role" => "tool", "content" => "result", "tool_call_id" => "0"],
      ],
    ]);

    $result = $processor->process($params);

    // The unusable call is dropped, the turn it leaves behind carries nothing
    // and goes too, and the result is then an orphan: three drops, and an
    // empty conversation to match.
    $this->assertSame([], $result["messages"]);
    $this->assertSame(3, $result["dropped"]);
  }

  // ---------------------------------------------------------------------------
  // Rule 2 — leading system messages (spec-registry: MEM-5)
  // ---------------------------------------------------------------------------

  /**
   * A system message mid-list is moved to the front.
   */
  public function testMovesMidListSystemMessageToFront(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "messages" => [
        ["role" => "user", "content" => "u1"],
        ["role" => "system", "content" => "s1"],
        ["role" => "assistant", "content" => "a1"],
      ],
    ]);

    $result = $processor->process($params);

    $this->assertSame([
      ["role" => "system", "content" => "s1"],
      ["role" => "user", "content" => "u1"],
      ["role" => "assistant", "content" => "a1"],
    ], $result["messages"]);
    $this->assertSame(0, $result["dropped"]);
  }

  /**
   * Multiple system messages keep their relative order among themselves.
   */
  public function testPreservesRelativeOrderOfMultipleSystemMessages(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "messages" => [
        ["role" => "system", "content" => "s1"],
        ["role" => "user", "content" => "u1"],
        ["role" => "system", "content" => "s2"],
      ],
    ]);

    $result = $processor->process($params);

    $this->assertSame([
      ["role" => "system", "content" => "s1"],
      ["role" => "system", "content" => "s2"],
      ["role" => "user", "content" => "u1"],
    ], $result["messages"]);
  }

  // ---------------------------------------------------------------------------
  // Rule 4 — never starts with an orphaned tool message (spec-registry: MEM-5)
  // ---------------------------------------------------------------------------

  /**
   * A tool result preceding its declaring assistant turn is stripped.
   *
   * Not caught by id-matching alone (the declaring call exists SOMEWHERE), so
   * the leading-orphan guard strips it explicitly — and because that strip
   * un-answers the assistant turn, pairing is re-run, so the output is
   * provider-sendable rather than merely orphan-free.
   */
  public function testStripsLeadingToolMessageEvenWhenIdIsDeclaredLater(): void {
    $processor = $this->createProcessor();

    $expectedAssistant = [
      "role" => "assistant",
      "content" => "",
      "tool_calls" => [["tool_call_id" => "c1", "name" => "search"]],
    ];
    $params = new ParameterBag([
      "messages" => [
        ["role" => "tool", "content" => "out of order", "tool_call_id" => "c1"],
        $expectedAssistant,
      ],
    ]);

    $result = $processor->process($params);

    $messages = $this->assertArrayPathList($result, "messages");
    $this->assertCount(2, $messages);
    $this->assertSame($expectedAssistant, $messages[0]);
    $this->assertSame("tool", $messages[1]["role"]);
    $this->assertSame("c1", $messages[1]["tool_call_id"]);
    $this->assertIsString($messages[1]["content"]);
    $this->assertStringContainsString("interrupted", $messages[1]["content"]);
    $this->assertSame(1, $result["dropped"]);
  }

  /**
   * The leading-tool strip never leaves a tool_call without an answer.
   *
   * Regression: the strip used to run AFTER pairing and never re-pair, so
   * [tool(c1), assistant(tool_calls c1)] came out as a lone assistant
   * tool_calls turn — a shape every provider rejects, and the exact opposite
   * of what this node promises.
   */
  public function testLeadingToolStripLeavesNoDanglingToolCall(): void {
    $processor = $this->createProcessor();

    $params = new ParameterBag([
      "messages" => [
        ["role" => "tool", "content" => "out of order", "tool_call_id" => "c1"],
        [
          "role" => "assistant",
          "content" => "",
          "tool_calls" => [["tool_call_id" => "c1", "name" => "search"]],
        ],
      ],
    ]);

    $messages = $this->assertArrayPathList($processor->process($params), "messages");

    $this->assertNotSame("tool", $messages[0]["role"]);
    $declared = [];
    $answered = [];
    foreach ($messages as $message) {
      $calls = $message["tool_calls"] ?? [];
      $this->assertIsArray($calls);
      foreach ($calls as $call) {
        $this->assertIsArray($call);
        $declared[] = $call["tool_call_id"];
      }
      if ($message["role"] === "tool") {
        $answered[] = $message["tool_call_id"];
      }
    }
    $this->assertSame($declared, $answered);
  }

  // ---------------------------------------------------------------------------
  // Schema
  // ---------------------------------------------------------------------------

  /**
   * Tests the parameter schema declares the "messages" input.
   *
   * It carries the `messages` x-data-type.
   */
  public function testParameterSchema(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getParameterSchema();

    $properties = $this->assertArrayPathArray($schema, "properties");
    $this->assertArrayHasKey("messages", $properties);
    $this->assertSame("messages", $this->assertArrayPath($properties, "messages.x-data-type"));
  }

  /**
   * Tests the output schema declares "messages" and "dropped".
   *
   * "messages" carries the `messages` x-data-type; "dropped" is an integer.
   */
  public function testOutputSchema(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getOutputSchema();

    $properties = $this->assertArrayPathArray($schema, "properties");
    $this->assertArrayHasKey("messages", $properties);
    $this->assertArrayHasKey("dropped", $properties);
    $this->assertSame("messages", $this->assertArrayPath($properties, "messages.x-data-type"));
    $this->assertSame("integer", $this->assertArrayPath($properties, "dropped.type"));
  }

}
