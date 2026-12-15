<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\flowdrop_session\Traits\DeclaresChatTurnPortsTrait;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Constants\Origin;
use Drupal\flowdrop_session\DTO\TurnOptions;
use Drupal\flowdrop_session\DTO\TurnResult;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Exception\TurnMessageRefusedException;
use Drupal\flowdrop_session\Room\MessageDraft;
use Drupal\flowdrop_session\Room\MessageQuery;
use Drupal\flowdrop_session\Room\RoomReaderInterface;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use Drupal\flowdrop_session\Room\RoomSpec;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\AbstractLogger;

/**
 * A turn is a call against the workflow interface (#3592465, D22).
 *
 * The Playground is NOT installed: everything here is flowdrop_session's own
 * behaviour. A workflow that declares chat turn ports gets its message,
 * history and ids through the fillers and its replies from its `reply`
 * outputs; nothing reads a node id or type. A form-only workflow refuses a
 * message and runs on inputs. A workflow that declares no turn port keeps
 * today's guess, with a warning, until 3.0.
 *
 * spec-registry: TURN-3
 * spec-registry: TURN-7
 * spec-registry: TURN-9
 * spec-registry: TURN-10
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[RunTestsInSeparateProcesses]
final class InterfaceTurnTest extends WorkflowExecutionTestBase {

  use DeclaresChatTurnPortsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_session_test'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->assertFalse($this->container->get('module_handler')->moduleExists('flowdrop_playground'));
  }

  /**
   * A chat workflow turns through its interface `turn`, Playground-free.
   *
   * The fixture declares the (deprecated) `turn` annotations. The turn fills
   * `message` and `history` (the conversation, not the engine's or a
   * console's rows), writes one reply
   * per `reply` port, and returns every declared output.
   */
  public function testChatWorkflowTurnsThroughItsInterface(): void {
    $this->createStateGraphWorkflow('proof_chat', [
      $this->node('chat_input.1', 'chat_input', [], ['name' => 'Chat Input', 'category' => 'input']),
      $this->repeatNode('history_sink', 'x', 1),
      $this->node('chat_output.1', 'chat_output', [], ['name' => 'Chat Output', 'category' => 'output']),
    ], [
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
      $this->edge('chat_input.1', 'history', 'history_sink', 'value'),
    ]);
    $workflow = $this->reloadWorkflow('proof_chat')
      ->setInputPorts([
        ['name' => 'message', 'node_id' => 'chat_input.1', 'port' => 'message', 'turn' => 'message'],
        [
          'name' => 'history',
          'node_id' => 'chat_input.1',
          'port' => 'history',
          'turn' => 'history',
          'meta' => ['limit' => 10],
        ],
      ])
      ->setOutputPorts([
        ['name' => 'reply', 'node_id' => 'chat_output.1', 'port' => 'message', 'turn' => 'reply'],
      ]);
    $workflow->save();

    $session = $this->createSession($workflow);
    $writer = $this->container->get(RoomWriterInterface::class);
    $writer->post($session, MessageDraft::user('Earlier'));
    $writer->post($session, MessageDraft::assistant('Earlier reply'));
    // Not the conversation: a console report and an engine trigger row.
    $writer->post($session, MessageDraft::assistant('Console report')->from(Origin::Playground));
    $writer->post($session, MessageDraft::user('Execute workflow')->from(Origin::Engine));

    $result = $this->executeTurn($session, 'Hello');

    $this->assertSame(TurnResult::STATUS_COMPLETED, $result->status);
    $input = $this->nodeInput($result, 'chat_input.1');
    $this->assertSame('Hello', $input['message'] ?? NULL);
    $this->assertSame(
      [[MessageRole::USER, 'Earlier'], [MessageRole::ASSISTANT, 'Earlier reply'], [MessageRole::USER, 'Hello']],
      array_map(static fn (array $item): array => [$item['role'], $item['content']], $this->history($input)),
    );
    $this->assertArrayNotHasKey('sessionId', $input, 'Undeclared turn ports are not filled.');

    $replies = $this->rowsOf($session, $result->pipelineId);
    $this->assertCount(1, $replies);
    $this->assertSame('Hello', $replies[0]->getContent());
    $this->assertSame(Origin::Workflow, $replies[0]->getOrigin());
    $this->assertSame('reply', $replies[0]->getMessageMetadata()['output'] ?? NULL);
    $this->assertSame('proof_chat', $replies[0]->getMessageMetadata()['workflow_id'] ?? NULL);
    $this->assertSame((int) $result->userMessageId, $replies[0]->getParentMessageId());
    $this->assertSame('Hello', $result->finalAssistantMessage);
    $this->assertSame(['reply' => 'Hello'], $result->outputs, 'TurnResult carries every declared output (D25).');

    foreach ($this->transcript($session) as $row) {
      $this->assertNotSame(MessageRole::SYSTEM, $row->getRole(), 'No reporting row without the Playground.');
    }
    $this->assertArrayNotHasKey('message_history', $this->reloadSession($session)->getMetadata(), 'No history cache.');
  }

  /**
   * The history's `meta.limit` is counted after the conversation filter.
   */
  public function testHistoryLimitIsCountedAfterTheFilter(): void {
    $workflow = $this->chatWorkflow('limit_chat');
    $workflow->setInputPorts([
      ['name' => 'message', 'node_id' => 'chat_input.1', 'port' => 'message', 'turn' => 'message'],
      [
        'name' => 'history',
        'node_id' => 'chat_input.1',
        'port' => 'history',
        'turn' => 'history',
        'meta' => ['limit' => 2],
      ],
      ['name' => 'session', 'node_id' => 'chat_input.1', 'port' => 'sessionId', 'turn' => 'session_id'],
      ['name' => 'message_ref', 'node_id' => 'chat_input.1', 'port' => 'messageId', 'turn' => 'message_id'],
    ])->setOutputPorts([
      ['name' => 'answer', 'node_id' => 'chat_output.1', 'port' => 'message', 'turn' => 'reply'],
    ])->save();
    $session = $this->createSession($workflow);
    $writer = $this->container->get(RoomWriterInterface::class);
    $writer->post($session, MessageDraft::user('A'));
    $writer->post($session, MessageDraft::assistant('B'));
    $writer->post($session, MessageDraft::system('noise'));
    $writer->post($session, MessageDraft::system('more noise'));

    $result = $this->executeTurn($session, 'C');

    $input = $this->nodeInput($result, 'chat_input.1');
    $this->assertSame(['B', 'C'], array_column($this->history($input), 'content'), 'Two rows of the conversation, not two rows of the room.');
    $this->assertSame((int) $session->id(), $input['sessionId']);
    $this->assertSame((int) $result->userMessageId, $input['messageId']);
  }

  /**
   * A form-only workflow refuses a message and runs on its inputs (D4).
   */
  public function testFormOnlyWorkflowRefusesContentAndRunsOnInputs(): void {
    $workflow = $this->createStateGraphWorkflow('form_only', [
      $this->node('text_input.1', 'text_input', [], ['name' => 'Text Input']),
      $this->node('chat_output.1', 'chat_output', [], ['name' => 'Chat Output']),
    ], [
      $this->edge('text_input.1', 'text', 'chat_output.1', 'message'),
    ]);
    $workflow->setInputPorts([['name' => 'topic', 'node_id' => 'text_input.1', 'port' => 'data']])
      ->setOutputPorts([['name' => 'reply', 'node_id' => 'chat_output.1', 'port' => 'message', 'turn' => 'reply']])
      ->save();
    $session = $this->createSession($workflow);

    try {
      $this->executeTurn($session, 'A message', ['topic' => 'x']);
      $this->fail('A message to a form-only workflow is refused.');
    }
    catch (TurnMessageRefusedException $e) {
      $this->assertStringContainsString('choose the input the chat message fills', $e->getMessage());
    }
    $this->assertSame([], $this->transcript($session), 'Nothing is posted for a refused turn.');

    $result = $this->executeTurn($session, '', ['topic' => 'From the form']);
    $this->assertSame(TurnResult::STATUS_COMPLETED, $result->status);
    $this->assertSame(['text_input.1' => ['data' => 'From the form']], $this->loadPipeline((string) $result->pipelineId)->getInputData(), 'text_input.1 gets its input only, nothing else is guessed into it.');
    $this->assertSame('From the form', $result->finalAssistantMessage);
  }

  /**
   * A stored turn value the vocabulary does not know is ignored.
   */
  public function testUnknownTurnValueIsIgnored(): void {
    $workflow = $this->chatWorkflow('odd_turn');
    $workflow->setInputPorts([
      ['name' => 'message', 'node_id' => 'chat_input.1', 'port' => 'message', 'turn' => 'message'],
      ['name' => 'odd', 'node_id' => 'chat_input.1', 'port' => 'history', 'turn' => 'not_a_turn'],
    ])->setOutputPorts([
      ['name' => 'reply', 'node_id' => 'chat_output.1', 'port' => 'message', 'turn' => 'reply'],
    ]);
    // The validator refuses the value at save (R15); a stored one can still
    // arrive from an import or an older site, so bypass it.
    $workflow->setSyncing(TRUE)->save();
    $session = $this->createSession($this->reloadWorkflow('odd_turn'));

    $result = $this->executeTurn($session, 'Hi');

    $this->assertSame(['message' => 'Hi'], $this->nodeInput($result, 'chat_input.1'));
    $this->assertSame('Hi', $result->finalAssistantMessage);
  }

  /**
   * An undeclared workflow has no chat: a message is refused (Q12).
   *
   * Nothing is guessed from the `chat_input` / `chat_output` nodes any more.
   * The refusal comes before anything is persisted, and no deprecation
   * notice is logged (there is nothing to deprecate).
   */
  public function testUndeclaredWorkflowRefusesMessage(): void {
    $logs = $this->recordLogs();
    $session = $this->createSession($this->chatWorkflow('legacy_chat'));

    try {
      $this->executeTurn($session, 'One');
      $this->fail('A message to a workflow nobody set a chat up for is refused.');
    }
    catch (TurnMessageRefusedException $e) {
      $this->assertStringContainsString('choose the input the chat message fills', $e->getMessage());
    }
    $this->assertSame([], $this->transcript($session), 'Nothing is posted for a refused turn.');
    $this->assertSame([], array_filter(
      $logs->getArrayCopy(),
      static fn (array $record): bool => str_contains($record['message'], '`turn`'),
    ));
  }

  /**
   * An undeclared workflow still runs on its inputs and writes no replies.
   *
   * Neither the message ports of a chat node nor its output are guessed:
   * the run gets only the declared input, and no assistant row is written.
   */
  public function testUndeclaredWorkflowRunsOnInputsAndWritesNoAssistantRows(): void {
    $workflow = $this->createStateGraphWorkflow('legacy_text', [
      $this->node('text_input.1', 'text_input', [], ['name' => 'Text Input']),
      $this->node('chat_output.1', 'chat_output', [], ['name' => 'Chat Output']),
    ], [
      $this->edge('text_input.1', 'text', 'chat_output.1', 'message'),
    ]);
    $workflow->setInputPorts([['name' => 'topic', 'node_id' => 'text_input.1', 'port' => 'data']])->save();
    $session = $this->createSession($workflow);

    $result = $this->executeTurn($session, '', ['topic' => 'From the form']);

    $this->assertSame(TurnResult::STATUS_COMPLETED, $result->status);
    $this->assertSame(['text_input.1' => ['data' => 'From the form']], $this->loadPipeline((string) $result->pipelineId)->getInputData());
    $this->assertSame([], $this->rowsOf($session, $result->pipelineId), 'No chat output is guessed into a reply.');
    $this->assertNull($result->finalAssistantMessage);
    $this->assertSame([], $result->outputs);
  }

  /**
   * The interface `turn` is deprecated: one notice per workflow and request.
   */
  public function testDeclaredInterfaceTurnLogsOneDeprecationNotice(): void {
    $logs = $this->recordLogs();
    $workflow = $this->declareChatTurn($this->chatWorkflow('noticed_chat'));
    $session = $this->createSession($workflow);

    $this->executeTurn($session, 'One');
    $this->executeTurn($session, 'Two');

    $notices = array_filter(
      $logs->getArrayCopy(),
      static fn (array $record): bool => str_contains($record['message'], 'binds its chat through `turn`'),
    );
    $this->assertNotSame([], $notices, 'The deprecation is logged.');
    foreach ($notices as $notice) {
      $this->assertSame('noticed_chat', $notice['context']['@workflow'] ?? NULL);
    }
  }

  /**
   * The initial data a turn's pipeline gave one node.
   *
   * @return array<string, mixed>
   *   The node's ports.
   */
  private function nodeInput(TurnResult $result, string $nodeId): array {
    $input = $this->loadPipeline((string) $result->pipelineId)->getInputData()[$nodeId] ?? NULL;
    $this->assertIsArray($input);
    $ports = [];
    foreach ($input as $port => $value) {
      $ports[(string) $port] = $value;
    }
    return $ports;
  }

  /**
   * The history a node received.
   *
   * @param array<string, mixed> $input
   *   The node's ports.
   *
   * @return list<array{role: string, content: string}>
   *   The history items.
   */
  private function history(array $input): array {
    $items = [];
    foreach (is_array($input['history'] ?? NULL) ? $input['history'] : [] as $item) {
      $this->assertIsArray($item);
      $this->assertIsString($item['role'] ?? NULL);
      $this->assertIsString($item['content'] ?? NULL);
      $items[] = ['role' => $item['role'], 'content' => $item['content']];
    }
    $this->assertNotSame([], $items, 'The node received a history.');
    return $items;
  }

  /**
   * A chat-shaped workflow: chat input → chat output, no interface.
   */
  private function chatWorkflow(string $id): WorkflowDefinitionInterface {
    return $this->createStateGraphWorkflow($id, [
      $this->node('chat_input.1', 'chat_input', [], ['name' => 'Chat Input', 'category' => 'input']),
      $this->node('chat_output.1', 'chat_output', [], ['name' => 'Chat Output', 'category' => 'output']),
    ], [
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
    ]);
  }

  /**
   * Runs a waited turn.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   * @param string $content
   *   The message.
   * @param array<string, mixed> $inputs
   *   Named inputs.
   */
  private function executeTurn(FlowDropSessionInterface $session, string $content, array $inputs = []): TurnResult {
    return $this->container->get('flowdrop_session.turn_service')
      ->executeTurn((string) $session->id(), $content, new TurnOptions(wait: TRUE, inputs: $inputs));
  }

  /**
   * Creates a session bound to the workflow.
   */
  private function createSession(WorkflowDefinitionInterface $workflow): FlowDropSessionInterface {
    return $this->container->get(RoomRepositoryInterface::class)->create(RoomSpec::forWorkflow($workflow));
  }

  /**
   * Loads a workflow fresh from storage.
   */
  private function reloadWorkflow(string $id): WorkflowDefinitionInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow');
    $storage->resetCache([$id]);
    $workflow = $storage->load($id);
    $this->assertInstanceOf(WorkflowDefinitionInterface::class, $workflow);
    return $workflow;
  }

  /**
   * Loads a session fresh from storage.
   */
  private function reloadSession(FlowDropSessionInterface $session): FlowDropSessionInterface {
    $fresh = $this->container->get('entity_type.manager')->getStorage('flowdrop_session')->loadUnchanged((string) $session->id());
    $this->assertInstanceOf(FlowDropSessionInterface::class, $fresh);
    return $fresh;
  }

  /**
   * The room, oldest first.
   *
   * @return list<\Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface>
   *   The rows.
   */
  private function transcript(FlowDropSessionInterface $session): array {
    return $this->container->get(RoomReaderInterface::class)->read($session, MessageQuery::earliest(MessageQuery::MAX_LIMIT));
  }

  /**
   * The assistant rows a run wrote, oldest first.
   *
   * @return list<\Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface>
   *   The rows.
   */
  private function rowsOf(FlowDropSessionInterface $session, ?string $pipelineId): array {
    $this->assertNotNull($pipelineId);
    return $this->container->get(RoomReaderInterface::class)->read(
      $session,
      MessageQuery::earliest(MessageQuery::MAX_LIMIT)->roles(MessageRole::ASSISTANT)->execution($pipelineId),
    );
  }

  /**
   * Records every log record emitted through `logger.factory` channels.
   *
   * @return \ArrayObject<int, array{level: mixed, message: string, context: array<mixed>}>
   *   Live sink of the records.
   */
  private function recordLogs(): \ArrayObject {
    /** @var \ArrayObject<int, array{level: mixed, message: string, context: array<mixed>}> $records */
    $records = new \ArrayObject();
    $this->container->get('logger.factory')->addLogger(new class($records) extends AbstractLogger {

      /**
       * Constructs the recorder.
       *
       * @param \ArrayObject<int, array{level: mixed, message: string, context: array<mixed>}> $records
       *   The sink.
       */
      public function __construct(private readonly \ArrayObject $records) {
      }

      /**
       * {@inheritdoc}
       */
      public function log(mixed $level, string|\Stringable $message, array $context = []): void {
        $this->records->append(['level' => $level, 'message' => (string) $message, 'context' => $context]);
      }

    });
    return $records;
  }

}
