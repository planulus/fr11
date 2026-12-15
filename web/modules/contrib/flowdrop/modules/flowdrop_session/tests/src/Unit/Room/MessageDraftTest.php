<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Unit\Room;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_session\Constants\Display;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Constants\MessageStatus;
use Drupal\flowdrop_session\Constants\Origin;
use Drupal\flowdrop_session\Room\MessageDraft;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers the draft's defaults by role and its immutability.
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[CoversClass(MessageDraft::class)]
final class MessageDraftTest extends UnitTestCase {

  /**
   * Status and origin default by role when the writer states neither.
   */
  public function testDefaultsByRole(): void {
    $user = MessageDraft::user('hi');
    $this->assertSame(MessageRole::USER, $user->getRole());
    $this->assertSame(MessageStatus::Pending, $user->getStatus());
    $this->assertSame(Origin::User, $user->getOrigin());

    $assistant = MessageDraft::assistant('hello');
    $this->assertSame(MessageStatus::Completed, $assistant->getStatus());
    $this->assertSame(Origin::Workflow, $assistant->getOrigin());

    $system = MessageDraft::system('started');
    $this->assertSame(MessageStatus::Completed, $system->getStatus());
    $this->assertSame(Origin::Engine, $system->getOrigin());

    $log = MessageDraft::log('completed in 3ms');
    $this->assertSame(MessageRole::LOG, $log->getRole());
    $this->assertSame(Origin::Engine, $log->getOrigin());

    $this->assertSame(Display::Default, $user->getDisplay());
    $this->assertSame([], $user->getMetadata());
    $this->assertNull($user->getNodeId());
    $this->assertNull($user->getExecutionId());
    $this->assertNull($user->getReplyTo());
  }

  /**
   * Stated values win over the defaults, and metadata is never policy.
   */
  public function testStatedValuesWin(): void {
    $draft = MessageDraft::system('Approve?')
      ->from(Origin::Interrupt)
      ->status(MessageStatus::Pending)
      ->display(Display::Card)
      ->node('confirm.1')
      ->execution('42')
      ->replyTo(7)
      ->meta(['type' => 'interrupt_request', 'level' => 'info']);

    $this->assertSame(Origin::Interrupt, $draft->getOrigin());
    $this->assertSame(MessageStatus::Pending, $draft->getStatus());
    $this->assertSame(Display::Card, $draft->getDisplay());
    $this->assertSame('confirm.1', $draft->getNodeId());
    $this->assertSame('42', $draft->getExecutionId());
    $this->assertSame(7, $draft->getReplyTo());
    $this->assertSame(['type' => 'interrupt_request', 'level' => 'info'], $draft->getMetadata());

    // A metadata marker alone decides nothing: the old smuggled
    // `type = interrupt_request` no longer makes a row pending.
    $smuggled = MessageDraft::system('Approve?')->meta(['type' => 'interrupt_request']);
    $this->assertSame(MessageStatus::Completed, $smuggled->getStatus());
    $this->assertSame(Origin::Engine, $smuggled->getOrigin());
  }

  /**
   * Every modifier returns a new draft and leaves the original untouched.
   */
  public function testImmutable(): void {
    $base = MessageDraft::assistant('x');
    $changed = $base->from(Origin::Playground)
      ->display(Display::Hidden)
      ->node('n')
      ->execution('e')
      ->replyTo(1)
      ->status(MessageStatus::Failed)
      ->meta(['k' => 'v']);

    $this->assertNotSame($base, $changed);
    $this->assertSame(Origin::Workflow, $base->getOrigin());
    $this->assertSame(Display::Default, $base->getDisplay());
    $this->assertNull($base->getNodeId());
    $this->assertNull($base->getExecutionId());
    $this->assertNull($base->getReplyTo());
    $this->assertSame(MessageStatus::Completed, $base->getStatus());
    $this->assertSame([], $base->getMetadata());
  }

  /**
   * Empty node and execution ids read as "none".
   */
  public function testEmptyIdsAreNull(): void {
    $draft = MessageDraft::assistant('x')->node('')->execution('');
    $this->assertNull($draft->getNodeId());
    $this->assertNull($draft->getExecutionId());
  }

  /**
   * A role given as a string is checked against the known roles.
   */
  public function testForRole(): void {
    $this->assertSame(MessageRole::SYSTEM, MessageDraft::forRole('system', 'x')->getRole());

    $this->expectException(\InvalidArgumentException::class);
    MessageDraft::forRole('tool', 'x');
  }

}
