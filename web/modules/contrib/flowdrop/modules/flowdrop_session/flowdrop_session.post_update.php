<?php

/**
 * @file
 * Post-update hooks for the flowdrop_session module.
 */

declare(strict_types=1);

use Drupal\Component\Serialization\Json;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Constants\Origin;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;

/**
 * Delete `interrupt_request` session messages for linked interrupts.
 *
 * Linked interrupts (parent WorkflowExecution placeholders gated on a
 * sub-pipeline sentinel) used to emit a no-op "Sub-workflow … running
 * asynchronously" bubble into the parent's session stream. The sub
 * workflow's own messages already populate the stream and carry the
 * actual HITL prompt, so the placeholder is pure noise.
 *
 * Walks every `interrupt_request` message and deletes those whose
 * referenced interrupt has a non-empty `linked_interrupt_id`. Batched
 * 100 at a time so large installations don't OOM.
 *
 * @param array<string, mixed>|null $sandbox
 *   The batch sandbox.
 *
 * @param-out array<string, mixed> $sandbox
 */
function flowdrop_session_post_update_clean_linked_interrupt_request_messages(?array &$sandbox = NULL): void {
  $messageStorage = \Drupal::entityTypeManager()->getStorage('flowdrop_session_message');
  $interruptStorage = \Drupal::entityTypeManager()->getStorage('flowdrop_interrupt');

  if (!isset($sandbox['ids'])) {
    // Pre-filter on the metadata field is tricky (JSON blob), so we walk
    // everything once. Cheap enough for an install-time backfill.
    $sandbox['ids'] = $messageStorage->getQuery()
      ->condition('role', MessageRole::SYSTEM)
      ->accessCheck(FALSE)
      ->execute();
    $sandbox['total'] = count($sandbox['ids']);
    $sandbox['progress'] = 0;
    $sandbox['deleted'] = 0;
  }

  $ids = is_array($sandbox['ids']) ? $sandbox['ids'] : [];
  $batch = array_splice($ids, 0, 100);
  $sandbox['ids'] = $ids;
  $progressRaw = $sandbox['progress'] ?? 0;
  $progress = is_numeric($progressRaw) ? (int) $progressRaw : 0;
  $deletedRaw = $sandbox['deleted'] ?? 0;
  $deleted = is_numeric($deletedRaw) ? (int) $deletedRaw : 0;
  foreach ($batch as $id) {
    $progress++;
    if (!is_int($id) && !is_string($id)) {
      continue;
    }
    $message = $messageStorage->load($id);
    if (!$message instanceof FlowDropSessionMessageInterface) {
      continue;
    }
    if (!method_exists($message, 'getMessageMetadata')) {
      continue;
    }
    $metadata = $message->getMessageMetadata();
    if (!is_array($metadata) || ($metadata['type'] ?? NULL) !== 'interrupt_request') {
      continue;
    }
    $interruptId = $metadata['interrupt_id'] ?? NULL;
    if (!is_string($interruptId) || $interruptId === '') {
      continue;
    }
    $loaded = $interruptStorage->loadByProperties(['uuid' => $interruptId]);
    $interrupt = $loaded ? reset($loaded) : NULL;
    if ($interrupt === NULL) {
      continue;
    }
    if (!method_exists($interrupt, 'getLinkedInterruptId')) {
      continue;
    }
    $linked = $interrupt->getLinkedInterruptId();
    if (!is_string($linked) || $linked === '') {
      continue;
    }
    $message->delete();
    $deleted++;
  }

  $totalRaw = $sandbox['total'] ?? 0;
  $total = is_numeric($totalRaw) ? (int) $totalRaw : 0;
  $sandbox['progress'] = $progress;
  $sandbox['deleted'] = $deleted;
  $sandbox['#finished'] = $total === 0
    ? 1
    : ($progress / $total);

  if ($sandbox['#finished'] >= 1) {
    \Drupal::messenger()->addStatus(t('Deleted @count noise interrupt_request messages for linked interrupts.', [
      '@count' => $deleted,
    ]));
  }
}

/**
 * Stop persistently caching session message entities; drop stale entries.
 *
 * `flowdrop_session_message` is written several times per run and read back
 * between the writes, so its `cache_entity` rows were refilled and deleted on
 * every save and rarely served a read; two parallel runs doing that for
 * neighbouring ids deadlocked on the shared cache table (#3592449). The entity
 * type now declares `persistent_cache: FALSE`. That is entity-type metadata,
 * not storage schema, so the last-installed definition is refreshed here rather
 * than by `entity:updates`, and the entries the old definition left behind —
 * permanent items nothing would ever evict — are cleared with the bin, which is
 * rebuildable.
 */
function flowdrop_session_post_update_uncache_session_message(): void {
  $entityType = \Drupal::entityTypeManager()->getDefinition('flowdrop_session_message');
  \Drupal::entityDefinitionUpdateManager()->updateEntityType($entityType);
  \Drupal::cache('entity')->deleteAll();
}

/**
 * Fill the new `origin` column on every session message stored before it.
 *
 * Best effort: origin was never recorded, so it is inferred from what was —
 * the role and two metadata markers — by Origin::infer(), the same rule the
 * entity applies to a row saved without one:
 * - `metadata.type = 'interrupt_request'` → `interrupt`;
 * - `metadata.triggered_by = 'workflow_executor'` → `engine` (the synthetic
 *   "Execute workflow" trigger rows, user-role ones included);
 * - otherwise user → `user`, assistant → `workflow`, system and log →
 *   `engine`.
 * What is guessed: every reporting row flowdrop_session wrote itself
 * ("started", "no output", job logs, stop/reset/recovery notices, failures)
 * becomes `engine`, although a later release moves that reporting to a
 * console observer that stamps `playground` on new rows. Stored rows are not
 * reclassified then.
 *
 * Reads raw rows and writes with one UPDATE per origin per batch, so it
 * neither loads entities nor fires hooks or bumps `changed`. Only rows whose
 * origin is still NULL are touched, which makes it resumable and idempotent.
 *
 * @param array<string, mixed>|null $sandbox
 *   The batch sandbox.
 *
 * @param-out array<string, mixed> $sandbox
 */
function flowdrop_session_post_update_backfill_message_origin(?array &$sandbox = NULL): string {
  $database = \Drupal::database();
  $table = 'flowdrop_session_message';
  $batchSize = 1000;

  if (!isset($sandbox['last_id'])) {
    $total = $database->select($table, 'm')
      ->isNull('m.origin')
      ->countQuery()
      ->execute()
      ?->fetchField();
    $sandbox['total'] = is_numeric($total) ? (int) $total : 0;
    $sandbox['last_id'] = 0;
    $sandbox['progress'] = 0;
  }

  $lastIdRaw = $sandbox['last_id'];
  $lastId = is_numeric($lastIdRaw) ? (int) $lastIdRaw : 0;
  $rows = $database->select($table, 'm')
    ->fields('m', ['id', 'role', 'metadata'])
    ->isNull('m.origin')
    ->condition('m.id', $lastId, '>')
    ->orderBy('m.id')
    ->range(0, $batchSize)
    ->execute()
    ?->fetchAll() ?? [];

  /** @var array<string, list<int>> $idsByOrigin */
  $idsByOrigin = [];
  foreach ($rows as $row) {
    if (!$row instanceof \stdClass || !is_numeric($row->id)) {
      continue;
    }
    $id = (int) $row->id;
    $lastId = max($lastId, $id);
    $role = is_string($row->role) ? $row->role : '';
    $decoded = is_string($row->metadata) && $row->metadata !== '' ? Json::decode($row->metadata) : NULL;
    $metadata = [];
    if (is_array($decoded)) {
      foreach ($decoded as $key => $value) {
        $metadata[(string) $key] = $value;
      }
    }
    $idsByOrigin[Origin::infer($role, $metadata)->value][] = $id;
  }

  foreach ($idsByOrigin as $origin => $ids) {
    $database->update($table)
      ->fields(['origin' => $origin])
      ->condition('id', $ids, 'IN')
      ->isNull('origin')
      ->execute();
  }

  $progressRaw = $sandbox['progress'] ?? 0;
  $progress = (is_numeric($progressRaw) ? (int) $progressRaw : 0) + count($rows);
  $totalRaw = $sandbox['total'] ?? 0;
  $total = is_numeric($totalRaw) ? (int) $totalRaw : 0;
  $sandbox['last_id'] = $lastId;
  $sandbox['progress'] = $progress;
  $sandbox['#finished'] = count($rows) < $batchSize || $total === 0
    ? 1
    : min(0.99, $progress / $total);

  return (string) t('Inferred the origin of @count session message(s).', ['@count' => $progress]);
}
