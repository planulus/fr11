<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_memory\Kernel;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the memory record indexes that were declared but never installed.
 *
 * MemoryRecordStorageSchema has declared indexes since 89ff01b7 and no
 * upgraded site ever got them: the handler is resolved from the
 * last-installed entity type definition, and that definition predates the
 * declaration. Fresh installs were fine, which is why the gap survived — so
 * both routes are pinned here, along with the update hook's idempotence, its
 * interaction with the uncache post_update that runs after it, and the
 * removal of the redundant `memory_scope_index` declaration.
 */
#[Group('flowdrop_memory')]
class MemoryRecordStorageSchemaTest extends KernelTestBase {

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
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_orchestration',
    'flowdrop_memory',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('flowdrop_memory_record');
  }

  /**
   * The entity-level indexes MemoryRecordStorageSchema declares.
   */
  private const array INDEXES = [
    'memory_scope_lookup',
    'memory_expiry_index',
  ];

  /**
   * The declaration that was removed as a strict prefix of the lookup index.
   */
  private const string REMOVED_INDEX = 'memory_scope_index';

  /**
   * A fresh install carries both declared indexes and not the removed one.
   */
  public function testFreshInstallCarriesTheIndexes(): void {
    $this->assertIndexes('flowdrop_memory_record', self::INDEXES, TRUE);
    $this->assertIndexes('flowdrop_memory_record', [self::REMOVED_INDEX], FALSE);
  }

  /**
   * The update creates the indexes, twice over, and leaves no mismatch.
   *
   * Unwiring the handler reproduces exactly the state every upgraded site is
   * in: the class has been declared since 89ff01b7, but the definition saved
   * when the module was installed predates it, so the declaration was inert.
   */
  public function testUpdateAppliesTheIndexesIdempotently(): void {
    $this->unwireStorageSchema('flowdrop_memory_record');
    $this->assertIndexes('flowdrop_memory_record', self::INDEXES, FALSE);

    \Drupal::moduleHandler()->loadInclude('flowdrop_memory', 'install');

    flowdrop_memory_update_10002();
    $this->assertIndexes('flowdrop_memory_record', self::INDEXES, TRUE);
    $this->assertIndexes('flowdrop_memory_record', [self::REMOVED_INDEX], FALSE);

    // Running it again must neither throw nor change anything.
    flowdrop_memory_update_10002();
    $this->assertIndexes('flowdrop_memory_record', self::INDEXES, TRUE);
    $this->assertIndexes('flowdrop_memory_record', [self::REMOVED_INDEX], FALSE);

    $this->assertNoPendingDefinitionChanges('flowdrop_memory_record');
  }

  /**
   * The companion post_update is safe on top of the schema update.
   *
   * The uncache post_update re-saves the same definition for an unrelated
   * reason and always runs after every hook_update_N, so the pair must be a
   * no-op in that order.
   */
  public function testUncachePostUpdateLeavesTheIndexesAlone(): void {
    \Drupal::moduleHandler()->loadInclude('flowdrop_memory', 'install');
    \Drupal::moduleHandler()->loadInclude('flowdrop_memory', 'post_update.php');

    flowdrop_memory_update_10002();
    flowdrop_memory_post_update_uncache_memory_record();

    $this->assertIndexes('flowdrop_memory_record', self::INDEXES, TRUE);
    $this->assertNoPendingDefinitionChanges('flowdrop_memory_record');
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
    $this->assertDeclaredIndexes('flowdrop_memory_record', 'flowdrop_memory_record', [
      'memory_scope_lookup' => [
        $this->prefixed('scope', 191),
        $this->prefixed('scope_id', 191),
        $this->prefixed('memory_key', 191),
      ],
      'memory_expiry_index' => ['expires'],
    ]);
    $this->assertNotDeclared('flowdrop_memory_record', 'flowdrop_memory_record', [self::REMOVED_INDEX]);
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
