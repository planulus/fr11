<?php

/**
 * @file
 * Post-update hooks for the flowdrop_runtime module.
 */

declare(strict_types=1);

/**
 * Stop persistently caching workflow snapshot entities; drop stale entries.
 *
 * `flowdrop_workflow_snapshot` is written several times per run and read back
 * between the writes, so its `cache_entity` rows were refilled and deleted on
 * every save and rarely served a read; two parallel runs doing that for
 * neighbouring ids deadlocked on the shared cache table (#3592449). The entity
 * type now declares `persistent_cache: FALSE`. That is entity-type metadata,
 * not storage schema, so the last-installed definition is refreshed here rather
 * than by `entity:updates`, and the entries the old definition left behind —
 * permanent items nothing would ever evict — are cleared with the bin, which is
 * rebuildable.
 */
function flowdrop_runtime_post_update_uncache_snapshot(): void {
  $entityType = \Drupal::entityTypeManager()->getDefinition('flowdrop_workflow_snapshot');
  \Drupal::entityDefinitionUpdateManager()->updateEntityType($entityType);
  \Drupal::cache('entity')->deleteAll();
}

/**
 * Rebuild the router for the signal and snapshot routes moved under the API.
 *
 * The pipeline signal routes (flowdrop_interrupt) and the snapshot routes
 * (this module) moved under `/api/flowdrop/` (#3592420), and the editor's
 * endpoint configuration, built in PHP, now points at the new paths. A site
 * that took the code without rebuilding the router would answer the editor's
 * pause, resume and cancel with a 404. Intentionally empty: having a pending
 * post-update makes `drush updb` required, and running it rebuilds the router
 * with every other cache. flowdrop_interrupt depends on this module, so one
 * hook here covers both route files.
 */
function flowdrop_runtime_post_update_move_api_routes(): void {
  // Empty post-update hook to force a router rebuild.
}
