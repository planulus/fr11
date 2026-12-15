<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Retention;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Psr\Log\LoggerInterface;

/**
 * Measures FlowDrop's runtime stores and previews what a policy would match.
 *
 * Read-only in the strictest sense: this service runs COUNT and MIN queries
 * and reads `information_schema`. It never deletes, nulls or rewrites a row,
 * and no retention mode changes that in this release — `delete` is accepted
 * by the schema so a later release can honour it, but nothing sweeps today.
 * The `eligible*` numbers are a dry run, not a plan of record.
 *
 * This is an operational size-and-age report, NOT a GDPR erasure mechanism:
 * it makes no claim about personal data, offers no subject-level deletion,
 * and satisfying an erasure request needs a targeted process, not a
 * time-based policy.
 *
 * The whole report is cached because every line is a table scan. Computing
 * one is therefore an explicit act — a drush run, a refresh, or the daily
 * cron warm — and readers that render on a page request use cached()
 * instead, which never scans and simply says nothing is computed yet. The
 * stored report is permanent rather than timed: cron replaces it once a day,
 * and a report that expired on its own timer between two cron runs would
 * leave the status report blank for most of that day. It carries the config
 * cache tags of every setting it renders, so changing a mode or a threshold
 * drops it immediately rather than leaving a stale answer standing.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class RetentionReport implements RetentionReportInterface {

  use StringTranslationTrait;

  /**
   * Constructs a RetentionReport object.
   *
   * @param \Drupal\flowdrop\Retention\RetentionInfoInterface $retentionInfo
   *   The retention declarations.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   The cache bin holding the computed report.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Psr\Log\LoggerInterface $logger
   *   The FlowDrop logger channel.
   */
  public function __construct(
    private readonly RetentionInfoInterface $retentionInfo,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly CacheBackendInterface $cache,
    private readonly TimeInterface $time,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function report(bool $refresh = FALSE): array {
    if (!$refresh) {
      $stored = $this->cached();
      if ($stored !== NULL) {
        return $stored;
      }
    }

    $now = $this->time->getRequestTime();
    $declarations = $this->retentionInfo->getDeclarations();
    $tableSizes = $this->tableSizes($declarations);

    $rows = [];
    foreach ($declarations as $entityTypeId => $declaration) {
      $rows[$entityTypeId] = $this->row($entityTypeId, $declaration, $now, $tableSizes);
    }

    $this->cache->set(self::CACHE_ID, $rows, CacheBackendInterface::CACHE_PERMANENT, self::CACHE_TAGS);

    return $rows;
  }

  /**
   * {@inheritdoc}
   */
  public function cached(): ?array {
    $item = $this->cache->get(self::CACHE_ID);
    if ($item === FALSE || !is_array($item->data)) {
      return NULL;
    }

    /** @var array<string, \Drupal\flowdrop\Retention\RetentionRow> $rows */
    $rows = array_filter($item->data, static fn (mixed $row): bool => $row instanceof RetentionRow);

    return $rows === [] ? NULL : $rows;
  }

  /**
   * Measures one declared entity type.
   *
   * A broken table must not blank the whole report, so any failure becomes a
   * row of NULLs carrying the message.
   *
   * @param string $entityTypeId
   *   The entity type id.
   * @param array<string, mixed> $declaration
   *   The retention declaration for it.
   * @param int $now
   *   The request timestamp.
   * @param array<string, int> $tableSizes
   *   Byte sizes keyed by prefixed table name, from one batched query.
   *
   * @return \Drupal\flowdrop\Retention\RetentionRow
   *   The measured row.
   */
  private function row(string $entityTypeId, array $declaration, int $now, array $tableSizes): RetentionRow {
    $label = $declaration['label'] instanceof TranslatableMarkup
      ? $declaration['label']
      : new TranslatableMarkup('@type', ['@type' => $entityTypeId]);
    $kind = is_string($declaration['kind'] ?? NULL) ? $declaration['kind'] : RetentionInfoInterface::KIND_POLICY;
    $mode = $this->mode($declaration);

    try {
      $storage = $this->entityTypeManager->getStorage($entityTypeId);
      if (!$storage instanceof SqlContentEntityStorage) {
        throw new \RuntimeException("Entity type {$entityTypeId} is not SQL-backed.");
      }

      $ageField = is_string($declaration['age_field'] ?? NULL) ? $declaration['age_field'] : 'created';
      $statusField = is_string($declaration['status_field'] ?? NULL) ? $declaration['status_field'] : NULL;
      $terminal = $this->stringList($declaration['terminal_statuses'] ?? []);
      $nonTerminal = $this->stringList($declaration['non_terminal_statuses'] ?? []);
      $failure = $this->stringList($declaration['failure_statuses'] ?? []);
      $success = array_values(array_diff($terminal, $failure));

      // A store somebody else sweeps is measured against what that sweeper
      // will actually take, not against everything that is finished.
      $sweptStatuses = $this->sweptStatuses($entityTypeId);
      if ($sweptStatuses !== NULL) {
        $success = array_values(array_intersect($success, $sweptStatuses));
        $failure = array_values(array_intersect($failure, $sweptStatuses));
      }

      // A TTL type is judged on its expiry stamp, not on its age: `expires`
      // points into the future and is NULL for a permanent record.
      $eligibilityField = is_string($declaration['expiry_field'] ?? NULL)
        ? $declaration['expiry_field']
        : $ageField;

      $total = $this->count($entityTypeId);
      $bytes = $this->bytes($storage, $tableSizes);
      $oldest = $this->oldest($storage, $ageField);

      // Stated as an inclusion, not `NOT IN`: the composite
      // (status, <age field>) index can serve an IN list and cannot serve a
      // negation, and this is the one query that runs over every live row.
      $excluded = NULL;
      if ($statusField !== NULL && $nonTerminal !== []) {
        $excluded = $this->count($entityTypeId, static function (QueryInterface $query) use ($statusField, $nonTerminal): void {
          $query->condition($statusField, $nonTerminal, 'IN');
        });
      }

      [$successCutoff, $failureCutoff] = $this->cutoffs($declaration, $now);

      // An empty status list would compile to `IN ()`, which throws, so the
      // count is settled before any query is built rather than after.
      $eligibleSuccess = NULL;
      $eligibleFailure = NULL;
      if ($successCutoff !== NULL) {
        if ($statusField !== NULL && $success === []) {
          $eligibleSuccess = 0;
        }
        else {
          $eligibleSuccess = $this->count($entityTypeId, static function (QueryInterface $query) use ($statusField, $success, $eligibilityField, $successCutoff): void {
            if ($statusField !== NULL) {
              $query->condition($statusField, $success, 'IN');
            }
            $query->condition($eligibilityField, $successCutoff, '<');
          });
        }
      }
      if ($failureCutoff !== NULL && $statusField !== NULL && $failure !== []) {
        $eligibleFailure = $this->count($entityTypeId, static function (QueryInterface $query) use ($statusField, $failure, $eligibilityField, $failureCutoff): void {
          $query->condition($statusField, $failure, 'IN');
          $query->condition($eligibilityField, $failureCutoff, '<');
        });
      }

      return new RetentionRow(
        entityTypeId: $entityTypeId,
        label: $label,
        kind: $kind,
        mode: $mode,
        rows: $total,
        bytes: $bytes,
        oldest: $oldest,
        excludedRows: $excluded,
        eligibleSuccess: $eligibleSuccess,
        eligibleFailure: $eligibleFailure,
        eligibleBytesEstimate: $this->estimateBytes($bytes, $total, ($eligibleSuccess ?? 0) + ($eligibleFailure ?? 0)),
        existingPolicy: $this->existingPolicy($entityTypeId, $kind),
        generated: $now,
      );
    }
    catch (\Exception $e) {
      $this->logger->warning('Retention report could not measure @type: @message', [
        '@type' => $entityTypeId,
        '@message' => $e->getMessage(),
      ]);

      return new RetentionRow(
        entityTypeId: $entityTypeId,
        label: $label,
        kind: $kind,
        mode: $mode,
        rows: NULL,
        bytes: NULL,
        oldest: NULL,
        excludedRows: NULL,
        eligibleSuccess: NULL,
        eligibleFailure: NULL,
        eligibleBytesEstimate: NULL,
        existingPolicy: $this->existingPolicy($entityTypeId, $kind),
        generated: $now,
        error: $e->getMessage(),
      );
    }
  }

  /**
   * Counts entities, optionally narrowed by a caller-supplied condition.
   *
   * @param string $entityTypeId
   *   The entity type id.
   * @param (callable(\Drupal\Core\Entity\Query\QueryInterface): void)|null $narrow
   *   Applied to the query before counting.
   *
   * @return int
   *   The row count.
   */
  private function count(string $entityTypeId, ?callable $narrow = NULL): int {
    $query = $this->entityTypeManager->getStorage($entityTypeId)->getQuery();
    // Access bypassed: system reporting operation runs without user context.
    $query->accessCheck(FALSE);
    if ($narrow !== NULL) {
      $narrow($query);
    }
    $result = $query->count()->execute();

    return is_numeric($result) ? (int) $result : 0;
  }

  /**
   * The oldest value of the age field across the base table.
   *
   * @param \Drupal\Core\Entity\Sql\SqlContentEntityStorage $storage
   *   The entity storage.
   * @param string $ageField
   *   The declared age field name.
   *
   * @return int|null
   *   The oldest timestamp, or NULL when the table is empty or the value is
   *   not a timestamp.
   */
  private function oldest(SqlContentEntityStorage $storage, string $ageField): ?int {
    $mapping = $storage->getTableMapping();
    $baseTable = $storage->getBaseTable();
    if (!is_string($baseTable) || $baseTable === '') {
      return NULL;
    }
    $columns = $mapping->getColumnNames($ageField);
    $column = is_array($columns) && isset($columns['value']) && is_string($columns['value'])
      ? $columns['value']
      : $ageField;

    $select = $this->database->select($baseTable, 'base');
    $select->addExpression('MIN(base.' . $this->database->escapeField($column) . ')', 'oldest');
    $statement = $select->execute();
    $value = $statement === NULL ? NULL : $statement->fetchField();

    return is_numeric($value) && (int) $value > 0 ? (int) $value : NULL;
  }

  /**
   * Storage footprint of one entity type, from the batched measurement.
   *
   * @param \Drupal\Core\Entity\Sql\SqlContentEntityStorage $storage
   *   The entity storage.
   * @param array<string, int> $tableSizes
   *   Byte sizes keyed by prefixed table name.
   *
   * @return int|null
   *   Data plus index length in bytes, or NULL when not measurable.
   */
  private function bytes(SqlContentEntityStorage $storage, array $tableSizes): ?int {
    if ($tableSizes === []) {
      return NULL;
    }

    $bytes = NULL;
    foreach ($this->tableNames($storage) as $table) {
      if (isset($tableSizes[$table])) {
        $bytes = ($bytes ?? 0) + $tableSizes[$table];
      }
    }

    return $bytes;
  }

  /**
   * Measures every table of every declared type in one query.
   *
   * `information_schema` is MySQL/MariaDB only, so this is empty rather than
   * an error on SQLite or PostgreSQL — a missing size must never cost the
   * site its counts. One query for the whole report, not one per type:
   * `information_schema.TABLES` is not cheap to open.
   *
   * The figures are the server's cached statistics, not a live measurement.
   * MySQL 8 refreshes them only every `information_schema_stats_expiry`
   * seconds (86400 by default), so a size can lag the table by up to a day;
   * MariaDB and MySQL 5.7 recompute on read. For a report rebuilt daily that
   * is the right trade — `ANALYZE TABLE` on every runtime table would cost
   * more than the number is worth.
   *
   * @param array<string, array<string, mixed>> $declarations
   *   The retention declarations.
   *
   * @return array<string, int>
   *   Data plus index length in bytes, keyed by prefixed table name. Empty
   *   when the database cannot answer.
   */
  private function tableSizes(array $declarations): array {
    if (!in_array($this->database->driver(), ['mysql', 'mysqli'], TRUE)) {
      return [];
    }

    $options = $this->database->getConnectionOptions();
    $schema = $options['database'] ?? NULL;
    if (!is_string($schema) || $schema === '') {
      return [];
    }

    $tables = [];
    foreach (array_keys($declarations) as $entityTypeId) {
      try {
        $storage = $this->entityTypeManager->getStorage($entityTypeId);
      }
      catch (\Exception) {
        continue;
      }
      if ($storage instanceof SqlContentEntityStorage) {
        $tables = array_merge($tables, $this->tableNames($storage));
      }
    }
    $tables = array_values(array_unique($tables));
    if ($tables === []) {
      return [];
    }

    $statement = $this->database->query(
      'SELECT TABLE_NAME AS t, DATA_LENGTH + INDEX_LENGTH AS bytes FROM information_schema.TABLES WHERE TABLE_SCHEMA = :schema AND TABLE_NAME IN (:tables[])',
      [':schema' => $schema, ':tables[]' => $tables],
    );
    if ($statement === NULL) {
      return [];
    }

    $sizes = [];
    foreach ($statement as $record) {
      if (is_object($record) && isset($record->t, $record->bytes) && is_scalar($record->t) && is_numeric($record->bytes)) {
        $sizes[(string) $record->t] = (int) $record->bytes;
      }
    }

    return $sizes;
  }

  /**
   * Every prefixed table an entity type stores data in.
   *
   * Read from the table mapping rather than guessed from the base table
   * name, so a dedicated field table keeps counting even if core ever stops
   * naming them `<base>__<field>`.
   *
   * @param \Drupal\Core\Entity\Sql\SqlContentEntityStorage $storage
   *   The entity storage.
   *
   * @return array<int, string>
   *   The prefixed table names.
   */
  private function tableNames(SqlContentEntityStorage $storage): array {
    $prefix = $this->database->getPrefix();
    $names = [];
    foreach ($storage->getTableMapping()->getTableNames() as $table) {
      if (is_string($table) && $table !== '') {
        $names[] = $prefix . $table;
      }
    }

    return $names;
  }

  /**
   * Pro-rates the measured size across the eligible share of rows.
   *
   * @param int|null $bytes
   *   Total bytes, or NULL when unmeasured.
   * @param int|null $rows
   *   Total rows.
   * @param int $eligible
   *   Eligible rows.
   *
   * @return int|null
   *   The estimate, or NULL when it cannot be derived.
   */
  private function estimateBytes(?int $bytes, ?int $rows, int $eligible): ?int {
    if ($bytes === NULL || $rows === NULL || $rows <= 0 || $eligible <= 0) {
      return NULL;
    }

    return (int) round($bytes * (min($eligible, $rows) / $rows));
  }

  /**
   * The configured retention mode for a declared type.
   *
   * @param array<string, mixed> $declaration
   *   The declaration.
   *
   * @return string
   *   Either off or delete. Absent config reads as off.
   */
  private function mode(array $declaration): string {
    $configKey = $declaration['config_key'] ?? NULL;
    if (!is_string($configKey) || $configKey === '') {
      return 'off';
    }
    $mode = $this->configFactory->get('flowdrop.settings')->get('retention.' . $configKey . '.mode');

    return is_string($mode) && $mode !== '' ? $mode : 'off';
  }

  /**
   * The two age cutoffs a dry run measures against.
   *
   * Policy types use their own configured thresholds. The types another
   * module already sweeps are measured against *that* module's max_age, so
   * the report says what the existing cleanup is about to take rather than
   * inventing a FlowDrop threshold for a store FlowDrop does not govern.
   * TTL types are measured against the expiry stamp itself.
   *
   * @param array<string, mixed> $declaration
   *   The declaration.
   * @param int $now
   *   The request timestamp.
   *
   * @return array{0: int|null, 1: int|null}
   *   The success-like and failure-like cutoff timestamps.
   */
  private function cutoffs(array $declaration, int $now): array {
    $configKey = $declaration['config_key'] ?? NULL;
    if (is_string($configKey) && $configKey !== '') {
      $base = 'retention.' . $configKey . '.';
      $settings = $this->configFactory->get('flowdrop.settings');
      $maxAge = $this->seconds($settings->get($base . 'max_age'));
      $failureMaxAge = $this->seconds($settings->get($base . 'failure_max_age'));

      return [
        $maxAge === NULL ? NULL : $now - $maxAge,
        $failureMaxAge === NULL ? NULL : $now - $failureMaxAge,
      ];
    }

    $entityTypeId = $declaration['entity_type'] ?? NULL;
    if ($entityTypeId === 'flowdrop_interrupt') {
      $maxAge = $this->seconds($this->configFactory->get('flowdrop_interrupt.settings')->get('cleanup_max_age'));
      return $maxAge === NULL ? [NULL, NULL] : [$now - $maxAge, $now - $maxAge];
    }
    if ($entityTypeId === 'flowdrop_workflow_snapshot') {
      $maxAge = $this->seconds($this->configFactory->get('flowdrop_runtime.settings')->get('snapshot_cleanup.max_age'));
      return $maxAge === NULL ? [NULL, NULL] : [$now - $maxAge, $now - $maxAge];
    }
    if ($entityTypeId === 'flowdrop_memory_record') {
      // An expiry stamp is already the cutoff: anything stamped before now
      // has lapsed. A permanent record stores NULL there, and NULL never
      // satisfies a `<` comparison, so it is excluded without a special case.
      return [$now, NULL];
    }

    return [NULL, NULL];
  }

  /**
   * The statuses another module's cleanup restricts itself to.
   *
   * The snapshot sweeper deletes only the statuses named in
   * `snapshot_cleanup.statuses` — completed and failed by default — so a
   * cancelled snapshot is terminal, and old, and still never collected.
   * Reporting it as eligible would promise a reclaim that never happens, so
   * the dry run applies the same restriction. The fallback mirrors the
   * sweeper's own, which treats an unset key as completed plus failed.
   *
   * @param string $entityTypeId
   *   The entity type id.
   *
   * @return array<int, string>|null
   *   The statuses the existing cleanup is limited to, or NULL when nothing
   *   restricts it.
   */
  private function sweptStatuses(string $entityTypeId): ?array {
    if ($entityTypeId !== 'flowdrop_workflow_snapshot') {
      return NULL;
    }

    $statuses = $this->configFactory->get('flowdrop_runtime.settings')->get('snapshot_cleanup.statuses');
    if (!is_array($statuses)) {
      return ['completed', 'failed'];
    }

    return $this->stringList($statuses);
  }

  /**
   * Narrows a config value to a non-negative number of seconds.
   *
   * @param mixed $value
   *   The raw config value.
   *
   * @return int|null
   *   The seconds, or NULL when the key is absent or unusable.
   */
  private function seconds(mixed $value): ?int {
    if (!is_numeric($value)) {
      return NULL;
    }
    $seconds = (int) $value;

    return $seconds >= 0 ? $seconds : NULL;
  }

  /**
   * What already governs a store FlowDrop's own policy does not.
   *
   * @param string $entityTypeId
   *   The entity type id.
   * @param string $kind
   *   The declared kind.
   *
   * @return string|null
   *   A one-line description, or NULL for policy types.
   */
  private function existingPolicy(string $entityTypeId, string $kind): ?string {
    if ($kind === RetentionInfoInterface::KIND_POLICY) {
      return NULL;
    }

    if ($entityTypeId === 'flowdrop_interrupt') {
      $settings = $this->configFactory->get('flowdrop_interrupt.settings');
      // An absent key means enabled: the module ships cleanup on, and only an
      // explicit FALSE turns it off.
      $enabled = $settings->get('cleanup_enabled') !== FALSE;
      $maxAge = $this->seconds($settings->get('cleanup_max_age'));

      return $enabled
        ? sprintf('interrupt cron cleanup, max_age %s', $this->days($maxAge))
        : 'interrupt cron cleanup disabled';
    }

    if ($entityTypeId === 'flowdrop_workflow_snapshot') {
      $settings = $this->configFactory->get('flowdrop_runtime.settings');
      $enabled = $settings->get('snapshot_cleanup.enabled') !== FALSE;
      $maxAge = $this->seconds($settings->get('snapshot_cleanup.max_age'));
      $statuses = $settings->get('snapshot_cleanup.statuses');
      $statusList = is_array($statuses) ? implode('/', $this->stringList($statuses)) : '';

      return $enabled
        ? sprintf(
          'snapshot cron cleanup, max_age %s%s',
          $this->days($maxAge),
          $statusList === '' ? '' : ' (' . $statusList . ')',
        )
        : 'snapshot cron cleanup disabled';
    }

    if ($entityTypeId === 'flowdrop_memory_record') {
      return 'TTL (expires)';
    }

    return NULL;
  }

  /**
   * Renders a second count as whole days.
   *
   * @param int|null $seconds
   *   The seconds.
   *
   * @return string
   *   A short human string.
   */
  private function days(?int $seconds): string {
    if ($seconds === NULL) {
      return 'unset';
    }

    return sprintf('%dd', intdiv($seconds, 86400));
  }

  /**
   * Narrows an arbitrary value to a list of strings.
   *
   * @param mixed $value
   *   The raw value.
   *
   * @return array<int, string>
   *   The strings it contained, in order.
   */
  private function stringList(mixed $value): array {
    if (!is_array($value)) {
      return [];
    }

    return array_values(array_filter($value, 'is_string'));
  }

}
