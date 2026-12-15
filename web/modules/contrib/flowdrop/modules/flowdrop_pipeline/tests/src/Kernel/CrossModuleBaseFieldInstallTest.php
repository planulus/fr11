<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Kernel;

use Drupal\Core\Entity\Sql\SqlEntityStorageInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;

/**
 * Guards the base-field install path onto the flowdrop_pipeline entity type.
 *
 * Flowdrop_runtime and flowdrop_session each contribute a base field to
 * flowdrop_pipeline via hook_entity_base_field_info() (snapshot_id and
 * session_id). Drupal does not auto-install base fields added to *another*
 * entity type on module install, so each module's hook_install() must create
 * the storage explicitly.
 *
 * A previous implementation guarded that install on
 * EntityDefinitionUpdateManager::getFieldStorageDefinition(), which returns the
 * code-declared (hook) definition and is therefore never NULL once the module
 * is enabled — so the install was skipped and fresh sites never got the
 * physical column. This test reproduces the real install path (enable
 * flowdrop_pipeline first, then install the contributing modules through the
 * module installer, which runs hook_install) and asserts the columns land.
 *
 * @group flowdrop_pipeline
 */
class CrossModuleBaseFieldInstallTest extends KernelTestBase {

  use FlowDropKernelTestTrait;

  /**
   * {@inheritdoc}
   *
   * Deliberately omits flowdrop_runtime and flowdrop_session: they are enabled
   * mid-test through the module installer so their hook_install() runs for
   * real. If they were listed here, installEntitySchema('flowdrop_pipeline')
   * would pick up their contributed fields automatically and mask the bug.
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

    // Only the entity types available before runtime/session are enabled.
    // flowdrop_pipeline's storage is created here without snapshot_id or
    // session_id, exactly as on a site that installed pipeline first.
    $this->installEntitySchema('user');
    $this->installEntitySchema('flowdrop_workflow');
    $this->installEntitySchema('flowdrop_pipeline');
    $this->installEntitySchema('flowdrop_job');
    $this->installEntitySchema('flowdrop_node_type');
  }

  /**
   * The contributed columns are absent until the owning module is installed.
   */
  public function testColumnsAbsentBeforeOwningModulesInstalled(): void {
    $installed = $this->installedPipelineFieldStorage();
    $this->assertArrayNotHasKey('snapshot_id', $installed);
    $this->assertArrayNotHasKey('session_id', $installed);
  }

  /**
   * Installing the owning modules creates the physical pipeline columns.
   *
   * Flowdrop_session depends on flowdrop_runtime, so installing session pulls
   * runtime in first — one install call exercises both hook_install() paths.
   */
  public function testFreshInstallCreatesContributedColumns(): void {
    $this->container->get('module_installer')->install(['flowdrop_session']);

    // The last-installed schema repository is the authoritative record of what
    // is physically present — the same source the fixed guard now reads.
    $installed = $this->installedPipelineFieldStorage();
    $this->assertArrayHasKey('snapshot_id', $installed, 'flowdrop_runtime installed snapshot_id.');
    $this->assertArrayHasKey('session_id', $installed, 'flowdrop_session installed session_id.');

    // And prove the columns really exist on the storage table, not just in the
    // definition repository.
    $this->assertPipelineColumnExists('snapshot_id');
    $this->assertPipelineColumnExists('session_id');
  }

  /**
   * The backfill update installs a missing column and is idempotent.
   *
   * Simulates a site left column-less by the old guard: install the owning
   * modules, drop the storage back off, then run the backfill update hook.
   */
  public function testUpdateBackfillIsIdempotent(): void {
    $this->container->get('module_installer')->install(['flowdrop_session']);
    $manager = \Drupal::entityDefinitionUpdateManager();

    // Reproduce the affected state: session_id declared in code but its storage
    // never installed.
    $storage_definition = $manager->getFieldStorageDefinition('session_id', 'flowdrop_pipeline');
    $this->assertNotNull($storage_definition);
    $manager->uninstallFieldStorageDefinition($storage_definition);
    $this->assertArrayNotHasKey('session_id', $this->installedPipelineFieldStorage());

    \Drupal::moduleHandler()->loadInclude('flowdrop_session', 'install');

    $first = flowdrop_session_update_10004();
    $this->assertStringContainsStringIgnoringCase('installed', $first);
    $this->assertArrayHasKey('session_id', $this->installedPipelineFieldStorage());
    $this->assertPipelineColumnExists('session_id');

    // Second run is a no-op — the column already exists.
    $second = flowdrop_session_update_10004();
    $this->assertStringContainsStringIgnoringCase('already present', $second);
    $this->assertArrayHasKey('session_id', $this->installedPipelineFieldStorage());
  }

  /**
   * Field storage definitions physically installed on flowdrop_pipeline.
   *
   * @return \Drupal\Core\Field\FieldStorageDefinitionInterface[]
   *   Keyed by field name.
   */
  private function installedPipelineFieldStorage(): array {
    return \Drupal::service('entity.last_installed_schema.repository')
      ->getLastInstalledFieldStorageDefinitions('flowdrop_pipeline');
  }

  /**
   * Asserts the given base field has a real column on the pipeline table.
   */
  private function assertPipelineColumnExists(string $field_name): void {
    $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_pipeline');
    $this->assertInstanceOf(SqlEntityStorageInterface::class, $storage);
    $mapping = $storage->getTableMapping();
    $table = $mapping->getFieldTableName($field_name);
    $schema = \Drupal::database()->schema();
    foreach ($mapping->getColumnNames($field_name) as $column) {
      $this->assertTrue(
        $schema->fieldExists($table, $column),
        sprintf('Column %s.%s exists for base field %s.', $table, $column, $field_name),
      );
    }
  }

}
