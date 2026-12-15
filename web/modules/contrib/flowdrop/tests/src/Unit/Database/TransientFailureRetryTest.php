<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\Database;

use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop\Database\TransientFailureRetry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * A save that loses a lock race is retried; any other failure is not.
 *
 * Covers spec-registry: ERR-16 (bookkeeping saves survive a transient lock
 * conflict)
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
class TransientFailureRetryTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * Core's SAVED_NEW / SAVED_UPDATED; a unit test process lacks them.
   */
  private const SAVED_NEW = 1;
  private const SAVED_UPDATED = 2;

  /**
   * The pauses the helper asked for, in microseconds.
   *
   * @var list<int>
   */
  private array $pauses = [];

  /**
   * Builds the helper with a recording sleeper and no logger.
   */
  private function retry(): TransientFailureRetry {
    $this->pauses = [];
    return new TransientFailureRetry(NULL, function (int $microseconds): void {
      $this->pauses[] = $microseconds;
    });
  }

  /**
   * Wraps a driver failure the way core does: PDO → wrapper → storage.
   */
  private static function storageFailure(\PDOException $driver): EntityStorageException {
    $wrapper = new DatabaseExceptionWrapper($driver->getMessage(), 0, $driver);
    return new EntityStorageException($driver->getMessage(), 0, $wrapper);
  }

  /**
   * Builds a \PDOException carrying a SQLSTATE and a driver code.
   *
   * @param string $sqlstate
   *   The SQLSTATE, also used as the exception code like the MySQL driver.
   * @param int|null $driverCode
   *   The driver-specific code, or NULL for none.
   * @param string $message
   *   The driver message.
   */
  private static function pdo(string $sqlstate, ?int $driverCode, string $message = 'boom'): \PDOException {
    $e = new class ($message, $sqlstate) extends \PDOException {

      public function __construct(string $message, string $sqlstate) {
        parent::__construct($message);
        $this->code = $sqlstate;
      }

    };
    $e->errorInfo = $driverCode === NULL ? [$sqlstate] : [$sqlstate, $driverCode, $message];
    return $e;
  }

  /**
   * The failures the databases label transient, and some that are not.
   *
   * @return iterable<string, array{\Throwable, bool}>
   *   The failure and whether it should be retried.
   */
  public static function failures(): iterable {
    yield 'MySQL deadlock (40001/1213)' => [
      self::storageFailure(self::pdo('40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction')),
      TRUE,
    ];
    yield 'MySQL lock wait timeout (HY000/1205)' => [
      self::storageFailure(self::pdo('HY000', 1205, 'Lock wait timeout exceeded')),
      TRUE,
    ];
    yield 'PostgreSQL deadlock (40P01)' => [
      self::storageFailure(self::pdo('40P01', NULL, 'deadlock detected')),
      TRUE,
    ];
    yield 'PostgreSQL serialization failure (40001)' => [
      self::storageFailure(self::pdo('40001', NULL, 'could not serialize access')),
      TRUE,
    ];
    yield 'SQLite busy (HY000/5)' => [
      self::storageFailure(self::pdo('HY000', 5, 'database is locked')),
      TRUE,
    ];
    yield 'bare wrapper, no storage layer' => [
      new DatabaseExceptionWrapper('deadlock', 0, self::pdo('40001', 1213)),
      TRUE,
    ];
    yield 'MySQL refused value (HY000/1366)' => [
      self::storageFailure(self::pdo('HY000', 1366, 'Incorrect string value')),
      FALSE,
    ];
    yield 'MySQL missing table (42S02/1146)' => [
      self::storageFailure(self::pdo('42S02', 1146, 'Table does not exist')),
      FALSE,
    ];
    yield 'MySQL server gone (HY000/2006)' => [
      self::storageFailure(self::pdo('HY000', 2006, 'MySQL server has gone away')),
      FALSE,
    ];
    yield 'not a database failure at all' => [
      new \RuntimeException('deadlock, but in a sentence'),
      FALSE,
    ];
    yield 'storage exception with no PDO cause' => [
      new EntityStorageException('refused'),
      FALSE,
    ];
  }

  /**
   * The predicate reads the SQLSTATE and driver code, not the message.
   */
  #[DataProvider('failures')]
  public function testIsTransient(\Throwable $failure, bool $transient): void {
    $this->assertSame($transient, TransientFailureRetry::isTransient($failure));
  }

  /**
   * A transient failure is retried with a pause, and the retry's result wins.
   */
  public function testTransientFailureIsRetriedThenSucceeds(): void {
    $calls = 0;
    $this->retry()->run(function () use (&$calls): void {
      $calls++;
      if ($calls === 1) {
        throw self::storageFailure(self::pdo('40001', 1213));
      }
    }, 'flowdrop_job 1');

    $this->assertSame(2, $calls);
    $this->assertSame([TransientFailureRetry::BACKOFF_MICROSECONDS[0]], $this->pauses);
  }

  /**
   * The attempts are bounded: the last failure escapes unchanged.
   */
  public function testExhaustedRetriesRethrowTheLastFailure(): void {
    $calls = 0;
    $last = NULL;
    try {
      $this->retry()->run(function () use (&$calls, &$last): void {
        $calls++;
        $last = self::storageFailure(self::pdo('40001', 1213, "attempt {$calls}"));
        throw $last;
      }, 'flowdrop_job 1');
      $this->fail('The exhausted retry must rethrow.');
    }
    catch (EntityStorageException $e) {
      $this->assertSame($last, $e, 'The exception that escapes is the last attempt\'s, not a wrapper.');
    }

    $this->assertSame(TransientFailureRetry::ATTEMPTS, $calls);
    $this->assertSame(TransientFailureRetry::BACKOFF_MICROSECONDS, $this->pauses, 'One pause before each retry, growing.');
  }

  /**
   * A failure the database does not label transient is not retried.
   */
  public function testNonTransientFailureIsRethrownAtOnce(): void {
    $calls = 0;
    $failure = self::storageFailure(self::pdo('HY000', 1366, 'Incorrect string value'));
    try {
      $this->retry()->run(function () use (&$calls, $failure): void {
        $calls++;
        throw $failure;
      }, 'flowdrop_job 1');
      $this->fail('A refused value must escape.');
    }
    catch (EntityStorageException $e) {
      $this->assertSame($failure, $e);
    }

    $this->assertSame(1, $calls);
    $this->assertSame([], $this->pauses);
  }

  /**
   * A rolled-back insert is an insert again, never a silent update.
   */
  public function testRetriedInsertKeepsTheEntityNew(): void {
    $entity = $this->prophesize(EntityInterface::class);
    $entity->getEntityTypeId()->willReturn('flowdrop_job');
    $entity->id()->willReturn(NULL);
    // Core clears the flag only after the cache reset that can deadlock, so
    // in the real flow isNew() stays TRUE; this simulates a storage that
    // flipped it before failing, to pin that the helper restores it.
    $isNew = TRUE;
    $entity->isNew()->will(function () use (&$isNew): bool {
      return $isNew;
    });
    $entity->enforceIsNew(TRUE)->will(function () use (&$isNew, $entity) {
      $isNew = TRUE;
      return $entity->reveal();
    });

    $seenNew = [];
    $result = $this->retry()->saveEntity($entity->reveal(), function () use (&$seenNew, &$isNew): int {
      $seenNew[] = $isNew;
      if (count($seenNew) === 1) {
        $isNew = FALSE;
        throw self::storageFailure(self::pdo('40001', 1213));
      }
      return self::SAVED_NEW;
    });

    $this->assertSame(self::SAVED_NEW, $result);
    $this->assertSame([TRUE, TRUE], $seenNew, 'Both attempts ran as an insert.');
  }

  /**
   * The underlying save's return value comes back through the helper.
   */
  public function testSaveEntityReturnsTheSaveResult(): void {
    $entity = $this->prophesize(EntityInterface::class);
    $entity->getEntityTypeId()->willReturn('flowdrop_job');
    $entity->id()->willReturn(7);
    $entity->isNew()->willReturn(FALSE);

    $result = $this->retry()->saveEntity($entity->reveal(), fn(): int => self::SAVED_UPDATED);

    $this->assertSame(self::SAVED_UPDATED, $result);
    $this->assertSame([], $this->pauses);
  }

}
