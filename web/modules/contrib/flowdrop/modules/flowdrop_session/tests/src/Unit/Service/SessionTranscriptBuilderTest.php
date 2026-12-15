<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Unit\Service;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_session\Service\SessionTranscriptBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins how the session page groups a session's messages into turns.
 *
 * Fixtures copy the message shape of two real sessions on the dev site
 * (2026-10-04): 1072, a Playground ReAct turn (run 7262, 25 log lines, two
 * tool calls, one reply), and 1096, a queued execution whose turn failed
 * before a run was created. Their sequence numbers differ in shape: 1072's
 * equal the message IDs, 1096's trigger message has 0.
 *
 * @group flowdrop_session
 *
 * @phpstan-import-type TranscriptMessage from \Drupal\flowdrop_session\Service\SessionTranscriptBuilder
 */
#[Group('flowdrop_session')]
#[CoversClass(SessionTranscriptBuilder::class)]
class SessionTranscriptBuilderTest extends UnitTestCase {

  /**
   * A message array.
   *
   * @param int $id
   *   The message ID.
   * @param string $role
   *   The role.
   * @param string $content
   *   The content.
   * @param string $execution
   *   The execution ID, or ''.
   * @param array<string, mixed> $metadata
   *   The metadata.
   * @param string $status
   *   The status.
   * @param int|null $sequence
   *   The sequence number, or NULL for the ID.
   *
   * @return TranscriptMessage
   *   The message.
   */
  private function msg(int $id, string $role, string $content = '', string $execution = '', array $metadata = [], string $status = 'completed', ?int $sequence = NULL): array {
    return [
      'id' => $id,
      'role' => $role,
      'status' => $status,
      'content' => $content,
      'timestamp' => 1791106089,
      'sequence' => $sequence ?? $id,
      'execution_id' => $execution,
      'node_id' => '',
      'metadata' => $metadata,
    ];
  }

  /**
   * Session 1072's messages: user, started, 25 logs, completed, reply.
   *
   * @return list<TranscriptMessage>
   *   The messages, shuffled to prove the sort.
   */
  private function session1072(): array {
    $inputs = ['inputs' => ['message' => 'Fetch it']];
    $messages = [$this->msg(29547, 'user', 'Execute workflow with input data', '7262', $inputs)];
    $info = ['level' => 'info'];
    $messages[] = $this->msg(29548, 'system', 'started', '7262', $info);
    for ($id = 29549; $id <= 29573; $id++) {
      $messages[] = $this->msg($id, 'log', 'completed in 1ms', '7262', ['nodeLabel' => 'Node', 'level' => 'info']);
    }
    $messages[] = $this->msg(29574, 'system', 'completed in 29s', '7262', ['level' => 'info']);
    $messages[] = $this->msg(29575, 'assistant', "Perfect! I've fetched it.", '7262');
    return array_reverse($messages);
  }

  /**
   * The tool calls of run 7262.
   *
   * @return array<int, list<array{job_id: int, label: string, duration_us: int|null}>>
   *   By run ID.
   */
  private function tools7262(): array {
    return [
      7262 => [
        ['job_id' => 35519, 'label' => 'HTTP Request - GET', 'duration_us' => 353636],
        ['job_id' => 35526, 'label' => 'HTML to Markdown', 'duration_us' => 39064],
      ],
    ];
  }

  /**
   * Session 1072: one turn, one run with two tools, 25 logs, one reply.
   */
  public function testPlaygroundTurn(): void {
    $turns = SessionTranscriptBuilder::turns($this->session1072(), [7262], $this->tools7262());

    $this->assertCount(1, $turns);
    $turn = $turns[0];
    $this->assertSame('turn', $turn['kind']);
    $this->assertSame(1, $turn['number']);
    $this->assertSame(29547, $turn['user']['id'] ?? NULL);
    $this->assertSame(1791106089, $turn['time']);
    $this->assertFalse($turn['failed']);
    $this->assertSame([7262], array_column($turn['runs'], 'id'));
    $this->assertSame([35519, 35526], array_column($turn['runs'][0]['tools'], 'job_id'));
    $this->assertCount(25, $turn['logs']);
    $this->assertSame(range(29549, 29573), array_column($turn['logs'], 'id'), 'Logs keep sequence order.');
    $this->assertSame(['started', 'completed in 29s'], array_column($turn['notices'], 'content'));
    $this->assertSame([], $turn['errors']);
    $this->assertSame([29575], array_column($turn['replies'], 'id'));
  }

  /**
   * Session 1096: a failed turn with no run; its error joins by user message.
   */
  public function testQueuedFailedTurnWithoutRun(): void {
    $messages = [
      $this->msg(29623, 'system', 'Execution failed', '', [
        'level' => 'error',
        'error_type' => 'RuntimeException',
        'user_message_id' => '29622',
      ]),
      $this->msg(29622, 'user', 'Execute workflow (queued)', '', [
        'inputs' => ['id' => 1],
        'triggered_by' => 'workflow_executor_queue',
      ], 'failed', 0),
    ];

    $turns = SessionTranscriptBuilder::turns($messages, [], []);

    $this->assertCount(1, $turns);
    $this->assertTrue($turns[0]['failed']);
    $this->assertSame([], $turns[0]['runs']);
    $this->assertSame([29623], array_column($turns[0]['errors'], 'id'));
    $this->assertSame([], $turns[0]['notices']);
  }

  /**
   * An error naming an earlier user message joins that turn, not the latest.
   */
  public function testErrorJoinsTheTurnItNames(): void {
    $messages = [
      $this->msg(1, 'user', 'first', '', [], 'failed', 0),
      $this->msg(2, 'user', 'second'),
      $this->msg(3, 'assistant', 'reply to second'),
      $this->msg(4, 'system', 'Execution failed', '', ['level' => 'error', 'user_message_id' => 1]),
    ];

    $turns = SessionTranscriptBuilder::turns($messages, [], []);

    $this->assertSame([1, 2], array_column($turns, 'number'));
    $this->assertSame([4], array_column($turns[0]['errors'], 'id'));
    $this->assertTrue($turns[0]['failed']);
    $this->assertSame([], $turns[1]['errors']);
    $this->assertFalse($turns[1]['failed']);
    $this->assertSame([3], array_column($turns[1]['replies'], 'id'));
  }

  /**
   * Two turns, each with its own run, numbered from the page's first number.
   */
  public function testTwoTurns(): void {
    $messages = [
      $this->msg(10, 'user', 'one', '100'),
      $this->msg(11, 'assistant', 'a', '100'),
      $this->msg(12, 'user', 'two', '101'),
      $this->msg(13, 'log', 'completed in 2ms', '101'),
      $this->msg(14, 'assistant', 'b', '101'),
    ];

    $turns = SessionTranscriptBuilder::turns($messages, [100, 101], [], 21);

    $this->assertSame([21, 22], array_column($turns, 'number'));
    $this->assertSame([100], array_column($turns[0]['runs'], 'id'));
    $this->assertSame([101], array_column($turns[1]['runs'], 'id'));
    $this->assertSame([], $turns[1]['runs'][0]['tools']);
    $this->assertSame([13], array_column($turns[1]['logs'], 'id'));
  }

  /**
   * Messages before the first user message form a leading group.
   */
  public function testBeforeTheFirstTurn(): void {
    $turns = SessionTranscriptBuilder::turns([
      $this->msg(5, 'user', 'hi'),
      $this->msg(4, 'system', 'Session created'),
    ], [], []);

    $this->assertSame(['before', 'turn'], array_column($turns, 'kind'));
    $this->assertNull($turns[0]['number']);
    $this->assertSame(1, $turns[1]['number']);
    $this->assertSame([4], array_column($turns[0]['notices'], 'id'));
  }

  /**
   * A run of another session is never shown.
   */
  public function testRunFromAnotherSessionIsIgnored(): void {
    $turns = SessionTranscriptBuilder::turns($this->session1072(), [], $this->tools7262());

    $this->assertSame([], $turns[0]['runs']);
    $this->assertCount(25, $turns[0]['logs'], 'The messages still show.');
  }

  /**
   * A row with an unknown role is shown as a notice, never dropped.
   *
   * `tool` is one of them: the role was declared and never written, and was
   * removed, so a stray `tool` row is drawn like any other unknown role.
   */
  public function testUnknownRoleIsDrawnAsNotice(): void {
    $turns = SessionTranscriptBuilder::turns([
      $this->msg(1, 'user', 'hi'),
      $this->msg(2, 'tool', '{"result":1}'),
      $this->msg(3, 'mystery', 'unknown role'),
    ], [], []);

    $this->assertSame([], $turns[0]['logs']);
    $this->assertSame([2, 3], array_column($turns[0]['notices'], 'id'));
  }

  /**
   * Order is by sequence number, then ID: a 0 sequence sorts first.
   */
  public function testOrderBySequenceThenId(): void {
    $turns = SessionTranscriptBuilder::turns([
      $this->msg(30, 'assistant', 'late', '', [], 'completed', 30),
      $this->msg(20, 'log', 'tie b', '', [], 'completed', 5),
      $this->msg(10, 'log', 'tie a', '', [], 'completed', 5),
      $this->msg(40, 'user', 'trigger', '', [], 'completed', 0),
    ], [], []);

    $this->assertCount(1, $turns);
    $this->assertSame(40, $turns[0]['user']['id'] ?? NULL);
    $this->assertSame([10, 20], array_column($turns[0]['logs'], 'id'));
  }

}
