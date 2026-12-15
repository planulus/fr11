<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface;
use Drupal\user\EntityOwnerInterface;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Pins every arm of snapshot entity access, allow AND deny.
 *
 * A snapshot stores what a run actually carried — node outputs and the
 * initial input, i.e. whatever the user fed the workflow. The own/any
 * split on this handler is the read boundary between users' runs, and the
 * two permission bypasses in front of it ("administer flowdrop", then
 * "administer flowdrop_workflow_snapshot") are disclosure paths of their
 * own. Every arm is asserted in both directions.
 *
 * `SnapshotAccessTest` covers the route and list-API surfaces that sit on
 * top of this handler; this test covers the handler itself.
 *
 * Covers spec-registry: MEM-15 (the same ladder on the snapshot handler,
 * whose ownership guard sits after the two admin rungs rather than before).
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[RunTestsInSeparateProcesses]
class SnapshotAccessControlTest extends WorkflowExecutionTestBase {

  use ProphecyTrait;
  use UserCreationTrait;

  /**
   * The snapshot owner.
   */
  private AccountInterface $owner;

  /**
   * A snapshot owned by $owner.
   */
  private FlowDropWorkflowSnapshotInterface $snapshot;

  /**
   * The operations and the permission verb each one uses.
   *
   * @var array<string, string>
   */
  private const OPERATIONS = [
    'view' => 'view',
    'update' => 'edit',
    'delete' => 'delete',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Burn uid 1: the superuser bypasses every access check, which would
    // make each assertion below pass vacuously.
    $this->createUser();

    $this->owner = $this->createUser([]);
    $this->snapshot = $this->createSnapshot('exec_owned', (int) $this->owner->id());
  }

  /**
   * Creates and saves a snapshot owned by the given user id.
   *
   * @param string $executionId
   *   The execution id.
   * @param int $ownerId
   *   The owning user id.
   *
   * @return \Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface
   *   The saved snapshot.
   */
  private function createSnapshot(string $executionId, int $ownerId): FlowDropWorkflowSnapshotInterface {
    $snapshot = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_workflow_snapshot')
      ->create([
        'label' => 'Snapshot ' . $executionId,
        'workflow_id' => 'test_workflow',
        'workflow_version' => '1.0',
        'snapshot_status' => 'completed',
        'execution_id' => $executionId,
        'uid' => $ownerId,
      ]);
    $snapshot->save();
    $this->assertInstanceOf(FlowDropWorkflowSnapshotInterface::class, $snapshot);
    return $snapshot;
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
      ->getAccessControlHandler('flowdrop_workflow_snapshot');
    $result = $handler->createAccess(NULL, $account, [], TRUE);
    $this->assertInstanceOf(AccessResultInterface::class, $result);
    return $result;
  }

  /**
   * The "administer flowdrop" bypass opens every operation, and only it.
   */
  public function testAdministerFlowDropBypassIsBothDirections(): void {
    $superAdmin = $this->createUser(['administer flowdrop']);
    $nobody = $this->createUser([]);

    foreach (array_keys(self::OPERATIONS) as $operation) {
      $this->assertTrue(
        $this->snapshot->access($operation, $superAdmin),
        sprintf('"administer flowdrop" grants %s on a foreign snapshot.', $operation),
      );
      $this->assertFalse(
        $this->snapshot->access($operation, $nobody),
        sprintf('Without any permission, %s is denied.', $operation),
      );
    }

    $this->assertTrue($this->createAccess($superAdmin)->isAllowed());
    $this->assertFalse($this->createAccess($nobody)->isAllowed());
  }

  /**
   * The entity-type admin permission opens every operation, and only it.
   */
  public function testEntityTypeAdminBypassIsBothDirections(): void {
    $snapshotAdmin = $this->createUser(['administer flowdrop_workflow_snapshot']);
    $foreignAdmin = $this->createUser(['administer flowdrop runtime']);

    foreach (array_keys(self::OPERATIONS) as $operation) {
      $this->assertTrue(
        $this->snapshot->access($operation, $snapshotAdmin),
        sprintf('"administer flowdrop_workflow_snapshot" grants %s.', $operation),
      );
      $this->assertFalse(
        $this->snapshot->access($operation, $foreignAdmin),
        sprintf('An unrelated admin permission must not grant %s.', $operation),
      );
    }

    $this->assertTrue($this->createAccess($snapshotAdmin)->isAllowed());
    $this->assertFalse($this->createAccess($foreignAdmin)->isAllowed());
  }

  /**
   * Each operation: "any" grants, "own" is scoped, neither forbids.
   *
   * The cross-product also proves the arms do not bleed: a "delete any"
   * holder must not thereby read the snapshot's stored payload.
   */
  public function testOwnAnyAndNoneAcrossEveryOperation(): void {
    foreach (self::OPERATIONS as $operation => $verb) {
      $anyScoped = $this->createUser([sprintf('%s any flowdrop_workflow_snapshot', $verb)]);
      $ownScoped = $this->createUser([sprintf('%s own flowdrop_workflow_snapshot', $verb)]);
      $ownSnapshot = $this->createSnapshot('exec_' . $verb, (int) $ownScoped->id());
      $nobody = $this->createUser([]);

      $this->assertTrue(
        $this->snapshot->access($operation, $anyScoped),
        sprintf('"%s any" grants %s on a foreign snapshot.', $verb, $operation),
      );
      $this->assertTrue(
        $ownSnapshot->access($operation, $ownScoped),
        sprintf('"%s own" grants %s on the holder\'s own snapshot.', $verb, $operation),
      );
      $this->assertFalse(
        $this->snapshot->access($operation, $ownScoped),
        sprintf('"%s own" must NOT grant %s on a foreign snapshot.', $verb, $operation),
      );
      $this->assertFalse(
        $this->snapshot->access($operation, $nobody),
        sprintf('No snapshot permission means no %s.', $operation),
      );

      foreach (array_keys(self::OPERATIONS) as $other) {
        if ($other !== $operation) {
          $this->assertFalse(
            $this->snapshot->access($other, $anyScoped),
            sprintf('"%s any" must not also grant %s.', $verb, $other),
          );
        }
      }
    }
  }

  /**
   * Uid 0 owns nothing: every "own" arm refuses an anonymous snapshot.
   *
   * A snapshot carries what a run was fed and what each node emitted, and
   * anonymous runs stamp owner 0. All three arms compare owner ids, so a
   * bare equality makes `0 === 0` true and a site granting any "own
   * snapshot" permission to the anonymous role lets every visitor read,
   * edit and delete every other visitor's run.
   *
   * Covers spec-registry: MEM-9 (uid 0 is not an identity).
   */
  public function testAnonymousOwnsNoSnapshotOnAnyArm(): void {
    $anonymousSnapshot = $this->createSnapshot('exec_anon', 0);

    foreach (self::OPERATIONS as $operation => $verb) {
      $permission = sprintf('%s own flowdrop_workflow_snapshot', $verb);

      $anonymous = $this->prophesize(AccountInterface::class);
      $anonymous->id()->willReturn(0);
      $anonymous->hasPermission(Argument::any())->willReturn(FALSE);
      $anonymous->hasPermission($permission)->willReturn(TRUE);

      $this->assertFalse(
        $anonymousSnapshot->access($operation, $anonymous->reveal()),
        sprintf('Uid 0 never holds %s on a uid-0 snapshot through ownership.', $operation),
      );

      // The guard is narrow: a real owner with the same permission keeps
      // the operation on their own snapshot.
      $realOwner = $this->createUser([$permission]);
      $ownSnapshot = $this->createSnapshot('exec_real_' . $verb, (int) $realOwner->id());
      $this->assertTrue(
        $ownSnapshot->access($operation, $realOwner),
        sprintf('A positive-uid owner still holds %s on their own snapshot.', $operation),
      );
    }
  }

  /**
   * An unknown operation is neutral, i.e. denied for everyone but admins.
   */
  public function testUnknownOperationIsNeutral(): void {
    $viewAny = $this->createUser(['view any flowdrop_workflow_snapshot']);

    $result = $this->snapshot->access('archive', $viewAny, TRUE);
    $this->assertTrue($result->isNeutral(), 'An unknown operation falls through to neutral.');
    $this->assertFalse($result->isAllowed());

    $this->assertTrue(
      $this->snapshot->access('archive', $this->createUser(['administer flowdrop'])),
      'The bypass runs before the operation switch.',
    );
  }

  /**
   * An entity with no owner field is neutral, not allowed.
   *
   * Every arm below the bypasses compares owner ids, so an entity that
   * cannot report one must fall through rather than be granted.
   */
  public function testEntityWithoutOwnershipIsNeutral(): void {
    $viewAny = $this->createUser(['view any flowdrop_workflow_snapshot']);
    // A user entity is a content entity that is deliberately NOT an
    // EntityOwnerInterface — it has no owner to compare against.
    $unowned = $this->createUser([]);
    $this->assertInstanceOf(EntityInterface::class, $unowned);
    $this->assertNotInstanceOf(EntityOwnerInterface::class, $unowned);

    $handler = $this->container->get('entity_type.manager')
      ->getAccessControlHandler('flowdrop_workflow_snapshot');
    $result = $handler->access($unowned, 'view', $viewAny, TRUE);
    $this->assertInstanceOf(AccessResultInterface::class, $result);
    $this->assertTrue($result->isNeutral(), 'An entity with no owner yields neutral.');

    // The bypasses run first, so the guard is genuinely below them.
    $bypass = $handler->access($unowned, 'view', $this->createUser(['administer flowdrop']), TRUE);
    $this->assertInstanceOf(AccessResultInterface::class, $bypass);
    $this->assertTrue($bypass->isAllowed());
  }

  /**
   * Create access: the two admin tiers only.
   *
   * Snapshots are written programmatically by a run, so no "create own"
   * grant exists — a user holding every own/any permission still cannot
   * forge one.
   */
  public function testCreateAccessArms(): void {
    $this->assertTrue($this->createAccess($this->createUser(['administer flowdrop']))->isAllowed());
    $this->assertTrue(
      $this->createAccess($this->createUser(['administer flowdrop_workflow_snapshot']))->isAllowed(),
    );

    $wellStocked = $this->createUser([
      'view any flowdrop_workflow_snapshot',
      'edit any flowdrop_workflow_snapshot',
      'delete any flowdrop_workflow_snapshot',
    ]);
    $this->assertFalse(
      $this->createAccess($wellStocked)->isAllowed(),
      'Own/any permissions do not add up to a create grant.',
    );
  }

  /**
   * The ownership arms are cached per user; the bypasses are not.
   *
   * A wrong cache context on an access result is itself a disclosure bug:
   * an owner-scoped decision cached without "user" is served to the next
   * account carrying the same permissions.
   */
  public function testOwnershipResultsAreCachedPerUser(): void {
    foreach (self::OPERATIONS as $operation => $verb) {
      $ownScoped = $this->createUser([sprintf('%s own flowdrop_workflow_snapshot', $verb)]);
      $ownSnapshot = $this->createSnapshot('exec_cache_' . $verb, (int) $ownScoped->id());

      $result = $ownSnapshot->access($operation, $ownScoped, TRUE);
      // A decision that is not cacheable at all cannot carry a context, so
      // asserting the shape here is part of asserting the cacheability.
      $this->assertInstanceOf(CacheableDependencyInterface::class, $result,
        sprintf('The %s ownership decision must be a cacheable access result.', $operation));
      $contexts = $result->getCacheContexts();
      $this->assertContains('user', $contexts, sprintf('%s varies per user.', $operation));
      $this->assertContains('user.permissions', $contexts);
      $this->assertContains(
        'flowdrop_workflow_snapshot:' . $ownSnapshot->id(),
        $result->getCacheTags(),
        'The decision is invalidated when the snapshot changes owner.',
      );
    }

    $bypass = $this->snapshot->access('view', $this->createUser(['administer flowdrop']), TRUE);
    $this->assertInstanceOf(CacheableDependencyInterface::class, $bypass,
      'The bypass decision must be a cacheable access result.');
    $this->assertNotContains(
      'user',
      $bypass->getCacheContexts(),
      'A permission-only decision must not be needlessly split per user.',
    );
  }

}
