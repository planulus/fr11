<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Database;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Retries a save that failed on a transient lock conflict.
 *
 * Two processes saving neighbouring rows in parallel transactions can
 * deadlock on InnoDB, and the loser gets SQLSTATE 40001 (MySQL error 1213,
 * "try restarting transaction"). Core's SQL entity storage rolls its
 * transaction back and rethrows, and the new flag is only cleared after the
 * post-save work, so the same save can simply be run again: the deadlock
 * clears by definition, and a run of many minutes should not end over a lock
 * held for milliseconds (#3592445). The shared `cache_entity` table was the
 * first place this bit; the runtime entity types no longer use that cache
 * (#3592449), and the retry stays as insurance for the entity tables
 * themselves and for other database backends.
 *
 * The retry is bounded and only for failures the database itself labels
 * transient: deadlocks and lock-wait timeouts. A refused value, a missing
 * table or a lost connection are rethrown at once. Nothing is retried while
 * the caller holds a transaction of its own: a deadlock rolls the WHOLE
 * transaction back, and Drupal nests transactions as savepoints, so a second
 * attempt would write outside the transaction the caller believes it is in.
 * The save runs once and the failure escapes to the caller, whose
 * transaction has already been undone.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class TransientFailureRetry {

  /**
   * How many times a save is attempted in total.
   */
  public const ATTEMPTS = 3;

  /**
   * The pause before the second and third attempts, in microseconds.
   *
   * @var list<int>
   */
  public const BACKOFF_MICROSECONDS = [50_000, 200_000];

  /**
   * MySQL/MariaDB driver codes for a deadlock and a lock-wait timeout.
   *
   * @var list<int>
   */
  private const MYSQL_TRANSIENT_CODES = [1213, 1205];

  /**
   * SQLite driver codes for SQLITE_BUSY and SQLITE_LOCKED.
   *
   * @var list<int>
   */
  private const SQLITE_TRANSIENT_CODES = [5, 6];

  /**
   * SQLSTATE values for a serialization failure and a PostgreSQL deadlock.
   *
   * @var list<string>
   */
  private const TRANSIENT_SQLSTATES = ['40001', '40P01'];

  /**
   * The logger.
   */
  private readonly LoggerInterface $logger;

  /**
   * The sleeper, so a test can observe the pauses instead of waiting them.
   *
   * @var \Closure(int): void
   */
  private readonly \Closure $sleep;

  /**
   * Constructs the retry helper.
   *
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface|\Psr\Log\LoggerInterface|null $logger
   *   The logger channel factory (the `flowdrop` channel is used), a
   *   logger, or NULL for none.
   * @param (\Closure(int): void)|null $sleep
   *   Receives the microseconds to pause; defaults to usleep().
   * @param \Drupal\Core\Database\Connection|null $connection
   *   The connection whose transaction state decides whether a retry is
   *   allowed, or NULL to always retry (a unit-test convenience: production
   *   wiring passes the default connection).
   */
  public function __construct(
    LoggerChannelFactoryInterface|LoggerInterface|null $logger = NULL,
    ?\Closure $sleep = NULL,
    private readonly ?Connection $connection = NULL,
  ) {
    $this->logger = match (TRUE) {
      $logger instanceof LoggerChannelFactoryInterface => $logger->get('flowdrop'),
      $logger instanceof LoggerInterface => $logger,
      default => new NullLogger(),
    };
    $this->sleep = $sleep ?? static function (int $microseconds): void {
      usleep($microseconds);
    };
  }

  /**
   * Saves an entity, retrying while the failure is a transient lock conflict.
   *
   * A FlowDrop content entity's save() calls this with its parent
   * implementation (see RetriesTransientSaveFailureTrait), so every caller
   * of save() gets the retry without wiring anything.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity being saved.
   * @param \Closure(): int $save
   *   The underlying save.
   *
   * @return int
   *   SAVED_NEW or SAVED_UPDATED, as the underlying save returns it.
   *
   * @throws \Throwable
   *   The last failure, once the attempts are used up or the failure is not
   *   transient.
   */
  public function saveEntity(EntityInterface $entity, \Closure $save): int {
    $wasNew = $entity->isNew();
    $result = 0;
    $this->run(function () use ($entity, $wasNew, $save, &$result): void {
      // Core only clears the new flag after the cache reset that can
      // deadlock, so this is a belt for a strap that is already there: a
      // rolled-back insert must be an insert again, never a silent update
      // of a row that does not exist.
      if ($wasNew && !$entity->isNew()) {
        $entity->enforceIsNew(TRUE);
      }
      $result = $save();
    }, sprintf('%s %s', $entity->getEntityTypeId(), $entity->id() ?? '(new)'));
    return $result;
  }

  /**
   * Runs a save, retrying it while the failure is a transient lock conflict.
   *
   * @param \Closure(): void $save
   *   The save to run.
   * @param string $what
   *   What is being saved, for the log line ("flowdrop_job 6519").
   *
   * @throws \Throwable
   *   The last failure, once the attempts are used up or the failure is not
   *   transient — or the first failure, when the caller holds a transaction.
   */
  public function run(\Closure $save, string $what): void {
    if ($this->connection?->inTransaction()) {
      // A deadlock has rolled the caller's transaction back under it; running
      // the save again here would commit outside it. Let the caller see the
      // failure and decide what its transaction is worth now.
      $save();
      return;
    }
    for ($attempt = 1;; $attempt++) {
      try {
        $save();
        return;
      }
      catch (\Throwable $e) {
        if ($attempt >= self::ATTEMPTS || !self::isTransient($e)) {
          throw $e;
        }
        $pause = self::BACKOFF_MICROSECONDS[min($attempt, count(self::BACKOFF_MICROSECONDS)) - 1];
        $firstLine = strtok($e->getMessage(), "\n");
        $this->logger->notice('Saving @what hit a transient database failure (@message); retrying in @ms ms (attempt @next of @max).', [
          '@what' => $what,
          '@message' => $firstLine === FALSE ? get_class($e) : $firstLine,
          '@ms' => intdiv($pause, 1000),
          '@next' => $attempt + 1,
          '@max' => self::ATTEMPTS,
        ]);
        ($this->sleep)($pause);
      }
    }
  }

  /**
   * Whether a failure is one the database asks the caller to retry.
   *
   * Walks the exception chain for the driver's \PDOException (core wraps it
   * in a DatabaseExceptionWrapper, and entity storage wraps that again in an
   * EntityStorageException) and reads its SQLSTATE and driver code.
   *
   * @param \Throwable $e
   *   The failure.
   *
   * @return bool
   *   TRUE for a deadlock or lock-wait timeout on MySQL, MariaDB, PostgreSQL
   *   or SQLite; FALSE for everything else.
   */
  public static function isTransient(\Throwable $e): bool {
    for ($current = $e; $current !== NULL; $current = $current->getPrevious()) {
      if (!$current instanceof \PDOException) {
        continue;
      }
      $info = is_array($current->errorInfo) ? $current->errorInfo : [];
      $sqlstate = isset($info[0]) && is_string($info[0]) ? $info[0] : (string) $current->getCode();
      $driverCode = $info[1] ?? NULL;
      if (in_array($sqlstate, self::TRANSIENT_SQLSTATES, TRUE)) {
        return TRUE;
      }
      if (is_int($driverCode) && in_array($driverCode, self::MYSQL_TRANSIENT_CODES, TRUE)) {
        return TRUE;
      }
      if ($sqlstate === 'HY000' && is_int($driverCode) && in_array($driverCode, self::SQLITE_TRANSIENT_CODES, TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
