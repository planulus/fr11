<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the conditional session index across a later flowdrop_session install.
 *
 * Flowdrop_session is deliberately absent from $modules at first: this is the
 * one order PipelineStorageSchemaTest cannot cover, and the one where the
 * conditional declaration could plausibly leave a site permanently without the
 * index.
 */
#[Group('flowdrop_pipeline')]
class PipelineSessionIndexUpdateTest extends KernelTestBase {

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
    'flowdrop_runtime',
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
    $this->installEntitySchema('flowdrop_workflow_snapshot');
    $this->installEntitySchema('flowdrop_pipeline');
  }

  /**
   * The index that only exists once flowdrop_session owns session_id.
   */
  private const string SESSION_STATUS_INDEX = 'flowdrop_pipeline__session_status';

  /**
   * The session index appears when flowdrop_session is installed afterwards.
   *
   * `session_id` is attached to flowdrop_pipeline by flowdrop_session through
   * hook_entity_base_field_info(), so the storage schema declares
   * `(session_id, status)` only when the column is in the generated schema.
   * That conditional is not a one-shot: installing the field later routes
   * through core's `createSharedTableSchema()`, which recomputes the entity
   * schema and creates every index touching the new column. This pins that,
   * because the alternative reading — the index is lost forever on a site
   * that adds sessions after upgrading — would be a silent hole.
   */
  public function testTheSessionIndexAppearsWhenSessionIsInstalledLater(): void {
    // The upgrade runs first, on a site that has no session_id column.
    $this->assertFalse(
      \Drupal::database()->schema()->fieldExists('flowdrop_pipeline', 'session_id'),
      'The pipeline table has no session_id column yet.',
    );
    \Drupal::moduleHandler()->loadInclude('flowdrop_pipeline', 'install');
    flowdrop_pipeline_update_10005();
    $this->assertIndexes('flowdrop_pipeline', [self::SESSION_STATUS_INDEX], FALSE);

    // Now flowdrop_session arrives and brings its base field with it.
    $this->enableModules(['flowdrop_session']);
    $this->installEntitySchema('flowdrop_session');
    $this->installEntitySchema('flowdrop_session_message');
    \Drupal::moduleHandler()->loadInclude('flowdrop_session', 'install');
    flowdrop_session_install();

    $this->assertTrue(
      \Drupal::database()->schema()->fieldExists('flowdrop_pipeline', 'session_id'),
      'Installing flowdrop_session added the session_id column.',
    );
    $this->assertIndexes('flowdrop_pipeline', [self::SESSION_STATUS_INDEX], TRUE);
    $this->assertNoPendingDefinitionChanges('flowdrop_pipeline');
  }

  /**
   * Asserts each named index is present, or absent, on a table.
   *
   * @param string $table
   *   The table to inspect.
   * @param string[] $names
   *   Index names.
   * @param bool $expected
   *   TRUE to require each index, FALSE to require its absence.
   */
  private function assertIndexes(string $table, array $names, bool $expected): void {
    $schema = \Drupal::database()->schema();
    foreach ($names as $name) {
      $this->assertSame(
        $expected,
        $schema->indexExists($table, $name),
        sprintf('Index %s on %s is %s.', $name, $table, $expected ? 'present' : 'absent'),
      );
    }
  }

  /**
   * Asserts the update left no mismatched entity definition behind.
   *
   * @param string $entity_type_id
   *   The entity type that must not appear in the change summary.
   */
  private function assertNoPendingDefinitionChanges(string $entity_type_id): void {
    $summary = \Drupal::entityDefinitionUpdateManager()->getChangeSummary();
    $this->assertArrayNotHasKey(
      $entity_type_id,
      $summary,
      sprintf('No mismatched entity definitions remain for %s.', $entity_type_id),
    );
  }

}
