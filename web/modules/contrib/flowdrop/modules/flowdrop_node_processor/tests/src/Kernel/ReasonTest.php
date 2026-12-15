<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Kernel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop\DTO\Reason\ModelChoices;
use Drupal\flowdrop\DTO\Reason\ReasonRequest;
use Drupal\flowdrop\DTO\Reason\ReasonResult;
use Drupal\flowdrop\DTO\Tool\ToolCollection;
use Drupal\flowdrop\Service\Reasoning\ChatReasonerInterface;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\Reason;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Reason node — one tool-aware inference against a fake backend.
 *
 * No live provider: a fake ChatReasonerInterface captures the ReasonRequest and
 * returns a canned ReasonResult, so we assert the node's own contract — buffer
 * healing before inference, the trailing-assistant no-op, and the tool-calls
 * passthrough — without any AI dependency.
 *
 * @group flowdrop_node_processor
 */
#[RunTestsInSeparateProcesses]
#[Group('flowdrop_node_processor')]
#[CoversClass(Reason::class)]
final class ReasonTest extends KernelTestBase {

  use FlowDropArrayAssertionsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop', 'flowdrop_node_processor'];

  /**
   * A fake reasoner that records requests and returns a canned result.
   *
   * @param \Drupal\flowdrop\DTO\Reason\ReasonResult $result
   *   The canned result to return from every reason() call.
   * @param array<string, mixed> $captured
   *   The by-ref bucket the fake writes each call's request/count into.
   */
  private function fakeReasoner(ReasonResult $result, array &$captured): ChatReasonerInterface {
    return new class($result, $captured) implements ChatReasonerInterface {

      /**
       * @param \Drupal\flowdrop\DTO\Reason\ReasonResult $result
       *   The canned result to return from every reason() call.
       * @param array<string, mixed> $captured
       *   The by-ref bucket to write each call's request/count into.
       */
      public function __construct(
        private ReasonResult $result,
        private array &$captured,
      ) {}

      /**
       * {@inheritdoc}
       */
      public function reason(ReasonRequest $request): ReasonResult {
        $count = $this->captured['calls'] ?? 0;
        $this->captured['calls'] = (is_int($count) ? $count : 0) + 1;
        $this->captured['request'] = $request;
        return $this->result;
      }

      /**
       * {@inheritdoc}
       */
      public function getModelChoices(string $operationType = 'chat'): ModelChoices {
        return new ModelChoices();
      }

    };
  }

  /**
   * Builds a Reason node bound to the given fake reasoner.
   */
  private function reasonNode(ChatReasonerInterface $reasoner): Reason {
    $node = new Reason([], 'flowdrop_node_processor:reason', [], $reasoner);
    $node->setTools(new ToolCollection([]));
    return $node;
  }

  /**
   * Tool calls pass through to the output ports.
   *
   * The model's tool calls pass through to the output ports, and the assistant
   * turn is surfaced for the append node.
   */
  public function testToolCallsPassThrough(): void {
    $captured = [];
    $calls = [['name' => 'writer', 'args' => ['x' => 1], 'tool_call_id' => 'c1']];
    $node = $this->reasonNode($this->fakeReasoner(new ReasonResult('thinking', $calls), $captured));

    $result = $node->process(new ParameterBag([
      'messages' => [['role' => 'user', 'content' => 'go']],
    ]));

    $this->assertTrue($result['has_tool_calls']);
    $this->assertSame($calls, $result['tool_calls']);
    $this->assertSame('thinking', $result['text']);
    $this->assertSame('assistant', $this->assertArrayPath($result, 'assistant_message.role'));
    $this->assertSame($calls, $this->assertArrayPath($result, 'assistant_message.tool_calls'));
  }

  /**
   * A trailing assistant turn is a no-op re-entry.
   *
   * A buffer that (after healing) ends on a completed assistant turn is a
   * spurious re-entry: the node is a no-op and never calls the backend.
   */
  public function testTrailingAssistantIsNoOp(): void {
    $captured = [];
    $node = $this->reasonNode($this->fakeReasoner(new ReasonResult('unused'), $captured));

    $result = $node->process(new ParameterBag([
      'messages' => [
        ['role' => 'user', 'content' => 'go'],
        ['role' => 'assistant', 'content' => 'here is your answer'],
      ],
    ]));

    $this->assertFalse($result['has_tool_calls']);
    $this->assertSame('', $result['text']);
    $this->assertSame([], $result['assistant_message']);
    // The backend must not have been consulted.
    $this->assertArrayNotHasKey('calls', $captured);
  }

  /**
   * Tool pairing is healed before inference.
   *
   * A dangling tool_call is answered with a synthetic result, so the request
   * the backend sees ends on a tool turn (not the dangling assistant turn).
   */
  public function testHealingAppliedBeforeInference(): void {
    $captured = [];
    $node = $this->reasonNode($this->fakeReasoner(new ReasonResult('ok'), $captured));

    $node->process(new ParameterBag([
      'messages' => [
        ['role' => 'user', 'content' => 'go'],
        [
          'role' => 'assistant',
          'content' => '',
          'tool_calls' => [
            ['name' => 'writer', 'args' => [], 'tool_call_id' => 'c1'],
          ],
        ],
      ],
    ]));

    $this->assertSame(1, $captured['calls']);
    $request = $captured['request'];
    $this->assertInstanceOf(ReasonRequest::class, $request);
    $messages = $request->getMessages();
    // user, assistant(tool_calls), synthetic tool result.
    $this->assertCount(3, $messages);
    $this->assertSame('tool', end($messages)->getRole());
    $this->assertSame('c1', end($messages)->getToolCallId());
  }

  /**
   * An empty conversation throws a clear error.
   */
  public function testEmptyMessagesThrows(): void {
    $captured = [];
    $node = $this->reasonNode($this->fakeReasoner(new ReasonResult('x'), $captured));

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('no messages to reason over');
    $node->process(new ParameterBag(['messages' => []]));
  }

}
