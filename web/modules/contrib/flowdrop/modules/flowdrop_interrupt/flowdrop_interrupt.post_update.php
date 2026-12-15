<?php

/**
 * @file
 * Post-update hooks for the flowdrop_interrupt module.
 */

declare(strict_types=1);

use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptDirection;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_node_type\ShippedConfirmationPolicy;

/**
 * Backfill direction and job_id on existing interrupts.
 *
 * Direction is set authoritatively to Outward — every interrupt that
 * existed before the 1.13 schema additions was raised by a node and is
 * outward by definition. Inward signals (Cancel / Pause) are introduced in
 * a later phase.
 *
 * job_id is best-effort: walks each interrupt's pipeline (if any) and
 * matches against jobs whose metadata.interrupt_id equals the interrupt's
 * UUID. Rows that can't be backfilled keep job_id = NULL; the resume path
 * falls back to scanning jobs for those legacy rows.
 *
 * Batched 50 at a time to bound memory on large installations.
 *
 * @param array<string, mixed>|null $sandbox
 *   The batch sandbox.
 *
 * @param-out array<string, mixed> $sandbox
 */
function flowdrop_interrupt_post_update_backfill_direction_and_job_id(?array &$sandbox = NULL): void {
  $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_interrupt');

  if (!isset($sandbox['ids'])) {
    $sandbox['ids'] = $storage->getQuery()->accessCheck(FALSE)->execute();
    $sandbox['total'] = count($sandbox['ids']);
    $sandbox['progress'] = 0;
    $sandbox['backfilled_jobs'] = 0;
  }

  $ids = is_array($sandbox['ids']) ? $sandbox['ids'] : [];
  $progress = is_int($sandbox['progress'] ?? NULL) ? $sandbox['progress'] : 0;
  $total = is_int($sandbox['total'] ?? NULL) ? $sandbox['total'] : 0;
  $backfilled_jobs = is_int($sandbox['backfilled_jobs'] ?? NULL) ? $sandbox['backfilled_jobs'] : 0;

  $batch = array_splice($ids, 0, 50);
  $sandbox['ids'] = $ids;
  foreach ($batch as $id) {
    // Counted before the guards, never after: `#finished` is derived from
    // this against the id count captured on the first pass, and the runner's
    // only exit is `#finished >= 1`. An id that fails to load — a row deleted
    // between the query and the pass that reaches it — would otherwise leave
    // the counter permanently short of the total with an empty id list, and
    // `drush updb` would re-invoke this hook forever with nothing left to do.
    $progress++;
    $entity = is_int($id) || is_string($id) ? $storage->load($id) : NULL;
    if (!$entity instanceof FlowDropInterruptInterface) {
      continue;
    }

    $entity->setDirection(InterruptDirection::Outward);

    if ($entity->getJobId() === NULL) {
      $job_id = _flowdrop_interrupt_find_job_for_interrupt($entity);
      if ($job_id !== NULL) {
        $entity->setJobId($job_id);
        $backfilled_jobs++;
      }
    }

    $entity->save();
  }
  $sandbox['progress'] = $progress;
  $sandbox['backfilled_jobs'] = $backfilled_jobs;

  $sandbox['#finished'] = $total === 0
    ? 1
    : ($progress / $total);

  if ($sandbox['#finished'] >= 1) {
    \Drupal::messenger()->addStatus(t('Backfilled @total interrupts; @jobs linked to a job.', [
      '@total' => $progress,
      '@jobs' => $backfilled_jobs,
    ]));
  }
}

/**
 * Backfill `linked_interrupt_id` from `context['linked_interrupt_id']`.
 *
 * Phase 1 stored the cascade-target UUID in the context array as
 * scaffolding. Phase 6 promotes it to a typed column. This pass migrates
 * existing rows so cascade resolution finds linked followers via the new
 * indexed column without needing a context-array fallback.
 *
 * Idempotent: rows whose typed column is already populated are skipped.
 * Rows without the context key are skipped too. Batched 100 at a time
 * (column update is cheaper than the direction/job_id backfill).
 *
 * @param array<string, mixed>|null $sandbox
 *   The batch sandbox.
 *
 * @param-out array<string, mixed> $sandbox
 */
function flowdrop_interrupt_post_update_backfill_linked_interrupt_id(?array &$sandbox = NULL): void {
  $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_interrupt');

  if (!isset($sandbox['ids'])) {
    $sandbox['ids'] = $storage->getQuery()->accessCheck(FALSE)->execute();
    $sandbox['total'] = count($sandbox['ids']);
    $sandbox['progress'] = 0;
    $sandbox['backfilled'] = 0;
  }

  $ids = is_array($sandbox['ids']) ? $sandbox['ids'] : [];
  $progress = is_int($sandbox['progress'] ?? NULL) ? $sandbox['progress'] : 0;
  $total = is_int($sandbox['total'] ?? NULL) ? $sandbox['total'] : 0;
  $backfilled = is_int($sandbox['backfilled'] ?? NULL) ? $sandbox['backfilled'] : 0;

  $batch = array_splice($ids, 0, 100);
  $sandbox['ids'] = $ids;
  foreach ($batch as $id) {
    // Counted before the guards for the same reason as the direction pass
    // above: a skipped id that never increments this leaves `#finished`
    // permanently below 1 and the update runner looping forever.
    $progress++;
    $entity = is_int($id) || is_string($id) ? $storage->load($id) : NULL;
    if (!$entity instanceof FlowDropInterruptInterface) {
      continue;
    }

    if ($entity->getLinkedInterruptId() !== NULL) {
      continue;
    }
    $context = $entity->getContext();
    $linked = $context['linked_interrupt_id'] ?? NULL;
    if (!is_string($linked) || $linked === '') {
      continue;
    }
    $entity->setLinkedInterruptId($linked);
    $entity->save();
    $backfilled++;
  }
  $sandbox['progress'] = $progress;
  $sandbox['backfilled'] = $backfilled;

  $sandbox['#finished'] = $total === 0
    ? 1
    : ($progress / $total);

  if ($sandbox['#finished'] >= 1) {
    \Drupal::messenger()->addStatus(t('Backfilled @count interrupts with linked_interrupt_id from context.', [
      '@count' => $backfilled,
    ]));
  }
}

/**
 * Removes the interrupt `default_expiration` setting, which had no readers.
 *
 * Interrupt expiry is driven by the expiration stamped on the interrupt entity
 * when it is raised; this settings key was never consulted. It is gone from
 * the schema, so saved config has to shed it too or strict config-schema
 * validation fails on existing sites.
 */
function flowdrop_interrupt_post_update_remove_unread_default_expiration(): void {
  $config = \Drupal::configFactory()->getEditable('flowdrop_interrupt.settings');
  if ($config->get('default_expiration') !== NULL) {
    $config->clear('default_expiration')->save();
  }
}

/**
 * Finds the job entity ID interrupted by the given interrupt, if any.
 *
 * Used only by the backfill — not on the runtime hot path.
 */
function _flowdrop_interrupt_find_job_for_interrupt(FlowDropInterruptInterface $interrupt): ?int {
  $pipeline_id = $interrupt->getPipelineId();
  if ($pipeline_id === NULL || $pipeline_id === '') {
    return NULL;
  }

  $pipeline_storage = \Drupal::entityTypeManager()->getStorage('flowdrop_pipeline');
  $pipeline = $pipeline_storage->load($pipeline_id);
  if ($pipeline === NULL) {
    $matches = $pipeline_storage->loadByProperties(['uuid' => $pipeline_id]);
    $pipeline = $matches ? reset($matches) : NULL;
  }
  if ($pipeline === NULL || !method_exists($pipeline, 'getJobs')) {
    return NULL;
  }

  $uuid = $interrupt->uuid();
  $node_id = $interrupt->getNodeId();
  $jobs = $pipeline->getJobs();
  if (!is_iterable($jobs)) {
    return NULL;
  }
  foreach ($jobs as $job) {
    if (!$job instanceof FlowDropJobInterface) {
      continue;
    }
    if ($job->getNodeId() !== $node_id) {
      continue;
    }
    $metadata = $job->getMetadata();
    if (($metadata['interrupt_id'] ?? NULL) === $uuid) {
      $id = $job->id();
      return $id !== NULL ? (int) $id : NULL;
    }
  }
  return NULL;
}

/**
 * Deliver the shipped confirmation policy to existing sites.
 *
 * `call_and_wait` declares `ask` in `config/install`. It is the one node in
 * the shipped set where the derived default was already right: the node
 * calls a third party, and approving that call is precisely the gate's
 * question. Declaring it makes the choice visible instead of incidental.
 *
 * The gate and the node's own interrupt are different questions and do not
 * double-prompt: the gate fires before `process()` and asks whether the call
 * may go out, while the node's interrupt waits for the answer to come back.
 * `resolveResumeInterrupt()` skips gate-flavoured interrupts for exactly
 * this reason (RT-GATE-1).
 *
 * `ask` is what an undecided type already derived to, so this tightens
 * nothing. A site that upgraded through the 2.2 grandfather has the type
 * stamped `skip` and keeps it — an operator who has run this node unattended
 * is not handed a gate by an update.
 */
function flowdrop_interrupt_post_update_stamp_shipped_confirmation_policies(): string {
  $stamped = ShippedConfirmationPolicy::stampFrom('flowdrop_interrupt');
  return $stamped === []
    ? 'The call_and_wait node type already had a decided confirmation policy.'
    : 'Applied the shipped confirmation policy to: ' . implode(', ', $stamped) . '.';
}

/**
 * Stop persistently caching interrupt entities; drop stale entries.
 *
 * `flowdrop_interrupt` is written several times per run and read back between
 * the writes, so its `cache_entity` rows were refilled and deleted on every
 * save and rarely served a read; two parallel runs doing that for neighbouring
 * ids deadlocked on the shared cache table (#3592449). The entity type now
 * declares `persistent_cache: FALSE`. That is entity-type metadata, not storage
 * schema, so the last-installed definition is refreshed here rather than by
 * `entity:updates`, and the entries the old definition left behind — permanent
 * items nothing would ever evict — are cleared with the bin, which is
 * rebuildable.
 */
function flowdrop_interrupt_post_update_uncache_interrupt(): void {
  $entityType = \Drupal::entityTypeManager()->getDefinition('flowdrop_interrupt');
  \Drupal::entityDefinitionUpdateManager()->updateEntityType($entityType);
  \Drupal::cache('entity')->deleteAll();
}
