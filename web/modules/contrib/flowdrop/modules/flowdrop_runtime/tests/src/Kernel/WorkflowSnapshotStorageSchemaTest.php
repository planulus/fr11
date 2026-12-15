<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Kernel;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the snapshot table's lookup indexes: install and upgrade alike.
 *
 * The table carried no index on any of the three columns the runtime queries,
 * and the fix is a storage schema handler that an existing site only picks up
 * when its last-installed entity type definition is re-saved. The update hook
 * must be safe to run twice and must leave no "mismatched entity definitions"
 * behind.
 */
#[Group('flowdrop_runtime')]
class WorkflowSnapshotStorageSchemaTest extends KernelTestBase {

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
    $this->installEntitySchema('flowdrop_pipeline');
    $this->installEntitySchema('flowdrop_workflow_snapshot');
  }

  /**
   * The entity-level indexes this schema declares.
   *
   * Spelled out rather than read from the class, so a rename has to be made
   * deliberately in two places.
   */
  private const array INDEXES = [
    'flowdrop_workflow_snapshot__execution',
    'flowdrop_workflow_snapshot__thread_created',
    'flowdrop_workflow_snapshot__created_status',
  ];

  /**
   * A fresh install carries all three snapshot lookup indexes.
   */
  public function testFreshInstallCarriesTheIndexes(): void {
    $this->assertIndexes('flowdrop_workflow_snapshot', self::INDEXES, TRUE);
  }

  /**
   * The update creates the indexes, twice over, and leaves no mismatch.
   */
  public function testUpdateAppliesTheIndexesIdempotently(): void {
    $this->unwireStorageSchema('flowdrop_workflow_snapshot');
    $this->assertIndexes('flowdrop_workflow_snapshot', self::INDEXES, FALSE);

    \Drupal::moduleHandler()->loadInclude('flowdrop_runtime', 'install');

    flowdrop_runtime_update_10005();
    $this->assertIndexes('flowdrop_workflow_snapshot', self::INDEXES, TRUE);

    // Running it again must neither throw nor change anything.
    flowdrop_runtime_update_10005();
    $this->assertIndexes('flowdrop_workflow_snapshot', self::INDEXES, TRUE);

    $this->assertNoPendingDefinitionChanges('flowdrop_workflow_snapshot');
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
   * The declared column order of every index, and of none that was dropped.
   *
   * Names alone would let a reordered index pass; this is what pins the
   * ordering the EXPLAIN plans depend on.
   */
  public function testTheDeclaredColumnOrderIsPinned(): void {
    $this->assertDeclaredIndexes('flowdrop_workflow_snapshot', 'flowdrop_workflow_snapshot', [
      'flowdrop_workflow_snapshot__execution' => [$this->prefixed('execution_id', 64)],
      'flowdrop_workflow_snapshot__thread_created' => [$this->prefixed('thread_id', 64), 'created'],
      'flowdrop_workflow_snapshot__created_status' => ['created', 'snapshot_status'],
    ]);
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
