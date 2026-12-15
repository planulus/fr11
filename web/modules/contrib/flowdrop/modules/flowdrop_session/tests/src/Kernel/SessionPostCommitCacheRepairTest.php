<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Kernel;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Entity\FlowDropSession;
use Drupal\flowdrop_session\Hook\EntityCacheHooks;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins that a commit clears whatever a concurrent poll cached mid-transaction.
 *
 * The bug (#3592435): a turn saves the session after every message, and each
 * save invalidates the persistent entity cache from *inside* the transaction.
 * A poll that read the pre-commit snapshot can put it back afterwards, and
 * the entry then lives until the next write — which, after the last message
 * of a run, never comes. The session's row says `completed` and the API says
 * `running`, forever.
 *
 * The poll is simulated by writing the pre-update cache item back by hand
 * after the in-transaction save: that is exactly the state a losing racer
 * leaves behind, and it is the only way to stage a second connection's
 * snapshot from a single-connection kernel test.
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[CoversClass(EntityCacheHooks::class)]
class SessionPostCommitCacheRepairTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * A saved session, currently `running`.
   */
  private FlowDropSession $session;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->createUser();
    $owner = $this->createUser([]);
    $this->setCurrentUser($owner);

    $workflow = $this->createWorkflow('cache_repair', [], []);
    $session = FlowDropSession::create([
      'workflow_id' => $workflow->id(),
      'name' => 'Long turn',
      'status' => SessionStatus::Running->value,
      'uid' => (int) $owner->id(),
      'metadata' => '{}',
    ]);
    $session->save();
    $this->session = $session;
  }

  /**
   * A finished session is not served as running by a poisoned cache entry.
   */
  public function testCommitDropsSnapshotCachedByPollMidTransaction(): void {
    $id = (int) $this->session->id();
    $stale = $this->warmedCacheItem($id);

    $transaction = $this->container->get('database')->startTransaction();
    $this->session->setStatus(SessionStatus::Completed->value)->save();
    // The poll lost the race: it read `running` before the update committed
    // and writes that snapshot back after core's in-transaction invalidation.
    $this->reCache($id, $stale);
    // Committing the root transaction must undo that.
    unset($transaction);

    $this->assertSame(SessionStatus::Completed->value, $this->statusOnFreshRequest($id));
  }

  /**
   * A rolled-back transaction leaves the cached values alone — they are true.
   */
  public function testRollbackKeepsTheCachedValues(): void {
    $id = (int) $this->session->id();
    $stale = $this->warmedCacheItem($id);

    $transaction = $this->container->get('database')->startTransaction();
    $this->session->setStatus(SessionStatus::Completed->value)->save();
    $this->reCache($id, $stale);
    $transaction->rollBack();
    unset($transaction);

    $this->assertSame(SessionStatus::Running->value, $this->statusOnFreshRequest($id));
    $this->assertSame(
      SessionStatus::Running->value,
      $this->container->get('database')->select('flowdrop_session', 's')
        ->fields('s', ['status'])
        ->condition('s.id', $id)
        ->execute()
        ?->fetchField()
    );
  }

  /**
   * Loads the session so the persistent cache holds its current values.
   *
   * @param int $id
   *   The session id.
   *
   * @return \stdClass
   *   The cache item written by that load.
   */
  private function warmedCacheItem(int $id): \stdClass {
    $this->container->get('entity.memory_cache')->deleteAll();
    $this->container->get('entity_type.manager')->getStorage('flowdrop_session')->load($id);

    $item = $this->container->get('cache.entity')->get('values:flowdrop_session:' . $id);
    $this->assertInstanceOf(\stdClass::class, $item, 'The session entity is persistently cached, so the race is reachable.');

    return $item;
  }

  /**
   * Writes a previously captured cache item back, as a losing poll would.
   *
   * @param int $id
   *   The session id.
   * @param \stdClass $item
   *   The cache item captured before the update.
   */
  private function reCache(int $id, \stdClass $item): void {
    $this->container->get('cache.entity')->set(
      'values:flowdrop_session:' . $id,
      $item->data,
      CacheBackendInterface::CACHE_PERMANENT,
      is_array($item->tags) ? $item->tags : []
    );
  }

  /**
   * Reads the session's status the way the next request would.
   *
   * Only the static cache is dropped: the persistent entry is precisely
   * what is under test, so clearing it would clear the bug with it.
   *
   * @param int $id
   *   The session id.
   *
   * @return string
   *   The status a fresh load reports.
   */
  private function statusOnFreshRequest(int $id): string {
    $this->container->get('entity.memory_cache')->deleteAll();
    $session = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_session')
      ->load($id);
    $this->assertInstanceOf(FlowDropSession::class, $session);

    return $session->getStatus();
  }

}
