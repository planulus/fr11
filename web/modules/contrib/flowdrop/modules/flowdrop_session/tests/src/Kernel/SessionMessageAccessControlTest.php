<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Access\AccessResultReasonInterface;
use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Entity\FlowDropSession;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessage;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Pins every arm of session-message access, allow AND deny.
 *
 * Messages ARE the conversation transcript — the prompt a user typed and
 * whatever the workflow answered. Their access handler is the read
 * boundary between users' conversations, and it decides on the PARENT
 * session's owner, not on anything the message itself carries.
 *
 * Three arms sit in front of that decision, each of them a disclosure
 * path if it leaks: the global "administer flowdrop" bypass, the
 * entity-type "administer flowdrop_session" bypass, and the missing-parent
 * guard. Each is asserted with an account that must pass and an account
 * that must not.
 *
 * Covers spec-registry: MEM-15 (the same ladder, plus this handler's two
 * narrowings: no update/delete below the admin tier, and an orphaned message
 * forbidden ahead of the `any` rung).
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[RunTestsInSeparateProcesses]
class SessionMessageAccessControlTest extends WorkflowExecutionTestBase {

  use ProphecyTrait;
  use UserCreationTrait;

  /**
   * The workflow sessions are bound to.
   */
  private WorkflowDefinitionInterface $workflow;

  /**
   * The session owner.
   */
  private AccountInterface $owner;

  /**
   * A message in a session owned by $owner.
   */
  private FlowDropSessionMessageInterface $message;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Burn uid 1: the superuser bypasses every access check, which would
    // make each assertion below pass vacuously.
    $this->createUser();

    $this->workflow = $this->createWorkflow('message_access', [], []);
    $this->owner = $this->createUser([]);
    $this->message = $this->createMessageInSessionOwnedBy((int) $this->owner->id());
  }

  /**
   * Creates a session owned by the given uid.
   *
   * @param int $uid
   *   The owning user id.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionInterface
   *   The saved session.
   */
  private function createSessionOwnedBy(int $uid): FlowDropSessionInterface {
    $session = FlowDropSession::create([
      'workflow_id' => $this->workflow->id(),
      'name' => 'Message access fixture',
      'status' => SessionStatus::Idle->value,
      'uid' => $uid,
      'metadata' => '{}',
    ]);
    $session->save();
    return $session;
  }

  /**
   * Creates a message inside a fresh session owned by the given uid.
   *
   * @param int $uid
   *   The owning user id of the parent session.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface
   *   The saved message.
   */
  private function createMessageInSessionOwnedBy(int $uid): FlowDropSessionMessageInterface {
    return $this->createMessageForSessionId((int) $this->createSessionOwnedBy($uid)->id());
  }

  /**
   * Creates a message pointing at the given session id.
   *
   * @param int $sessionId
   *   The parent session id — deliberately allowed to dangle, so the
   *   missing-parent arm can be reached.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface
   *   The saved message.
   */
  private function createMessageForSessionId(int $sessionId): FlowDropSessionMessageInterface {
    $message = FlowDropSessionMessage::create([
      'session_id' => $sessionId,
      'role' => MessageRole::USER,
      'content' => 'Something private.',
      'sequence_number' => 1,
    ]);
    $message->save();
    return $message;
  }

  /**
   * Returns the create-access result for an account.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The acting account.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   The access result object.
   */
  private function createAccess(AccountInterface $account): AccessResultInterface {
    $handler = $this->container->get('entity_type.manager')
      ->getAccessControlHandler('flowdrop_session_message');
    $result = $handler->createAccess(NULL, $account, [], TRUE);
    $this->assertInstanceOf(AccessResultInterface::class, $result);
    return $result;
  }

  /**
   * The "administer flowdrop" bypass reads and deletes any message.
   */
  public function testAdministerFlowDropBypassIsBothDirections(): void {
    $superAdmin = $this->createUser(['administer flowdrop']);
    $nobody = $this->createUser([]);

    foreach (['view', 'delete'] as $operation) {
      $this->assertTrue(
        $this->message->access($operation, $superAdmin),
        sprintf('"administer flowdrop" grants %s on a foreign message.', $operation),
      );
      $this->assertFalse(
        $this->message->access($operation, $nobody),
        sprintf('Without any permission, %s is denied.', $operation),
      );
    }

    $this->assertTrue($this->createAccess($superAdmin)->isAllowed());
    $this->assertFalse($this->createAccess($nobody)->isAllowed());
  }

  /**
   * The entity-type admin permission opens messages, and only it.
   */
  public function testEntityTypeAdminBypassIsBothDirections(): void {
    $sessionAdmin = $this->createUser(['administer flowdrop_session']);
    $foreignAdmin = $this->createUser(['administer flowdrop_workflow_snapshot']);

    foreach (['view', 'delete'] as $operation) {
      $this->assertTrue(
        $this->message->access($operation, $sessionAdmin),
        sprintf('"administer flowdrop_session" grants %s on a foreign message.', $operation),
      );
      $this->assertFalse(
        $this->message->access($operation, $foreignAdmin),
        sprintf('An unrelated admin permission must not grant %s.', $operation),
      );
    }

    $this->assertTrue($this->createAccess($sessionAdmin)->isAllowed());
    $this->assertFalse($this->createAccess($foreignAdmin)->isAllowed());
  }

  /**
   * An orphaned message is forbidden — it fails closed, not open.
   *
   * Ownership is read off the parent session, so a message whose parent
   * has gone away has no owner to compare against. The handler must
   * refuse rather than fall through to a permission-only decision.
   */
  public function testOrphanedMessageIsForbiddenEvenForViewAny(): void {
    $orphan = $this->createMessageForSessionId(987654);
    $viewAny = $this->createUser(['view any flowdrop_session_message']);
    $superAdmin = $this->createUser(['administer flowdrop']);

    $result = $orphan->access('view', $viewAny, TRUE);
    $this->assertTrue($result->isForbidden(), 'A message with no parent session is forbidden.');
    // A forbidden result with no reason at all would leave the operator
    // guessing, so the shape is part of what this arm guarantees.
    $this->assertInstanceOf(AccessResultReasonInterface::class, $result,
      'The missing-parent refusal must carry a reason.');
    $this->assertSame('Parent session not found.', $result->getReason());

    // The guard sits BEHIND the admin bypasses, so an administrator can
    // still reach an orphan to clean it up.
    $this->assertTrue(
      $orphan->access('view', $superAdmin),
      'The admin bypass runs before the missing-parent guard.',
    );
  }

  /**
   * The view arm: any grants, own follows the parent session's owner.
   */
  public function testViewArmOwnAnyAndNone(): void {
    $viewAny = $this->createUser(['view any flowdrop_session_message']);
    $stranger = $this->createUser(['view own flowdrop_session_message']);
    $ownerOfOther = $this->createUser(['view own flowdrop_session_message']);
    $ownMessage = $this->createMessageInSessionOwnedBy((int) $ownerOfOther->id());
    $nobody = $this->createUser([]);

    $this->assertTrue(
      $this->message->access('view', $viewAny),
      '"view any message" reads a foreign conversation.',
    );
    $this->assertTrue(
      $ownMessage->access('view', $ownerOfOther),
      '"view own message" reads the holder\'s own conversation.',
    );
    $this->assertFalse(
      $this->message->access('view', $stranger),
      '"view own message" must NOT read another user\'s conversation.',
    );
    $this->assertFalse(
      $this->message->access('view', $nobody),
      'No message permission means no read at all.',
    );
  }

  /**
   * Uid 0 does not read an anonymous conversation through "view own".
   *
   * Ownership is read off the parent session, so an anonymous-owned
   * session yields owner 0 and an anonymous reader yields account 0. A
   * bare equality holds there, which on a public chat site — the exact
   * deployment that grants "view own flowdrop_session_message" to the
   * anonymous role — hands every visitor every other visitor's transcript.
   *
   * Covers spec-registry: MEM-9 (uid 0 is not an identity).
   */
  public function testAnonymousDoesNotReadAnAnonymousTranscript(): void {
    $anonymousMessage = $this->createMessageInSessionOwnedBy(0);

    $anonymous = $this->prophesize(AccountInterface::class);
    $anonymous->id()->willReturn(0);
    $anonymous->hasPermission(Argument::any())->willReturn(FALSE);
    $anonymous->hasPermission('view own flowdrop_session_message')->willReturn(TRUE);
    $anonymous->hasPermission('execute session workflow')->willReturn(TRUE);

    $this->assertFalse(
      $anonymousMessage->access('view', $anonymous->reveal()),
      'Uid 0 never reads a uid-0 conversation through ownership.',
    );

    // The guard is narrow: a real owner with the same permission still
    // reads their own transcript.
    $realOwner = $this->createUser(['view own flowdrop_session_message']);
    $this->assertTrue(
      $this->createMessageInSessionOwnedBy((int) $realOwner->id())->access('view', $realOwner),
      'A positive-uid owner still reads their own transcript.',
    );
  }

  /**
   * Holding a SESSION permission does not open the message transcript.
   *
   * The two permission families are separate on purpose: a session-level
   * observer sees that a conversation exists, not what was said in it.
   */
  public function testSessionViewPermissionsDoNotGrantMessageAccess(): void {
    $sessionObserver = $this->createUser([
      'view any flowdrop_session',
      'edit any flowdrop_session',
    ]);

    $this->assertFalse(
      $this->message->access('view', $sessionObserver),
      '"view any flowdrop_session" alone does not disclose message content.',
    );
  }

  /**
   * Delete is admin-only: even the owner of the conversation is refused.
   */
  public function testDeleteIsForbiddenBelowTheAdminTier(): void {
    $ownerWithEverything = $this->createUser([
      'view own flowdrop_session_message',
      'view any flowdrop_session_message',
      'delete any flowdrop_session',
      'execute session workflow',
    ]);
    $ownMessage = $this->createMessageInSessionOwnedBy((int) $ownerWithEverything->id());

    $result = $ownMessage->access('delete', $ownerWithEverything, TRUE);
    $this->assertTrue($result->isForbidden(), 'Messages are not deletable below the admin tier.');
    $this->assertTrue(
      $ownMessage->access('view', $ownerWithEverything),
      'The same account can still read it — only delete is refused.',
    );
  }

  /**
   * Update (and any other operation) is neutral, i.e. denied.
   *
   * A transcript is an append-only record; nothing below the admin tier
   * may rewrite what was said.
   */
  public function testUpdateOperationIsNeutral(): void {
    $viewAny = $this->createUser(['view any flowdrop_session_message']);

    $result = $this->message->access('update', $viewAny, TRUE);
    $this->assertTrue($result->isNeutral(), 'Update falls through to neutral.');
    $this->assertFalse($result->isAllowed());

    $this->assertTrue(
      $this->message->access('update', $this->createUser(['administer flowdrop'])),
      'The bypass runs before the operation switch.',
    );
  }

  /**
   * A non-message entity handed to this handler is neutral, not allowed.
   */
  public function testForeignEntityTypeIsNeutral(): void {
    $viewAny = $this->createUser(['view any flowdrop_session_message']);
    $session = $this->createSessionOwnedBy((int) $viewAny->id());

    $handler = $this->container->get('entity_type.manager')
      ->getAccessControlHandler('flowdrop_session_message');
    $result = $handler->access($session, 'view', $viewAny, TRUE);
    $this->assertInstanceOf(AccessResultInterface::class, $result);
    $this->assertTrue($result->isNeutral(), 'A non-message entity yields neutral.');
  }

  /**
   * Create access: three grants, and a forbidden default.
   *
   * Messages are written by a running turn, so the execute capability is
   * the ordinary grant — a reader must not be able to forge one.
   */
  public function testCreateAccessArms(): void {
    $this->assertTrue($this->createAccess($this->createUser(['administer flowdrop']))->isAllowed());
    $this->assertTrue($this->createAccess($this->createUser(['administer flowdrop_session']))->isAllowed());
    $this->assertTrue($this->createAccess($this->createUser(['execute session workflow']))->isAllowed());

    $reader = $this->createUser([
      'view any flowdrop_session_message',
      'view any flowdrop_session',
    ]);
    $this->assertTrue(
      $this->createAccess($reader)->isForbidden(),
      'A reader may not write into a transcript.',
    );
  }

  /**
   * The ownership arm is cached per user and follows the parent session.
   *
   * The dependency is on the SESSION, not on the message: re-homing the
   * session must invalidate every message decision derived from it.
   */
  public function testOwnershipResultIsCachedPerUserAndOnTheSession(): void {
    $ownerOfOther = $this->createUser(['view own flowdrop_session_message']);
    $ownMessage = $this->createMessageInSessionOwnedBy((int) $ownerOfOther->id());
    $session = $ownMessage->getSession();
    $this->assertInstanceOf(FlowDropSessionInterface::class, $session);

    $result = $ownMessage->access('view', $ownerOfOther, TRUE);
    // A decision that is not cacheable at all cannot carry a context, so
    // asserting the shape here is part of asserting the cacheability.
    $this->assertInstanceOf(CacheableDependencyInterface::class, $result,
      'The ownership decision must be a cacheable access result.');
    $contexts = $result->getCacheContexts();
    $this->assertContains('user', $contexts, 'The ownership decision varies per user.');
    $this->assertContains('user.permissions', $contexts);
    $this->assertContains(
      'flowdrop_session:' . $session->id(),
      $result->getCacheTags(),
      'The decision is invalidated when the parent session changes owner.',
    );

    $bypass = $ownMessage->access('view', $this->createUser(['administer flowdrop']), TRUE);
    $this->assertInstanceOf(CacheableDependencyInterface::class, $bypass,
      'The bypass decision must be a cacheable access result.');
    $this->assertNotContains(
      'user',
      $bypass->getCacheContexts(),
      'A permission-only decision must not be needlessly split per user.',
    );
  }

}
