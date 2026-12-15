<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Kernel;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineStorageSchema;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the pipeline table's indexes: fresh install and upgrade alike.
 *
 * Four composite indexes and the `parent_pipeline_id` index are added and
 * three single-column field indexes are removed, and both halves depend on a
 * storage schema handler that an existing site only picks up when its
 * last-installed entity type definition is re-saved. `session_id`'s field
 * index is deliberately spared, so that is pinned too. The
 * `(session_id, status)` index is conditional on
 * flowdrop_session owning that column, so this test installs that module and
 * requires the index; PipelineSessionIndexUpdateTest covers the other order.
 * The update hook must be safe to run twice and must leave no "mismatched
 * entity definitions" behind.
 */
#[Group('flowdrop_pipeline')]
class PipelineStorageSchemaTest extends KernelTestBase {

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
    'flowdrop_session',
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
    $this->installEntitySchema('flowdrop_session');
    $this->installEntitySchema('flowdrop_session_message');
    $this->installEntitySchema('flowdrop_pipeline');
  }

  /**
   * The entity-level indexes the pipeline storage schema declares.
   *
   * Spelled out rather than read from the class, so a rename has to be made
   * deliberately in two places.
   */
  private const array INDEXES = [
    'flowdrop_pipeline__changed_status',
    'flowdrop_pipeline__completed_id',
    'flowdrop_pipeline__workflow_status',
    'flowdrop_pipeline__session_status',
    'flowdrop_pipeline__parent',
  ];

  /**
   * A fresh install carries every declared index and none of the dead ones.
   *
   * Flowdrop_session is installed here, so the conditional
   * `(session_id, status)` index must be present too.
   */
  public function testFreshInstallCarriesTheIndexes(): void {
    $this->assertIndexes('flowdrop_pipeline', self::INDEXES, TRUE);
    $this->assertIndexes('flowdrop_pipeline', $this->deadIndexNames(), FALSE);
    $this->assertIndexes('flowdrop_pipeline', [$this->keptSessionIdIndexName()], TRUE);
  }

  /**
   * The update adds the indexes, drops the dead ones, and repeats cleanly.
   */
  public function testUpdateAppliesTheIndexesIdempotently(): void {
    $this->unwireStorageSchema('flowdrop_pipeline');
    $this->resaveFieldStorage('flowdrop_pipeline', FlowDropPipelineStorageSchema::UNINDEXED_FIELDS);

    $this->assertIndexes('flowdrop_pipeline', self::INDEXES, FALSE);
    // The pre-state assertion stays permanently: deadIndexNames() rebuilds
    // core's generated names, hashed branch included, and only a run that has
    // seen them exist proves the reconstruction is still right. Without it a
    // typo would make the post-update "absent" assertion pass vacuously.
    $this->assertIndexes('flowdrop_pipeline', $this->deadIndexNames(), TRUE);

    \Drupal::moduleHandler()->loadInclude('flowdrop_pipeline', 'install');

    flowdrop_pipeline_update_10005();
    $this->assertIndexes('flowdrop_pipeline', self::INDEXES, TRUE);
    $this->assertIndexes('flowdrop_pipeline', $this->deadIndexNames(), FALSE);

    // Running it again must neither throw nor change anything.
    flowdrop_pipeline_update_10005();
    $this->assertIndexes('flowdrop_pipeline', self::INDEXES, TRUE);
    $this->assertIndexes('flowdrop_pipeline', $this->deadIndexNames(), FALSE);

    $this->assertNoPendingDefinitionChanges('flowdrop_pipeline');
  }

  /**
   * Update 10008 adds the parent index to a site that ran 10005 before it.
   *
   * Such a site has the storage schema handler active and the four composite
   * indexes in place, and its stored entity schema data lists exactly those
   * four. Dropping the index and its record reproduces that state. The update
   * must create the index, leave nothing mismatched, and repeat cleanly.
   */
  public function testUpdate10008AddsTheParentIndex(): void {
    $index = 'flowdrop_pipeline__parent';
    \Drupal::database()->schema()->dropIndex('flowdrop_pipeline', $index);
    $store = \Drupal::keyValue('entity.storage_schema.sql');
    $data = $store->get('flowdrop_pipeline.entity_schema_data');
    $this->assertIsArray($data);
    $table = $data['flowdrop_pipeline'] ?? NULL;
    $this->assertIsArray($table);
    $indexes = $table['indexes'] ?? NULL;
    $this->assertIsArray($indexes);
    $this->assertArrayHasKey($index, $indexes);
    unset($indexes[$index]);
    $table['indexes'] = $indexes;
    $data['flowdrop_pipeline'] = $table;
    $store->set('flowdrop_pipeline.entity_schema_data', $data);

    $this->assertIndexes('flowdrop_pipeline', [$index], FALSE);
    $this->assertArrayHasKey(
      'flowdrop_pipeline',
      \Drupal::entityDefinitionUpdateManager()->getChangeSummary(),
      'Before the update the status report shows a mismatched definition.',
    );

    \Drupal::moduleHandler()->loadInclude('flowdrop_pipeline', 'install');
    flowdrop_pipeline_update_10008();
    $this->assertIndexes('flowdrop_pipeline', [$index], TRUE);
    $this->assertNoPendingDefinitionChanges('flowdrop_pipeline');

    flowdrop_pipeline_update_10008();
    $this->assertIndexes('flowdrop_pipeline', self::INDEXES, TRUE);
    $this->assertNoPendingDefinitionChanges('flowdrop_pipeline');
  }

  /**
   * The session_id single-column index survives the update.
   *
   * It is physically `(session_id, id)` on InnoDB, which is the only thing
   * that can order `WorkflowExecutionService`'s
   * `session_id = :id AND status NOT IN (terminal…) ORDER BY id DESC LIMIT 1`.
   */
  public function testTheSessionIdFieldIndexIsKept(): void {
    \Drupal::moduleHandler()->loadInclude('flowdrop_pipeline', 'install');
    flowdrop_pipeline_update_10005();

    $this->assertIndexes('flowdrop_pipeline', [$this->keptSessionIdIndexName()], TRUE);
    $this->assertNotContains(
      'session_id',
      FlowDropPipelineStorageSchema::UNINDEXED_FIELDS,
      'session_id is not in the suppressed list.',
    );
  }

  /**
   * The auto-generated index names of the suppressed base fields.
   *
   * @return string[]
   *   Index names that must not exist once the handler is active.
   */
  private function deadIndexNames(): array {
    return [
      $this->fieldIndexName('flowdrop_pipeline', 'job_priority_strategy'),
      $this->fieldIndexName('flowdrop_pipeline', 'retry_strategy'),
      $this->fieldIndexName('flowdrop_pipeline', 'workflow_id', 'target_id'),
    ];
  }

  /**
   * The core-generated index name for `session_id`, which is kept.
   *
   * @return string
   *   The index name.
   */
  private function keptSessionIdIndexName(): string {
    return $this->fieldIndexName('flowdrop_pipeline', 'session_id', 'target_id');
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
   * Reproduces a pre-update site by unwiring the storage schema handler.
   *
   * Re-saving the last-installed definition without the handler makes core's
   * own base storage schema authoritative, which drops the declared indexes
   * and rewrites the stored entity schema data — exactly the state a site
   * installed before this release is in.
   *
   * @param string $entity_type_id
   *   The entity type to unwire.
   */
  private function unwireStorageSchema(string $entity_type_id): void {
    $manager = \Drupal::entityDefinitionUpdateManager();
    $definition = $manager->getEntityType($entity_type_id);
    $this->assertNotNull($definition);
    // EntityTypeInterface has no unsetHandlerClass(), and setHandlerClass()
    // does not accept NULL, so the handlers array is rewritten directly.
    $handlers = $definition->getHandlerClasses();
    unset($handlers['storage_schema']);
    $definition->set('handlers', $handlers);
    $manager->updateEntityType($definition);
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

  /**
   * Re-saves field storage definitions, restoring their core-derived indexes.
   *
   * @param string $entity_type_id
   *   The entity type the fields belong to.
   * @param string[] $field_names
   *   The base field names to re-save.
   */
  private function resaveFieldStorage(string $entity_type_id, array $field_names): void {
    $manager = \Drupal::entityDefinitionUpdateManager();
    foreach ($field_names as $field_name) {
      $definition = $manager->getFieldStorageDefinition($field_name, $entity_type_id);
      $this->assertNotNull($definition);
      $manager->updateFieldStorageDefinition($definition);
    }
  }

  /**
   * The index name core generates for a single-column base field index.
   *
   * Mirrors SqlContentEntityStorageSchema::getFieldSchemaIdentifierName(),
   * which is protected; the name is deterministic and driver-independent, so
   * reproducing the rule is the only way to name the index under test. The
   * hashed branch is not hypothetical — `job_priority_strategy` takes it.
   *
   * @param string $entity_type_id
   *   The entity type id.
   * @param string $field_name
   *   The base field name.
   * @param string $column
   *   The field property the index covers.
   *
   * @return string
   *   The generated index name.
   */
  private function fieldIndexName(string $entity_type_id, string $field_name, string $column = 'value'): string {
    $key = $entity_type_id . '_field__' . $field_name . '__' . $column;
    if (strlen($key) > 48) {
      $key = substr($entity_type_id, 0, 36) . '__' . substr(hash('sha256', $key), 0, 10);
    }
    return $key;
  }

  /**
   * The declared column order of every index, and of none that was dropped.
   *
   * Names alone would let a reordered index pass; this is what pins the
   * ordering the EXPLAIN plans depend on.
   */
  public function testTheDeclaredColumnOrderIsPinned(): void {
    $status = $this->prefixed('status', 32);
    $this->assertDeclaredIndexes('flowdrop_pipeline', 'flowdrop_pipeline', [
      'flowdrop_pipeline__changed_status' => ['changed', $status],
      'flowdrop_pipeline__completed_id' => ['completed', 'id'],
      'flowdrop_pipeline__workflow_status' => ['workflow_id', $status],
      'flowdrop_pipeline__session_status' => ['session_id', $status],
      'flowdrop_pipeline__parent' => ['parent_pipeline_id'],
    ]);
    $this->assertNotDeclared('flowdrop_pipeline', 'flowdrop_pipeline', $this->deadIndexNames());
  }

  /**
   * Asserts the column specifiers the declared indexes carry, prefix-aware.
   *
   * Index *names* on their own pin nothing about column order, which is the
   * whole point of these indexes — an age-leading and a status-leading index
   * over the same two columns have the same name space and completely
   * different plans. The declared spec is read back out of the live storage
   * schema handler rather than out of the database, so the assertion runs on
   * SQLite as well as MySQL and covers the driver-dependent key prefix at the
   * same time.
   *
   * @param string $entity_type_id
   *   The entity type whose storage schema declares the indexes.
   * @param string $table
   *   The base table name.
   * @param array<string, array<int, mixed>> $expected
   *   Expected column specifiers, keyed by index name.
   */
  private function assertDeclaredIndexes(string $entity_type_id, string $table, array $expected): void {
    $declared = $this->declaredIndexes($entity_type_id, $table);
    foreach ($expected as $name => $columns) {
      $this->assertSame($columns, $declared[$name] ?? NULL, sprintf('Column order of %s.', $name));
    }
  }

  /**
   * Asserts the storage schema declares no index under the given names.
   *
   * @param string $entity_type_id
   *   The entity type whose storage schema is inspected.
   * @param string $table
   *   The base table name.
   * @param string[] $names
   *   Index names that must not be declared.
   */
  private function assertNotDeclared(string $entity_type_id, string $table, array $names): void {
    $declared = $this->declaredIndexes($entity_type_id, $table);
    foreach ($names as $name) {
      $this->assertArrayNotHasKey($name, $declared, sprintf('%s is not declared.', $name));
    }
  }

  /**
   * Every index the entity's storage schema declares for a table.
   *
   * @param string $entity_type_id
   *   The entity type id.
   * @param string $table
   *   The base table name.
   *
   * @return array<string, array<int, mixed>>
   *   Column specifiers keyed by index name.
   */
  private function declaredIndexes(string $entity_type_id, string $table): array {
    $storage = \Drupal::entityTypeManager()->getStorage($entity_type_id);
    $handler = (new \ReflectionMethod($storage, 'getStorageSchema'))->invoke($storage);
    $this->assertIsObject($handler);

    $definition = \Drupal::entityTypeManager()->getDefinition($entity_type_id);
    $this->assertInstanceOf(ContentEntityTypeInterface::class, $definition);

    $schema = (new \ReflectionMethod($handler, 'getEntitySchema'))->invoke($handler, $definition, TRUE);
    $this->assertIsArray($schema);
    $table_schema = $schema[$table] ?? NULL;
    $this->assertIsArray($table_schema);
    $indexes = $table_schema['indexes'] ?? NULL;
    $this->assertIsArray($indexes);

    $declared = [];
    foreach ($indexes as $name => $columns) {
      $this->assertIsString($name);
      $this->assertIsArray($columns);
      $declared[$name] = array_values($columns);
    }

    return $declared;
  }

  /**
   * A column specifier carrying the key prefix this driver actually honours.
   *
   * @param string $column
   *   The column name.
   * @param int $length
   *   The prefix length in characters, applied on MySQL only.
   *
   * @return string|array{string, int}
   *   The expected Schema API column specifier.
   */
  private function prefixed(string $column, int $length): string|array {
    return in_array(\Drupal::database()->driver(), ['mysql', 'mysqli'], TRUE)
      ? [$column, $length]
      : $column;
  }

}
