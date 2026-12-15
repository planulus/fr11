<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Entity\FlowDropSession;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Pins every arm of the session entity access matrix, allow AND deny.
 *
 * A session is a conversation: its transcript, its per-user memory bucket
 * and the right to drive it all hang off this handler. Every arm below is
 * a disclosure or mutation path for another user's data, so each is
 * asserted in both directions — an account that must be allowed and an
 * account that must be denied. An access test that only proves the allow
 * side proves nothing.
 *
 * The two permission bypasses ("administer flowdrop", then the entity-type
 * "administer flowdrop_session") sit in front of every operation, so each
 * is also checked against an account that does not hold it.
 *
 * Covers spec-registry: MEM-15 (the four-rung ladder, forbidden at the end of
 * it, neutral for an unnamed operation, and the cacheability of each rung).
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[RunTestsInSeparateProcesses]
class SessionAccessControlTest extends WorkflowExecutionTestBase {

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
   * A session owned by $owner.
   */
  private FlowDropSessionInterface $session;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Burn uid 1: the superuser bypasses every access check, which would
    // make each assertion below pass vacuously.
    $this->createUser();

    $this->workflow = $this->createWorkflow('session_access', [], []);
    $this->owner = $this->createUser([]);
    $this->session = $this->createSessionOwnedBy((int) $this->owner->id());
  }

  /**
   * Creates an idle session owned by the given uid.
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
      'name' => 'Session access fixture',
      'status' => SessionStatus::Idle->value,
      'uid' => $uid,
      'metadata' => '{}',
    ]);
    $session->save();
    return $session;
  }

  /**
   * Builds a uid-0 account holding exactly the given permissions.
   *
   * Anonymous cannot be produced by createUser(), and the point of these
   * cases is an account whose id() is 0 while it still carries the "own"
   * permission a site may hand to the anonymous role.
   *
   * @param string[] $permissions
   *   The permissions the anonymous account holds.
   *
   * @return \Drupal\Core\Session\AccountInterface
   *   The uid-0 account.
   */
  private function anonymousHolding(array $permissions): AccountInterface {
    $anonymous = $this->prophesize(AccountInterface::class);
    $anonymous->id()->willReturn(0);
    $anonymous->hasPermission(Argument::any())->willReturn(FALSE);
    foreach ($permissions as $permission) {
      $anonymous->hasPermission($permission)->willReturn(TRUE);
    }
    return $anonymous->reveal();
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
      ->getAccessControlHandler('flowdrop_session');
    $result = $handler->createAccess(NULL, $account, [], TRUE);
    $this->assertInstanceOf(AccessResultInterface::class, $result);
    return $result;
  }

  /**
   * The "administer flowdrop" bypass opens every operation, and only it.
   *
   * This is the outermost bypass — if it leaks, no arm below it matters.
   */
  public function testAdministerFlowDropBypassIsBothDirections(): void {
    $superAdmin = $this->createUser(['administer flowdrop']);
    $nobody = $this->createUser([]);

    foreach (['view', 'update', 'delete'] as $operation) {
      $this->assertTrue(
        $this->session->access($operation, $superAdmin),
        sprintf('"administer flowdrop" grants %s on a foreign session.', $operation),
      );
      $this->assertFalse(
        $this->session->access($operation, $nobody),
        sprintf('Without any permission, %s is denied on a foreign session.', $operation),
      );
    }

    $this->assertTrue($this->createAccess($superAdmin)->isAllowed());
    $this->assertFalse($this->createAccess($nobody)->isAllowed());
  }

  /**
   * The entity-type admin permission opens every operation, and only it.
   *
   * The deny side uses an account holding the OTHER module's admin
   * permission, so the assertion cannot pass by accident through the
   * bypass above it.
   */
  public function testEntityTypeAdminBypassIsBothDirections(): void {
    $sessionAdmin = $this->createUser(['administer flowdrop_session']);
    $foreignAdmin = $this->createUser(['administer flowdrop_workflow_snapshot']);

    foreach (['view', 'update', 'delete'] as $operation) {
      $this->assertTrue(
        $this->session->access($operation, $sessionAdmin),
        sprintf('"administer flowdrop_session" grants %s on a foreign session.', $operation),
      );
      $this->assertFalse(
        $this->session->access($operation, $foreignAdmin),
        sprintf('An unrelated admin permission must not grant %s.', $operation),
      );
    }

    $this->assertTrue($this->createAccess($sessionAdmin)->isAllowed());
    $this->assertFalse($this->createAccess($foreignAdmin)->isAllowed());
  }

  /**
   * The view arm: any grants, own is scoped to the owner, none forbids.
   */
  public function testViewArmOwnAnyAndNone(): void {
    $viewAny = $this->createUser(['view any flowdrop_session']);
    $viewOwnStranger = $this->createUser(['view own flowdrop_session']);
    $viewOwnOwner = $this->createUser(['view own flowdrop_session']);
    $ownSession = $this->createSessionOwnedBy((int) $viewOwnOwner->id());
    $nobody = $this->createUser([]);

    $this->assertTrue(
      $this->session->access('view', $viewAny),
      '"view any" reads a foreign session.',
    );
    $this->assertTrue(
      $ownSession->access('view', $viewOwnOwner),
      '"view own" reads the holder\'s own session.',
    );
    $this->assertFalse(
      $this->session->access('view', $viewOwnStranger),
      '"view own" must NOT read another user\'s session.',
    );
    $this->assertFalse(
      $this->session->access('view', $nobody),
      'No session permission means no read at all.',
    );
  }

  /**
   * The update arm: ownership alone grants it, a stranger never gets it.
   *
   * Covers spec-registry: MEM-9 (driving a session is a write).
   */
  public function testUpdateArmOwnershipAndEditAny(): void {
    $editAny = $this->createUser(['edit any flowdrop_session']);
    $stranger = $this->createUser(['view any flowdrop_session', 'edit own flowdrop_session']);

    $this->assertTrue(
      $this->session->access('update', $this->owner),
      'Ownership alone grants update — no "edit own" required.',
    );
    $this->assertTrue(
      $this->session->access('update', $editAny),
      '"edit any" drives a foreign session.',
    );
    $this->assertFalse(
      $this->session->access('update', $stranger),
      'A non-owner holding view-any + edit-own is refused update.',
    );
  }

  /**
   * Uid 0 never owns a uid-0 session — anonymous is not an identity.
   *
   * EntityOwnerTrait reports 0 for anonymous, so an owner check accepting
   * 0 would hand every anonymous visitor write access to every
   * anonymous-owned conversation, and with it one shared per-user memory
   * bucket.
   *
   * Covers spec-registry: MEM-9 (driving a session is a write).
   */
  public function testAnonymousNeverOwnsAnAnonymousSession(): void {
    $anonymousSession = $this->createSessionOwnedBy(0);

    $anonymous = $this->anonymousHolding([
      'view own flowdrop_session',
      'execute session workflow',
    ]);

    $this->assertFalse(
      $anonymousSession->access('update', $anonymous),
      'Anonymous never holds update through ownership.',
    );

    // The same session is updatable by a real owner, so the assertion
    // above is about uid 0 and not about the fixture.
    $realOwned = $this->createSessionOwnedBy((int) $this->owner->id());
    $this->assertTrue($realOwned->access('update', $this->owner));
  }

  /**
   * Uid 0 does not read a uid-0 session through "view own".
   *
   * The view arm compares owner ids exactly as the update arm does, so it
   * needs the same `> 0` guard. Without it, `0 === 0` holds and any site
   * that grants "view own flowdrop_session" to the anonymous role — the
   * obvious configuration for a public chat — lets every visitor read
   * every other visitor's conversation.
   *
   * Covers spec-registry: MEM-9 (uid 0 is not an identity).
   */
  public function testAnonymousDoesNotViewAnAnonymousSession(): void {
    $anonymousSession = $this->createSessionOwnedBy(0);

    $this->assertFalse(
      $anonymousSession->access('view', $this->anonymousHolding(['view own flowdrop_session'])),
      'Uid 0 never reads a uid-0 session through ownership.',
    );

    // The guard is narrow: a real owner with the same permission still
    // reads their own session.
    $realOwner = $this->createUser(['view own flowdrop_session']);
    $this->assertTrue(
      $this->createSessionOwnedBy((int) $realOwner->id())->access('view', $realOwner),
      'A positive-uid owner still reads their own session.',
    );
  }

  /**
   * Uid 0 does not delete a uid-0 session through "delete own".
   *
   * Same guard, worse consequence: this arm destroys the conversation
   * rather than disclosing it.
   *
   * Covers spec-registry: MEM-9 (uid 0 is not an identity).
   */
  public function testAnonymousDoesNotDeleteAnAnonymousSession(): void {
    $anonymousSession = $this->createSessionOwnedBy(0);

    $this->assertFalse(
      $anonymousSession->access('delete', $this->anonymousHolding(['delete own flowdrop_session'])),
      'Uid 0 never deletes a uid-0 session through ownership.',
    );

    $realOwner = $this->createUser(['delete own flowdrop_session']);
    $this->assertTrue(
      $this->createSessionOwnedBy((int) $realOwner->id())->access('delete', $realOwner),
      'A positive-uid owner still deletes their own session.',
    );
  }

  /**
   * The delete arm: any grants, own is scoped to the owner, none forbids.
   */
  public function testDeleteArmOwnAnyAndNone(): void {
    $deleteAny = $this->createUser(['delete any flowdrop_session']);
    $deleteOwnStranger = $this->createUser(['delete own flowdrop_session']);
    $deleteOwnOwner = $this->createUser(['delete own flowdrop_session']);
    $ownSession = $this->createSessionOwnedBy((int) $deleteOwnOwner->id());

    $this->assertTrue(
      $this->session->access('delete', $deleteAny),
      '"delete any" removes a foreign session.',
    );
    $this->assertTrue(
      $ownSession->access('delete', $deleteOwnOwner),
      '"delete own" removes the holder\'s own session.',
    );
    $this->assertFalse(
      $this->session->access('delete', $deleteOwnStranger),
      '"delete own" must NOT remove another user\'s session.',
    );
    $this->assertFalse(
      $this->session->access('delete', $this->owner),
      'Ownership alone does not grant delete — only update is ownership-reachable.',
    );
  }

  /**
   * An unknown operation is neutral, i.e. denied for everyone but admins.
   */
  public function testUnknownOperationIsNeutral(): void {
    $viewAny = $this->createUser(['view any flowdrop_session']);
    $superAdmin = $this->createUser(['administer flowdrop']);

    $result = $this->session->access('archive', $viewAny, TRUE);
    $this->assertTrue($result->isNeutral(), 'An unknown operation falls through to neutral.');
    $this->assertFalse($result->isAllowed());

    $this->assertTrue(
      $this->session->access('archive', $superAdmin),
      'The bypass runs before the operation switch, so admins still pass.',
    );
  }

  /**
   * A non-session entity handed to this handler is neutral, not allowed.
   *
   * The guard is the reason a mis-registered handler fails closed rather
   * than granting on an entity whose ownership it cannot read.
   */
  public function testForeignEntityTypeIsNeutral(): void {
    $viewAny = $this->createUser(['view any flowdrop_session']);
    $snapshot = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_workflow_snapshot')
      ->create([
        'label' => 'Not a session',
        'workflow_id' => 'session_access',
        'execution_id' => 'exec_not_a_session',
        'uid' => (int) $viewAny->id(),
      ]);
    $snapshot->save();

    $handler = $this->container->get('entity_type.manager')
      ->getAccessControlHandler('flowdrop_session');
    $result = $handler->access($snapshot, 'view', $viewAny, TRUE);
    $this->assertInstanceOf(AccessResultInterface::class, $result);
    $this->assertTrue($result->isNeutral(), 'A non-session entity yields neutral.');
  }

  /**
   * Create access: three grants, and a forbidden default.
   */
  public function testCreateAccessArms(): void {
    $this->assertTrue($this->createAccess($this->createUser(['administer flowdrop']))->isAllowed());
    $this->assertTrue($this->createAccess($this->createUser(['administer flowdrop_session']))->isAllowed());
    $this->assertTrue($this->createAccess($this->createUser(['create flowdrop_session']))->isAllowed());

    // A user who may read and even drive sessions still may not create
    // one: the create grant is its own permission.
    $reader = $this->createUser(['view any flowdrop_session', 'edit any flowdrop_session']);
    $this->assertTrue($this->createAccess($reader)->isForbidden());
  }

  /**
   * The owner arms carry per-user cacheability; the bypasses do not.
   *
   * A wrong cache context on an access result is itself a disclosure bug:
   * an owner-scoped decision cached without "user" is served to the next
   * account with the same permissions.
   */
  public function testOwnershipResultsAreCachedPerUser(): void {
    $result = $this->session->access('update', $this->owner, TRUE);
    // A decision that is not cacheable at all cannot carry a context, so
    // asserting the shape here is part of asserting the cacheability.
    $this->assertInstanceOf(CacheableDependencyInterface::class, $result,
      'The ownership decision must be a cacheable access result.');
    $contexts = $result->getCacheContexts();
    $this->assertContains('user', $contexts, 'The ownership decision varies per user.');
    $this->assertContains('user.permissions', $contexts);
    $this->assertContains(
      'flowdrop_session:' . $this->session->id(),
      $result->getCacheTags(),
      'The decision is invalidated when the session (and so its owner) changes.',
    );

    $superAdmin = $this->createUser(['administer flowdrop']);
    $bypass = $this->session->access('update', $superAdmin, TRUE);
    $this->assertInstanceOf(CacheableDependencyInterface::class, $bypass,
      'The bypass decision must be a cacheable access result.');
    $this->assertContains('user.permissions', $bypass->getCacheContexts());
    $this->assertNotContains(
      'user',
      $bypass->getCacheContexts(),
      'A permission-only decision must not be needlessly split per user.',
    );
  }

  /**
   * The owner field stays with the edit-any/administer tier.
   *
   * Ownership alone grants entity update so the turn route works, but
   * update also opens the edit form and any generic PATCH surface. Writing
   * the owner field re-binds the session's memory principal and hands
   * future turns to another account.
   *
   * Covers spec-registry: MEM-9 (driving a session is a write).
   */
  public function testOwnerFieldClampAcrossTheTiers(): void {
    $uid = $this->session->get('uid');

    // Denied: the owner, who nonetheless holds entity update.
    $this->assertTrue($this->session->access('update', $this->owner));
    $this->assertFalse($uid->access('edit', $this->owner), 'The owner may not re-home the session.');

    // Allowed: each of the three tiers named by the clamp.
    foreach ([
      'administer flowdrop',
      'administer flowdrop_session',
      'edit any flowdrop_session',
    ] as $permission) {
      $this->assertTrue(
        $uid->access('edit', $this->createUser([$permission])),
        sprintf('"%s" keeps the owner field.', $permission),
      );
    }

    // The clamp is scoped to the owner field and to the edit operation:
    // other fields keep the default update reach for the owner.
    $this->assertTrue(
      $this->session->get('name')->access('edit', $this->owner),
      'The clamp must not spill onto other fields.',
    );
    $this->assertTrue(
      $uid->access('view', $this->owner),
      'The clamp is on edit, not on reading the owner field.',
    );
  }

}
