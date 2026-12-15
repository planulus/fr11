<?php

/**
 * @file
 * Post-update hooks for the flowdrop_job module.
 */

declare(strict_types=1);

/**
 * Removes job-type default keys that never reached job creation.
 *
 * `default_priority`, `default_max_retries` and `node_executor_plugin` were
 * exported on every job type and read by nothing: job priority and retry
 * budgets come from the node configuration, and node execution is resolved
 * through the processor plugin manager. The keys are gone from the schema, so
 * saved config has to shed them too or strict config-schema validation fails
 * on existing sites.
 */
function flowdrop_job_post_update_remove_unread_job_type_defaults(): void {
  $configFactory = \Drupal::configFactory();
  $keys = ['default_priority', 'default_max_retries', 'node_executor_plugin'];

  foreach ($configFactory->listAll('flowdrop_job.flowdrop_job_type.') as $name) {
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
 * Stop persistently caching job entities; drop stale entries.
 *
 * `flowdrop_job` is written several times per run and read back between the
 * writes, so its `cache_entity` rows were refilled and deleted on every save
 * and rarely served a read; two parallel runs doing that for neighbouring ids
 * deadlocked on the shared cache table (#3592449). The entity type now declares
 * `persistent_cache: FALSE`. That is entity-type metadata, not storage schema,
 * so the last-installed definition is refreshed here rather than by
 * `entity:updates`, and the entries the old definition left behind — permanent
 * items nothing would ever evict — are cleared with the bin, which is
 * rebuildable.
 */
function flowdrop_job_post_update_uncache_job(): void {
  $entityType = \Drupal::entityTypeManager()->getDefinition('flowdrop_job');
  \Drupal::entityDefinitionUpdateManager()->updateEntityType($entityType);
  \Drupal::cache('entity')->deleteAll();
}
