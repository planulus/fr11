<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Kernel;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop\Access\OwnerQueryAccess;
use Drupal\flowdrop_stategraph\Checkpointer\EntityCheckpointer;
use Drupal\flowdrop_stategraph\DTO\Checkpoint;
use Drupal\flowdrop_stategraph\DTO\GraphState;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Pins that list queries honour "view own" for the owned FlowDrop types.
 *
 * Jobs, pipelines, sessions and checkpoints grant `view` per entity by
 * ownership. An entity query with accessCheck(TRUE) lists only the rows the
 * viewer may view, counts included; accessCheck(FALSE) is the runtime lookup
 * and still sees every row.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
#[RunTestsInSeparateProcesses]
#[CoversClass(OwnerQueryAccess::class)]
final class OwnerScopedListQueryTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'options',
    'text',
    'flowdrop_ui_components',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_job',
    'flowdrop_workflow',
    'flowdrop_pipeline',
    'flowdrop_orchestration',
    'flowdrop_runtime',
    'flowdrop_session',
    'flowdrop_stategraph',
  ];

  /**
   * The owner A.
   */
  private AccountInterface $ownerA;

  /**
   * The owner B.
   */
  private AccountInterface $ownerB;

  /**
   * Row ids per entity type, keyed by "a", "b" and "anon" (uid 0).
   *
   * @var array<string, array<string, int>>
   */
  private array $rows = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('flowdrop_job');
    $this->installEntitySchema('flowdrop_pipeline');
    $this->installEntitySchema('flowdrop_session');
    $this->installEntitySchema('state_checkpoint');
    $this->installConfig(['system', 'flowdrop_stategraph']);

    // Burn uid 1: the superuser bypasses every access check.
    $this->createUser();
    $this->ownerA = $this->createUser();
    $this->ownerB = $this->createUser();

    $manager = $this->container->get('entity_type.manager');
    $owners = [
      'a' => (int) $this->ownerA->id(),
      'b' => (int) $this->ownerB->id(),
      'anon' => 0,
    ];
    foreach ($owners as $key => $uid) {
      $values = [
        'flowdrop_job' => [
          'bundle' => 'default',
          'label' => 'Job ' . $key,
          'node_type_id' => 'text_output',
          'status' => 'idle',
          'metadata' => '{}',
          'uid' => $uid,
        ],
        'flowdrop_pipeline' => [
          'bundle' => 'default',
          'label' => 'Pipeline ' . $key,
          'status' => 'completed',
          'job_id' => [],
          'uid' => $uid,
        ],
        'flowdrop_session' => [
          'workflow_id' => 'wf',
          'name' => 'Session ' . $key,
          'status' => 'idle',
          'metadata' => '{}',
          'uid' => $uid,
        ],
        'state_checkpoint' => [
          'checkpoint_id' => 'cp_' . $key,
          'thread_id' => 'thread_' . $key,
          'node_id' => 'node',
          'state_data' => '{}',
          'metadata' => '{}',
          'uid' => $uid,
        ],
      ];
      foreach ($values as $type => $fields) {
        $entity = $manager->getStorage($type)->create($fields);
        $entity->save();
        $this->rows[$type][$key] = (int) $entity->id();
      }
    }
  }

  /**
   * The owned types with the permissions the access handler reads.
   *
   * @return array<string, array{string, string, string, string}>
   *   Entity type, view own, view any and the type admin permission.
   */
  public static function typeProvider(): array {
    $rows = [];
    foreach (['job' => 'flowdrop_job', 'pipeline' => 'flowdrop_pipeline'] as $key => $type) {
      $rows[$key] = [$type, "view own $type", "view any $type", "administer $type types"];
    }
    $rows['session'] = [
      'flowdrop_session',
      'view own flowdrop_session',
      'view any flowdrop_session',
      'administer flowdrop_session',
    ];
    $rows['checkpoint'] = [
      'state_checkpoint',
      'view own state_checkpoint',
      'view any state_checkpoint',
      'administer flowdrop_stategraph',
    ];
    return $rows;
  }

  /**
   * Lists the row keys an access-checked query returns, and its count.
   *
   * @return array{string[], int}
   *   The sorted row keys and the count.
   */
  private function visible(string $type, bool $accessCheck): array {
    $storage = $this->container->get('entity_type.manager')->getStorage($type);
    $ids = $storage->getQuery()->accessCheck($accessCheck)->execute();
    $count = $storage->getQuery()->accessCheck($accessCheck)->count()->execute();
    $byId = array_flip(array_map('strval', $this->rows[$type]));
    $keys = array_map(static fn ($id): string => $byId[(string) $id], array_values($ids));
    sort($keys);
    return [$keys, (int) $count];
  }

  /**
   * Switches to a user holding exactly the given permissions.
   *
   * @param string[] $permissions
   *   The permissions.
   */
  private function actAs(array $permissions): AccountInterface {
    $account = $this->createUser($permissions);
    $this->setCurrentUser($account);
    return $account;
  }

  /**
   * Asserts the keys and count for the current user.
   *
   * @param string $type
   *   The entity type.
   * @param string[] $expected
   *   The expected row keys.
   * @param string $message
   *   The failure message.
   */
  private function assertVisible(string $type, array $expected, string $message): void {
    [$keys, $count] = $this->visible($type, TRUE);
    $this->assertSame($expected, $keys, $message);
    $this->assertSame(count($expected), $count, $message . ' (count)');
  }

  /**
   * Owner A with "view own" sees exactly A's row.
   */
  #[DataProvider('typeProvider')]
  public function testOwnerSeesOnlyOwnRow(string $type, string $own): void {
    $this->setCurrentUser($this->grantTo($this->ownerA, [$own]));
    $this->assertVisible($type, ['a'], 'owner A');

    $this->setCurrentUser($this->grantTo($this->ownerB, [$own]));
    $this->assertVisible($type, ['b'], 'owner B');
  }

  /**
   * View any, the type admin permission and administer flowdrop see all.
   */
  #[DataProvider('typeProvider')]
  public function testBypassPermissionsSeeAllRows(string $type, string $own, string $any, string $admin): void {
    foreach ([$any, $admin, 'administer flowdrop'] as $permission) {
      $this->actAs([$permission]);
      $this->assertVisible($type, ['a', 'anon', 'b'], $permission);
    }
  }

  /**
   * Lists and counts of the type vary per user, not only per permission set.
   *
   * The admin lists and the dashboard counts both take the entity type's list
   * cache contexts, so two users with the same roles never share a list.
   */
  #[DataProvider('typeProvider')]
  public function testListsVaryPerUser(string $type): void {
    $entityTypeManager = $this->container->get('entity_type.manager');
    $this->assertInstanceOf(EntityTypeManagerInterface::class, $entityTypeManager);
    $definition = $entityTypeManager->getDefinition($type);
    $this->assertInstanceOf(EntityTypeInterface::class, $definition);
    $this->assertContains('user', $definition->getListCacheContexts());
  }

  /**
   * An account with none of those permissions lists nothing.
   */
  #[DataProvider('typeProvider')]
  public function testNoPermissionSeesNoRows(string $type): void {
    $this->actAs([]);
    $this->assertVisible($type, [], 'no permission');
  }

  /**
   * Without the access check the query is a runtime lookup and sees all.
   */
  #[DataProvider('typeProvider')]
  public function testWithoutAccessCheckSeesAllRows(string $type, string $own): void {
    $this->actAs([$own]);
    [$keys, $count] = $this->visible($type, FALSE);
    $this->assertSame(['a', 'anon', 'b'], $keys);
    $this->assertSame(3, $count);
  }

  /**
   * Anonymous is never an owner: "view own" shows it no uid 0 row.
   */
  #[DataProvider('typeProvider')]
  public function testAnonymousIsNeverAnOwner(string $type, string $own): void {
    Role::load('anonymous')?->delete();
    Role::create(['id' => 'anonymous', 'label' => 'Anonymous'])
      ->grantPermission($own)
      ->save();
    $this->setCurrentUser(new AnonymousUserSession());
    $this->assertVisible($type, [], 'anonymous with view own');

    // The per-entity check agrees with the listing.
    $entity = $this->container->get('entity_type.manager')->getStorage($type)->load($this->rows[$type]['anon']);
    $this->assertInstanceOf(EntityInterface::class, $entity);
    $this->assertFalse($entity->access('view'));
  }

  /**
   * The query's account metadata is used before the current user.
   */
  public function testAccountMetadataWinsOverCurrentUser(): void {
    $owner = $this->grantTo($this->ownerA, ['view own flowdrop_job']);
    $this->setCurrentUser($this->createUser(['administer flowdrop']));
    $ids = $this->container->get('entity_type.manager')->getStorage('flowdrop_job')
      ->getQuery()
      ->accessCheck(TRUE)
      ->addMetaData('account', $owner)
      ->execute();
    $this->assertSame([(string) $this->rows['flowdrop_job']['a']], array_map('strval', array_values($ids)));
  }

  /**
   * A "view own" user sees only their own rows in the Jobs list builder.
   */
  public function testJobListBuilderShowsOnlyOwnRows(): void {
    $this->setCurrentUser($this->grantTo($this->ownerA, ['view own flowdrop_job']));

    $pager = $this->container->get('pager.manager');
    (new \ReflectionProperty($pager, 'maxPagerElementId'))->setValue($pager, -1);
    $stack = $this->container->get('request_stack');
    $request = Request::create('/admin/flowdrop/jobs');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $stack->push($request);
    try {
      $listBuilder = $this->container->get('entity_type.manager')->getListBuilder('flowdrop_job');
      $listed = array_values(array_map(
        static fn (EntityInterface $entity): string => (string) $entity->label(),
        $listBuilder->load(),
      ));
      $build = $listBuilder->render();
    }
    finally {
      $stack->pop();
    }
    $this->assertSame(['Job a'], $listed);
    $table = $build['table'];
    $this->assertIsArray($table);
    $cache = $table['#cache'];
    $this->assertIsArray($cache);
    $this->assertIsArray($cache['contexts']);
    $this->assertContains('user', $cache['contexts']);
  }

  /**
   * The checkpointer is a runtime lookup: it sees a thread whoever runs it.
   */
  public function testCheckpointerListIgnoresViewOwn(): void {
    $checkpointer = new EntityCheckpointer(
      $this->container->get('entity_type.manager'),
      $this->container->get('logger.channel.flowdrop_stategraph'),
    );
    $this->setCurrentUser($this->ownerA);
    $state = new GraphState(threadId: 'shared', data: ['k' => 'v'], iterationCount: 1);
    foreach (['one', 'two'] as $id) {
      $checkpointer->put(new Checkpoint(
        id: $id,
        threadId: 'shared',
        state: $state,
        nodeId: 'node',
        createdAt: time(),
        parentCheckpointId: NULL,
        metadata: [],
      ));
    }

    // No permissions at all, as a queue or cron run would be.
    $this->setCurrentUser(new AnonymousUserSession());
    $this->assertCount(2, $checkpointer->list('shared'));

    $this->assertSame(2, $checkpointer->deleteThread('shared'));
    $this->assertSame([], $checkpointer->list('shared'));
  }

  /**
   * Grants permissions to an existing user through a fresh role.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user.
   * @param string[] $permissions
   *   The permissions.
   *
   * @return \Drupal\user\UserInterface
   *   The reloaded user, holding the new role.
   */
  private function grantTo(AccountInterface $account, array $permissions): UserInterface {
    $role = Role::create(['id' => 'r' . $this->randomMachineName(8), 'label' => 'Role']);
    foreach ($permissions as $permission) {
      $role->grantPermission($permission);
    }
    $role->save();
    $user = $this->container->get('entity_type.manager')->getStorage('user')->load($account->id());
    $this->assertInstanceOf(UserInterface::class, $user);
    $user->addRole((string) $role->id());
    $user->save();
    return $user;
  }

}
