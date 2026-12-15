<?php

/**
 * @file
 * Post-update hooks for the flowdrop_stategraph module.
 */

declare(strict_types=1);

use Drupal\Core\Config\FileStorage;

/**
 * Drop the write-only checkpoint_retention* and debug_mode settings.
 *
 * No runtime code ever read them from module config: checkpoint pruning per
 * the configured policy was never implemented, and debug mode is a
 * per-workflow orchestrator setting, not a module-level one. Removing the
 * keys keeps existing sites' config valid against the slimmed schema.
 */
function flowdrop_stategraph_post_update_remove_unread_settings(): void {
  \Drupal::configFactory()->getEditable('flowdrop_stategraph.settings')
    ->clear('checkpoint_retention')
    ->clear('checkpoint_retention_days')
    ->clear('debug_mode')
    ->save();
}

/**
 * Install the state_storage node type.
 *
 * `state_storage` has shipped as a processor plugin, with a documented config
 * table in the node guide and a billing in the module README, while no node
 * type entity ever existed for it in any release. The plugin was reachable in
 * principle — StateGraphOrchestrator injects `__data__` from GraphState
 * unconditionally and folds `state_update` back — but with no node type there
 * was nothing to place on a canvas and nothing to configure, since node config
 * resolves from the node type plus the plugin schema. The documentation
 * described a node nobody could add.
 *
 * The entity now ships in `config/install`, which Drupal imports on module
 * INSTALL only, so an existing site would keep the documented-but-absent node.
 * This creates it from the shipped file, byte-for-byte, so an upgraded site
 * converges on the fresh-install shape.
 *
 * Only a genuinely absent entity is created — a site that hand-built the node
 * type (the workaround while none shipped) keeps its own, which also makes the
 * hook idempotent.
 */
function flowdrop_stategraph_post_update_install_state_storage_node_type(): void {
  $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_node_type');
  if ($storage->load('state_storage') !== NULL) {
    return;
  }

  /** @var \Drupal\Core\Extension\ModuleExtensionList $moduleList */
  $moduleList = \Drupal::service('extension.list.module');
  $source = new FileStorage($moduleList->getPath('flowdrop_stategraph') . '/config/install');
  $data = $source->read('flowdrop_node_type.flowdrop_node_type.state_storage');
  if (!is_array($data)) {
    return;
  }

  // The shipped file carries neither key; strip them defensively so the new
  // entity mints its own uuid rather than colliding with an exported one.
  unset($data['uuid'], $data['_core']);
  $storage->create($data)->save();

  \Drupal::messenger()->addStatus(
    t('Installed the State Storage FlowDrop node type.')
  );
}

/**
 * Stop persistently caching state checkpoint entities; drop stale entries.
 *
 * `state_checkpoint` is written several times per run and read back between the
 * writes, so its `cache_entity` rows were refilled and deleted on every save
 * and rarely served a read; two parallel runs doing that for neighbouring ids
 * deadlocked on the shared cache table (#3592449). The entity type now declares
 * `persistent_cache: FALSE`. That is entity-type metadata, not storage schema,
 * so the last-installed definition is refreshed here rather than by
 * `entity:updates`, and the entries the old definition left behind — permanent
 * items nothing would ever evict — are cleared with the bin, which is
 * rebuildable.
 */
function flowdrop_stategraph_post_update_uncache_checkpoint(): void {
  $entityType = \Drupal::entityTypeManager()->getDefinition('state_checkpoint');
  \Drupal::entityDefinitionUpdateManager()->updateEntityType($entityType);
  \Drupal::cache('entity')->deleteAll();
}
