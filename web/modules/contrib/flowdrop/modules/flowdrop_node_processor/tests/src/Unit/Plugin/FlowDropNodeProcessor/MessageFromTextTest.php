<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\MessageFromText;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests the Message From Text node processor.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(MessageFromText::class)]
class MessageFromTextTest extends TestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Creates a MessageFromText processor.
   *
   * @return \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\MessageFromText
   *   The processor instance.
   */
  private function createProcessor(): MessageFromText {
    return new MessageFromText([], "message_from_text", ["id" => "message_from_text"]);
  }

  // ---------------------------------------------------------------------------
  // The adapter itself (spec-registry: MEM-16)
  // ---------------------------------------------------------------------------

  /**
   * Text with no role declared becomes a one-element user turn.
   *
   * Covers spec-registry: MEM-16
   */
  public function testTextBecomesUserMessageByDefault(): void {
    $result = $this->createProcessor()->process(new ParameterBag(['text' => 'hello']));

    $this->assertSame([['role' => 'user', 'content' => 'hello']], $result['messages']);
    $this->assertSame(['role' => 'user', 'content' => 'hello'], $result['message'],
      'The single-object port must carry the same row as the list.');
  }

  /**
   * A declared role is used verbatim.
   *
   * Covers spec-registry: MEM-16
   */
  public function testDeclaredRoleIsUsed(): void {
    $result = $this->createProcessor()->process(new ParameterBag([
      'text' => 'I will check.',
      'role' => 'assistant',
    ]));

    $this->assertSame([['role' => 'assistant', 'content' => 'I will check.']], $result['messages']);
  }

  /**
   * An unrecognised role falls back to `user` rather than reaching a provider.
   *
   * Covers spec-registry: MEM-16
   */
  public function testUnknownRoleFallsBackToUser(): void {
    $result = $this->createProcessor()->process(new ParameterBag([
      'text' => 'hello',
      'role' => 'operator',
    ]));

    $this->assertSame('user', $this->assertArrayPath($result, 'messages.0.role'));
  }

  // ---------------------------------------------------------------------------
  // No text, no message (spec-registry: MEM-16)
  // ---------------------------------------------------------------------------

  /**
   * Empty text emits no message at all, on both ports.
   *
   * A blank turn would satisfy the reason node's empty-messages guard while
   * giving the model nothing to answer.
   *
   * Covers spec-registry: MEM-16
   */
  public function testEmptyTextEmitsNoMessage(): void {
    $result = $this->createProcessor()->process(new ParameterBag(['text' => '']));

    $this->assertSame([], $result['messages']);
    $this->assertSame([], $result['message']);
  }

  /**
   * An unwired text port emits no message either.
   *
   * Covers spec-registry: MEM-16
   */
  public function testUnwiredTextEmitsNoMessage(): void {
    $result = $this->createProcessor()->process(new ParameterBag(['role' => 'user']));

    $this->assertSame([], $result['messages']);
  }

  /**
   * A `tool` row with no text is no exception — pairing repair owns that case.
   *
   * Covers spec-registry: MEM-16
   */
  public function testEmptyToolResultEmitsNoMessage(): void {
    $result = $this->createProcessor()->process(new ParameterBag([
      'text' => '',
      'role' => 'tool',
      'tool_call_id' => 'call_1',
    ]));

    $this->assertSame([], $result['messages']);
  }

  // ---------------------------------------------------------------------------
  // Content coercion (spec-registry: MEM-16)
  // ---------------------------------------------------------------------------

  /**
   * A non-string scalar is cast, not dropped.
   *
   * Covers spec-registry: MEM-16
   */
  public function testNonStringScalarContentIsCast(): void {
    $result = $this->createProcessor()->process(new ParameterBag(['text' => 42]));

    $this->assertSame('42', $this->assertArrayPath($result, 'messages.0.content'));
  }

  /**
   * Parts-style content is JSON-serialized rather than blanked.
   *
   * The same choice conversation_normalize makes, so the two cannot disagree
   * about what a multimodal value means.
   *
   * Covers spec-registry: MEM-16
   */
  public function testPartsStyleContentIsSerialized(): void {
    $parts = [['type' => 'text', 'text' => 'hi']];

    $result = $this->createProcessor()->process(new ParameterBag(['text' => $parts]));

    $this->assertSame(json_encode($parts), $this->assertArrayPath($result, 'messages.0.content'));
  }

  /**
   * Content that cannot be encoded reads as no text.
   *
   * Covers spec-registry: MEM-16
   */
  public function testUnencodableContentEmitsNoMessage(): void {
    $result = $this->createProcessor()->process(new ParameterBag([
      'text' => [INF],
    ]));

    $this->assertSame([], $result['messages']);
  }

  // ---------------------------------------------------------------------------
  // Role-gated pairing id (spec-registry: MEM-16)
  // ---------------------------------------------------------------------------

  /**
   * A tool result carries its pairing id, whitespace-trimmed.
   *
   * Covers spec-registry: MEM-16
   */
  public function testToolRoleCarriesTheToolCallId(): void {
    $result = $this->createProcessor()->process(new ParameterBag([
      'text' => '{"temp": 7}',
      'role' => 'tool',
      'tool_call_id' => '  call_1  ',
    ]));

    $this->assertSame([
      ['role' => 'tool', 'content' => '{"temp": 7}', 'tool_call_id' => 'call_1'],
    ], $result['messages']);
  }

  /**
   * A pairing id on a non-tool role is dropped, never carried through.
   *
   * On any other role the id names no pairing — a row whose id looks
   * answerable and is not would wedge nothing loudly and mislead every reader.
   *
   * Covers spec-registry: MEM-16
   */
  public function testToolCallIdIsIgnoredOnNonToolRole(): void {
    $result = $this->createProcessor()->process(new ParameterBag([
      'text' => 'hello',
      'role' => 'user',
      'tool_call_id' => 'call_1',
    ]));

    $this->assertArrayNotHasKey('tool_call_id', $this->assertArrayPathArray($result, 'messages.0'));
  }

  /**
   * A tool row with a blank pairing id declares no key at all.
   *
   * Covers spec-registry: MEM-16
   */
  public function testBlankToolCallIdDeclaresNoKey(): void {
    $result = $this->createProcessor()->process(new ParameterBag([
      'text' => 'done',
      'role' => 'tool',
      'tool_call_id' => '   ',
    ]));

    $this->assertSame([['role' => 'tool', 'content' => 'done']], $result['messages']);
  }

  // ---------------------------------------------------------------------------
  // Wireability (spec-registry: MEM-16)
  // ---------------------------------------------------------------------------

  /**
   * The list output is `messages`-typed, so it wires into every consumer.
   *
   * `messages` is one-way compatible with `array`/`json`, so this port reaches
   * the reason node's `messages` input, message_assemble's ports and
   * conversation_normalize; a `json` port would reach none of them.
   *
   * Covers spec-registry: MEM-16
   */
  public function testMessagesOutputIsMessagesTyped(): void {
    $schema = $this->createProcessor()->getOutputSchema();

    $this->assertSame('messages', $this->assertArrayPath($schema, 'properties.messages.x-data-type'));
    $this->assertArrayNotHasKey('x-data-type', $this->assertArrayPathArray($schema, 'properties.message'),
      'The single-object port is plain json — retyping it would make it unwireable.');
  }

  /**
   * The role enum is the closed set of provider roles.
   *
   * Covers spec-registry: MEM-16
   */
  public function testRoleEnumIsTheClosedRoleSet(): void {
    $schema = $this->createProcessor()->getParameterSchema();

    $this->assertSame(['user', 'assistant', 'system', 'tool'], $this->assertArrayPath($schema, 'properties.role.enum'));
    $this->assertSame('user', $this->assertArrayPath($schema, 'properties.role.default'));
  }

}
