<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Kernel;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptStorageSchema;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the interrupt table's hot-path indexes: install and upgrade alike.
 *
 * The inward-signal index was installed with the raw Schema API, which left
 * it out of the entity's stored schema data; the five added here go through
 * the storage schema handler, which an existing site only picks up when its
 * last-installed entity type definition is re-saved — and which re-records
 * the old index at the same time. Two single-column field indexes, each a
 * strict prefix of a new composite, go in the same hook. It must be safe to
 * run twice and must leave no "mismatched entity definitions" behind.
 */
#[Group('flowdrop_interrupt')]
class InterruptStorageSchemaTest extends KernelTestBase {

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
    'flowdrop_interrupt',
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
    $this->installEntitySchema('flowdrop_workflow_snapshot');
    $this->installEntitySchema('flowdrop_session');
    $this->installEntitySchema('flowdrop_session_message');
    $this->installEntitySchema('flowdrop_interrupt');
  }

  /**
   * The index flowdrop_interrupt_update_10005() creates with the raw API.
   */
  private const string INWARD_SIGNAL_INDEX = 'flowdrop_interrupt__inward_signal';

  /**
   * The entity-level indexes this schema declares.
   *
   * Spelled out rather than read from the class, so a rename has to be made
   * deliberately in two places.
   */
  private const array INDEXES = [
    'flowdrop_interrupt__inward_signal',
    'flowdrop_interrupt__pipeline_status_created',
    'flowdrop_interrupt__session_status',
    'flowdrop_interrupt__uid_status',
    'flowdrop_interrupt__status_scheduled_type',
    'flowdrop_interrupt__changed_status',
  ];

  /**
   * A fresh install carries every declared index and neither dead one.
   */
  public function testFreshInstallCarriesTheIndexes(): void {
    $this->assertIndexes('flowdrop_interrupt', self::INDEXES, TRUE);
    $this->assertIndexes('flowdrop_interrupt', $this->deadIndexNames(), FALSE);
  }

  /**
   * The update creates the indexes, twice over, and leaves no mismatch.
   */
  public function testUpdateAppliesTheIndexesIdempotently(): void {
    $this->unwireStorageSchema('flowdrop_interrupt');
    $this->resaveFieldStorage('flowdrop_interrupt', FlowDropInterruptStorageSchema::UNINDEXED_FIELDS);

    $this->assertIndexes('flowdrop_interrupt', self::INDEXES, FALSE);
    // The pre-state assertion stays permanently: the dead-index names are
    // rebuilt from core's own naming rule, and only a run that has seen them
    // exist proves the reconstruction is still right.
    $this->assertIndexes('flowdrop_interrupt', $this->deadIndexNames(), TRUE);

    \Drupal::moduleHandler()->loadInclude('flowdrop_interrupt', 'install');

    flowdrop_interrupt_update_10008();
    $this->assertIndexes('flowdrop_interrupt', self::INDEXES, TRUE);
    $this->assertIndexes('flowdrop_interrupt', $this->deadIndexNames(), FALSE);

    // Running it again must neither throw nor change anything.
    flowdrop_interrupt_update_10008();
    $this->assertIndexes('flowdrop_interrupt', self::INDEXES, TRUE);
    $this->assertIndexes('flowdrop_interrupt', $this->deadIndexNames(), FALSE);

    $this->assertNoPendingDefinitionChanges('flowdrop_interrupt');
  }

  /**
   * The auto-generated index names of the suppressed base fields.
   *
   * @return string[]
   *   Index names that must not exist once the handler is active.
   */
  private function deadIndexNames(): array {
    return array_map(
      fn (string $field): string => $this->fieldIndexName('flowdrop_interrupt', $field, 'target_id'),
      FlowDropInterruptStorageSchema::UNINDEXED_FIELDS,
    );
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
   * reproducing the rule is the only way to name the index under test.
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
    $pipeline = $this->prefixed('pipeline_id', 64);
    $this->assertDeclaredIndexes('flowdrop_interrupt', 'flowdrop_interrupt', [
      'flowdrop_interrupt__inward_signal' => [
        $this->prefixed('target_pipeline_id', 64),
        'direction',
        'status',
      ],
      'flowdrop_interrupt__pipeline_status_created' => [$pipeline, 'status', 'created'],
      'flowdrop_interrupt__session_status' => ['session_id', 'status', 'created'],
      'flowdrop_interrupt__uid_status' => ['uid', 'status', 'created'],
      // scheduled_at must precede the IN-listed type, or the sweeper's
      // ORDER BY scheduled_at filesorts. Measured both ways.
      'flowdrop_interrupt__status_scheduled_type' => ['status', 'scheduled_at', 'type'],
      'flowdrop_interrupt__changed_status' => ['changed', 'status'],
    ]);
    $this->assertNotDeclared('flowdrop_interrupt', 'flowdrop_interrupt', $this->deadIndexNames());
  }

  /**
   * The update survives an index that exists physically but is unrecorded.
   *
   * Update 10005 added the inward-signal index with the
   * raw Schema API, which leaves it out of the entity's stored schema data.
   * A
   * site that ran it is therefore in a state core never created on its own:
   * `onEntityTypeUpdate()` will not drop the index first, because its own
   * record of the schema does not mention it, and then creates it. That is
   * safe — `SqlContentEntityStorageSchema::addIndex()` drops before it adds,
   * unlike the raw `Schema::addIndex()` that throws on a duplicate — but the
   * safety is one method call deep, so it is pinned here rather than assumed.
   */
  public function testUpdateSurvivesAnUnrecordedRawIndex(): void {
    \Drupal::moduleHandler()->loadInclude('flowdrop_interrupt', 'install');

    // Reproduce the state exactly: no handler, so nothing is recorded, and
    // then the raw index put back the way update 10005 created it.
    $this->unwireStorageSchema('flowdrop_interrupt');
    $this->assertIndexes('flowdrop_interrupt', [self::INWARD_SIGNAL_INDEX], FALSE);
    flowdrop_interrupt_update_10005();
    $this->assertIndexes('flowdrop_interrupt', [self::INWARD_SIGNAL_INDEX], TRUE);

    flowdrop_interrupt_update_10008();
    $this->assertIndexes('flowdrop_interrupt', self::INDEXES, TRUE);

    // Running it again must neither throw nor change anything.
    flowdrop_interrupt_update_10008();
    $this->assertIndexes('flowdrop_interrupt', self::INDEXES, TRUE);

    $this->assertNoPendingDefinitionChanges('flowdrop_interrupt');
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
