<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_session\Constants\Display;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Constants\MessageStatus;
use Drupal\flowdrop_session\Constants\Origin;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Entity\FlowDropSession;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Room\MessageDraft;
use Drupal\flowdrop_session\Room\MessageQuery;
use Drupal\flowdrop_session\Room\RoomReaderInterface;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\flowdrop_session\Room\RoomReader;
use Drupal\flowdrop_session\Room\RoomWriter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Covers the room writer and reader.
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[RunTestsInSeparateProcesses]
#[CoversClass(RoomWriter::class)]
#[CoversClass(RoomReader::class)]
class RoomWriterReaderTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * The room writer.
   */
  private RoomWriterInterface $writer;

  /**
   * The room reader.
   */
  private RoomReaderInterface $reader;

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
    $owner = $this->createUser([], 'room_owner');
    $this->setCurrentUser($owner);

    $workflow = $this->createWorkflow('room_fixture', [], []);
    $room = FlowDropSession::create([
      'workflow_id' => $workflow->id(),
      'name' => 'Room fixture',
      'status' => SessionStatus::Idle->value,
      'uid' => (int) $owner->id(),
      'metadata' => '{}',
    ]);
    $room->save();
    $this->room = $room;

    $writer = $this->container->get(RoomWriterInterface::class);
    $reader = $this->container->get(RoomReaderInterface::class);
    $this->assertInstanceOf(RoomWriterInterface::class, $writer);
    $this->assertInstanceOf(RoomReaderInterface::class, $reader);
    $this->writer = $writer;
    $this->reader = $reader;
  }

  /**
   * Each interface is its own service, not the session facade.
   */
  public function testInterfacesResolveToTheirOwnClasses(): void {
    $this->assertInstanceOf(RoomWriter::class, $this->writer);
    $this->assertInstanceOf(RoomReader::class, $this->reader);
    $this->assertSame($this->writer, $this->container->get('flowdrop_session.room_writer'));
    $this->assertSame($this->reader, $this->container->get('flowdrop_session.room_reader'));
  }

  /**
   * A draft is written whole: every axis and link in the one row.
   */
  public function testPostWritesTheDraftWhole(): void {
    $user = $this->writer->post($this->room, MessageDraft::user('question'));
    $reply = $this->writer->post($this->room, MessageDraft::assistant('answer')
      ->from(Origin::Workflow)
      ->display(Display::Card)
      ->node('chat_output.1')
      ->execution('77')
      ->replyTo((int) $user->id())
      ->meta(['source' => 'workflow_execution']));

    $reply = $this->reload($reply);
    $this->assertSame(MessageRole::ASSISTANT, $reply->getRole());
    $this->assertSame(Origin::Workflow, $reply->getOrigin());
    $this->assertSame(MessageStatus::Completed->value, $reply->getStatus());
    $this->assertSame('chat_output.1', $reply->getNodeId());
    $this->assertSame('77', $reply->getExecutionId());
    $this->assertSame((int) $user->id(), $reply->getParentMessageId());
    $this->assertSame(['source' => 'workflow_execution', 'display' => 'card'], $reply->getMessageMetadata());
    $this->assertSame((int) $reply->id(), $reply->getSequenceNumber(), 'The entity id is the sequence number.');

    // The writer stamps nothing it was not given: no userName on a posted
    // user row, which is the door's job.
    $user = $this->reload($user);
    $this->assertSame(MessageStatus::Pending->value, $user->getStatus());
    $this->assertSame(Origin::User, $user->getOrigin());
    $this->assertArrayNotHasKey('userName', $user->getMessageMetadata());
  }

  /**
   * The interrupt question is pending by statement, not by metadata.
   */
  public function testInterruptRowStatesItsStatus(): void {
    $question = $this->writer->post($this->room, MessageDraft::system('Approve?')
      ->from(Origin::Interrupt)
      ->status(MessageStatus::Pending)
      ->meta(['interrupt_id' => 'abc']));

    $question = $this->reload($question);
    $this->assertSame(MessageStatus::Pending->value, $question->getStatus());
    $this->assertSame(Origin::Interrupt, $question->getOrigin());
    $this->assertArrayNotHasKey('type', $question->getMessageMetadata());
  }

  /**
   * Each window and filter selects in the query, bounded and ordered.
   */
  public function testReadWindowsAndFilters(): void {
    $rows = [];
    $rows[] = $this->writer->post($this->room, MessageDraft::user('u1'));
    $rows[] = $this->writer->post($this->room, MessageDraft::assistant('a1')->execution('1'));
    $rows[] = $this->writer->post($this->room, MessageDraft::system('started')->from(Origin::Playground)->execution('1'));
    $rows[] = $this->writer->post($this->room, MessageDraft::user('u2'));
    $rows[] = $this->writer->post($this->room, MessageDraft::assistant('a2')->execution('2'));
    $rows[] = $this->writer->post($this->room, MessageDraft::log('log')->execution('2'));
    $seq = array_map(static fn (FlowDropSessionMessageInterface $m): int => $m->getSequenceNumber(), $rows);

    $this->assertSame(['u2', 'a2', 'log'], $this->contents($this->reader->read($this->room, MessageQuery::latest(3))));
    $this->assertSame(['log', 'a2', 'u2'], $this->contents($this->reader->read($this->room, MessageQuery::latest(3)->ascending(FALSE))));
    $this->assertSame(['started', 'u2'], $this->contents($this->reader->read($this->room, MessageQuery::afterSequence($seq[1], 2))));
    $this->assertSame(['a1', 'started'], $this->contents($this->reader->read($this->room, MessageQuery::page(2, $seq[3]))));
    $this->assertSame(['u1', 'a1'], $this->contents($this->reader->read($this->room, MessageQuery::earliest(2))));
    $this->assertSame(['a2', 'log'], $this->contents($this->reader->read($this->room, MessageQuery::latest(2)->above($seq[3]))));
    $this->assertSame(['u2'], $this->contents($this->reader->read($this->room, MessageQuery::page(5, $seq[4])->above($seq[2]))), 'A lower bound narrows a page from below.');

    $conversation = MessageQuery::latest(10)
      ->roles(MessageRole::USER, MessageRole::ASSISTANT)
      ->origins(Origin::User, Origin::Workflow);
    $this->assertSame(['u1', 'a1', 'u2', 'a2'], $this->contents($this->reader->read($this->room, $conversation)));
    $this->assertSame(4, $this->reader->count($this->room, $conversation));

    $run = MessageQuery::latest(10)->execution('2');
    $this->assertSame(['a2', 'log'], $this->contents($this->reader->read($this->room, $run)));
    $this->assertSame(['started'], $this->contents($this->reader->read($this->room, MessageQuery::latest(10)->origins(Origin::Playground))));

    // count() ignores the cap, honours the bound.
    $this->assertSame(6, $this->reader->count($this->room, MessageQuery::latest(1)));
    $this->assertSame(2, $this->reader->count($this->room, MessageQuery::afterSequence($seq[3], 1)));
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
   * The contents of the given messages, in returned order.
   *
   * @param list<\Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface> $messages
   *   The messages.
   *
   * @return list<string>
   *   Their contents.
   */
  private function contents(array $messages): array {
    return array_map(static fn (FlowDropSessionMessageInterface $m): string => $m->getContent(), $messages);
  }

}
