<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Kernel\Retention;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;
use Drupal\flowdrop\Retention\RetentionInfoInterface;
use Drupal\flowdrop\Retention\RetentionReportInterface;

/**
 * Brings up every runtime entity type the retention declaration names.
 *
 * The declaration is filtered to installed entity types, so a test that
 * installs a subset proves nothing about the rest. This base installs the
 * whole set once.
 */
#[RunTestsInSeparateProcesses]
abstract class RetentionKernelTestBase extends KernelTestBase {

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
    'flowdrop_ui_components',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_node_processor',
    'flowdrop_workflow',
    'flowdrop_orchestration',
    'flowdrop_runtime',
    'flowdrop_pipeline',
    'flowdrop_job',
    'flowdrop_session',
    'flowdrop_interrupt',
    'flowdrop_stategraph',
    'flowdrop_memory',
  ];

  /**
   * Every entity type the retention declaration covers.
   */
  protected const ENTITY_TYPES = [
    'flowdrop_workflow',
    'flowdrop_workflow_snapshot',
    'flowdrop_pipeline',
    'flowdrop_job',
    'flowdrop_session',
    'flowdrop_session_message',
    'flowdrop_interrupt',
    'state_checkpoint',
    'flowdrop_memory_record',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    foreach (self::ENTITY_TYPES as $entityTypeId) {
      $this->installEntitySchema($entityTypeId);
    }
    $this->installConfig(['flowdrop', 'flowdrop_interrupt', 'flowdrop_runtime', 'flowdrop_pipeline']);
  }

  /**
   * Creates a pipeline with a fixed status and age.
   *
   * The `changed` column is written straight to the base table after the
   * save. ChangedItem resets `changed` to the request time whenever the
   * submitted value still equals the original one, so a setChangedTime()
   * before save() is silently discarded on the very first save — which is
   * exactly the save a fixture makes. A direct UPDATE is the only way to
   * plant an old row, and it is what the retention report reads anyway.
   *
   * @param string $status
   *   The pipeline status.
   * @param int $daysAgo
   *   How far back to date the row.
   *
   * @return string
   *   The pipeline id.
   */
  protected function createPipeline(string $status, int $daysAgo): string {
    $storage = $this->entityTypeManager()->getStorage('flowdrop_pipeline');
    $pipeline = $storage->create([
      'bundle' => 'default',
      'label' => 'Retention fixture',
      'workflow_id' => 'retention_fixture',
      'status' => $status,
    ]);
    $pipeline->save();
    $id = (string) $pipeline->id();

    $changed = $this->time()->getRequestTime() - ($daysAgo * 86400);
    $this->connection()
      ->update('flowdrop_pipeline')
      ->fields(['changed' => $changed])
      ->condition('id', $id)
      ->execute();

    $storage->resetCache([$id]);

    return $id;
  }

  /**
   * The entity type manager.
   *
   * @return \Drupal\Core\Entity\EntityTypeManagerInterface
   *   The service.
   */
  protected function entityTypeManager(): EntityTypeManagerInterface {
    $service = $this->container->get('entity_type.manager');
    $this->assertInstanceOf(EntityTypeManagerInterface::class, $service);

    return $service;
  }

  /**
   * The database connection.
   *
   * @return \Drupal\Core\Database\Connection
   *   The service.
   */
  protected function connection(): Connection {
    $service = $this->container->get('database');
    $this->assertInstanceOf(Connection::class, $service);

    return $service;
  }

  /**
   * The time service.
   *
   * @return \Drupal\Component\Datetime\TimeInterface
   *   The service.
   */
  protected function time(): TimeInterface {
    $service = $this->container->get('datetime.time');
    $this->assertInstanceOf(TimeInterface::class, $service);

    return $service;
  }

  /**
   * The retention declaration service.
   *
   * @return \Drupal\flowdrop\Retention\RetentionInfoInterface
   *   The service.
   */
  protected function infoService(): RetentionInfoInterface {
    $service = $this->container->get('flowdrop.retention_info');
    $this->assertInstanceOf(RetentionInfoInterface::class, $service);

    return $service;
  }

  /**
   * Creates a session with a fixed status and age.
   *
   * Dated the same way as createPipeline(), and for the same reason.
   *
   * @param string $status
   *   The session status.
   * @param int $daysAgo
   *   How far back to date the row.
   *
   * @return string
   *   The session id.
   */
  protected function createSession(string $status, int $daysAgo): string {
    $storage = $this->entityTypeManager()->getStorage('flowdrop_session');
    $session = $storage->create([
      'name' => 'Retention fixture',
      'workflow_id' => 'retention_fixture',
      'status' => $status,
    ]);
    $session->save();
    $id = (string) $session->id();

    $this->connection()
      ->update('flowdrop_session')
      ->fields(['changed' => $this->time()->getRequestTime() - ($daysAgo * 86400)])
      ->condition('id', $id)
      ->execute();

    $storage->resetCache([$id]);

    return $id;
  }

  /**
   * Creates a workflow snapshot with a fixed status and age.
   *
   * @param string $status
   *   The snapshot status.
   * @param int $daysAgo
   *   How far back to date the row.
   *
   * @return string
   *   The snapshot id.
   */
  protected function createSnapshot(string $status, int $daysAgo): string {
    $storage = $this->entityTypeManager()->getStorage('flowdrop_workflow_snapshot');
    $snapshot = $storage->create([
      'label' => 'Retention fixture',
      'workflow_id' => 'retention_fixture',
      'workflow_version' => 'v1',
      'execution_id' => 'exec-' . $status . '-' . $daysAgo,
      'snapshot_status' => $status,
    ]);
    $snapshot->save();
    $id = (string) $snapshot->id();

    $this->connection()
      ->update('flowdrop_workflow_snapshot')
      ->fields(['created' => $this->time()->getRequestTime() - ($daysAgo * 86400)])
      ->condition('id', $id)
      ->execute();

    $storage->resetCache([$id]);

    return $id;
  }

  /**
   * Whether the test database can answer an information_schema size query.
   *
   * @return bool
   *   TRUE on MySQL/MariaDB.
   */
  protected function databaseReportsTableSizes(): bool {
    return in_array($this->connection()->driver(), ['mysql', 'mysqli'], TRUE);
  }

  /**
   * Reads a declaration key that must be a list of strings.
   *
   * @param array<string, mixed> $declaration
   *   The declaration.
   * @param string $key
   *   The key to read.
   *
   * @return array<int, string>
   *   The list.
   */
  protected function declarationList(array $declaration, string $key): array {
    $value = $declaration[$key] ?? NULL;
    $this->assertIsArray($value, "Declaration key $key is not a list.");
    foreach ($value as $item) {
      $this->assertIsString($item, "Declaration key $key holds a non-string.");
    }

    /** @var array<int, string> $value */
    return array_values($value);
  }

  /**
   * Reads a declaration key that must be renderable as a string.
   *
   * @param array<string, mixed> $declaration
   *   The declaration.
   * @param string $key
   *   The key to read.
   *
   * @return string
   *   The rendered value.
   */
  protected function declarationString(array $declaration, string $key): string {
    $value = $declaration[$key] ?? NULL;
    $this->assertTrue(is_string($value) || $value instanceof \Stringable, "Declaration key $key is not renderable.");

    return (string) $value;
  }

  /**
   * The retention report service.
   *
   * @return \Drupal\flowdrop\Retention\RetentionReportInterface
   *   The service.
   */
  protected function reportService(): RetentionReportInterface {
    $service = $this->container->get('flowdrop.retention_report');
    $this->assertInstanceOf(RetentionReportInterface::class, $service);

    return $service;
  }

}
