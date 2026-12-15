<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_job\Kernel;

use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins `status` as the job's one lifecycle field, and what cancel means.
 *
 * `status` used to be declared twice — a boolean "Enabled" flag and the
 * `list_string` lifecycle field — with `entity_keys` advertising
 * `published => status`. The second declaration won, so the key pointed
 * Drupal's published semantics at a varchar of lifecycle values and
 * hook_user_cancel()'s `condition('status', 1)` matched nothing on any site
 * (#3592456).
 *
 * The key also had one physical consequence — core stamps NOT NULL onto every
 * column named by an entity key — so part of the point here is that removing
 * it costs no `ALTER TABLE`: FlowDropJobStorageSchema declares the constraint
 * instead, and the update hook only re-saves the field storage definition for
 * the site that actually records `status` as nullable.
 */
#[Group('flowdrop_job')]
class JobStatusEntityKeyTest extends KernelTestBase {

  use FlowDropKernelTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'views',
    'field',
    'options',
    'text',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_job',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('flowdrop_node_type');
    $this->installEntitySchema('flowdrop_job');
    $this->installConfig(['user']);
  }

  /**
   * Status is the lifecycle field and is not a published key.
   */
  public function testStatusIsTheLifecycleFieldNotPublished(): void {
    $definitions = \Drupal::service('entity_field.manager')
      ->getBaseFieldDefinitions('flowdrop_job');
    $this->assertArrayHasKey('status', $definitions);
    $this->assertSame('list_string', $definitions['status']->getType());
    $this->assertSame(
      JobStatus::allowedValues(),
      $definitions['status']->getSetting('allowed_values'),
    );

    $definition = \Drupal::entityTypeManager()->getDefinition('flowdrop_job');
    $this->assertInstanceOf(EntityTypeInterface::class, $definition);
    $this->assertFalse($definition->hasKey('published'));
    $this->assertEmpty($definition->getKey('published'));

    // The last-installed definition a fresh install writes agrees.
    $installed = \Drupal::entityDefinitionUpdateManager()
      ->getEntityType('flowdrop_job');
    $this->assertInstanceOf(EntityTypeInterface::class, $installed);
    $this->assertFalse($installed->hasKey('published'));
  }

  /**
   * A fresh install declares, and creates, `status` NOT NULL.
   */
  public function testFreshInstallKeepsStatusNotNull(): void {
    $this->assertStatusColumnNotNull();
  }

  /**
   * Cancelling a user stops its unfinished jobs and nothing else.
   */
  public function testUserCancelBlockUnpublishCancelsUnfinishedJobs(): void {
    $owner = $this->createUserAccount('owner');
    $other = $this->createUserAccount('other');

    $running = $this->createJob($owner->id(), JobStatus::Running);
    $idle = $this->createJob($owner->id(), JobStatus::Idle);
    $interrupted = $this->createJob($owner->id(), JobStatus::Interrupted);
    $completed = $this->createJob($owner->id(), JobStatus::Completed);
    $skipped = $this->createJob($owner->id(), JobStatus::Skipped);
    $foreign = $this->createJob($other->id(), JobStatus::Running);

    \Drupal::moduleHandler()->invokeAll(
      'user_cancel',
      [[], $owner, 'user_cancel_block_unpublish'],
    );

    $this->assertJobStatus($running, JobStatus::Cancelled);
    $this->assertJobStatus($idle, JobStatus::Cancelled);
    // An interrupted job is cancelled, but its outward interrupt row is left
    // pending for the interrupt cleanup sweep — see the hook's class docblock.
    $this->assertJobStatus($interrupted, JobStatus::Cancelled);
    // Terminal jobs are historical record: untouched.
    $this->assertJobStatus($completed, JobStatus::Completed);
    $this->assertJobStatus($skipped, JobStatus::Skipped);
    // Another account's job is none of this hook's business.
    $this->assertJobStatus($foreign, JobStatus::Running);

    // Cancellation stamps a completion time on the jobs it stopped.
    $this->assertGreaterThan(0, $this->reload($running)->getCompleted());
  }

  /**
   * The reassign method anonymizes jobs instead of cancelling them.
   *
   * Its sweep is chunked like the cancellation one, so more than one entity is
   * used: a bug in the chunking is invisible with a single row.
   */
  public function testReassignAnonymizesEveryJobWithoutCancelling(): void {
    $owner = $this->createUserAccount('owner');
    $other = $this->createUserAccount('other');

    $running = $this->createJob($owner->id(), JobStatus::Running);
    $completed = $this->createJob($owner->id(), JobStatus::Completed);
    $foreign = $this->createJob($other->id(), JobStatus::Running);

    \Drupal::moduleHandler()->invokeAll(
      'user_cancel',
      [[], $owner, 'user_cancel_reassign'],
    );

    $this->assertSame(0, (int) $this->reload($running)->getOwnerId());
    $this->assertSame(0, (int) $this->reload($completed)->getOwnerId());
    $this->assertSame((int) $other->id(), (int) $this->reload($foreign)->getOwnerId());

    // Reassignment is not cancellation: statuses are left alone.
    $this->assertJobStatus($running, JobStatus::Running);
    $this->assertJobStatus($completed, JobStatus::Completed);
  }

  /**
   * The real upgrade path: 10001 then 10002, over a table that has data.
   */
  public function testUpdateRemovesThePublishedKeyIdempotently(): void {
    $owner = $this->createUserAccount('owner');
    $this->createJob($owner->id(), JobStatus::Running);
    $this->createJob($owner->id(), JobStatus::Completed);
    $this->reproducePreUpdateState();

    $installed = \Drupal::entityDefinitionUpdateManager()
      ->getEntityType('flowdrop_job');
    $this->assertInstanceOf(EntityTypeInterface::class, $installed);
    $this->assertSame('status', $installed->getKey('published'));
    $this->assertNull(
      $installed->getHandlerClass('storage_schema'),
      'The pre-update site has no storage schema handler installed.',
    );

    \Drupal::moduleHandler()->loadInclude('flowdrop_job', 'install');

    // The index work lands first; only then is the key dropped.
    flowdrop_job_update_10001();
    flowdrop_job_update_10002();
    $this->assertInstalledHasNoPublishedKey();

    // Running it again must neither throw nor change anything.
    flowdrop_job_update_10002();
    $this->assertInstalledHasNoPublishedKey();

    $summary = \Drupal::entityDefinitionUpdateManager()->getChangeSummary();
    $this->assertArrayNotHasKey('flowdrop_job', $summary);

    // The constraint the key used to justify is still there, unaltered, and
    // the rows that were in the table are untouched.
    $this->assertStatusColumnNotNull();
    $this->assertSame(2, $this->countJobs());
  }

  /**
   * A site that records `status` nullable is repaired by the hook.
   *
   * The guarded re-save exists for a site that was somehow installed without
   * the `published` key, whose stored field schema data therefore says the
   * column may be NULL. That is the only case allowed to cost an `ALTER
   * TABLE`; every other site takes the branch the test above covers.
   */
  public function testUpdateRepairsSiteRecordedNullable(): void {
    $owner = $this->createUserAccount('owner');
    $this->createJob($owner->id(), JobStatus::Running);
    $this->reproducePreUpdateState();
    $this->stampStoredNotNull(FALSE);

    \Drupal::moduleHandler()->loadInclude('flowdrop_job', 'install');
    flowdrop_job_update_10001();
    flowdrop_job_update_10002();

    $this->assertInstalledHasNoPublishedKey();
    $this->assertStatusColumnNotNull();
    $this->assertArrayNotHasKey(
      'flowdrop_job',
      \Drupal::entityDefinitionUpdateManager()->getChangeSummary(),
    );
  }

  /**
   * Reproduces a site that predates both the index work and the key removal.
   *
   * Three things, all of which a fresh kernel install already has right: the
   * storage schema handler is unwired from the last-installed definition (a
   * handler named on the entity class has no effect until that definition is
   * re-saved, which is exactly what update 10001 does), the bogus `published`
   * key is put back, and the NOT NULL the key used to impose is written into
   * the stored field schema data rather than assumed. Without the first of
   * those the fixture is not a pre-update site at all and the post-update
   * assertions would pass even if 10001 were deleted.
   */
  private function reproducePreUpdateState(): void {
    $manager = \Drupal::entityDefinitionUpdateManager();
    $definition = $manager->getEntityType('flowdrop_job');
    $this->assertInstanceOf(EntityTypeInterface::class, $definition);

    // EntityTypeInterface has no unsetHandlerClass(), and setHandlerClass()
    // does not accept NULL, so the handlers array is rewritten directly.
    $handlers = $definition->getHandlerClasses();
    unset($handlers['storage_schema']);
    $definition->set('handlers', $handlers);

    $keys = $definition->getKeys();
    $keys['published'] = 'status';
    $definition->set('entity_keys', $keys);

    $manager->updateEntityType($definition);

    $this->stampStoredNotNull(TRUE);
  }

  /**
   * Writes the `not null` flag of the stored `status` field schema data.
   */
  private function stampStoredNotNull(bool $value): void {
    $store = \Drupal::keyValue('entity.storage_schema.sql');
    $key = 'flowdrop_job.field_schema_data.status';
    $schema = $store->get($key);
    if (!is_array($schema)) {
      $schema = [];
    }
    NestedArray::setValue(
      $schema,
      ['flowdrop_job', 'fields', 'status', 'not null'],
      $value,
    );
    $store->set($key, $schema);
    \Drupal::service('entity_field.manager')->clearCachedFieldDefinitions();
  }

  /**
   * Asserts the last-installed definition carries no `published` key.
   */
  private function assertInstalledHasNoPublishedKey(): void {
    $installed = \Drupal::entityDefinitionUpdateManager()
      ->getEntityType('flowdrop_job');
    $this->assertInstanceOf(EntityTypeInterface::class, $installed);
    $this->assertFalse($installed->hasKey('published'));
  }

  /**
   * Asserts `status` is declared NOT NULL, and physically is.
   *
   * The storage schema handler declares the constraint the removed entity key
   * used to impose, which is what lets the update hook drop the key without
   * altering the largest table this module owns. The stored field schema data
   * is what core diffs against, so it is the authoritative assertion; the live
   * column is checked too wherever the driver can be asked.
   */
  private function assertStatusColumnNotNull(): void {
    $stored = \Drupal::keyValue('entity.storage_schema.sql')
      ->get('flowdrop_job.field_schema_data.status');
    if (!is_array($stored)) {
      $stored = [];
    }
    $this->assertTrue(
      NestedArray::getValue($stored, ['flowdrop_job', 'fields', 'status', 'not null']),
      'The stored field schema data declares status NOT NULL.',
    );

    $database = \Drupal::database();
    if (!in_array($database->driver(), ['mysql', 'mysqli'], TRUE)) {
      return;
    }
    $nullable = $database->query(
      'SELECT IS_NULLABLE FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = :table
          AND COLUMN_NAME = :column',
      [
        ':table' => $database->getPrefix() . 'flowdrop_job',
        ':column' => 'status',
      ],
    )?->fetchField();
    $this->assertSame('NO', $nullable, 'The status column is NOT NULL.');
  }

  /**
   * Creates a saved user account.
   */
  private function createUserAccount(string $name): User {
    $account = User::create(['name' => $name, 'status' => 1]);
    $account->save();
    return $account;
  }

  /**
   * Creates a saved job owned by a user, in a given status.
   */
  private function createJob(mixed $uid, JobStatus $status): FlowDropJobInterface {
    $job = \Drupal::entityTypeManager()
      ->getStorage('flowdrop_job')
      ->create([
        'bundle' => 'default',
        'label' => 'job-' . $status->value,
        'node_type_id' => 'text_output',
        'uid' => $uid,
        'status' => $status->value,
      ]);
    $this->assertInstanceOf(FlowDropJobInterface::class, $job);
    $job->save();
    return $job;
  }

  /**
   * Reloads a job from storage, bypassing the static cache.
   */
  private function reload(FlowDropJobInterface $job): FlowDropJobInterface {
    $reloaded = \Drupal::entityTypeManager()
      ->getStorage('flowdrop_job')
      ->loadUnchanged((string) $job->id());
    $this->assertInstanceOf(FlowDropJobInterface::class, $reloaded);
    return $reloaded;
  }

  /**
   * Asserts a job's persisted status.
   */
  private function assertJobStatus(FlowDropJobInterface $job, JobStatus $expected): void {
    $this->assertSame($expected->value, $this->reload($job)->getStatus());
  }

  /**
   * Counts the rows in the job table.
   */
  private function countJobs(): int {
    $ids = \Drupal::entityTypeManager()
      ->getStorage('flowdrop_job')
      ->getQuery()
      ->accessCheck(FALSE)
      ->execute();
    return count($ids);
  }

}
