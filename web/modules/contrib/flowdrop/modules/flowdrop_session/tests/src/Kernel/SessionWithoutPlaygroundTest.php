<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Constants\MessageStatus;
use Drupal\flowdrop_session\Constants\Origin;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\DTO\TurnOptions;
use Drupal\flowdrop_session\DTO\TurnResult;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Event\SessionResetEvent;
use Drupal\flowdrop_session\Event\SessionStoppedEvent;
use Drupal\flowdrop_session\Event\SessionTurnCompletedEvent;
use Drupal\flowdrop_session\Event\SessionTurnFailedEvent;
use Drupal\flowdrop_session\Event\SessionTurnResultsEvent;
use Drupal\flowdrop_session\Room\MessageDraft;
use Drupal\flowdrop_session\Room\MessageQuery;
use Drupal\flowdrop_session\Room\RoomReaderInterface;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use Drupal\flowdrop_session\Room\RoomSpec;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\flowdrop_session\Service\SessionRunControlInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\Tests\flowdrop_session\Traits\DeclaresChatTurnPortsTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * The session works without the Playground and writes no reporting rows.
 *
 * The Playground is optional (#3592465, §2.9 of the plan). Its observers
 * post the reporting rows (started, job logs, run outcome, no output,
 * stop/reset/timeout notices) and, since #3592467, the failure rows
 * ("Execution failed", cron's recovery notice); flowdrop_session only
 * changes state and announces what happened. With the Playground not
 * installed a room holds what people and the workflow wrote — a failed
 * turn included — and the announcements still go out:
 * SessionTurnResultsEvent on every stop (resumes and failures included),
 * SessionStoppedEvent, SessionResetEvent and SessionTurnFailedEvent.
 *
 * Covers spec-registry: TURN-11 (no failure row without the Playground).
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[RunTestsInSeparateProcesses]
final class SessionWithoutPlaygroundTest extends WorkflowExecutionTestBase {

  use DeclaresChatTurnPortsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_session_test'];

  /**
   * The session events seen, in order.
   *
   * @var list<\Symfony\Contracts\EventDispatcher\Event>
   */
  private array $events = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->assertFalse($this->container->get('module_handler')->moduleExists('flowdrop_playground'));
    $dispatcher = $this->container->get('event_dispatcher');
    foreach ([
      SessionTurnResultsEvent::NAME,
      SessionStoppedEvent::NAME,
      SessionResetEvent::NAME,
      SessionTurnFailedEvent::NAME,
    ] as $name) {
      $dispatcher->addListener($name, function (Event $event): void {
        $this->events[] = $event;
      });
    }
  }

  /**
   * A completed turn: the reply, nothing else; results with the outputs.
   */
  public function testCompletedTurnWritesOnlyTheConversation(): void {
    $workflow = $this->createChatWorkflow('np_chat');
    $workflow->setOutputPorts([
      ['name' => 'answer', 'node_id' => 'chat_output.1', 'port' => 'message', 'turn' => 'reply'],
    ])->save();
    $session = $this->createSession($workflow);

    $result = $this->executeTurn($session, 'Hello');

    $this->assertSame(TurnResult::STATUS_COMPLETED, $result->status);
    $this->assertSame([
      [MessageRole::USER, 'Hello', Origin::User],
      [MessageRole::ASSISTANT, 'Hello', Origin::Workflow],
    ], $this->transcript($session));

    $results = $this->resultsEvents();
    $this->assertCount(1, $results);
    $event = $results[0];
    $this->assertSame(SessionTurnCompletedEvent::STATUS_COMPLETED, $event->status);
    $this->assertSame((string) $session->id(), $event->sessionId);
    $this->assertSame($result->userMessageId, $event->turnId);
    $this->assertSame($result->pipelineId, $event->pipelineId);
    $this->assertSame('np_chat', $event->workflow->id());
    $this->assertSame(['answer' => 'Hello'], $event->outputs, 'The declared outputs, name → value.');
    $this->assertArrayHasKey('chat_output.1', $event->results);
    $this->assertFalse($event->nested);
    $this->assertFalse($event->resumed);
  }

  /**
   * A failed turn: no row; the results event says failed and why.
   */
  public function testFailedTurnWritesNothing(): void {
    $this->registerExplodingNodeType();
    $session = $this->createSession($this->createStateGraphWorkflow('np_boom', [
      $this->node('chat_input.1', 'chat_input', [], ['name' => 'Chat Input', 'category' => 'input']),
      $this->node('boom', 'exploding_node', [], ['name' => 'Boom']),
    ], []));

    try {
      $this->executeTurn($session, 'Boom');
    }
    catch (\Throwable) {
      // How the failure surfaces is not what this test pins.
    }

    $this->assertSame([[MessageRole::USER, 'Boom', Origin::User]], $this->transcript($session));
    $results = $this->resultsEvents();
    $this->assertCount(1, $results);
    $failed = $results[0];
    $this->assertSame(SessionTurnCompletedEvent::STATUS_FAILED, $failed->status);
    $this->assertSame([], $failed->outputs);
    $this->assertFalse($failed->nested);
    $this->assertFalse($failed->resumed);
    $this->assertNotNull($failed->turnId);
    $this->assertNotNull($failed->pipelineId);
    $this->assertSame('np_boom', $failed->workflow->id());
    $this->assertNotNull($failed->errorType, 'The class of what the run threw.');
    $this->assertTrue(is_a($failed->errorType, \Throwable::class, TRUE));

    $session = $this->reload($session);
    $this->assertSame(SessionStatus::Completed->value, $session->getStatus(), 'The session is released.');
    $pipeline = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline')->load($failed->pipelineId);
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    $this->assertSame(PipelineStatus::Failed->value, $pipeline->getStatus(), 'The pipeline is the turn record.');
  }

  /**
   * A resumed run that fails: no row; SessionTurnFailedEvent says so.
   */
  public function testResumeFailureWritesNothing(): void {
    $this->registerExplodingNodeType();
    $session = $this->createSession($this->createStateGraphWorkflow('np_resume_boom', [
      $this->node('chat_input.1', 'chat_input', [], ['name' => 'Chat Input', 'category' => 'input']),
      $this->confirmationNode('confirm'),
      $this->node('boom', 'exploding_node', [], ['name' => 'Boom']),
    ], [
      ['id' => 'e1', 'source' => 'chat_input.1', 'target' => 'confirm'],
      ['id' => 'e2', 'source' => 'confirm', 'target' => 'boom'],
    ]));
    $turn = $this->executeTurn($session, 'Approve the boom');
    $this->assertSame(TurnResult::STATUS_AWAITING_INPUT, $turn->status);

    $interrupts = $this->container->get('entity_type.manager')->getStorage('flowdrop_interrupt')->loadMultiple();
    $interrupt = reset($interrupts);
    $this->assertNotFalse($interrupt);
    $this->container->get('flowdrop_interrupt.manager')->resolveInterrupt((string) $interrupt->uuid(), TRUE);

    $this->assertSame([
      [MessageRole::USER, 'Approve the boom', Origin::User],
      [MessageRole::SYSTEM, 'Continue?', Origin::Interrupt],
    ], $this->transcript($session));
    $failed = array_values(array_filter($this->events, static fn (Event $event): bool => $event instanceof SessionTurnFailedEvent));
    $this->assertCount(1, $failed);
    $this->assertSame(SessionTurnFailedEvent::REASON_RESUME_ERROR, $failed[0]->reason);
    $this->assertSame((string) $session->id(), $failed[0]->sessionId);
    $this->assertSame((string) $interrupt->uuid(), $failed[0]->interruptId);
    $this->assertNull($failed[0]->turnId);
    $this->assertSame(SessionStatus::Completed->value, $this->reload($session)->getStatus(), 'The session is released.');
  }

  /**
   * Cron releases a stuck session: no row; SessionTurnFailedEvent says so.
   */
  public function testCronRecoveryWritesNothing(): void {
    $session = $this->createSession($this->createChatWorkflow('np_stuck'));
    $session->setStatus(SessionStatus::Running->value)->save();
    $this->container->get('database')->update('flowdrop_session')
      ->fields(['changed' => time() - 3600])
      ->condition('id', $session->id())
      ->execute();
    $this->container->get('entity_type.manager')->getStorage('flowdrop_session')->resetCache();

    $this->container->get('module_handler')->invoke('flowdrop_session', 'cron');

    $this->assertSame([], $this->transcript($session));
    $this->assertCount(1, $this->events);
    $stuck = $this->events[0];
    $this->assertInstanceOf(SessionTurnFailedEvent::class, $stuck);
    $this->assertSame(SessionTurnFailedEvent::REASON_STUCK, $stuck->reason);
    $this->assertSame(SessionStatus::Running->value, $stuck->previousStatus);
    $this->assertNull($stuck->turnId);
    $this->assertSame(SessionStatus::Idle->value, $this->reload($session)->getStatus());
  }

  /**
   * A HITL pause and its resume: one results event per stop.
   */
  public function testResumeAnnouncesItsStop(): void {
    $session = $this->createSession($this->createStateGraphWorkflow('np_hitl', [
      $this->node('chat_input.1', 'chat_input', [], ['name' => 'Chat Input', 'category' => 'input']),
      $this->confirmationNode('confirm'),
      $this->node('chat_output.1', 'chat_output', [], ['name' => 'Chat Output', 'category' => 'output']),
    ], [
      ['id' => 'e1', 'source' => 'chat_input.1', 'target' => 'confirm'],
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
      ['id' => 'e2', 'source' => 'confirm', 'target' => 'chat_output.1'],
    ]));

    $turn = $this->executeTurn($session, 'Needs approval');
    $this->assertSame(TurnResult::STATUS_AWAITING_INPUT, $turn->status);

    $interrupts = $this->container->get('entity_type.manager')->getStorage('flowdrop_interrupt')->loadMultiple();
    $interrupt = reset($interrupts);
    $this->assertNotFalse($interrupt);
    $this->container->get('flowdrop_interrupt.manager')->resolveInterrupt((string) $interrupt->uuid(), TRUE);

    $results = $this->resultsEvents();
    $this->assertCount(2, $results);
    [$paused, $resumed] = $results;
    $this->assertSame(SessionTurnCompletedEvent::STATUS_AWAITING_INPUT, $paused->status);
    $this->assertFalse($paused->resumed);
    $this->assertSame(SessionTurnCompletedEvent::STATUS_COMPLETED, $resumed->status);
    $this->assertTrue($resumed->resumed);
    $this->assertFalse($resumed->nested);
    $this->assertSame($turn->userMessageId, $resumed->turnId, 'The resumed stop names the turn that started the run.');
    $this->assertSame($turn->pipelineId, $resumed->pipelineId);
    $this->assertSame('np_hitl', $resumed->workflow->id());
    $this->assertArrayHasKey('chat_output.1', $resumed->results);

    // No reporting rows: the person, the question, the reply.
    $this->assertSame([
      [MessageRole::USER, 'Needs approval', Origin::User],
      [MessageRole::SYSTEM, 'Continue?', Origin::Interrupt],
      [MessageRole::ASSISTANT, 'Needs approval', Origin::Workflow],
    ], $this->transcript($session));
  }

  /**
   * Stop and reset change state and announce it; they write no row.
   */
  public function testStopAndResetWriteNothing(): void {
    $session = $this->createSession($this->createChatWorkflow('np_control'));
    $pipeline = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline')->create([
      'label' => 'Stop',
      'bundle' => 'default',
      'workflow_id' => 'np_control',
      'status' => PipelineStatus::Running->value,
      'session_id' => $session->id(),
    ]);
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    $pipeline->save();
    $session->setStatus(SessionStatus::Running->value)->setCurrentPipelineId((int) $pipeline->id())->save();
    $runControl = $this->container->get(SessionRunControlInterface::class);

    $runControl->stop($session);
    $this->container->get(RoomWriterInterface::class)->post($session, MessageDraft::user('stuck'));
    $this->assertSame(1, $runControl->reset($session));

    $this->assertSame([[MessageRole::USER, 'stuck', Origin::User]], $this->transcript($session));
    $this->assertCount(2, $this->events);
    $stopped = $this->events[0];
    $this->assertInstanceOf(SessionStoppedEvent::class, $stopped);
    $this->assertSame((string) $session->id(), $stopped->sessionId);
    $this->assertSame((string) $pipeline->id(), $stopped->pipelineId);
    $reset = $this->events[1];
    $this->assertInstanceOf(SessionResetEvent::class, $reset);
    $this->assertSame(1, $reset->cancelledCount);
  }

  /**
   * Cron gives up on a stale row: it is failed and announced, no notice.
   */
  public function testCronTimeoutWritesNothing(): void {
    $session = $this->createSession($this->createChatWorkflow('np_cron'));
    $message = $this->container->get('entity_type.manager')->getStorage('flowdrop_session_message')->create([
      'session_id' => $session->id(),
      'role' => MessageRole::USER,
      'content' => 'hello',
      'status' => MessageStatus::Processing->value,
      'sequence_number' => 1,
      'timestamp' => time() - 3600,
      'retry_count' => 3,
    ]);
    $this->assertInstanceOf(FlowDropSessionMessageInterface::class, $message);
    $message->save();

    $this->container->get('module_handler')->invoke('flowdrop_session', 'cron');

    $this->assertSame([[MessageRole::USER, 'hello', Origin::User]], $this->transcript($session));
    $this->assertCount(1, $this->events);
    $failed = $this->events[0];
    $this->assertInstanceOf(SessionTurnFailedEvent::class, $failed);
    $this->assertSame(SessionTurnFailedEvent::REASON_TIMEOUT, $failed->reason);
    $this->assertSame((string) $message->id(), $failed->turnId);
    $this->assertSame(3, $failed->retryCount);
  }

  /**
   * Registers the test-only node type that always throws.
   */
  private function registerExplodingNodeType(): void {
    $this->container->get('entity_type.manager')->getStorage('flowdrop_node_type')->create([
      'id' => 'exploding_node',
      'label' => 'Exploding Node',
      'category' => 'data',
      'enabled' => TRUE,
      'parameters' => [],
      'outputs' => ['ok' => ['exposed' => TRUE]],
      'executor_plugin' => 'flowdrop_session_test:exploding_node',
    ])->save();
  }

  /**
   * The session as stored.
   */
  private function reload(FlowDropSessionInterface $session): FlowDropSessionInterface {
    $reloaded = $this->container->get('entity_type.manager')->getStorage('flowdrop_session')->loadUnchanged((string) $session->id());
    $this->assertInstanceOf(FlowDropSessionInterface::class, $reloaded);
    return $reloaded;
  }

  /**
   * The results events seen, in order.
   *
   * @return list<\Drupal\flowdrop_session\Event\SessionTurnResultsEvent>
   *   The events.
   */
  private function resultsEvents(): array {
    return array_values(array_filter(
      $this->events,
      static fn (Event $event): bool => $event instanceof SessionTurnResultsEvent,
    ));
  }

  /**
   * The room as role, content and origin, oldest first.
   *
   * @return list<array{0: string, 1: string, 2: \Drupal\flowdrop_session\Constants\Origin}>
   *   The rows.
   */
  private function transcript(FlowDropSessionInterface $session): array {
    return array_map(
      static fn (FlowDropSessionMessageInterface $row): array => [
        $row->getRole(),
        $row->getContent(),
        $row->getOrigin(),
      ],
      $this->container->get(RoomReaderInterface::class)->read($session, MessageQuery::earliest(MessageQuery::MAX_LIMIT)),
    );
  }

  /**
   * Runs a waited turn.
   */
  private function executeTurn(FlowDropSessionInterface $session, string $content): TurnResult {
    return $this->container->get('flowdrop_session.turn_service')
      ->executeTurn((string) $session->id(), $content, new TurnOptions(wait: TRUE));
  }

  /**
   * Creates a session bound to the workflow.
   */
  private function createSession(WorkflowDefinitionInterface $workflow): FlowDropSessionInterface {
    return $this->container->get(RoomRepositoryInterface::class)->create(RoomSpec::forWorkflow($workflow));
  }

  /**
   * A chat-shaped StateGraph workflow: chat input → chat output.
   */
  private function createChatWorkflow(string $id): WorkflowDefinitionInterface {
    return $this->createStateGraphWorkflow($id, [
      $this->node('chat_input.1', 'chat_input', [], ['name' => 'Chat Input', 'category' => 'input']),
      $this->node('chat_output.1', 'chat_output', [], ['name' => 'Chat Output', 'category' => 'output']),
    ], [
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
    ]);
  }

  /**
   * {@inheritdoc}
   *
   * Every chat fixture is bound through the deprecated interface `turn`.
   */
  protected function createStateGraphWorkflow(string $id, array $nodes, array $edges, array $orchestratorSettings = []): WorkflowDefinitionInterface {
    return $this->declareChatTurnIfChat(parent::createStateGraphWorkflow($id, $nodes, $edges, $orchestratorSettings), $nodes);
  }

}
