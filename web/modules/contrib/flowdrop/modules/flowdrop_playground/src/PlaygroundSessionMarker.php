<?php

declare(strict_types=1);

namespace Drupal\flowdrop_playground;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\SynchronizableInterface;
use Drupal\flowdrop_session\Constants\Origin;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;

/**
 * Marks the sessions that hold Playground messages (#3592465).
 *
 * A session is marked when any of its message rows has the origin
 * `playground`. Rows whose origin is still NULL are not inspected: the
 * flowdrop_session origin backfill may not have run yet, and an origin is
 * never guessed. Those sessions are counted instead, so the caller can say
 * how many are left for a later pass.
 *
 * Used by `flowdrop_playground_post_update_mark_playground_sessions()` and by
 * `drush flowdrop:playground:mark-sessions`, which runs the same pass again
 * once the origins are backfilled. A session already marked is skipped, so
 * any number of passes converges. Marks are saved through the entity API with
 * the entity in syncing mode so `changed` keeps its value: the retention
 * sweep ages sessions by it, and a mark is not activity.
 *
 * @internal
 */
final class PlaygroundSessionMarker {

  /**
   * The message table.
   */
  private const string TABLE = 'flowdrop_session_message';

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Marks the next batch of sessions with a Playground row.
   *
   * @param int $afterId
   *   Only sessions with a higher id are looked at.
   * @param int $limit
   *   The most sessions to look at.
   *
   * @return array{last_id: int, marked: int, seen: int}
   *   The highest session id looked at (`$afterId` when none), how many were
   *   newly marked, and how many were looked at; fewer than `$limit` seen
   *   means the pass is done.
   */
  public function markBatch(int $afterId, int $limit): array {
    $query = $this->database->select(self::TABLE, 'm');
    $query->addField('m', 'session_id');
    $ids = $query
      ->condition('m.origin', Origin::Playground->value)
      ->condition('m.session_id', $afterId, '>')
      ->groupBy('m.session_id')
      ->orderBy('m.session_id')
      ->range(0, $limit)
      ->execute()
      ?->fetchCol() ?? [];
    $sessionIds = array_map(static fn(mixed $id): int => is_numeric($id) ? (int) $id : 0, $ids);
    if ($sessionIds === []) {
      return ['last_id' => $afterId, 'marked' => 0, 'seen' => 0];
    }

    $marked = 0;
    $sessions = $this->entityTypeManager->getStorage('flowdrop_session')->loadMultiple($sessionIds);
    foreach ($sessions as $session) {
      if (!$session instanceof FlowDropSessionInterface || PlaygroundSessionMark::isMarked($session)) {
        continue;
      }
      $session->setThirdPartySetting(PlaygroundSessionMark::MODULE, PlaygroundSessionMark::KEY, TRUE);
      if ($session instanceof SynchronizableInterface) {
        $session->setSyncing(TRUE);
      }
      $session->save();
      $marked++;
    }
    return ['last_id' => max($sessionIds), 'marked' => $marked, 'seen' => count($sessionIds)];
  }

  /**
   * Marks every session with a Playground row, batch by batch.
   *
   * @param int $batchSize
   *   Sessions per batch; the entity cache is reset between batches.
   *
   * @return int
   *   How many sessions were newly marked.
   */
  public function markAll(int $batchSize = 200): int {
    $marked = 0;
    $lastId = 0;
    do {
      $batch = $this->markBatch($lastId, $batchSize);
      $marked += $batch['marked'];
      $lastId = $batch['last_id'];
      $this->entityTypeManager->getStorage('flowdrop_session')->resetCache();
    } while ($batch['seen'] === $batchSize);
    return $marked;
  }

  /**
   * How many sessions could not be checked yet.
   *
   * @return int
   *   The sessions with a message row whose origin is NULL and no Playground
   *   row; 0 once the origin backfill has run.
   */
  public function uncheckedCount(): int {
    $unchecked = $this->database->select(self::TABLE, 'm');
    $unchecked->addExpression('COUNT(DISTINCT m.session_id)', 'sessions');
    $unchecked->isNull('m.origin');
    $playground = $this->database->select(self::TABLE, 'p');
    $playground->addField('p', 'id');
    $playground->where('p.session_id = m.session_id');
    $playground->condition('p.origin', Origin::Playground->value);
    $unchecked->notExists($playground);
    $count = $unchecked->execute()?->fetchField();
    return is_numeric($count) ? (int) $count : 0;
  }

}
