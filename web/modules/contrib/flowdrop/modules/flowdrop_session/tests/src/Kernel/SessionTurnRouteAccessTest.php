<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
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
 * Pins the trust model on the canonical session turn route.
 *
 * A turn WRITES to the session and runs under the OWNER's identity — the
 * owner's `user` memory scope included — so the route is gated on the
 * entity's `update` operation, not `view`. Two halves have to hold at
 * once, and each is a release blocker on its own:
 *
 * - An observer holding "view any flowdrop_session" (+ the execute
 *   capability) must NOT reach another user's turn.
 * - An ordinary chat user must still reach their OWN turn, without
 *   holding "edit own flowdrop_session" — no shipped role grants it, so
 *   requiring it would lock every chat user out of their conversation.
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[RunTestsInSeparateProcesses]
class SessionTurnRouteAccessTest extends WorkflowExecutionTestBase {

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

    $this->workflow = $this->createStateGraphWorkflow('turn_route_access', [
      $this->node('chat_input.1', 'chat_input', [], [
        'name' => 'Chat Input',
        'category' => 'input',
      ]),
      $this->node('chat_output.1', 'chat_output', [], [
        'name' => 'Chat Output',
        'category' => 'output',
      ]),
    ], [
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
    ]);

    // The permission set an ordinary chat user actually has: see and run
    // their own sessions. Deliberately NO "edit own flowdrop_session".
    $this->owner = $this->createUser([
      'view own flowdrop_session',
      'execute session workflow',
    ]);
    $this->session = $this->createSessionOwnedBy((int) $this->owner->id());
  }

  /**
   * Creates an idle session owned by the given uid.
   */
  private function createSessionOwnedBy(int $uid): FlowDropSessionInterface {
    $session = FlowDropSession::create([
      'workflow_id' => $this->workflow->id(),
      'name' => 'Turn route fixture',
      'status' => SessionStatus::Idle->value,
      'uid' => $uid,
      'metadata' => '{}',
    ]);
    $session->save();
    return $session;
  }

  /**
   * The turn route is gated on update, keeps execute + CSRF.
   *
   * The access rules below mean nothing if the route asks for `view`.
   *
   * Covers spec-registry: MEM-9 (driving a session is a write).
   */
  public function testTurnRouteRequiresUpdateAccess(): void {
    $route = $this->container->get('router.route_provider')
      ->getRouteByName('flowdrop_session.api.session.turn');

    $this->assertSame('flowdrop_session.update', $route->getRequirement('_entity_access'));
    $this->assertSame(
      'execute session workflow+administer flowdrop',
      $route->getRequirement('_permission'),
    );
    $this->assertSame('TRUE', $route->getRequirement('_csrf_request_header_token'));
  }

  /**
   * An owner reaches their own turn without any edit permission.
   *
   * Covers spec-registry: MEM-9 (driving a session is a write).
   */
  public function testOwnerHoldsUpdateOnTheirOwnSession(): void {
    $this->assertTrue(
      $this->session->access('update', $this->owner),
      'A session owner may update their own session without "edit own".',
    );
  }

  /**
   * A view-only observer is refused the turn — this is the 403 case.
   *
   * "view any flowdrop_session" is an observer permission; combined with
   * the execute capability it used to be enough to run someone else's
   * conversation (and, through it, read their per-user memory).
   *
   * Covers spec-registry: MEM-9 (driving a session is a write).
   */
  public function testObserverIsForbiddenOnAnotherUsersSession(): void {
    $observer = $this->createUser([
      'view any flowdrop_session',
      'execute session workflow',
    ]);

    $this->assertTrue(
      $this->session->access('view', $observer),
      'The observer can still SEE the session — only the turn is refused.',
    );
    $this->assertFalse(
      $this->session->access('update', $observer),
      'An observer with view-any + execute is refused the turn route.',
    );
  }

  /**
   * A non-owner needs "edit any" to drive someone else's session.
   *
   * Covers spec-registry: MEM-9 (driving a session is a write).
   */
  public function testEditAnyHolderMayUpdateForeignSession(): void {
    $supervisor = $this->createUser([
      'view any flowdrop_session',
      'edit any flowdrop_session',
      'execute session workflow',
    ]);

    $this->assertTrue($this->session->access('update', $supervisor));
  }

  /**
   * Update-through-ownership does not include re-homing the session.
   *
   * Ownership alone grants entity `update` so the turn route works, but
   * `update` also opens the entity edit form and any generic PATCH surface.
   * Writing the owner field re-binds the session's per-user memory
   * principal and hands future turns to another account, so it stays with
   * the edit-any/administer tier.
   *
   * Covers spec-registry: MEM-9 (driving a session is a write).
   */
  public function testOwnerMayNotReassignTheOwnerField(): void {
    $this->assertTrue(
      $this->session->access('update', $this->owner),
      'The clamp must bite an account that HOLDS entity update.',
    );
    $this->assertFalse(
      $this->session->get('uid')->access('edit', $this->owner),
      'Update through ownership must not include writing the owner field.',
    );

    $supervisor = $this->createUser(['edit any flowdrop_session']);
    $this->assertTrue(
      $this->session->get('uid')->access('edit', $supervisor),
      'The edit-any tier keeps the owner field.',
    );
  }

  /**
   * Anonymous is not an owner: uid 0 does not "own" a uid-0 session.
   *
   * EntityOwnerTrait reports 0 for anonymous, so an owner check accepting
   * 0 would give every anonymous visitor write access to every
   * anonymous-owned conversation — one shared session, one shared
   * per-user memory bucket.
   *
   * Covers spec-registry: MEM-9 (driving a session is a write).
   */
  public function testAnonymousIsNotOwnerOfAnAnonymousSession(): void {
    $anonymousSession = $this->createSessionOwnedBy(0);

    // A uid-0 account carrying the chat permissions — the most permissive
    // anonymous a site could configure.
    $anonymous = $this->prophesize(AccountInterface::class);
    $anonymous->id()->willReturn(0);
    $anonymous->hasPermission(Argument::any())->willReturn(FALSE);
    $anonymous->hasPermission('view own flowdrop_session')->willReturn(TRUE);
    $anonymous->hasPermission('execute session workflow')->willReturn(TRUE);

    $this->assertFalse(
      $anonymousSession->access('update', $anonymous->reveal()),
      'Anonymous never holds update through ownership.',
    );
  }

}
