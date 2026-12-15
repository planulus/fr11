<?php

/**
 * @file
 * Post-update hooks for the flowdrop_pipeline module.
 */

declare(strict_types=1);

use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;

/**
 * Backfill session_id and pending-interrupt slots onto FlowDropPipeline.
 *
 * Lifts per-pipeline state off session metadata onto typed pipeline
 * columns. Walks every session that has either:
 *  - playground execution context that references a pipeline (sets
 *    session_id on those pipelines), or
 *  - legacy pending_interrupt_* keys in session metadata (copies them onto
 *    the matching pipeline and clears the metadata).
 *
 * Idempotent. Batched 50 sessions per pass so large installs don't OOM.
 *
 * @param array<string, mixed>|null $sandbox
 *   The batch sandbox.
 *
 * @param-out array<string, mixed>|null $sandbox
 *   Stays NULL on a pipeline-only install, where the hook returns before it
 *   would open a sandbox it has neither a source nor a destination for.
 */
function flowdrop_pipeline_post_update_backfill_session_and_pending_interrupt(?array &$sandbox = NULL): void {
  // Nothing to backfill when flowdrop_session isn't enabled — both the
  // source data (session metadata) and the destination column (session_id,
  // provided by flowdrop_session) are absent on a pipeline-only install.
  // Hook stays in flowdrop_pipeline intentionally: moving it would rename
  // the function, which Drupal would re-run on sites that already
  // completed it under the original name.
  if (!\Drupal::moduleHandler()->moduleExists('flowdrop_session')) {
    return;
  }
  $sessionStorage = \Drupal::entityTypeManager()->getStorage('flowdrop_session');
  $pipelineStorage = \Drupal::entityTypeManager()->getStorage('flowdrop_pipeline');

  if (!isset($sandbox['ids'])) {
    $sandbox['ids'] = $sessionStorage->getQuery()->accessCheck(FALSE)->execute();
    $sandbox['total'] = count($sandbox['ids']);
    $sandbox['progress'] = 0;
    $sandbox['stamped_session'] = 0;
    $sandbox['moved_pending'] = 0;
  }

  $ids = is_array($sandbox['ids']) ? $sandbox['ids'] : [];
  $progress = is_int($sandbox['progress'] ?? NULL) ? $sandbox['progress'] : 0;
  $total = is_int($sandbox['total'] ?? NULL) ? $sandbox['total'] : 0;
  $stamped_session = is_int($sandbox['stamped_session'] ?? NULL) ? $sandbox['stamped_session'] : 0;
  $moved_pending = is_int($sandbox['moved_pending'] ?? NULL) ? $sandbox['moved_pending'] : 0;

  $batch = array_splice($ids, 0, 50);
  $sandbox['ids'] = $ids;
  foreach ($batch as $sessionId) {
    $progress++;
    if (!is_int($sessionId) && !is_string($sessionId)) {
      continue;
    }
    $session = $sessionStorage->load($sessionId);
    if (!$session instanceof FlowDropSessionInterface) {
      continue;
    }

    $metadata = $session->getMetadata();
    $pendingId = $metadata['pending_interrupt_id'] ?? NULL;
    $pendingType = $metadata['pending_interrupt_type'] ?? NULL;
    $pendingPipelineId = $metadata['pending_execution_id'] ?? NULL;

    // Move pending state from session metadata onto the pipeline it
    // belongs to. The pending_execution_id is the pipeline id.
    if ((is_int($pendingPipelineId) || is_string($pendingPipelineId)) && $pendingPipelineId !== '') {
      $pipeline = $pipelineStorage->load($pendingPipelineId);
      if ($pipeline instanceof FlowDropPipelineInterface) {
        $dirty = FALSE;
        if ($pipeline->getSessionId() === NULL) {
          $pipeline->setSessionId((string) $sessionId);
          $stamped_session++;
          $dirty = TRUE;
        }
        if (
          $pipeline->getPendingInterruptId() === NULL
          && is_string($pendingId) && $pendingId !== ''
        ) {
          $pipeline->setPendingInterruptId($pendingId);
          $pipeline->setPendingInterruptType(is_string($pendingType) ? $pendingType : NULL);
          $moved_pending++;
          $dirty = TRUE;
        }
        if ($dirty) {
          $pipeline->save();
        }
      }
    }

    // Stamp session_id on any other pipelines that reference this session
    // in their execution_context.playground.session_id but don't yet have
    // the typed column populated.
    $candidateIds = $pipelineStorage->getQuery()
      ->condition('execution_context', '%"session_id":"' . $sessionId . '"%', 'LIKE')
      ->accessCheck(FALSE)
      ->execute();
    foreach ($pipelineStorage->loadMultiple($candidateIds) as $pipeline) {
      if ($pipeline instanceof FlowDropPipelineInterface && $pipeline->getSessionId() === NULL) {
        $pipeline->setSessionId((string) $sessionId);
        $pipeline->save();
        $stamped_session++;
      }
    }

    // Drop the legacy keys from session metadata regardless of whether
    // we found a matching pipeline — they're no longer authoritative.
    if (
      array_key_exists('pending_interrupt_id', $metadata)
      || array_key_exists('pending_interrupt_type', $metadata)
      || array_key_exists('pending_execution_id', $metadata)
    ) {
      unset(
        $metadata['pending_interrupt_id'],
        $metadata['pending_interrupt_type'],
        $metadata['pending_execution_id'],
      );
      $session->setMetadata($metadata);
      $session->save();
    }
  }

  $sandbox['progress'] = $progress;
  $sandbox['stamped_session'] = $stamped_session;
  $sandbox['moved_pending'] = $moved_pending;

  $sandbox['#finished'] = $total === 0
    ? 1
    : ($progress / $total);

  if ($sandbox['#finished'] >= 1) {
    \Drupal::messenger()->addStatus(t(
      'Backfilled pipelines: @stamped session_id stamps, @moved pending-interrupt moves.',
      [
        '@stamped' => $stamped_session,
        '@moved' => $moved_pending,
      ]
    ));
  }
}

/**
 * Removes pipeline-type default keys that never reached pipeline creation.
 *
 * `default_max_concurrent_jobs`, `default_job_priority_strategy`,
 * `default_retry_strategy` and `allowed_workflow_types` were exported on every
 * pipeline type and read by nothing: pipeline concurrency and priority come
 * from the orchestration request options, retry from the node configuration,
 * and no launch path ever consulted the workflow-type allowlist. The keys are
 * gone from the schema, so saved config has to shed them too or strict
 * config-schema validation fails on existing sites.
 */
function flowdrop_pipeline_post_update_remove_unread_pipeline_type_defaults(): void {
  $configFactory = \Drupal::configFactory();
  $keys = [
    'default_max_concurrent_jobs',
    'default_job_priority_strategy',
    'default_retry_strategy',
    'allowed_workflow_types',
  ];

  foreach ($configFactory->listAll('flowdrop_pipeline.flowdrop_pipeline_type.') as $name) {
    if (!is_string($name)) {
      continue;
    }
    $config = $configFactory->getEditable($name);
    $changed = FALSE;
    foreach ($keys as $key) {
      if ($config->get($key) !== NULL) {
        $config->clear($key);
        $changed = TRUE;
      }
    }
    if ($changed) {
      $config->save();
    }
  }
}

/**
 * Clears `completed` stamps that only the old `created` field type wrote.
 *
 * The `completed` base field used to be declared as the `created` field TYPE,
 * whose item class stamps REQUEST_TIME in `applyDefaultValue()`. Every
 * pipeline row therefore carries a `completed` value from the moment it was
 * created, and the pipeline API published it as `lastExecuted` — a finish
 * time for runs that never finished. The field is a plain `timestamp` now,
 * so new rows are correct; this pass corrects the rows already on disk.
 *
 * Only NON-TERMINAL pipelines are touched, and that limit is the whole of the
 * discrimination available. A stamp is provably bogus exactly when the
 * pipeline is not finished: `completed` is written by `markAsCompleted()` /
 * `markAsFailed()` / `markAsCancelled()`, each of which sets a terminal
 * status in the same call, so a pending / running / paused row cannot have
 * acquired one legitimately. For a TERMINAL row the two possible origins —
 * a genuine finish, or the creation stamp on a run that reached a terminal
 * status without the finish path ever running — are indistinguishable
 * whenever the values coincide, and there is no second column recording
 * which happened. Those rows are left as they are rather than guessed at:
 * the value they carry is the one their own lifecycle wrote.
 *
 * Idempotent. Batched 50 pipelines per pass.
 *
 * @param array<string, mixed>|null $sandbox
 *   The batch sandbox.
 *
 * @param-out array<string, mixed> $sandbox
 *   Always an array: unlike the session/pending-interrupt backfill above,
 *   this hook has no early-return arm, so it opens the sandbox on every
 *   invocation and never leaves it NULL.
 */
function flowdrop_pipeline_post_update_clear_unfinished_completed_stamps(?array &$sandbox = NULL): void {
  $pipelineStorage = \Drupal::entityTypeManager()->getStorage('flowdrop_pipeline');

  if (!isset($sandbox['ids'])) {
    // Narrowed to rows that actually carry a stamp; the status filter is
    // applied per row below so a row with no status value is still examined
    // rather than silently excluded by a SQL NOT IN against NULL.
    $sandbox['ids'] = $pipelineStorage->getQuery()
      ->exists('completed')
      ->accessCheck(FALSE)
      ->execute();
    $sandbox['total'] = count($sandbox['ids']);
    $sandbox['progress'] = 0;
    $sandbox['cleared'] = 0;
  }

  $ids = is_array($sandbox['ids']) ? $sandbox['ids'] : [];
  $progress = is_int($sandbox['progress'] ?? NULL) ? $sandbox['progress'] : 0;
  $total = is_int($sandbox['total'] ?? NULL) ? $sandbox['total'] : 0;
  $cleared = is_int($sandbox['cleared'] ?? NULL) ? $sandbox['cleared'] : 0;

  $terminal = PipelineStatus::terminalStatuses();

  $batch = array_splice($ids, 0, 50);
  $sandbox['ids'] = $ids;
  foreach ($batch as $pipelineId) {
    // Counted here, at the top: `$total` counts ids, so `$progress` must
    // count ids CONSUMED and not entities successfully processed. A row
    // deleted between the query and the pass that reaches it would otherwise
    // never be counted, `#finished` would stick below 1, and `drush updb`
    // would re-invoke this hook forever with an empty id list.
    $progress++;
    if (!is_int($pipelineId) && !is_string($pipelineId)) {
      continue;
    }
    $pipeline = $pipelineStorage->load($pipelineId);
    if (!$pipeline instanceof FlowDropPipelineInterface) {
      continue;
    }
    if (in_array($pipeline->getStatus(), $terminal, TRUE)) {
      continue;
    }
    if ($pipeline->get('completed')->value === NULL) {
      continue;
    }

    $pipeline->set('completed', NULL);
    $pipeline->save();
    $cleared++;
  }

  $sandbox['progress'] = $progress;
  $sandbox['cleared'] = $cleared;

  $sandbox['#finished'] = $total === 0
    ? 1
    : ($progress / $total);

  if ($sandbox['#finished'] >= 1) {
    \Drupal::messenger()->addStatus(t(
      'Cleared @cleared completion stamp(s) from pipelines that have not finished.',
      ['@cleared' => $cleared]
    ));
  }
}

/**
 * Clear the pending-interrupt slot from pipelines that have finished.
 *
 * `pending_interrupt_id` had no owner until now: exactly one path cleared it
 * (`SessionInterruptResolvedSubscriber` on resolution), while the only two
 * others are a session reset and a stuck-session cron recovery, neither of
 * which fires on a normal finish. A run that completed, failed or was
 * cancelled by any other route kept the pointer; its interrupt then reached
 * `resolved` and `InterruptManager::cleanupOldInterrupts()` deleted it, which
 * it is entitled to do. The pipeline API then reported a finished run as
 * carrying a live `pendingInterrupt` a client could try to resolve.
 * `FlowDropPipeline::preSave()` now clears the slot on any terminal status, so
 * no new row can acquire one; this repairs the rows already stored. Measured
 * on one dev site: 56.
 *
 * **Only terminal pipelines are touched, and this is the whole point.** A
 * `paused` pipeline pointing at a vanished interrupt is a different and worse
 * problem — a run nothing can resume — and nulling its slot would convert it
 * into a run that merely *looks* resumable, destroying the only evidence of
 * what it was waiting for. Those need triage, resume-or-cancel, one at a time.
 * They are counted and named here and deliberately left alone.
 *
 * `changed` is restored after the save. It is the field a retention policy
 * ages these rows by, and a repair that silently made 56 finished runs thirty
 * days younger would be a retention bug introduced by a cleanup.
 *
 * @param array<string, mixed>|null $sandbox
 *   The batch sandbox.
 *
 * @param-out array<string, mixed> $sandbox
 *   The batch sandbox.
 */
function flowdrop_pipeline_post_update_clear_finished_pending_interrupts(?array &$sandbox = NULL): void {
  $pipelineStorage = \Drupal::entityTypeManager()->getStorage('flowdrop_pipeline');

  if (!isset($sandbox['ids'])) {
    // Every row carrying a slot; the terminal test is applied per row below,
    // so a row with an unexpected status value is examined rather than
    // silently excluded by a SQL comparison against NULL.
    $sandbox['ids'] = $pipelineStorage->getQuery()
      ->exists('pending_interrupt_id')
      ->accessCheck(FALSE)
      ->execute();
    $sandbox['total'] = count($sandbox['ids']);
    $sandbox['progress'] = 0;
    $sandbox['cleared'] = 0;
    $sandbox['skipped'] = [];
  }

  $ids = is_array($sandbox['ids']) ? $sandbox['ids'] : [];
  $progress = is_int($sandbox['progress'] ?? NULL) ? $sandbox['progress'] : 0;
  $total = is_int($sandbox['total'] ?? NULL) ? $sandbox['total'] : 0;
  $cleared = is_int($sandbox['cleared'] ?? NULL) ? $sandbox['cleared'] : 0;
  // Narrowed element by element, matching the defensive reads above: the
  // sandbox is opaque array<string, mixed> as far as static analysis knows.
  $skipped = [];
  if (is_array($sandbox['skipped'] ?? NULL)) {
    foreach ($sandbox['skipped'] as $skippedId) {
      if (is_string($skippedId)) {
        $skipped[] = $skippedId;
      }
    }
  }

  $terminal = PipelineStatus::terminalStatuses();

  $batch = array_splice($ids, 0, 50);
  $sandbox['ids'] = $ids;
  foreach ($batch as $pipelineId) {
    // Counted at the top: `$total` counts ids, so `$progress` must count ids
    // CONSUMED rather than entities processed, or a row deleted between the
    // query and the pass that reaches it leaves `#finished` below 1 forever.
    $progress++;
    if (!is_int($pipelineId) && !is_string($pipelineId)) {
      continue;
    }
    $pipeline = $pipelineStorage->load($pipelineId);
    if (!$pipeline instanceof FlowDropPipelineInterface) {
      continue;
    }
    if (!in_array($pipeline->getStatus(), $terminal, TRUE)) {
      // Only an unfinished run whose interrupt is GONE is worth reporting:
      // a paused run with a live interrupt is simply paused, and listing it
      // would bury the ones that matter. flowdrop_interrupt is not a
      // dependency of this module, so the check is conditional; with it
      // uninstalled nothing can resolve the slot anyway and there is nothing
      // useful to say.
      if (_flowdrop_pipeline_pending_interrupt_is_missing($pipeline)) {
        $skipped[] = (string) $pipeline->id();
      }
      continue;
    }
    if ($pipeline->getPendingInterruptId() === NULL) {
      continue;
    }

    $changed = $pipeline->getChangedTime();
    $pipeline->setPendingInterruptId(NULL);
    $pipeline->setPendingInterruptType(NULL);
    if ($changed !== NULL) {
      $pipeline->setChangedTime($changed);
    }
    $pipeline->save();
    $cleared++;
  }

  $sandbox['progress'] = $progress;
  $sandbox['cleared'] = $cleared;
  $sandbox['skipped'] = $skipped;

  $sandbox['#finished'] = $total === 0
    ? 1
    : ($progress / $total);

  if ($sandbox['#finished'] >= 1) {
    \Drupal::messenger()->addStatus(t(
      'Cleared @cleared stale pending-interrupt slot(s) from finished pipelines.',
      ['@cleared' => $cleared]
    ));
    if ($skipped !== []) {
      \Drupal::messenger()->addWarning(t(
        'Left @count unfinished pipeline(s) alone: @ids. Each is paused or running against an interrupt that no longer exists, so it cannot be resumed — but clearing the slot would hide that rather than fix it, and destroy the only record of what the run was waiting for. Resume or cancel each one individually.',
        ['@count' => count($skipped), '@ids' => implode(', ', $skipped)]
      ));
    }
  }
}

/**
 * Stop persistently caching pipeline entities; drop stale entries.
 *
 * `flowdrop_pipeline` is written several times per run and read back between
 * the writes, so its `cache_entity` rows were refilled and deleted on every
 * save and rarely served a read; two parallel runs doing that for neighbouring
 * ids deadlocked on the shared cache table (#3592449). The entity type now
 * declares `persistent_cache: FALSE`. That is entity-type metadata, not storage
 * schema, so the last-installed definition is refreshed here rather than by
 * `entity:updates`, and the entries the old definition left behind — permanent
 * items nothing would ever evict — are cleared with the bin, which is
 * rebuildable.
 */
function flowdrop_pipeline_post_update_uncache_pipeline(): void {
  $entityType = \Drupal::entityTypeManager()->getDefinition('flowdrop_pipeline');
  \Drupal::entityDefinitionUpdateManager()->updateEntityType($entityType);
  \Drupal::cache('entity')->deleteAll();
}

/**
 * Whether a pipeline's pending-interrupt slot points at nothing.
 *
 * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline
 *   The pipeline to check.
 *
 * @return bool
 *   TRUE when the slot is set and no interrupt carries that uuid. FALSE when
 *   the slot is empty, when the interrupt exists, or when flowdrop_interrupt
 *   is not installed and the question cannot be answered.
 */
function _flowdrop_pipeline_pending_interrupt_is_missing(FlowDropPipelineInterface $pipeline): bool {
  $pendingId = $pipeline->getPendingInterruptId();
  if ($pendingId === NULL || $pendingId === '') {
    return FALSE;
  }
  if (!\Drupal::moduleHandler()->moduleExists('flowdrop_interrupt')) {
    return FALSE;
  }

  $matches = \Drupal::entityTypeManager()
    ->getStorage('flowdrop_interrupt')
    ->getQuery()
    ->condition('uuid', $pendingId)
    ->accessCheck(FALSE)
    ->range(0, 1)
    ->execute();

  return $matches === [];
}

/**
 * Backfill flowdrop_job.pipeline_id from the pipeline's job_id references.
 *
 * Fills in what flowdrop_pipeline_update_10007() created empty. The pairing
 * already exists — every job on a pipeline is a row in
 * `flowdrop_pipeline__job_id` — so the backfill is a projection of that table
 * onto the new column, not a derivation.
 *
 * Batched by pipeline, 50 per pass, ordered by id and resumed from
 * `$sandbox['last_id']`. Each pass reads the job references of all its
 * pipelines in one SELECT, then writes each pipeline's jobs with an
 * `UPDATE … WHERE id IN (:ids[])` over literal ids, in chunks of 500. That
 * touches only that pipeline's jobs, rather than one unbounded `UPDATE … JOIN`
 * over the whole job table, which on a large site is a single long-running
 * statement holding locks across every row it will eventually write.
 *
 * The ids are fetched rather than passed as an `IN (SELECT …)` subquery on
 * purpose. MariaDB before 11.1 does not apply the semi-join optimization to a
 * single-table UPDATE, so the subquery runs as a DEPENDENT SUBQUERY and every
 * statement walks the whole job table: about an hour of `drush updb` for
 * 7,000 pipelines on a site with wide job rows (#3592505). A list of literal
 * ids is a primary-key lookup on every driver.
 *
 * `pipeline_id IS NULL` is part of the predicate, so a pipeline already
 * backfilled writes nothing and a re-run after a failure resumes rather than
 * rewrites. A job attached to more than one pipeline — which nothing creates,
 * but the reference field's shape does not forbid — keeps the first pipeline
 * that claims it, in id order.
 *
 * No entity is loaded and no cache is invalidated. Both are deliberate: jobs
 * are written directly because loading and re-saving every job on a site is
 * the cost this update exists to avoid paying at runtime, and `flowdrop_job`
 * declares `persistent_cache: FALSE` (see
 * flowdrop_job_post_update_uncache_job()), so there is no persistent entity
 * cache entry that a direct write could leave stale. A long-running request
 * holding job entities in its static cache is not a concern either: this runs
 * as an update, and the column it writes was NULL for every one of them.
 *
 * @param array<string, mixed> $sandbox
 *   Batch state.
 *
 * @return string
 *   A progress message.
 */
function flowdrop_pipeline_post_update_backfill_job_pipeline_id(array &$sandbox): string {
  $database = \Drupal::database();

  // The column only exists where the field storage was installed. A site that
  // has not run update 10007 yet has nothing to fill in. It is `pipeline_id`,
  // not `pipeline_id_target_id`: an entity_reference base field with one
  // stored property takes the field's own name in the shared table, exactly
  // as `uid` and `node_type_id` do.
  if (!$database->schema()->fieldExists('flowdrop_job', 'pipeline_id')) {
    $sandbox['#finished'] = 1;
    return (string) t('The pipeline_id column is not installed; nothing to backfill.');
  }

  if (!isset($sandbox['done'])) {
    $sandbox['done'] = 0;
    $sandbox['last_id'] = 0;
    $count = $database->select('flowdrop_pipeline', 'p')
      ->countQuery()
      ->execute()
      ?->fetchField();
    $sandbox['total'] = is_numeric($count) ? (int) $count : 0;
  }
  $done = is_numeric($sandbox['done'] ?? NULL) ? (int) $sandbox['done'] : 0;
  $last_id = is_numeric($sandbox['last_id'] ?? NULL) ? (int) $sandbox['last_id'] : 0;
  $total = is_numeric($sandbox['total'] ?? NULL) ? (int) $sandbox['total'] : 0;

  $pipeline_ids = $database->select('flowdrop_pipeline', 'p')
    ->fields('p', ['id'])
    ->condition('p.id', $last_id, '>')
    ->orderBy('p.id', 'ASC')
    ->range(0, 50)
    ->execute()
    ?->fetchCol() ?? [];

  $pipeline_ids = array_values(array_map('intval', array_filter($pipeline_ids, 'is_numeric')));

  // Every job reference of this pass's pipelines, in one statement, grouped
  // by pipeline in PHP. A pipeline with no jobs simply has no group. The rows
  // are read one at a time rather than fetched as a list: a looping run gains
  // a job per iteration, so 50 pipelines can carry many thousands of
  // references, and only their integer ids need to stay in memory.
  $jobs_by_pipeline = [];
  if ($pipeline_ids !== []) {
    $references = $database->select('flowdrop_pipeline__job_id', 'j')
      ->fields('j', ['entity_id', 'job_id_target_id'])
      ->condition('j.entity_id', $pipeline_ids, 'IN')
      ->condition('j.deleted', 0)
      ->orderBy('j.entity_id', 'ASC')
      ->orderBy('j.delta', 'ASC')
      ->execute() ?? [];
    foreach ($references as $reference) {
      $reference = (array) $reference;
      $pipeline = $reference['entity_id'] ?? NULL;
      $job = $reference['job_id_target_id'] ?? NULL;
      if (is_numeric($pipeline) && is_numeric($job)) {
        $jobs_by_pipeline[(int) $pipeline][] = (int) $job;
      }
    }
  }

  // Pipelines are written in ascending id order and `pipeline_id IS NULL`
  // guards every write, so a job referenced by two pipelines keeps the one
  // with the lower id, within a pass as across passes.
  foreach ($pipeline_ids as $pipeline_id) {
    foreach (array_chunk($jobs_by_pipeline[$pipeline_id] ?? [], 500) as $job_ids) {
      $database->update('flowdrop_job')
        ->fields(['pipeline_id' => $pipeline_id])
        ->condition('id', $job_ids, 'IN')
        ->isNull('pipeline_id')
        ->execute();
    }

    $last_id = $pipeline_id;
    $done++;
  }

  $sandbox['last_id'] = $last_id;
  $sandbox['done'] = $done;
  // The total is a progress estimate taken once, capped below 1 so that only
  // an empty pass finishes the batch: pipelines created while it runs are
  // stamped on creation and need no backfill, but they do move the ceiling,
  // so completion is decided by the empty page and not by the count.
  $sandbox['#finished'] = $pipeline_ids === [] ? 1 : ($total > 0 ? min($done / $total, 0.99) : 0.99);

  return (string) t('Backfilled job pipeline references for @count pipelines.', ['@count' => $done]);
}

/**
 * Rebuilds the router for the pipeline page's title callback.
 *
 * The canonical pipeline route now takes its title from the workflow's label,
 * through a route provider. Routes are cached, so an existing site needs the
 * rebuild that running updates triggers; there is nothing to migrate.
 */
function flowdrop_pipeline_post_update_rebuild_pipeline_title_route(): void {
}
