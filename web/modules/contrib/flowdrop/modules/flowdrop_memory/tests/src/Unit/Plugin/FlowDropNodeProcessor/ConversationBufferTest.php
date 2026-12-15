<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_memory\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\Argument;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\flowdrop\DTO\ExecutionContextDTO;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Exception\InvalidNodeConfigurationException;
use Drupal\flowdrop_memory\Plugin\FlowDropNodeProcessor\ConversationBuffer;
use Drupal\flowdrop_memory\Service\MemoryManager;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\Tests\UnitTestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Log\LoggerInterface;

/**
 * Tests the ConversationBuffer node processor.
 *
 * @group flowdrop_memory
 */
#[Group('flowdrop_memory')]
#[CoversClass(ConversationBuffer::class)]
class ConversationBufferTest extends UnitTestCase {
  use FlowDropArrayAssertionsTrait;
  use ProphecyTrait;

  /**
   * The memory manager mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_memory\Service\MemoryManager>
   */
  private $memoryManager;

  /**
   * The logger mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Psr\Log\LoggerInterface>
   */
  private $logger;

  /**
   * The lock backend mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Lock\LockBackendInterface>
   */
  private $lock;

  /**
   * The time service mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Component\Datetime\TimeInterface>
   */
  private $time;

  /**
   * The fixed "now" the injected time service reports.
   */
  private const NOW = 1750000000;

  /**
   * The processor under test.
   *
   * @var \Drupal\flowdrop_memory\Plugin\FlowDropNodeProcessor\ConversationBuffer
   */
  private ConversationBuffer $processor;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->memoryManager = $this->prophesize(MemoryManager::class);
    $this->logger = $this->prophesize(LoggerInterface::class);
    $this->time = $this->prophesize(TimeInterface::class);
    $this->time->getCurrentTime()->willReturn(self::NOW);
    $this->lock = $this->prophesize(LockBackendInterface::class);
    $this->lock->acquire(Argument::type('string'), Argument::any())->willReturn(TRUE);
    $this->lock->release(Argument::type('string'))->willReturn(NULL);

    $this->processor = $this->buildProcessor();
    // The buffer's default scope is `session`, and an identity scope refuses
    // without an identity (MEM-13) — hand the shared processor one so the
    // append/dedupe/window tests exercise a resolving scope. Refusal tests
    // override this with an identity-less context of their own.
    $this->processor->setExecutionContext($this->makeContext(metadata: ['session_id' => 'sess-1']));
  }

  /**
   * Builds the processor from the current mocks.
   *
   * @return \Drupal\flowdrop_memory\Plugin\FlowDropNodeProcessor\ConversationBuffer
   *   The processor under test.
   */
  private function buildProcessor(): ConversationBuffer {
    return new ConversationBuffer(
      [],
      'conversation_buffer',
      ['id' => 'conversation_buffer'],
      $this->memoryManager->reveal(),
      $this->logger->reveal(),
      $this->time->reveal(),
      $this->lock->reveal(),
    );
  }

  /**
   * Builds an ExecutionContextDTO for testing.
   *
   * @param string $workflowId
   *   The workflow ID.
   * @param string $pipelineId
   *   The pipeline ID.
   * @param string $executionId
   *   The execution ID.
   * @param array<string, mixed> $metadata
   *   The execution context metadata.
   */
  private function makeContext(
    string $workflowId = 'wf-id',
    string $pipelineId = 'pl-id',
    string $executionId = 'ex-id',
    array $metadata = [],
  ): ExecutionContextDTO {
    return new ExecutionContextDTO([], $workflowId, $pipelineId, $executionId, 'node-id', $metadata);
  }

  /**
   * Stubs a ParameterBagInterface prophecy.
   *
   * @return \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop\DTO\ParameterBagInterface>
   *   The stubbed prophecy.
   */
  private function stubParams(
    string $scope,
    string $key,
    string $role,
    mixed $content,
    int $maxMessages = 0,
  ): ObjectProphecy {
    $params = $this->prophesize(ParameterBagInterface::class);
    $params->getString('scope', 'session')->willReturn($scope);
    $params->getString('key', 'chat_history')->willReturn($key);
    // No message input: the simple role/content path is used.
    $params->get('message')->willReturn(NULL);
    $params->getString('role')->willReturn($role);
    $params->get('content')->willReturn($content);
    $params->getInt('max_messages', 0)->willReturn($maxMessages);
    $params->getString('backend', 'static')->willReturn('static');
    return $params;
  }

  /**
   * Stubs a ParameterBagInterface driven by the `message` input.
   *
   * @param mixed $message
   *   The `message` input value (single message object or list of them).
   * @param int $maxMessages
   *   The sliding-window size.
   *
   * @return \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop\DTO\ParameterBagInterface>
   *   The stubbed prophecy.
   */
  private function stubMessageParams(mixed $message, int $maxMessages = 0): ObjectProphecy {
    $params = $this->prophesize(ParameterBagInterface::class);
    $params->getString('scope', 'session')->willReturn('session');
    $params->getString('key', 'chat_history')->willReturn('chat_history');
    $params->getInt('max_messages', 0)->willReturn($maxMessages);
    $params->getString('backend', 'static')->willReturn('static');
    $params->get('message')->willReturn($message);
    return $params;
  }

  // ---------------------------------------------------------------------------
  // process — basic append behaviour
  // ---------------------------------------------------------------------------

  /**
   * Tests process().
   */
  public function testProcessAppendsMessageToEmptyBuffer(): void {
    $params = $this->stubParams('session', 'chat_history', 'user', 'Hello');
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn([]);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::that(
      fn($messages) => is_array($messages) && count($messages) === 1 && is_array($messages[0]) && $messages[0]['role'] === 'user' && $messages[0]['content'] === 'Hello'
    ), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $messages = $this->assertArrayPathList($output, 'messages');
    $this->assertCount(1, $messages);
    $this->assertSame('user', $messages[0]['role']);
    $this->assertSame('Hello', $messages[0]['content']);
  }

  /**
   * Tests process().
   */
  public function testProcessAppendsToExistingBuffer(): void {
    $existing = [
      ['role' => 'user', 'content' => 'First', 'timestamp' => 1000],
    ];
    $params = $this->stubParams('session', 'chat_history', 'assistant', 'Reply');
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn($existing);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::that(
      fn($messages) => is_array($messages) && count($messages) === 2 && is_array($messages[1]) && $messages[1]['role'] === 'assistant'
    ), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $messages = $this->assertArrayPathList($output, 'messages');
    $this->assertCount(2, $messages);
    $this->assertSame('assistant', $messages[1]['role']);
  }

  /**
   * Tests process().
   */
  public function testProcessMessageIncludesTimestamp(): void {
    $params = $this->stubParams('session', 'chat_history', 'user', 'Hi');
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn([]);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::any(), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $messages = $this->assertArrayPathList($output, 'messages');
    // The timestamp comes from the injected datetime.time service, not from
    // PHP's ambient clock — which is what makes it controllable here.
    $this->assertSame(self::NOW, $messages[0]['timestamp']);
  }

  /**
   * Tests process().
   */
  public function testProcessResetsCorruptedNonArrayStorage(): void {
    $params = $this->stubParams('session', 'chat_history', 'user', 'Hi');
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn('corrupted');
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::that(
      fn($messages) => is_array($messages) && count($messages) === 1
    ), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertCount(1, $this->assertArrayPathList($output, 'messages'));
  }

  // ---------------------------------------------------------------------------
  // process — sliding window
  // ---------------------------------------------------------------------------

  /**
   * Tests process().
   *
   * Also the case that separates `appended` from a size delta: the window
   * evicts as many messages as this call added.
   *
   * Covers spec-registry: MEM-14
   */
  public function testProcessTrimsToMaxMessagesWindow(): void {
    $existing = [
      ['role' => 'user', 'content' => 'A', 'timestamp' => 1],
      ['role' => 'assistant', 'content' => 'B', 'timestamp' => 2],
      ['role' => 'user', 'content' => 'C', 'timestamp' => 3],
    ];
    $params = $this->stubParams('session', 'chat_history', 'assistant', 'D', maxMessages: 3);
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn($existing);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::that(
      fn($messages) => is_array($messages) && count($messages) === 3 && is_array($messages[0]) && $messages[0]['content'] === 'B'
    ), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $messages = $this->assertArrayPathList($output, 'messages');
    $this->assertCount(3, $messages);
    $this->assertSame('B', $messages[0]['content']);
    $this->assertSame('D', $messages[2]['content']);
    // `appended` counts appends, not the size delta: the window evicted A to
    // make room, so the buffer is the same size and one message was still
    // added.
    $this->assertSame(3, $output['count']);
    $this->assertSame(1, $output['appended']);
    $this->assertTrue($output['appended_any']);
  }

  /**
   * Tests process().
   */
  public function testProcessUnlimitedWhenMaxMessagesIsZero(): void {
    $existing = array_fill(0, 10, ['role' => 'user', 'content' => 'x', 'timestamp' => 1]);
    $params = $this->stubParams('session', 'chat_history', 'user', 'new', maxMessages: 0);
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn($existing);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::that(
      fn($messages) => is_array($messages) && count($messages) === 11
    ), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertCount(11, $this->assertArrayPathList($output, 'messages'));
  }

  /**
   * Tests process().
   */
  public function testProcessWindowOfOneKeepsOnlyLatestMessage(): void {
    $existing = [
      ['role' => 'user', 'content' => 'old', 'timestamp' => 1],
    ];
    $params = $this->stubParams('session', 'chat_history', 'assistant', 'new', maxMessages: 1);
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn($existing);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::that(
      fn($messages) => is_array($messages) && count($messages) === 1 && is_array($messages[0]) && $messages[0]['content'] === 'new'
    ), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $messages = $this->assertArrayPathList($output, 'messages');
    $this->assertCount(1, $messages);
    $this->assertSame('new', $messages[0]['content']);
  }

  // ---------------------------------------------------------------------------
  // process — scope resolution
  // ---------------------------------------------------------------------------

  /**
   * Tests process().
   */
  public function testProcessDefaultsToSessionScope(): void {
    $params = $this->stubParams('session', 'chat_history', 'user', 'Hi');
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn([]);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::any(), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertSame('session', $output['scope']);
    $this->assertSame('sess-1', $output['resolved_scope_id']);
  }

  /**
   * Tests process().
   */
  public function testProcessResolvesSessionScopeFromContext(): void {
    $this->processor->setExecutionContext($this->makeContext(metadata: ['session_id' => 'sess-abc']));

    $params = $this->stubParams('session', 'chat_history', 'user', 'Hi');
    $this->memoryManager->get('session', 'sess-abc', 'chat_history', [], 'static')->willReturn([]);
    $this->memoryManager->set('session', 'sess-abc', 'chat_history', Argument::any(), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertSame('sess-abc', $output['resolved_scope_id']);
  }

  /**
   * Tests process().
   */
  public function testProcessResolvesWorkflowScopeFromContext(): void {
    $this->processor->setExecutionContext($this->makeContext(workflowId: 'wf-99'));

    $params = $this->stubParams('workflow', 'history', 'user', 'Hi');
    $this->memoryManager->get('workflow', 'wf-99', 'history', [], 'static')->willReturn([]);
    $this->memoryManager->set('workflow', 'wf-99', 'history', Argument::any(), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertSame('wf-99', $output['resolved_scope_id']);
  }

  // ---------------------------------------------------------------------------
  // process — output shape
  // ---------------------------------------------------------------------------

  /**
   * Tests process().
   */
  public function testProcessReturnsCorrectCount(): void {
    $existing = [
      ['role' => 'user', 'content' => 'A', 'timestamp' => 1],
    ];
    $params = $this->stubParams('session', 'chat_history', 'assistant', 'B');
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn($existing);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::any(), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertSame(2, $output['count']);
  }

  /**
   * Tests process().
   */
  public function testProcessReturnsKeyInOutput(): void {
    $params = $this->stubParams('session', 'my_history', 'user', 'Hi');
    $this->memoryManager->get('session', 'sess-1', 'my_history', [], 'static')->willReturn([]);
    $this->memoryManager->set('session', 'sess-1', 'my_history', Argument::any(), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertSame('my_history', $output['key']);
  }

  /**
   * Tests process().
   */
  public function testProcessExposesAllRequiredOutputKeys(): void {
    $params = $this->stubParams('session', 'chat_history', 'user', 'Hi');
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn([]);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::any(), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertArrayHasKey('messages', $output);
    $this->assertArrayHasKey('count', $output);
    $this->assertArrayHasKey('key', $output);
    $this->assertArrayHasKey('scope', $output);
    $this->assertArrayHasKey('resolved_scope_id', $output);
  }

  // ---------------------------------------------------------------------------
  // process — full-message (agent-loop) append
  // ---------------------------------------------------------------------------

  /**
   * An assistant tool call round-trips with tool_calls preserved in metadata.
   */
  public function testProcessAppendsAssistantToolCall(): void {
    $toolCalls = [['id' => 'call_1', 'name' => 'search', 'arguments' => ['q' => 'cats']]];
    $params = $this->stubMessageParams([
      'role' => 'assistant',
      'content' => '',
      'tool_calls' => $toolCalls,
    ]);
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn([]);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::any(), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    // Empty content with tool_calls is kept (models call tools silently), and
    // the provider-flat tool_calls are lifted under metadata.
    $messages = $this->assertArrayPathList($output, 'messages');
    $this->assertCount(1, $messages);
    $this->assertSame('assistant', $messages[0]['role']);
    $this->assertSame($toolCalls, $this->assertArrayPath($messages[0], 'metadata.tool_calls'));
  }

  /**
   * A tool-role result is accepted when it carries a tool_call_id.
   */
  public function testProcessAppendsToolResult(): void {
    $params = $this->stubMessageParams([
      'role' => 'tool',
      'content' => 'Found 3 cats',
      'tool_call_id' => 'call_1',
    ]);
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn([]);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::any(), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $messages = $this->assertArrayPathList($output, 'messages');
    $this->assertSame('tool', $messages[0]['role']);
    $this->assertSame('call_1', $this->assertArrayPath($messages[0], 'metadata.tool_call_id'));
  }

  /**
   * A tool-role turn without a tool_call_id fails loudly (providers reject it).
   */
  public function testProcessRejectsToolMessageWithoutToolCallId(): void {
    $params = $this->stubMessageParams([
      'role' => 'tool',
      'content' => 'orphan result',
    ]);
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn([]);

    $this->expectException(InvalidNodeConfigurationException::class);
    $this->processor->process($params->reveal());
  }

  /**
   * An array of messages appends each one in order.
   */
  public function testProcessAppendsArrayOfMessages(): void {
    $params = $this->stubMessageParams([
      ['role' => 'user', 'content' => 'Hi'],
      ['role' => 'assistant', 'content' => 'Hello'],
    ]);
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn([]);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::any(), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $messages = $this->assertArrayPathList($output, 'messages');
    $this->assertCount(2, $messages);
    $this->assertSame('Hi', $messages[0]['content']);
    $this->assertSame('Hello', $messages[1]['content']);
  }

  /**
   * An empty-content message that is not a tool call is dropped.
   */
  public function testProcessDropsEmptyNonToolMessage(): void {
    $params = $this->stubMessageParams(['role' => 'user', 'content' => '']);
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn([]);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::any(), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertCount(0, $this->assertArrayPathList($output, 'messages'));
  }

  // ---------------------------------------------------------------------------
  // process — pair-safe windowing
  // ---------------------------------------------------------------------------

  /**
   * The window cuts on a user turn so a tool_use/tool_result pair is kept.
   */
  public function testProcessWindowCutsOnUserTurnWithToolMetadata(): void {
    $existing = [
      ['role' => 'assistant', 'content' => '', 'metadata' => ['tool_calls' => [['id' => 'c1']]], 'timestamp' => 1],
      ['role' => 'tool', 'content' => 'res', 'metadata' => ['tool_call_id' => 'c1'], 'timestamp' => 2],
      ['role' => 'user', 'content' => 'next', 'metadata' => [], 'timestamp' => 3],
    ];
    // maxMessages 3, buffer becomes 4 after append; naive boundary index = 1
    // (a tool result) — the window must move the cut forward to the user turn.
    $params = $this->stubMessageParams(['role' => 'assistant', 'content' => 'answer'], maxMessages: 3);
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn($existing);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::any(), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    // Cut on the user turn: [user 'next', assistant 'answer'] — pair not split.
    $messages = $this->assertArrayPathList($output, 'messages');
    $this->assertCount(2, $messages);
    $this->assertSame('user', $messages[0]['role']);
    $this->assertSame('answer', $messages[1]['content']);
  }

  /**
   * With no user turn past the boundary the buffer is kept whole, not split.
   */
  public function testProcessWindowKeepsBufferWholeWhenNoUserBoundary(): void {
    $existing = [
      ['role' => 'assistant', 'content' => '', 'metadata' => ['tool_calls' => [['id' => 'c1']]], 'timestamp' => 1],
      ['role' => 'tool', 'content' => 'r1', 'metadata' => ['tool_call_id' => 'c1'], 'timestamp' => 2],
      ['role' => 'assistant', 'content' => '', 'metadata' => ['tool_calls' => [['id' => 'c2']]], 'timestamp' => 3],
    ];
    // Append a tool result; no user turn anywhere — keeping whole avoids
    // orphaning a tool_use from its tool_result.
    $params = $this->stubMessageParams(['role' => 'tool', 'content' => 'r2', 'tool_call_id' => 'c2'], maxMessages: 2);
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn($existing);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::any(), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertCount(4, $this->assertArrayPathList($output, 'messages'));
  }

  // ---------------------------------------------------------------------------
  // process — idempotent append by tool_call_id (spec-registry: MEM-1)
  // ---------------------------------------------------------------------------

  /**
   * Re-appending a tool result with an already-present tool_call_id is a no-op.
   *
   * The scheduler re-fire / loopback-resume case that must not duplicate a
   * tool turn.
   *
   * Covers spec-registry: MEM-1, MEM-14
   */
  public function testProcessDropsDuplicateToolResultByToolCallId(): void {
    $existing = [
      [
        'role' => 'assistant',
        'content' => '',
        'metadata' => ['tool_calls' => [['tool_call_id' => 'c1', 'name' => 'search']]],
        'timestamp' => 1,
      ],
      ['role' => 'tool', 'content' => 'first result', 'metadata' => ['tool_call_id' => 'c1'], 'timestamp' => 2],
    ];
    $params = $this->stubMessageParams(['role' => 'tool', 'content' => 're-fired result', 'tool_call_id' => 'c1']);
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn($existing);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::that(
      fn($messages) => is_array($messages) && count($messages) === 2
    ), NULL, 'static')->shouldBeCalled();
    $this->logger->debug(Argument::containingString('duplicate tool result'), Argument::any())->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $messages = $this->assertArrayPathList($output, 'messages');
    $this->assertCount(2, $messages);
    $this->assertSame(2, $output['count']);
    // The drop is otherwise invisible to the graph: `count` is a snapshot, so
    // a re-fire reports the same number as the pass that really appended.
    $this->assertSame(0, $output['appended']);
    $this->assertFalse($output['appended_any']);
  }

  /**
   * A tool result with a NEW tool_call_id is appended normally.
   *
   * Covers spec-registry: MEM-14
   */
  public function testProcessAppendsToolResultWithUnseenToolCallId(): void {
    $existing = [
      [
        'role' => 'assistant',
        'content' => '',
        'metadata' => ['tool_calls' => [['tool_call_id' => 'c1', 'name' => 'search']]],
        'timestamp' => 1,
      ],
      ['role' => 'tool', 'content' => 'first result', 'metadata' => ['tool_call_id' => 'c1'], 'timestamp' => 2],
    ];
    $params = $this->stubMessageParams(['role' => 'tool', 'content' => 'second result', 'tool_call_id' => 'c2']);
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn($existing);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::that(
      fn($messages) => is_array($messages) && count($messages) === 3
    ), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertCount(3, $this->assertArrayPathList($output, 'messages'));
    $this->assertSame(1, $output['appended']);
    $this->assertTrue($output['appended_any']);
  }

  /**
   * Re-appending a fully-known assistant tool_calls turn is a no-op.
   *
   * Assistant-side of the same guard as MEM-1: the tool_calls ids are already
   * fully present in the buffer.
   *
   * Covers spec-registry: MEM-2
   */
  public function testProcessDropsDuplicateAssistantToolCallsTurn(): void {
    $existing = [
      [
        'role' => 'assistant',
        'content' => '',
        'metadata' => ['tool_calls' => [['tool_call_id' => 'c1', 'name' => 'search']]],
        'timestamp' => 1,
      ],
    ];
    $params = $this->stubMessageParams([
      'role' => 'assistant',
      'content' => '',
      'tool_calls' => [['tool_call_id' => 'c1', 'name' => 'search']],
    ]);
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn($existing);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::that(
      fn($messages) => is_array($messages) && count($messages) === 1
    ), NULL, 'static')->shouldBeCalled();
    $this->logger->debug(Argument::containingString('duplicate assistant tool_calls'), Argument::any())->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertCount(1, $this->assertArrayPathList($output, 'messages'));
    $this->assertSame(1, $output['count']);
  }

  /**
   * An assistant turn with at least one NEW tool_call id is not a duplicate.
   *
   * Even if it partially overlaps a previously seen id.
   */
  public function testProcessKeepsAssistantTurnWithPartiallyNewToolCallIds(): void {
    $existing = [
      [
        'role' => 'assistant',
        'content' => '',
        'metadata' => ['tool_calls' => [['tool_call_id' => 'c1', 'name' => 'search']]],
        'timestamp' => 1,
      ],
    ];
    $params = $this->stubMessageParams([
      'role' => 'assistant',
      'content' => '',
      'tool_calls' => [['tool_call_id' => 'c1', 'name' => 'search'], ['tool_call_id' => 'c2', 'name' => 'lookup']],
    ]);
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn($existing);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::that(
      fn($messages) => is_array($messages) && count($messages) === 2
    ), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertCount(2, $this->assertArrayPathList($output, 'messages'));
  }

  // ---------------------------------------------------------------------------
  // process — open-turn healing at user-turn boundaries (spec-registry: MEM-3)
  // ---------------------------------------------------------------------------

  /**
   * Appending a `user` message heals a dangling assistant tool_calls tail.
   *
   * A synthetic tool result is inserted before the user turn.
   *
   * Covers spec-registry: MEM-3
   */
  public function testProcessHealsOpenTailBeforeAppendingUserMessage(): void {
    $existing = [
      ['role' => 'user', 'content' => 'find cats', 'timestamp' => 1],
      [
        'role' => 'assistant',
        'content' => '',
        'metadata' => ['tool_calls' => [['tool_call_id' => 'c1', 'name' => 'search']]],
        'timestamp' => 2,
      ],
      // No tool result for c1 — the loop crashed mid-turn.
    ];
    $params = $this->stubMessageParams(['role' => 'user', 'content' => 'still there?']);
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn($existing);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::that(
      fn($messages) => is_array($messages) && count($messages) === 4
    ), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $messages = $this->assertArrayPathList($output, 'messages');
    $this->assertCount(4, $messages);
    // Index 2: the synthesized healed tool result, inserted before the user
    // turn appended at index 3.
    $this->assertSame('tool', $messages[2]['role']);
    $this->assertSame('c1', $this->assertArrayPath($messages[2], 'metadata.tool_call_id'));
    $this->assertTrue($this->assertArrayPath($messages[2], 'metadata.healed'));
    $this->assertSame('user', $messages[3]['role']);
    $this->assertSame('still there?', $messages[3]['content']);
  }

  /**
   * Healing does NOT trigger on a `tool` or `assistant` append.
   *
   * Only a `user`-turn boundary heals the open tail.
   *
   * Covers spec-registry: MEM-3
   */
  public function testProcessDoesNotHealOnNonUserAppend(): void {
    $existing = [
      [
        'role' => 'assistant',
        'content' => '',
        'metadata' => ['tool_calls' => [['tool_call_id' => 'c1', 'name' => 'search']]],
        'timestamp' => 1,
      ],
      // No tool result for c1.
    ];
    $params = $this->stubMessageParams(['role' => 'tool', 'content' => 'unrelated result', 'tool_call_id' => 'c2']);
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn($existing);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::that(
      // Only the incoming tool message is appended — no synthetic healing.
      fn($messages) => is_array($messages) && count($messages) === 2
    ), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $messages = $this->assertArrayPathList($output, 'messages');
    $this->assertCount(2, $messages);
    $this->assertSame('c2', $this->assertArrayPath($messages[1], 'metadata.tool_call_id'));
  }

  /**
   * A mid-buffer dangle heals next to its call, not at the buffer end.
   *
   * A provider requires each tool result to follow the assistant turn that
   * declared its id; a synthetic appended at the end of a conversation that
   * carried on past the crash is still rejected.
   *
   * Covers spec-registry: MEM-3
   */
  public function testProcessHealsMidBufferDangleAdjacentToItsCall(): void {
    $existing = [
      [
        'role' => 'assistant',
        'content' => '',
        'metadata' => ['tool_calls' => [['tool_call_id' => 'c1', 'name' => 'search']]],
        'timestamp' => 1,
      ],
      // The loop crashed here, but the conversation carried on.
      ['role' => 'user', 'content' => 'anything?', 'metadata' => [], 'timestamp' => 2],
      ['role' => 'assistant', 'content' => 'sorry, lost it', 'metadata' => [], 'timestamp' => 3],
    ];
    $params = $this->stubMessageParams(['role' => 'user', 'content' => 'try again']);
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn($existing);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::any(), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $messages = $this->assertArrayPathList($output, 'messages');
    $this->assertCount(5, $messages);
    // Index 1: directly after the declaring assistant turn.
    $this->assertSame('tool', $messages[1]['role']);
    $this->assertSame('c1', $this->assertArrayPath($messages[1], 'metadata.tool_call_id'));
    $this->assertTrue($this->assertArrayPath($messages[1], 'metadata.healed'));
    $this->assertSame(self::NOW, $messages[1]['timestamp']);
    // The rest of the conversation keeps its order behind the insertion.
    $this->assertSame('anything?', $messages[2]['content']);
    $this->assertSame('sorry, lost it', $messages[3]['content']);
    $this->assertSame('try again', $messages[4]['content']);
  }

  // ---------------------------------------------------------------------------
  // process — a real result reclaims its healed slot (spec-registry: MEM-10)
  // ---------------------------------------------------------------------------

  /**
   * A real tool result that lands late replaces the synthetic placeholder.
   *
   * Without this the MEM-1 dedupe guard sees the id as answered and drops the
   * real result forever, leaving the model reading "interrupted" for a call
   * that in fact returned.
   *
   * Covers spec-registry: MEM-10
   */
  public function testProcessReplacesHealedSyntheticWithTheRealResult(): void {
    $existing = [
      [
        'role' => 'assistant',
        'content' => '',
        'metadata' => ['tool_calls' => [['tool_call_id' => 'c1', 'name' => 'search']]],
        'timestamp' => 1,
      ],
      [
        'role' => 'tool',
        'content' => 'Tool call was interrupted; no result.',
        'metadata' => ['tool_call_id' => 'c1', 'healed' => TRUE],
        'timestamp' => 2,
      ],
      ['role' => 'user', 'content' => 'still there?', 'metadata' => [], 'timestamp' => 3],
    ];
    $params = $this->stubMessageParams(['role' => 'tool', 'content' => 'Found 3 cats', 'tool_call_id' => 'c1']);
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn($existing);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::that(
      fn($messages) => is_array($messages) && count($messages) === 3
    ), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $messages = $this->assertArrayPathList($output, 'messages');
    // Same length, same slot: the synthetic is gone, not shadowed.
    $this->assertCount(3, $messages);
    $this->assertSame('tool', $messages[1]['role']);
    $this->assertSame('Found 3 cats', $messages[1]['content']);
    $this->assertSame('c1', $this->assertArrayPath($messages[1], 'metadata.tool_call_id'));
    $this->assertArrayNotHasKey('healed', $this->assertArrayPathArray($messages[1], 'metadata'));
    // The turns around it keep their positions.
    $this->assertSame('assistant', $messages[0]['role']);
    $this->assertSame('still there?', $messages[2]['content']);
    // A replacement changes a message rather than adding one, so it is not an
    // append — the buffer is the same length it was.
    $this->assertSame(0, $output['appended']);
    $this->assertFalse($output['appended_any']);
  }

  /**
   * A SECOND real result for the same id is still deduped after the swap.
   *
   * The replacement clears the healed marker, so the slot is an ordinary
   * answered result again and MEM-1 applies to it normally.
   *
   * Covers spec-registry: MEM-10
   */
  public function testProcessDedupesSecondRealResultAfterTheReplacement(): void {
    $existing = [
      [
        'role' => 'assistant',
        'content' => '',
        'metadata' => ['tool_calls' => [['tool_call_id' => 'c1', 'name' => 'search']]],
        'timestamp' => 1,
      ],
      // Already swapped: a real result, no healed marker.
      ['role' => 'tool', 'content' => 'Found 3 cats', 'metadata' => ['tool_call_id' => 'c1'], 'timestamp' => 2],
    ];
    $params = $this->stubMessageParams(['role' => 'tool', 'content' => 're-fired result', 'tool_call_id' => 'c1']);
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn($existing);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::any(), NULL, 'static')->shouldBeCalled();
    $this->logger->debug(Argument::containingString('duplicate tool result'), Argument::any())->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $messages = $this->assertArrayPathList($output, 'messages');
    $this->assertCount(2, $messages);
    $this->assertSame('Found 3 cats', $messages[1]['content'], 'A real result is never overwritten by a later one.');
  }

  /**
   * The intra-batch heal is reclaimed by a real result on a later call.
   *
   * One process() call appends `[assistant(tool_calls c1), user]`, which heals
   * c1 within the batch; the next call carries the real c1 result. The two
   * halves must compose — the heal is a placeholder, not a verdict.
   *
   * Covers spec-registry: MEM-10
   */
  public function testProcessReplacesAnIntraBatchHealOnLaterCall(): void {
    $batch = $this->stubMessageParams([
      ['role' => 'assistant', 'content' => '', 'tool_calls' => [['tool_call_id' => 'c1', 'name' => 'search']]],
      ['role' => 'user', 'content' => 'still there?'],
    ]);
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn([]);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::any(), NULL, 'static')->shouldBeCalled();

    $first = $this->processor->process($batch->reveal());
    $healedBuffer = $this->assertArrayPathList($first, 'messages');

    $this->assertCount(3, $healedBuffer);
    $this->assertSame('tool', $healedBuffer[1]['role']);
    $this->assertTrue($this->assertArrayPath($healedBuffer[1], 'metadata.healed'));

    // Second call: the tool finally answers.
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn($healedBuffer);
    $late = $this->stubMessageParams(['role' => 'tool', 'content' => 'Found 3 cats', 'tool_call_id' => 'c1']);

    $second = $this->processor->process($late->reveal());

    $messages = $this->assertArrayPathList($second, 'messages');
    $this->assertCount(3, $messages);
    $this->assertSame('Found 3 cats', $messages[1]['content']);
    $this->assertArrayNotHasKey('healed', $this->assertArrayPathArray($messages[1], 'metadata'));
  }

  // ---------------------------------------------------------------------------
  // process — provider-flat tool_call ids (spec-registry: MEM-11)
  // ---------------------------------------------------------------------------

  /**
   * An OpenAI-shaped `tool_calls` entry dedupes by its flat `id`.
   *
   * The docblock and the schema both advertise provider-flat input, so a
   * buffer written straight from a provider response must dedupe identically
   * to one written in this node's own `tool_call_id` shape.
   *
   * Covers spec-registry: MEM-11
   */
  public function testProcessDedupesToolResultAgainstOpenAiShapedToolCalls(): void {
    $existing = [
      [
        'role' => 'assistant',
        'content' => '',
        'metadata' => ['tool_calls' => [['id' => 'call_1', 'name' => 'search']]],
        'timestamp' => 1,
      ],
    ];
    // Re-firing the same assistant turn is a duplicate: its only id is known.
    $params = $this->stubMessageParams([
      'role' => 'assistant',
      'content' => '',
      'tool_calls' => [['id' => 'call_1', 'name' => 'search']],
    ]);
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn($existing);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::that(
      fn($messages) => is_array($messages) && count($messages) === 1
    ), NULL, 'static')->shouldBeCalled();
    $this->logger->debug(Argument::containingString('duplicate assistant tool_calls'), Argument::any())->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertCount(1, $this->assertArrayPathList($output, 'messages'));
  }

  /**
   * An OpenAI-shaped dangling call is healed like any other.
   *
   * Covers spec-registry: MEM-11
   */
  public function testProcessHealsOpenAiShapedDanglingToolCall(): void {
    $existing = [
      [
        'role' => 'assistant',
        'content' => '',
        'metadata' => ['tool_calls' => [['id' => 'call_1', 'name' => 'search']]],
        'timestamp' => 1,
      ],
    ];
    $params = $this->stubMessageParams(['role' => 'user', 'content' => 'still there?']);
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn($existing);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::any(), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $messages = $this->assertArrayPathList($output, 'messages');
    $this->assertCount(3, $messages);
    $this->assertSame('tool', $messages[1]['role']);
    $this->assertSame('call_1', $this->assertArrayPath($messages[1], 'metadata.tool_call_id'));
    $this->assertTrue($this->assertArrayPath($messages[1], 'metadata.healed'));
  }

  /**
   * A tool result answering an OpenAI-shaped call is not healed over.
   *
   * The declared side reads `id`, the answered side reads `tool_call_id`; if
   * only one of the two spellings were honoured the pair would never match and
   * every already-answered call would collect a spurious synthetic.
   *
   * Covers spec-registry: MEM-11
   */
  public function testProcessDoesNotHealAnAnsweredOpenAiShapedToolCall(): void {
    $existing = [
      [
        'role' => 'assistant',
        'content' => '',
        'metadata' => ['tool_calls' => [['id' => 'call_1', 'name' => 'search']]],
        'timestamp' => 1,
      ],
      ['role' => 'tool', 'content' => 'Found 3 cats', 'metadata' => ['tool_call_id' => 'call_1'], 'timestamp' => 2],
    ];
    $params = $this->stubMessageParams(['role' => 'user', 'content' => 'thanks']);
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn($existing);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::any(), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $messages = $this->assertArrayPathList($output, 'messages');
    $this->assertCount(3, $messages, 'An answered call must not collect a synthetic result.');
    $this->assertSame('user', $messages[2]['role']);
  }

  // ---------------------------------------------------------------------------
  // process — serialized read-modify-write (spec-registry: MEM-12)
  // ---------------------------------------------------------------------------

  /**
   * The append runs under a lock keyed on the resolved storage scope.
   *
   * Covers spec-registry: MEM-12
   */
  public function testProcessAppendsUnderTheBufferLockAndReleasesIt(): void {
    $this->processor->setExecutionContext($this->makeContext(metadata: ['session_id' => 'sess-abc']));
    $lockName = 'flowdrop_memory_buffer:session:sess-abc:chat_history';

    $this->lock->acquire($lockName, Argument::any())->willReturn(TRUE)->shouldBeCalledOnce();
    $this->lock->release($lockName)->shouldBeCalledOnce();
    $this->lock->wait(Argument::cetera())->shouldNotBeCalled();

    $params = $this->stubParams('session', 'chat_history', 'user', 'Hello');
    $this->memoryManager->get('session', 'sess-abc', 'chat_history', [], 'static')->willReturn([]);
    $this->memoryManager->set('session', 'sess-abc', 'chat_history', Argument::any(), NULL, 'static')->shouldBeCalledOnce();

    $output = $this->processor->process($params->reveal());

    $this->assertSame(1, $output['count']);
  }

  /**
   * A lock that never frees is logged and the turn is still appended.
   *
   * Proceeding unsynchronized risks a rare interleave; refusing would drop the
   * user's message outright, which is strictly worse — so the documented
   * choice is proceed-with-warning, and nothing is released that was never
   * acquired.
   *
   * Covers spec-registry: MEM-12
   */
  public function testProcessProceedsWithWarningWhenTheLockIsNeverAcquired(): void {
    $lockName = 'flowdrop_memory_buffer:session:sess-1:chat_history';
    $this->lock->acquire($lockName, Argument::any())->willReturn(FALSE);
    $this->lock->wait($lockName, Argument::any())->willReturn(TRUE)->shouldBeCalledOnce();
    $this->lock->release(Argument::any())->shouldNotBeCalled();
    $this->logger->warning(Argument::containingString('without the serialization lock'), Argument::any())->shouldBeCalledOnce();

    $params = $this->stubParams('session', 'chat_history', 'user', 'Hello');
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn([]);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::any(), NULL, 'static')->shouldBeCalledOnce();

    $output = $this->processor->process($params->reveal());

    $this->assertSame(1, $output['count'], 'The turn is appended rather than dropped.');
  }

  /**
   * A refused scope takes no lock at all — there is nothing to serialize.
   *
   * Covers spec-registry: MEM-12
   */
  public function testProcessTakesNoLockForRefusedScope(): void {
    $this->processor->setExecutionContext($this->makeContext());

    $this->lock->acquire(Argument::cetera())->shouldNotBeCalled();
    $this->lock->release(Argument::cetera())->shouldNotBeCalled();
    $this->logger->warning(Argument::type('string'), Argument::type('array'))->shouldBeCalledOnce();

    $params = $this->stubParams('user', 'chat_history', 'user', 'Hello');

    $output = $this->processor->process($params->reveal());

    $this->assertSame(0, $output['count']);
  }

  // ---------------------------------------------------------------------------
  // process — refused scope
  // ---------------------------------------------------------------------------

  /**
   * A `user`-scoped buffer with no uid neither reads nor appends.
   *
   * The empty answer is the point: resolving to '' would have appended this
   * turn to the shared `__global__` buffer every other identity-less run
   * also reads.
   *
   * Covers spec-registry: MEM-7 (refusal is honoured by every consumer).
   */
  public function testProcessRefusesUserScopeWithoutUserId(): void {
    $this->processor->setExecutionContext($this->makeContext());

    $params = $this->stubParams('user', 'chat_history', 'user', 'Hello');
    $this->memoryManager->get(Argument::cetera())->shouldNotBeCalled();
    $this->memoryManager->set(Argument::cetera())->shouldNotBeCalled();
    $this->logger->warning(Argument::type('string'), Argument::type('array'))->shouldBeCalledOnce();

    $output = $this->processor->process($params->reveal());

    $this->assertSame([], $output['messages']);
    $this->assertSame(0, $output['count']);
    $this->assertSame('user', $output['scope']);
    $this->assertSame('', $output['resolved_scope_id']);
  }

  /**
   * A `session` scope with no session identity refuses the same way.
   *
   * No read, no append, no lock — a session-less path must not splice its
   * turn into a buffer shared across sessions.
   *
   * Covers spec-registry: MEM-13 (session scope refuses without a session).
   */
  public function testProcessRefusesSessionScopeWithoutSessionId(): void {
    $this->processor->setExecutionContext($this->makeContext());

    $params = $this->stubParams('session', 'chat_history', 'user', 'Hello');
    $this->memoryManager->get(Argument::cetera())->shouldNotBeCalled();
    $this->memoryManager->set(Argument::cetera())->shouldNotBeCalled();
    $this->logger->warning(Argument::type('string'), Argument::type('array'))->shouldBeCalledOnce();

    $output = $this->processor->process($params->reveal());

    $this->assertSame([], $output['messages']);
    $this->assertSame(0, $output['count']);
    $this->assertSame('session', $output['scope']);
    $this->assertSame('', $output['resolved_scope_id']);
  }

  /**
   * The same refusal for an anonymous (uid 0) owner.
   *
   * Covers spec-registry: MEM-7 (refusal is honoured by every consumer).
   */
  public function testProcessRefusesUserScopeForAnonymousUid(): void {
    $this->processor->setExecutionContext($this->makeContext(metadata: ['user_id' => 0]));

    $params = $this->stubParams('user', 'chat_history', 'user', 'Hello');
    $this->memoryManager->get(Argument::cetera())->shouldNotBeCalled();
    $this->memoryManager->set(Argument::cetera())->shouldNotBeCalled();
    $this->logger->warning(Argument::type('string'), Argument::type('array'))->shouldBeCalledOnce();

    $output = $this->processor->process($params->reveal());

    $this->assertSame([], $output['messages']);
    $this->assertSame(0, $output['count']);
  }

  /**
   * A real uid keeps the buffer per-user rather than refusing.
   *
   * Covers spec-registry: MEM-6 (user scope refuses without a uid).
   */
  public function testProcessUsesUserScopeWithRealUid(): void {
    $this->processor->setExecutionContext($this->makeContext(metadata: ['user_id' => '7']));

    $params = $this->stubParams('user', 'chat_history', 'user', 'Hello');
    $this->memoryManager->get('user', '7', 'chat_history', [], 'static')->willReturn([]);
    $this->memoryManager->set('user', '7', 'chat_history', Argument::any(), NULL, 'static')->shouldBeCalled();
    $this->logger->warning(Argument::cetera())->shouldNotBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertSame('7', $output['resolved_scope_id']);
    $this->assertSame(1, $output['count']);
  }

  /**
   * The messages output lifts tool_calls/tool_call_id to the top level.
   *
   * The port declares the `messages` lane, whose rows carry both keys at the
   * top level — `ReasonMessage::fromArray()` reads nowhere else. Emitting only
   * the stored nesting meant a buffer wired straight into `reason` handed it
   * calls it could not see and results it could not pair, with no warning.
   */
  public function testMessagesOutputIsLaneShaped(): void {
    $toolCalls = [['id' => 'call_1', 'name' => 'search', 'arguments' => ['q' => 'cats']]];
    $params = $this->stubMessageParams([
      'role' => 'tool',
      'content' => 'Found 3 cats',
      'tool_call_id' => 'call_1',
    ]);
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn([
      ['role' => 'user', 'content' => 'cats?', 'metadata' => [], 'timestamp' => 1],
      ['role' => 'assistant', 'content' => '', 'metadata' => ['tool_calls' => $toolCalls], 'timestamp' => 2],
    ]);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::any(), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());
    $messages = $this->assertArrayPathList($output, 'messages');

    $this->assertCount(3, $messages);
    // The assistant turn declares its calls where the lane says they live.
    $this->assertSame($toolCalls, $messages[1]['tool_calls']);
    // The tool result answers an id the consumer can actually read.
    $this->assertSame('call_1', $messages[2]['tool_call_id']);
    // Additive: the nested spelling and the timestamp travel unchanged, so a
    // consumer reading either keeps working.
    $this->assertSame($toolCalls, $this->assertArrayPath($messages[1], 'metadata.tool_calls'));
    $this->assertSame('call_1', $this->assertArrayPath($messages[2], 'metadata.tool_call_id'));
    $this->assertArrayHasKey('timestamp', $messages[2]);
  }

  /**
   * The lift is at the port only — storage keeps the nested spelling.
   *
   * The dedupe guard, the placeholder swap and the healed tail all read
   * `metadata`, and the persisted format is what the memory upgrade path
   * knows. Flattening what is written back would drag both in.
   */
  public function testLaneShapingDoesNotChangeWhatIsStored(): void {
    $params = $this->stubMessageParams([
      'role' => 'tool',
      'content' => 'Found 3 cats',
      'tool_call_id' => 'call_1',
    ]);
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn([]);

    $stored = NULL;
    $this->memoryManager
      ->set('session', 'sess-1', 'chat_history', Argument::any(), NULL, 'static')
      ->will(function (array $args) use (&$stored): void {
        $stored = $args[3];
      })
      ->shouldBeCalled();

    $this->processor->process($params->reveal());

    $this->assertIsArray($stored);
    $first = $stored[0];
    $this->assertIsArray($first);
    $this->assertArrayNotHasKey('tool_call_id', $first);
    $this->assertSame('call_1', $this->assertArrayPath($first, 'metadata.tool_call_id'));
  }

  /**
   * Each key surfaces only on the role the lane permits it on.
   *
   * A `tool_call_id` on a user turn would reach a provider naming a pairing
   * nothing declared. Gated out of the row, it stays readable under metadata.
   */
  public function testLaneShapingGatesEachKeyByRole(): void {
    $params = $this->stubMessageParams([
      'role' => 'user',
      'content' => 'and dogs?',
    ]);
    $this->memoryManager->get('session', 'sess-1', 'chat_history', [], 'static')->willReturn([
      [
        'role' => 'user',
        'content' => 'cats?',
        'metadata' => ['tool_call_id' => 'call_1', 'tool_calls' => [['id' => 'call_1']]],
        'timestamp' => 1,
      ],
    ]);
    $this->memoryManager->set('session', 'sess-1', 'chat_history', Argument::any(), NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());
    $messages = $this->assertArrayPathList($output, 'messages');

    $this->assertArrayNotHasKey('tool_call_id', $messages[0]);
    $this->assertArrayNotHasKey('tool_calls', $messages[0]);
    $this->assertSame('call_1', $this->assertArrayPath($messages[0], 'metadata.tool_call_id'));
  }

}
