<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_job\Kernel;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop\Database\TransientFailureRetry;
use Drupal\flowdrop\Entity\RetriesTransientSaveFailureTrait;
use Drupal\flowdrop_job\FlowDropJobInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Every job and pipeline save goes through the transient-failure retry.
 *
 * The retry is on the entities' save() so that no caller — orchestrator
 * storage, job generation, a form, a cron sweep — has to opt in. A recording
 * stand-in replaces the container service and is expected to see both
 * entity types (#3592445).
 *
 * Covers spec-registry: ERR-16 (bookkeeping saves survive a transient lock
 * conflict; nothing is retried inside a caller's transaction)
 *
 * @group flowdrop_job
 */
#[Group('flowdrop_job')]
#[RunTestsInSeparateProcesses]
class TransientFailureRetryOnSaveTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var list<string>
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'options',
    'text',
    'flowdrop',
    'flowdrop_workflow',
    'flowdrop_orchestration',
    'flowdrop_runtime',
    'flowdrop_pipeline',
    'flowdrop_job',
    'flowdrop_node_type',
    'flowdrop_node_processor',
    'flowdrop_trigger',
    'flowdrop_memory',
    'flowdrop_session',
    'flowdrop_interrupt',
    'flowdrop_stategraph',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('flowdrop_workflow');
    $this->installEntitySchema('flowdrop_pipeline');
    $this->installEntitySchema('flowdrop_job');
    // The default bundles.
    $this->installConfig(['flowdrop_pipeline', 'flowdrop_job']);
  }

  /**
   * The service is registered, and both entities save through it.
   */
  public function testJobAndPipelineSavesRouteThroughTheRetry(): void {
    $this->assertInstanceOf(TransientFailureRetry::class, $this->container->get(TransientFailureRetry::class));

    $spy = new class () extends TransientFailureRetry {

      /**
       * "<entity type> <new|update>" per saveEntity() call.
       *
       * @var list<string>
       */
      public array $seen = [];

      public function __construct() {
        parent::__construct(NULL, static function (int $microseconds): void {});
      }

      /**
       * {@inheritdoc}
       */
      public function saveEntity(EntityInterface $entity, \Closure $save): int {
        $this->seen[] = $entity->getEntityTypeId() . ' ' . ($entity->isNew() ? 'new' : 'update');
        return parent::saveEntity($entity, $save);
      }

    };
    $this->container->set(TransientFailureRetry::class, $spy);

    $storage = $this->container->get('entity_type.manager');
    $this->assertInstanceOf(EntityTypeManagerInterface::class, $storage);
    $pipeline = $storage->getStorage('flowdrop_pipeline')->create(['label' => 'Retry pipeline', 'bundle' => 'default']);
    $this->assertSame(SAVED_NEW, $pipeline->save());

    $job = $storage->getStorage('flowdrop_job')->create([
      'label' => 'Retry job',
      'bundle' => 'default',
      'pipeline' => ['target_id' => $pipeline->id()],
      'node_type_id' => 'text_output',
    ]);
    $this->assertInstanceOf(FlowDropJobInterface::class, $job);
    $this->assertSame(SAVED_NEW, $job->save());
    $job->set('label', 'Retry job, renamed');
    $this->assertSame(SAVED_UPDATED, $job->save());

    $this->assertSame([
      'flowdrop_pipeline new',
      'flowdrop_job new',
      'flowdrop_job update',
    ], $spy->seen);
  }

  /**
   * Every FlowDrop content entity type saves through the trait.
   *
   * A node's own write (a memory record, a session message) deadlocks the
   * same way a bookkeeping save does, so the retry is not the job engine's
   * alone.
   */
  public function testEveryContentEntityUsesTheRetryTrait(): void {
    $missing = [];
    foreach (\Drupal::entityTypeManager()->getDefinitions() as $id => $definition) {
      if (!str_starts_with($definition->getProvider(), 'flowdrop') || $definition->getGroup() !== 'content') {
        continue;
      }
      if (!in_array(RetriesTransientSaveFailureTrait::class, class_uses($definition->getClass()) ?: [], TRUE)) {
        $missing[] = $id;
      }
    }
    $this->assertSame([], $missing, 'Content entity types whose class does not use RetriesTransientSaveFailureTrait.');
  }

  /**
   * A save under a caller's transaction runs once; the failure escapes.
   *
   * A deadlock rolls the whole transaction back, and Drupal nests
   * transactions as savepoints, so a second attempt would commit outside the
   * transaction the caller still believes it holds. Outside a transaction
   * the same failure is retried up to the attempt budget.
   */
  public function testNoRetryInsideAnOuterTransaction(): void {
    $connection = $this->container->get('database');
    $this->assertInstanceOf(Connection::class, $connection);
    $retry = new TransientFailureRetry(NULL, static function (int $microseconds): void {}, $connection);
    $deadlock = static function (): EntityStorageException {
      $driver = new class ('Deadlock found when trying to get lock', '40001') extends \PDOException {

        public function __construct(string $message, string $sqlstate) {
          parent::__construct($message);
          $this->code = $sqlstate;
        }

      };
      $driver->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock'];
      return new EntityStorageException('SQLSTATE[40001]', 0, $driver);
    };

    // Outside a transaction: the budget is spent.
    $attempts = 0;
    try {
      $retry->run(static function () use (&$attempts, $deadlock): void {
        $attempts++;
        throw $deadlock();
      }, 'flowdrop_job 1');
      $this->fail('The last failure must escape.');
    }
    catch (EntityStorageException) {
      $this->assertSame(TransientFailureRetry::ATTEMPTS, $attempts);
    }

    // Inside one: a single attempt, and the failure is the caller's problem.
    $transaction = $connection->startTransaction();
    $this->assertTrue($connection->inTransaction());
    $attempts = 0;
    try {
      $retry->run(static function () use (&$attempts, $deadlock): void {
        $attempts++;
        throw $deadlock();
      }, 'flowdrop_job 1');
      $this->fail('The failure must escape.');
    }
    catch (EntityStorageException) {
      $this->assertSame(1, $attempts, 'A save inside an enclosing transaction is not retried.');
    }
    finally {
      $transaction->rollBack();
    }

    // The container service is wired with the connection, so entity saves
    // get the guard too.
    $service = $this->container->get(TransientFailureRetry::class);
    $this->assertInstanceOf(TransientFailureRetry::class, $service);
    $transaction = $connection->startTransaction();
    $attempts = 0;
    try {
      $service->run(static function () use (&$attempts, $deadlock): void {
        $attempts++;
        throw $deadlock();
      }, 'flowdrop_job 2');
    }
    catch (EntityStorageException) {
      $this->assertSame(1, $attempts, 'The registered service sees the connection.');
    }
    finally {
      $transaction->rollBack();
    }
  }

}
