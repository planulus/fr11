<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Unit\Turn;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_session\Turn\TurnBinding;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * The value object a chat turn is bound by (F1).
 *
 * @group flowdrop_session
 */
#[CoversClass(TurnBinding::class)]
#[Group('flowdrop_session')]
final class TurnBindingTest extends UnitTestCase {

  /**
   * Builds a workflow double with the given interface entries.
   *
   * @param array<int, array<string, mixed>> $inputs
   *   The input ports.
   * @param array<int, array<string, mixed>> $outputs
   *   The output ports.
   */
  private function workflow(array $inputs, array $outputs): WorkflowDefinitionInterface {
    $workflow = $this->createStub(WorkflowDefinitionInterface::class);
    $workflow->method('getInputPorts')->willReturn($inputs);
    $workflow->method('getOutputPorts')->willReturn($outputs);
    return $workflow;
  }

  /**
   * None binds nothing at all.
   */
  public function testNone(): void {
    $none = TurnBinding::none();

    $this->assertTrue($none->isNone());
    $this->assertFalse($none->hasMessage());
    $this->assertFalse($none->isHalfSet());
    $this->assertNull($none->message());
    $this->assertSame([], $none->inputs);
    $this->assertSame([], $none->replies);
    $this->assertFalse($none->subWorkflowReplies);
    $this->assertSame(TurnBinding::SOURCE_NONE, $none->source);
    $this->assertSame([
      'message' => NULL,
      'history' => NULL,
      'session_id' => NULL,
      'message_id' => NULL,
      'replies' => [],
      'sub_workflow_replies' => FALSE,
      'source' => 'none',
    ], $none->toArray());
  }

  /**
   * An interface that declares no `turn` port is no binding.
   */
  public function testFromInterfaceTurnWithoutTurnPortsIsNone(): void {
    $binding = TurnBinding::fromInterfaceTurn($this->workflow(
      [['name' => 'topic', 'node_id' => 'text_input.1', 'port' => 'data']],
      [['name' => 'out', 'node_id' => 'chat_output.1', 'port' => 'message']],
    ));

    $this->assertTrue($binding->isNone());
  }

  /**
   * The interface `turn` annotations become inputs by turn and replies.
   */
  public function testFromInterfaceTurn(): void {
    $binding = TurnBinding::fromInterfaceTurn($this->workflow([
      ['name' => 'topic', 'node_id' => 'text_input.1', 'port' => 'data'],
      ['name' => 'msg', 'node_id' => 'chat_input.1', 'port' => 'message', 'turn' => 'message'],
      [
        'name' => 'past',
        'node_id' => 'chat_input.1',
        'port' => 'history',
        'turn' => 'history',
        'meta' => ['limit' => 4],
      ],
      ['name' => 'sid', 'node_id' => 'chat_input.1', 'port' => 'sessionId', 'turn' => 'session_id'],
      ['name' => 'mid', 'node_id' => 'chat_input.1', 'port' => 'messageId', 'turn' => 'message_id'],
    ], [
      [
        'name' => 'answer',
        'node_id' => 'chat_output.1',
        'port' => 'message',
        'turn' => 'reply',
        'meta' => ['display' => 'markdown'],
      ],
      ['name' => 'plain', 'node_id' => 'chat_output.2', 'port' => 'message'],
    ]));

    $this->assertSame(TurnBinding::SOURCE_INTERFACE_TURN, $binding->source);
    $this->assertFalse($binding->isNone());
    $this->assertFalse($binding->subWorkflowReplies, 'An interface turn never lets children post.');
    $this->assertSame(['message', 'history', 'session_id', 'message_id'], array_keys($binding->inputs));
    $this->assertSame('message', $binding->inputs['message']['turn']);
    $this->assertSame('msg', $binding->message()['name'] ?? NULL);
    $this->assertSame([
      ['node_id' => 'chat_output.1', 'port' => 'message', 'name' => 'answer', 'meta' => ['display' => 'markdown']],
    ], $binding->replies);
    $this->assertSame([
      'message' => 'msg',
      'history' => ['input' => 'past', 'limit' => 4],
      'session_id' => 'sid',
      'message_id' => 'mid',
      'replies' => [['node_id' => 'chat_output.1', 'port' => 'message']],
      'sub_workflow_replies' => FALSE,
      'source' => 'interface_turn',
    ], $binding->toArray());
  }

  /**
   * A history window defaults and is capped like the filler's.
   */
  public function testToArrayHistoryLimitDefaults(): void {
    $binding = TurnBinding::fromInterfaceTurn($this->workflow([
      ['name' => 'past', 'node_id' => 'chat_input.1', 'port' => 'history', 'turn' => 'history'],
    ], []));

    $this->assertSame(['input' => 'past', 'limit' => 10], $binding->toArray()['history']);
  }

  /**
   * Message and replies decide hasMessage() and isHalfSet().
   */
  public function testHasMessageAndHalfSet(): void {
    $message = ['name' => 'msg', 'node_id' => 'a', 'port' => 'message', 'turn' => 'message'];
    $reply = ['node_id' => 'b', 'port' => 'message'];

    $half = new TurnBinding(['message' => $message], [], FALSE, TurnBinding::SOURCE_SETTINGS);
    $this->assertTrue($half->hasMessage());
    $this->assertTrue($half->isHalfSet());
    $this->assertFalse($half->isNone());

    $full = new TurnBinding(['message' => $message], [$reply], TRUE, TurnBinding::SOURCE_SETTINGS);
    $this->assertTrue($full->hasMessage());
    $this->assertFalse($full->isHalfSet());
    $this->assertTrue($full->toArray()['sub_workflow_replies']);

    $formOnly = new TurnBinding([], [$reply], FALSE, TurnBinding::SOURCE_SETTINGS);
    $this->assertFalse($formOnly->hasMessage());
    $this->assertFalse($formOnly->isHalfSet(), 'No message, nothing to print for: not half set.');
    $this->assertFalse($formOnly->isNone(), 'Settings with replies only are a binding, not none.');
  }

}
