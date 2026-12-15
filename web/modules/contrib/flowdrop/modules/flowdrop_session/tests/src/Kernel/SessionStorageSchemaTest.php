<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Kernel;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageStorageSchema;
use Drupal\flowdrop_session\Entity\FlowDropSessionStorageSchema;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the session and session message indexes: install and upgrade alike.
 *
 * One update hook covers both entity types, since both storage schema
 * handlers only become active when their last-installed entity type
 * definition is re-saved, and both drop a single-column field index on the
 * way. It must be safe to run twice and must leave no "mismatched entity
 * definitions" behind for either type.
 */
#[Group('flowdrop_session')]
class SessionStorageSchemaTest extends KernelTestBase {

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
    $this->installEntitySchema('flowdrop_pipeline');
    $this->installEntitySchema('flowdrop_session');
    $this->installEntitySchema('flowdrop_session_message');
  }

  /**
   * The entity-level index declared on the session table.
   *
   * Spelled out rather than read from the class, so a rename has to be made
   * deliberately in two places.
   */
  private const array SESSION_INDEXES = [
    'flowdrop_session__changed_status',
  ];

  /**
   * The entity-level indexes declared on the session message table.
   *
   * Both orders of (timestamp, status) are here on purpose: the retention
   * report needs the age-leading one, CronHooks::findStaleMessages() needs
   * the status-leading one, and neither serves the other.
   */
  private const array MESSAGE_INDEXES = [
    'flowdrop_session_message__session_sequence',
    'flowdrop_session_message__session_execution',
    'flowdrop_session_message__session_role_timestamp',
    'flowdrop_session_message__timestamp_status',
    'flowdrop_session_message__status_timestamp',
  ];

  /**
   * A fresh install carries every declared index and neither dead one.
   */
  public function testFreshInstallCarriesTheIndexes(): void {
    $this->assertIndexes('flowdrop_session', self::SESSION_INDEXES, TRUE);
    $this->assertIndexes('flowdrop_session', $this->deadSessionIndexNames(), FALSE);
    $this->assertIndexes('flowdrop_session_message', self::MESSAGE_INDEXES, TRUE);
    $this->assertIndexes('flowdrop_session_message', $this->deadMessageIndexNames(), FALSE);
  }

  /**
   * The session's workflow_id index survives — no composite leads on it.
   *
   * `SessionService::getSessionsByWorkflow()` asks
   * `workflow_id = :id ORDER BY created DESC`.
   */
  public function testTheSessionWorkflowIdIndexIsKept(): void {
    $this->assertIndexes(
      'flowdrop_session',
      [$this->fieldIndexName('flowdrop_session', 'workflow_id', 'target_id')],
      TRUE,
    );
  }

  /**
   * The update covers both entity types and repeats cleanly.
   */
  public function testUpdateAppliesTheIndexesIdempotently(): void {
    $this->unwireStorageSchema('flowdrop_session');
    $this->unwireStorageSchema('flowdrop_session_message');
    $this->resaveFieldStorage('flowdrop_session', FlowDropSessionStorageSchema::UNINDEXED_FIELDS);
    $this->resaveFieldStorage('flowdrop_session_message', FlowDropSessionMessageStorageSchema::UNINDEXED_FIELDS);

    $this->assertIndexes('flowdrop_session', self::SESSION_INDEXES, FALSE);
    $this->assertIndexes('flowdrop_session_message', self::MESSAGE_INDEXES, FALSE);
    // The pre-state assertions stay permanently: the dead-index names are
    // rebuilt from core's own naming rule, and only a run that has seen them
    // exist proves the reconstruction is still right. Without it the
    // post-update "absent" assertions would pass vacuously on a typo.
    $this->assertIndexes('flowdrop_session', $this->deadSessionIndexNames(), TRUE);
    $this->assertIndexes('flowdrop_session_message', $this->deadMessageIndexNames(), TRUE);

    \Drupal::moduleHandler()->loadInclude('flowdrop_session', 'install');

    flowdrop_session_update_10005();
    $this->assertPostUpdateState();

    // Running it again must neither throw nor change anything.
    flowdrop_session_update_10005();
    $this->assertPostUpdateState();

    $this->assertNoPendingDefinitionChanges('flowdrop_session');
    $this->assertNoPendingDefinitionChanges('flowdrop_session_message');
  }

  /**
   * Asserts both tables carry the declared indexes and neither dead one.
   */
  private function assertPostUpdateState(): void {
    $this->assertIndexes('flowdrop_session', self::SESSION_INDEXES, TRUE);
    $this->assertIndexes('flowdrop_session', $this->deadSessionIndexNames(), FALSE);
    $this->assertIndexes('flowdrop_session_message', self::MESSAGE_INDEXES, TRUE);
    $this->assertIndexes('flowdrop_session_message', $this->deadMessageIndexNames(), FALSE);
  }

  /**
   * The auto-generated index names suppressed on the session table.
   *
   * @return string[]
   *   Index names that must not exist once the handler is active.
   */
  private function deadSessionIndexNames(): array {
    return [$this->fieldIndexName('flowdrop_session', 'execution_mode')];
  }

  /**
   * The auto-generated index names suppressed on the message table.
   *
   * @return string[]
   *   Index names that must not exist once the handler is active.
   */
  private function deadMessageIndexNames(): array {
    return [$this->fieldIndexName('flowdrop_session_message', 'session_id', 'target_id')];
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
    $status = $this->prefixed('status', 32);

    $this->assertDeclaredIndexes('flowdrop_session', 'flowdrop_session', [
      'flowdrop_session__changed_status' => ['changed', $status],
    ]);
    $this->assertNotDeclared('flowdrop_session', 'flowdrop_session', $this->deadSessionIndexNames());

    $this->assertDeclaredIndexes('flowdrop_session_message', 'flowdrop_session_message', [
      'flowdrop_session_message__session_sequence' => ['session_id', 'sequence_number'],
      'flowdrop_session_message__session_execution' => ['session_id', $this->prefixed('execution_id', 64)],
      'flowdrop_session_message__session_role_timestamp' => ['session_id', $this->prefixed('role', 16), 'timestamp'],
      // Both orders, and each in its own order: the retention sweep needs
      // timestamp first, findStaleMessages() needs status first.
      'flowdrop_session_message__timestamp_status' => ['timestamp', $status],
      'flowdrop_session_message__status_timestamp' => [$status, 'timestamp'],
    ]);
    $this->assertNotDeclared('flowdrop_session_message', 'flowdrop_session_message', $this->deadMessageIndexNames());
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
