<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Entity\FlowDropSession;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Service\SessionTranscriptBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Pins how the session page loads one page of turns from storage.
 *
 * The grouping itself is unit-tested (SessionTranscriptBuilderTest); this
 * covers what page() adds: the turn pager (newest page first, never splitting
 * a turn), runs limited to this session, and tool calls from the run's jobs.
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[RunTestsInSeparateProcesses]
#[CoversClass(SessionTranscriptBuilder::class)]
class SessionTranscriptBuilderPageTest extends WorkflowExecutionTestBase {

  /**
   * The builder under test.
   */
  protected SessionTranscriptBuilder $builder;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $builder = $this->container->get('flowdrop_session.transcript_builder');
    $this->assertInstanceOf(SessionTranscriptBuilder::class, $builder);
    $this->builder = $builder;
  }

  /**
   * Twenty-five turns over two pages: 6–25 first, then 1–5 with the notice.
   */
  public function testPagerByTurnNewestFirst(): void {
    $session = $this->createSession();
    $this->message($session, 'system', 'Session created');
    for ($turn = 1; $turn <= 25; $turn++) {
      $this->message($session, 'user', "question $turn");
      $this->message($session, 'log', "step $turn");
      $this->message($session, 'assistant', "answer $turn");
    }

    $newest = $this->builder->page($session, 0, 20);
    $this->assertSame(25, $newest['total_turns']);
    $this->assertSame(2, $newest['pages']);
    $this->assertSame(range(6, 25), array_column($newest['turns'], 'number'));
    $this->assertSame('question 6', $newest['turns'][0]['user']['content'] ?? NULL);
    $this->assertSame(['answer 25'], array_column(end($newest['turns'])['replies'], 'content'), 'The newest turn keeps its reply.');
    foreach ($newest['turns'] as $turn) {
      $this->assertCount(1, $turn['logs'], 'No turn is split across the page edge.');
      $this->assertCount(1, $turn['replies']);
    }

    $oldest = $this->builder->page($session, 1, 20);
    $this->assertSame(['before', 'turn', 'turn', 'turn', 'turn', 'turn'], array_column($oldest['turns'], 'kind'));
    $this->assertSame([NULL, 1, 2, 3, 4, 5], array_column($oldest['turns'], 'number'));
    $this->assertSame(['answer 5'], array_column($oldest['turns'][5]['replies'], 'content'), 'Turn 5 ends where turn 6 starts.');

    $clamped = $this->builder->page($session, 9, 20);
    $this->assertSame(1, $clamped['page'], 'A page past the end shows the last page.');
  }

  /**
   * A queued trigger with sequence 0 still starts the only turn.
   */
  public function testZeroSequenceTrigger(): void {
    $session = $this->createSession();
    $user = $this->message($session, 'user', 'Execute workflow (queued)', '', [], 'failed', 0);
    $this->message($session, 'system', 'Execution failed', '', [
      'level' => 'error',
      'error_type' => 'InvalidArgumentException',
      'user_message_id' => (string) $user->id(),
    ]);

    $page = $this->builder->page($session);

    $this->assertCount(1, $page['turns']);
    $this->assertTrue($page['turns'][0]['failed']);
    $this->assertSame([], $page['turns'][0]['runs']);
    $this->assertSame(['InvalidArgumentException'], array_map(static fn (array $m): mixed => $m['metadata']['error_type'] ?? NULL, $page['turns'][0]['errors']));
  }

  /**
   * Runs come from this session only; tool calls from the run's jobs.
   */
  public function testRunsAndToolCalls(): void {
    $session = $this->createSession();
    $other = $this->createSession();
    $run = $this->createRun($session, [
      [
        'label' => 'Reason',
        'metadata' => ['node_id' => 'reason.1', 'execution_time_us' => 1420000],
      ],
      [
        'label' => 'HTTP Request - GET',
        'metadata' => [
          'node_id' => 'http_request.1',
          'tool_invocation' => TRUE,
          'invoked_by' => 'tool_invoke.1',
          'execution_time_us' => 353636,
        ],
      ],
      [
        'label' => 'HTML to Markdown',
        'metadata' => ['node_id' => 'html_to_markdown.1', 'tool_invocation' => TRUE, 'execution_time_us' => '39064'],
      ],
    ]);
    $foreign = $this->createRun($other, []);

    $this->message($session, 'user', 'Fetch it', (string) $run->id());
    $this->message($session, 'log', 'completed in 1.42s', (string) $run->id());
    // A message naming a run of another session links nothing.
    $this->message($session, 'log', 'stray', (string) $foreign->id());
    $this->message($session, 'assistant', 'Done', (string) $run->id());

    $page = $this->builder->page($session);

    $this->assertSame([(int) $run->id()], array_column($page['turns'][0]['runs'], 'id'));
    $this->assertSame([(int) $run->id()], array_keys($page['runs']));
    $tools = $page['turns'][0]['runs'][0]['tools'];
    $this->assertSame(['HTTP Request - GET', 'HTML to Markdown'], array_column($tools, 'label'));
    $this->assertSame([353636, 39064], array_column($tools, 'duration_us'));
    $this->assertCount(4, $page['messages']);
  }

  /**
   * A huge turn is capped to the newest messages and marked partial.
   *
   * Session 313 on the dev site has one user message and 21,466 others.
   */
  public function testMessageCap(): void {
    $session = $this->createSession();
    $this->message($session, 'system', 'Session created');
    $this->message($session, 'user', 'question');
    for ($i = 1; $i <= 30; $i++) {
      $this->message($session, 'log', "step $i");
    }

    $page = $this->builder->page($session, 0, 20, 10);

    $this->assertSame(21, $page['omitted'], 'The notice and 20 older steps are left out.');
    $this->assertSame(['turn'], array_column($page['turns'], 'kind'), 'The user message is always kept.');
    $this->assertSame('question', $page['turns'][0]['user']['content'] ?? NULL);
    $this->assertTrue($page['turns'][0]['partial']);
    $this->assertSame(array_map(static fn (int $i): string => "step $i", range(21, 30)), array_column($page['turns'][0]['logs'], 'content'));

    $full = $this->builder->page($session);
    $this->assertSame(0, $full['omitted']);
    $this->assertSame([FALSE, FALSE], array_column($full['turns'], 'partial'));
  }

  /**
   * An empty session has one empty page.
   */
  public function testEmptySession(): void {
    $page = $this->builder->page($this->createSession());
    $this->assertSame([], $page['turns']);
    $this->assertSame(0, $page['total_turns']);
    $this->assertSame(1, $page['pages']);
  }

  /**
   * Creates and saves a session.
   */
  private function createSession(): FlowDropSessionInterface {
    $session = FlowDropSession::create([
      'name' => 'Transcript test',
      'status' => SessionStatus::Completed->value,
      'uid' => 0,
      'metadata' => '{}',
    ]);
    $session->save();
    return $session;
  }

  /**
   * Creates a message the way createMessage() does: sequence = ID.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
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
   *   An explicit sequence number, or NULL for the message ID.
   */
  private function message(FlowDropSessionInterface $session, string $role, string $content, string $execution = '', array $metadata = [], string $status = 'completed', ?int $sequence = NULL): FlowDropSessionMessageInterface {
    $message = $this->container->get('entity_type.manager')->getStorage('flowdrop_session_message')->create([
      'session_id' => ['target_id' => $session->id()],
      'role' => $role,
      'content' => $content,
      'status' => $status,
      'execution_id' => $execution === '' ? NULL : $execution,
    ]);
    $this->assertInstanceOf(FlowDropSessionMessageInterface::class, $message);
    $message->setMessageMetadata($metadata);
    $message->save();
    $message->setSequenceNumber($sequence ?? (int) $message->id());
    $message->save();
    return $message;
  }

  /**
   * Creates a run of a session with jobs.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   * @param list<array{label: string, metadata: array<string, mixed>}> $jobs
   *   The jobs.
   */
  private function createRun(FlowDropSessionInterface $session, array $jobs): FlowDropPipelineInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline');
    $run = $storage->create([
      'label' => 'Run',
      'bundle' => 'default',
      'status' => 'completed',
      'session_id' => $session->id(),
    ]);
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $run);
    $run->save();
    foreach ($jobs as $values) {
      $job = $this->container->get('entity_type.manager')->getStorage('flowdrop_job')->create([
        'bundle' => 'default',
        'label' => $values['label'],
        'node_type_id' => 'text_output',
        'status' => 'completed',
        'metadata' => Json::encode($values['metadata']),
        'pipeline_id' => $run->id(),
      ]);
      $this->assertInstanceOf(FlowDropJobInterface::class, $job);
      $job->save();
    }
    return $run;
  }

}
