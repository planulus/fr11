<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Kernel;

use Drupal\Core\Entity\Sql\SqlEntityStorageInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the pipeline's persisted tool plan: storage, update path, round trip.
 *
 * The plan is what queue workers and interrupt resumes hydrate a consumer's
 * tools from, so it must survive a save/reload byte-identical, and a site
 * upgrading from before the field must get the column from the update hook —
 * idempotently, since Drupal 11 no longer auto-updates entity schemas.
 */
#[Group('flowdrop_pipeline')]
class PipelineToolPlanFieldTest extends KernelTestBase {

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
  }

  /**
   * A fresh install has the column; the plan round-trips; NULL stays NULL.
   *
   * Covers spec-registry: RT-TOOL-12 (the plan is persisted on the run).
   */
  public function testPlanRoundTripsThroughStorage(): void {
    $this->assertPipelineColumnExists('tool_plan');

    $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_pipeline');
    $pipeline = $storage->create([
      'bundle' => 'default',
      'label' => 'plan',
      'workflow_id' => 'wf',
    ]);
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    $this->assertNull($pipeline->getToolPlan(), 'Never stamped means NULL, not an empty plan.');

    $plan = [
      'v' => 1,
      'consumers' => [
        'agent_1' => [
          'refs' => [['source' => 'node', 'node_id' => 'search_1']],
          'provenance' => [['bound_by' => 'edges']],
        ],
      ],
    ];
    $pipeline->setToolPlan($plan)->save();

    $reloaded = $storage->loadUnchanged((string) $pipeline->id());
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $reloaded);
    $this->assertSame($plan, $reloaded->getToolPlan());

    // An EMPTY plan (decided: nothing to hydrate) is an array, never NULL.
    $reloaded->setToolPlan(['v' => 1, 'consumers' => []])->save();
    $again = $storage->loadUnchanged((string) $pipeline->id());
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $again);
    $this->assertSame(['v' => 1, 'consumers' => []], $again->getToolPlan());

    $again->setToolPlan(NULL)->save();
    $cleared = $storage->loadUnchanged((string) $pipeline->id());
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $cleared);
    $this->assertNull($cleared->getToolPlan());
  }

  /**
   * The update hook installs the missing column and is a no-op afterwards.
   *
   * Covers spec-registry: RT-TOOL-12 (base-field install is idempotent).
   */
  public function testUpdateInstallsTheColumnIdempotently(): void {
    $manager = \Drupal::entityDefinitionUpdateManager();

    // Reproduce a pre-update site: tool_plan declared in code, storage absent.
    $definition = $manager->getFieldStorageDefinition('tool_plan', 'flowdrop_pipeline');
    $this->assertNotNull($definition);
    $manager->uninstallFieldStorageDefinition($definition);
    $this->assertArrayNotHasKey('tool_plan', $this->installedPipelineFieldStorage());

    \Drupal::moduleHandler()->loadInclude('flowdrop_pipeline', 'install');

    flowdrop_pipeline_update_10004();
    $this->assertArrayHasKey('tool_plan', $this->installedPipelineFieldStorage());
    $this->assertPipelineColumnExists('tool_plan');

    // Second run: the column already exists, nothing throws, nothing changes.
    flowdrop_pipeline_update_10004();
    $this->assertArrayHasKey('tool_plan', $this->installedPipelineFieldStorage());
    $this->assertPipelineColumnExists('tool_plan');
  }

  /**
   * The last-installed field storage definitions for the pipeline entity.
   *
   * @return array<array-key, \Drupal\Core\Field\FieldStorageDefinitionInterface>
   *   The definitions keyed by field name.
   */
  private function installedPipelineFieldStorage(): array {
    return \Drupal::service('entity.last_installed_schema.repository')
      ->getLastInstalledFieldStorageDefinitions('flowdrop_pipeline');
  }

  /**
   * Asserts a base field's column physically exists on the storage table.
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
