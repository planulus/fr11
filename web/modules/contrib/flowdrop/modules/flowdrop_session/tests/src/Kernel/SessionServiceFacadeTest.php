<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Constants\MessageStatus;
use Drupal\flowdrop_session\Constants\Origin;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Entity\FlowDropSession;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessage;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Room\MessageDraft;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\flowdrop_session\Service\SessionService;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The deprecated session facade keeps its behaviour on top of the contracts.
 *
 * Every method of SessionService delegates to a contract and raises
 * E_USER_DEPRECATED; these tests pin that a caller still on the facade sees
 * what it saw before 2.7.0.
 *
 * @group flowdrop_session
 * @group legacy
 */
#[Group('flowdrop_session')]
#[Group('legacy')]
#[IgnoreDeprecations]
#[RunTestsInSeparateProcesses]
#[CoversClass(SessionService::class)]
class SessionServiceFacadeTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * The facade under test.
   */
  private SessionService $sessionService;

  /**
   * The workflow the fixtures run.
   */
  private WorkflowDefinitionInterface $workflow;

  /**
   * The room under test.
   */
  private FlowDropSessionInterface $room;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->createUser();
    $owner = $this->createUser(['view own flowdrop_session'], 'room_owner');
    $this->setCurrentUser($owner);

    $this->workflow = $this->createWorkflow('facade_fixture', [], []);
    $room = FlowDropSession::create([
      'workflow_id' => $this->workflow->id(),
      'name' => 'Facade fixture',
      'status' => SessionStatus::Idle->value,
      'uid' => (int) $owner->id(),
      'metadata' => '{}',
    ]);
    $room->save();
    $this->room = $room;

    $service = $this->container->get('flowdrop_session.service');
    $this->assertInstanceOf(SessionService::class, $service);
    $this->sessionService = $service;
  }

  /**
   * The role verbs keep their policy: user name, inferred origin, pinning.
   */
  public function testRoleVerbsKeepTheirPolicy(): void {
    $user = $this->reload($this->sessionService->addUserMessage($this->room, 'hi'));
    $this->assertSame(MessageStatus::Pending->value, $user->getStatus());
    $this->assertSame(Origin::User, $user->getOrigin());
    $this->assertSame('room_owner', $user->getMessageMetadata()['userName'] ?? NULL, 'The verb is the door that knows the user.');

    $trigger = $this->reload($this->sessionService->addUserMessage($this->room, 'Execute workflow', ['triggered_by' => 'workflow_executor']));
    $this->assertSame(Origin::Engine, $trigger->getOrigin());

    // The legacy marker still makes an interrupt row pending.
    $legacy = $this->reload($this->sessionService->addSystemMessage($this->room, 'Approve?', ['type' => 'interrupt_request']));
    $this->assertSame(MessageStatus::Pending->value, $legacy->getStatus());
    $this->assertSame(Origin::Interrupt, $legacy->getOrigin());

    $notice = $this->reload($this->sessionService->addSystemMessage($this->room, 'started', [], '91'));
    $this->assertSame(MessageStatus::Completed->value, $notice->getStatus());
    $this->assertSame(Origin::Engine, $notice->getOrigin());
    $this->assertSame('91', $notice->getExecutionId());

    $log = $this->reload($this->sessionService->addLogMessage($this->room, 'completed', 'node.1', 'warning', [], '91'));
    $this->assertSame(MessageRole::LOG, $log->getRole());
    $this->assertSame('warning', $log->getMessageMetadata()['level'] ?? NULL);
    $this->assertSame('91', $log->getExecutionId());

    $reply = $this->reload($this->sessionService->addAssistantMessage($this->room, 'answer', 'chat_output.1'));
    $this->assertSame(Origin::Workflow, $reply->getOrigin());
    $this->assertSame('chat_output.1', $reply->getNodeId());

    $posted = $this->reload($this->sessionService->postMessage($this->room, 'appended'));
    $this->assertSame(MessageStatus::Completed->value, $posted->getStatus());
    $this->assertSame(Origin::User, $posted->getOrigin());

    // A legacy caller could pin the sequence number through metadata.
    $pinned = $this->reload($this->sessionService->addSystemMessage($this->room, 'pinned', ['sequence_number' => 4242]));
    $this->assertSame(4242, $pinned->getSequenceNumber());
    $this->assertArrayNotHasKey('sequence_number', $pinned->getMessageMetadata());
  }

  /**
   * An unknown role is refused at the door.
   */
  public function testUnknownRoleIsRefused(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->sessionService->postMessage($this->room, 'x', 'tool');
  }

  /**
   * The old readers return the windows they always returned.
   *
   * The default of getMessages() is the OLDEST window — the documented trap
   * the explicit getLatestMessages() exists for — and is always ascending.
   */
  public function testReadersKeepTheirWindows(): void {
    $roomId = (int) $this->room->id();
    // Twelve rows pinned to sequences 1..12, as stored rows may be.
    for ($sequence = 1; $sequence <= 12; $sequence++) {
      FlowDropSessionMessage::create([
        'session_id' => $roomId,
        'role' => $sequence % 2 === 0 ? MessageRole::ASSISTANT : MessageRole::USER,
        'content' => "message {$sequence}",
        'sequence_number' => $sequence,
        'execution_id' => $sequence > 6 ? 'run-2' : 'run-1',
      ])->save();
    }

    $this->assertSame([1, 2, 3, 4, 5], $this->sequences($this->sessionService->getMessages($roomId, limit: 5)));
    $this->assertSame([8, 9, 10, 11, 12], $this->sequences($this->sessionService->getMessages($roomId, limit: 5, latest: TRUE)));
    $this->assertSame([8, 9, 10, 11, 12], $this->sequences($this->sessionService->getLatestMessages($roomId, 5)));
    $this->assertSame(range(1, 12), $this->sequences($this->sessionService->getLatestMessages($roomId, 100)));
    $this->assertSame([5, 6, 7, 8, 9], $this->sequences($this->sessionService->getMessages($roomId, before_sequence: 10, limit: 5)));
    $this->assertSame([4, 5, 6], $this->sequences($this->sessionService->getMessages($roomId, after_sequence: 3, limit: 3)));
    $this->assertSame([10, 11, 12], $this->sequences($this->sessionService->getMessages($roomId, after_sequence: 9, limit: 5, latest: TRUE)));

    $this->assertTrue($this->sessionService->hasMessagesBefore($roomId, 2));
    $this->assertFalse($this->sessionService->hasMessagesBefore($roomId, 1));

    $replyIds = $this->sessionService->getAssistantMessageIdsForExecution((string) $roomId, 'run-2');
    $this->assertCount(3, $replyIds);
    $this->assertSame([], $this->sessionService->getAssistantMessageIdsForExecution((string) $roomId, 'run-none'));
  }

  /**
   * Session CRUD delegates to the repository, "Session N" still unnamed.
   */
  public function testSessionCrudDelegates(): void {
    $named = $this->sessionService->createSession($this->workflow, 'Custom', ['seed' => 'v']);
    $this->assertSame('Custom', $named->getName());
    $this->assertSame(['seed' => 'v'], $named->getMetadata());
    $this->assertSame(SessionStatus::Idle->value, $named->getStatus());

    $placeholder = $this->sessionService->createSession($this->workflow, 'Session 3');
    $this->assertSame((string) $this->workflow->label(), $placeholder->getName(), 'A stale "Session N" placeholder means "no name".');

    $found = $this->sessionService->getSessionsForWorkflow((string) $this->workflow->id());
    $this->assertCount(3, $found);
    $this->assertSame((string) $this->room->id(), (string) $this->sessionService->getSession((int) $this->room->id())?->id());

    $this->sessionService->addUserMessage($named, 'gone with it');
    $namedId = (int) $named->id();
    $this->sessionService->deleteSession($named);
    $this->assertNull($this->sessionService->getSession($namedId));
    $this->assertSame([], $this->sessionService->getMessages($namedId));
  }

  /**
   * The wire methods delegate to the normalizer, which strips the cache.
   */
  public function testFormattersDelegateToTheNormalizer(): void {
    $this->room->setMetadata(['seed' => 'v', 'message_history' => ['messages' => []]])->save();
    $row = $this->sessionService->formatSessionForApi($this->room);
    $this->assertSame(['seed' => 'v'], $row['metadata']);

    $message = $this->container->get(RoomWriterInterface::class)->post($this->room, MessageDraft::user('hi'));
    $rows = $this->sessionService->formatMessagesForApi([$message]);
    $this->assertSame($message->uuid(), $rows[0]['id']);
    $this->assertSame($rows[0], $this->sessionService->formatMessageForApi($message));
  }

  /**
   * Parking and run control delegate.
   */
  public function testParkingAndRunControlDelegate(): void {
    $carrier = $this->container->get(RoomWriterInterface::class)
      ->post($this->room, MessageDraft::user('carrier')->execution('run-9'));
    $artifact = ['type' => 'link', 'payload' => ['url' => 'https://example.com']];

    $found = $this->sessionService->getExecutionCarrierMessage((string) $this->room->id(), 'run-9');
    $this->assertNotNull($found);
    $this->assertSame((string) $carrier->id(), (string) $found->id());

    $this->sessionService->stashPendingToolArtifacts($found, [$artifact]);
    $this->assertSame([$artifact], $this->sessionService->takePendingToolArtifacts($found));
    $this->assertSame([], $this->sessionService->getToolArtifactsForMessage($found));
    $this->assertSame(SessionService::MAX_PENDING_TOOL_ARTIFACT_BYTES, 2097152);

    $this->assertSame(1, $this->sessionService->resetSession($this->room), 'The pending user row is cancelled.');
    $this->expectException(\RuntimeException::class);
    $this->sessionService->stopExecution($this->room);
  }

  /**
   * The legacy chat-input detector still answers through the facade.
   */
  public function testChatInputDetectionStillAnswers(): void {
    $this->assertFalse($this->sessionService->hasChatInputNode($this->workflow));
    $this->assertNull($this->sessionService->findChatInputNode($this->workflow));
    $this->assertSame((string) $this->container->get('current_user')->id(), $this->sessionService->getCurrentUserId());
  }

  /**
   * Reloads a message from storage.
   */
  private function reload(FlowDropSessionMessageInterface $message): FlowDropSessionMessageInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_session_message');
    $id = $message->id();
    $this->assertNotNull($id);
    $storage->resetCache([$id]);
    $loaded = $storage->load($id);
    $this->assertInstanceOf(FlowDropSessionMessageInterface::class, $loaded);
    return $loaded;
  }

  /**
   * The sequence numbers of the given messages, in returned order.
   *
   * @param array<\Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface> $messages
   *   The messages.
   *
   * @return list<int>
   *   Their sequence numbers.
   */
  private function sequences(array $messages): array {
    return array_values(array_map(
      static fn (FlowDropSessionMessageInterface $message): int => $message->getSequenceNumber(),
      $messages,
    ));
  }

}
