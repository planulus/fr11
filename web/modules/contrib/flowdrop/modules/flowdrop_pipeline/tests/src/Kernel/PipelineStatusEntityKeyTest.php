<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Kernel;

use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins `status` as the pipeline's one lifecycle field, and drops a bogus key.
 *
 * `status` used to be declared twice — a boolean "Enabled" flag and the
 * `list_string` lifecycle field — with `entity_keys` advertising
 * `published => status`. The second declaration won, so the key pointed
 * Drupal's published semantics at a varchar of lifecycle values and
 * hook_user_cancel()'s `condition('status', 1)` matched nothing on any site
 * (#3592456).
 *
 * The key also had one physical consequence — core stamps NOT NULL onto every
 * column named by an entity key — so the point of these tests is that removing
 * it costs no `ALTER TABLE`: FlowDropPipelineStorageSchema declares the
 * constraint instead, and the update hook only re-saves the field storage
 * definition for the site that actually records `status` as nullable.
 *
 * What `user_cancel_block_unpublish` now *does* to a pipeline is covered by
 * `Drupal\Tests\flowdrop_runtime\Kernel\UserCancelPipelineRunsTest`, because
 * the behaviour lives in flowdrop_runtime — it has to announce each
 * cancellation, and the announcer is that module's.
 */
#[Group('flowdrop_pipeline')]
class PipelineStatusEntityKeyTest extends KernelTestBase {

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
    'flowdrop_workflow',
    'flowdrop_orchestration',
    'flowdrop_job',
    'flowdrop_pipeline',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('flowdrop_workflow');
    $this->installEntitySchema('flowdrop_pipeline');
    $this->installEntitySchema('flowdrop_job');
    $this->installEntitySchema('flowdrop_node_type');
    $this->installConfig(['user']);
  }

  /**
   * Status is the lifecycle field and is not a published key.
   */
  public function testStatusIsTheLifecycleFieldNotPublished(): void {
    $definitions = \Drupal::service('entity_field.manager')
      ->getBaseFieldDefinitions('flowdrop_pipeline');
    $this->assertArrayHasKey('status', $definitions);
    $this->assertSame('list_string', $definitions['status']->getType());
    $this->assertSame(
      PipelineStatus::allowedValues(),
      $definitions['status']->getSetting('allowed_values'),
    );

    $definition = \Drupal::entityTypeManager()->getDefinition('flowdrop_pipeline');
    $this->assertInstanceOf(EntityTypeInterface::class, $definition);
    $this->assertFalse($definition->hasKey('published'));
    $this->assertEmpty($definition->getKey('published'));

    // The last-installed definition a fresh install writes agrees.
    $installed = \Drupal::entityDefinitionUpdateManager()
      ->getEntityType('flowdrop_pipeline');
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
   * The real upgrade path: 10005 then 10006, over a table that has data.
   *
   * The hooks run in their released order against a site that genuinely
   * predates both, and the second one must leave no mismatch and no altered
   * column behind.
   */
  public function testUpdateRemovesThePublishedKeyIdempotently(): void {
    $this->createPipeline(PipelineStatus::Running);
    $this->createPipeline(PipelineStatus::Completed);
    $this->reproducePreUpdateState();

    $installed = \Drupal::entityDefinitionUpdateManager()
      ->getEntityType('flowdrop_pipeline');
    $this->assertInstanceOf(EntityTypeInterface::class, $installed);
    $this->assertSame('status', $installed->getKey('published'));
    $this->assertNull(
      $installed->getHandlerClass('storage_schema'),
      'The pre-update site has no storage schema handler installed.',
    );

    \Drupal::moduleHandler()->loadInclude('flowdrop_pipeline', 'install');

    // The index work lands first; only then is the key dropped.
    flowdrop_pipeline_update_10005();
    flowdrop_pipeline_update_10006();
    $this->assertInstalledHasNoPublishedKey();

    // Running it again must neither throw nor change anything.
    flowdrop_pipeline_update_10006();
    $this->assertInstalledHasNoPublishedKey();

    $summary = \Drupal::entityDefinitionUpdateManager()->getChangeSummary();
    $this->assertArrayNotHasKey('flowdrop_pipeline', $summary);

    // The constraint the key used to justify is still there, unaltered, and
    // the rows that were in the table are untouched.
    $this->assertStatusColumnNotNull();
    $this->assertSame(2, $this->countPipelines());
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
    $this->createPipeline(PipelineStatus::Running);
    $this->reproducePreUpdateState();
    $this->stampStoredNotNull(FALSE);

    \Drupal::moduleHandler()->loadInclude('flowdrop_pipeline', 'install');
    flowdrop_pipeline_update_10005();
    flowdrop_pipeline_update_10006();

    $this->assertInstalledHasNoPublishedKey();
    $this->assertStatusColumnNotNull();
    $this->assertArrayNotHasKey(
      'flowdrop_pipeline',
      \Drupal::entityDefinitionUpdateManager()->getChangeSummary(),
    );
  }

  /**
   * Reproduces a site that predates both the index work and the key removal.
   *
   * Three things, all of which a fresh kernel install already has right:
   * the storage schema handler is unwired from the last-installed definition
   * (a handler named on the entity class has no effect until that definition
   * is re-saved, which is exactly what update 10005 does), the bogus
   * `published` key is put back, and the NOT NULL the key used to impose is
   * written into the stored field schema data rather than assumed. Without the
   * first of those the fixture is not a pre-update site at all and the
   * post-update assertions would pass even if 10005 were deleted.
   */
  private function reproducePreUpdateState(): void {
    $manager = \Drupal::entityDefinitionUpdateManager();
    $definition = $manager->getEntityType('flowdrop_pipeline');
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
    $key = 'flowdrop_pipeline.field_schema_data.status';
    $schema = $store->get($key);
    if (!is_array($schema)) {
      $schema = [];
    }
    NestedArray::setValue(
      $schema,
      ['flowdrop_pipeline', 'fields', 'status', 'not null'],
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
      ->getEntityType('flowdrop_pipeline');
    $this->assertInstanceOf(EntityTypeInterface::class, $installed);
    $this->assertFalse($installed->hasKey('published'));
  }

  /**
   * Asserts `status` is declared NOT NULL, and physically is.
   *
   * The storage schema handler declares the constraint the removed entity key
   * used to impose, which is what lets the update hook drop the key without
   * altering a table that can grow very large. The stored field schema data is
   * what core diffs against, so it is the authoritative assertion; the live
   * column is checked too wherever the driver can be asked.
   */
  private function assertStatusColumnNotNull(): void {
    $stored = \Drupal::keyValue('entity.storage_schema.sql')
      ->get('flowdrop_pipeline.field_schema_data.status');
    if (!is_array($stored)) {
      $stored = [];
    }
    $this->assertTrue(
      NestedArray::getValue($stored, ['flowdrop_pipeline', 'fields', 'status', 'not null']),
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
        ':table' => $database->getPrefix() . 'flowdrop_pipeline',
        ':column' => 'status',
      ],
    )?->fetchField();
    $this->assertSame('NO', $nullable, 'The status column is NOT NULL.');
  }

  /**
   * Creates a saved pipeline in a given status.
   */
  private function createPipeline(PipelineStatus $status): FlowDropPipelineInterface {
    $account = User::create(['name' => 'owner-' . $status->value, 'status' => 1]);
    $account->save();

    $pipeline = \Drupal::entityTypeManager()
      ->getStorage('flowdrop_pipeline')
      ->create([
        'bundle' => 'default',
        'label' => 'run-' . $status->value,
        'workflow_id' => 'wf',
        'uid' => $account->id(),
        'status' => $status->value,
      ]);
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    $pipeline->save();
    return $pipeline;
  }

  /**
   * Counts the rows in the pipeline table.
   */
  private function countPipelines(): int {
    $ids = \Drupal::entityTypeManager()
      ->getStorage('flowdrop_pipeline')
      ->getQuery()
      ->accessCheck(FALSE)
      ->execute();
    return count($ids);
  }

}
