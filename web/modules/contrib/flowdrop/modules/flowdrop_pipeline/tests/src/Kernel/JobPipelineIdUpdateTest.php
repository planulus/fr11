<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Kernel;

use Drupal\Core\Database\Database;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins update 10007: it creates the column and its index, twice over.
 *
 * A fresh install reaches the column through the entity schema and an
 * upgraded site reaches it through this update, so both routes have to be
 * pinned separately — the fresh one in JobPipelineIdFieldTest, this one here.
 * The index is asserted alongside the column because it is the half an update
 * can silently skip: the column is what makes the query legal, the index is
 * what makes it cheap, and a restore that scans the whole job table still
 * returns the right answer.
 */
#[Group('flowdrop_pipeline')]
class JobPipelineIdUpdateTest extends KernelTestBase {

  use FlowDropKernelTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'options',
    'text',
    'views',
    'flowdrop',
    'flowdrop_workflow',
    'flowdrop_node_category',
    'flowdrop_node_type',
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
    $this->installEntitySchema('flowdrop_node_type');
    $this->installEntitySchema('flowdrop_job');
    $this->installEntitySchema('flowdrop_pipeline');
  }

  /**
   * The update creates the column and index, and is a no-op on a second run.
   */
  public function testTheUpdateInstallsTheFieldIdempotently(): void {
    $manager = \Drupal::entityDefinitionUpdateManager();
    $schema = Database::getConnection()->schema();

    // Reproduce a pre-update site by removing the storage the fresh install
    // just created.
    $definition = $manager->getFieldStorageDefinition('pipeline_id', 'flowdrop_job');
    $this->assertNotNull($definition, 'The field is declared by the module hook.');
    $manager->uninstallFieldStorageDefinition($definition);
    $this->assertFalse(
      $schema->fieldExists('flowdrop_job', 'pipeline_id'),
      'The column is gone before the update runs.',
    );

    \Drupal::moduleHandler()->loadInclude('flowdrop_pipeline', 'install');

    flowdrop_pipeline_update_10007();
    $this->assertColumnAndIndexPresent();

    // A second run must neither throw nor change anything.
    flowdrop_pipeline_update_10007();
    $this->assertColumnAndIndexPresent();

    $this->assertArrayNotHasKey(
      'flowdrop_job',
      $manager->getChangeSummary(),
      'No mismatched entity definitions remain for flowdrop_job.',
    );

    // The update inlines its own copy of the definition rather than reading
    // the live one from the entity field manager, so the two are pinned
    // against each other here: if they drift, a site jumping several
    // releases would install the field in its final shape instead of the
    // 2.6.0 shape this update was written against.
    $installed_definition = \Drupal::service('entity.last_installed_schema.repository')
      ->getLastInstalledFieldStorageDefinitions('flowdrop_job')['pipeline_id'];
    $hook_definition = \Drupal::service('entity_field.manager')
      ->getFieldStorageDefinitions('flowdrop_job')['pipeline_id'];
    $this->assertSame(
      $hook_definition->getType(),
      $installed_definition->getType(),
      'The inlined update definition drifted from the hook\'s declaration.',
    );
    $this->assertSame(
      $hook_definition->getSettings(),
      $installed_definition->getSettings(),
      'The inlined update definition drifted from the hook\'s declaration.',
    );
    $this->assertSame(
      $hook_definition->getCardinality(),
      $installed_definition->getCardinality(),
      'The inlined update definition drifted from the hook\'s declaration.',
    );
    $this->assertSame(
      $hook_definition->isRevisionable(),
      $installed_definition->isRevisionable(),
      'The inlined update definition drifted from the hook\'s declaration.',
    );
    $this->assertSame(
      $hook_definition->isTranslatable(),
      $installed_definition->isTranslatable(),
      'The inlined update definition drifted from the hook\'s declaration.',
    );
  }

  /**
   * Asserts the pipeline_id column and every recorded index exist.
   */
  private function assertColumnAndIndexPresent(): void {
    $schema = Database::getConnection()->schema();
    $this->assertTrue(
      $schema->fieldExists('flowdrop_job', 'pipeline_id'),
      'The pipeline_id column exists on the job table.',
    );

    $stored = \Drupal::keyValue('entity.storage_schema.sql')
      ->get('flowdrop_job.field_schema_data.pipeline_id');
    $table = is_array($stored) ? ($stored['flowdrop_job'] ?? NULL) : NULL;
    $indexes = is_array($table) ? ($table['indexes'] ?? NULL) : NULL;
    $this->assertIsArray($indexes);
    $this->assertNotEmpty($indexes, 'The update recorded an index for pipeline_id.');

    foreach (array_keys($indexes) as $name) {
      $this->assertIsString($name);
      $this->assertTrue(
        $schema->indexExists('flowdrop_job', $name),
        sprintf('Index %s exists on flowdrop_job.', $name),
      );
    }
  }

}
