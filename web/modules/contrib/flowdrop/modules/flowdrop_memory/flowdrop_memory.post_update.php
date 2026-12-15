<?php

/**
 * @file
 * Post-update hooks for the flowdrop_memory module.
 */

declare(strict_types=1);

use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use Drupal\flowdrop_node_type\ShippedConfirmationPolicy;

/**
 * Declare the conversation_buffer `appended` output as shipped-hidden.
 *
 * The `appended` output is new, so an upgraded site's stored config for
 * `conversation_buffer` has no entry for it — and a MISSING output entry reads
 * exposed (`NodeMetadataResolver::filterOutputSchema()` defaults both `exposed`
 * and `exposed_by_default` to TRUE). A fresh install imports the shipped
 * `exposed: true` / `exposed_by_default: false` pair and hides the port, the
 * same treatment its neighbour `count` already gets. Its companion
 * `appended_any` is exposed by default and therefore needs no hook: exposed is
 * already what a missing entry resolves to.
 *
 * Only an ABSENT entry is written: any stored entry is the site's own decision
 * (an author who exposed or hid the port through the node type form) and is
 * left alone, which is also what makes the hook idempotent.
 */
function flowdrop_memory_post_update_hide_appended_output(): void {
  $entity = \Drupal::entityTypeManager()
    ->getStorage('flowdrop_node_type')
    ->load('conversation_buffer');
  if (!$entity instanceof FlowDropNodeTypeInterface) {
    return;
  }

  $outputs = $entity->getOutputs();
  if (array_key_exists('appended', $outputs)) {
    return;
  }

  $outputs['appended'] = [
    'exposed' => TRUE,
    'exposed_by_default' => FALSE,
  ];
  $entity->setOutputs($outputs);
  $entity->save();

  \Drupal::messenger()->addStatus(
    t('Hid the conversation_buffer "appended" output port by default, matching a fresh install.')
  );
}

/**
 * Advance the stored conversation_buffer plugin version to 1.1.0.
 *
 * The plugin gained the `appended`/`appended_any` outputs, so its attribute
 * and its shipped node type both moved 1.0.0 -> 1.1.0. An upgraded site keeps
 * whatever `plugin_version` it stored, and `FlowDropNodeTypeForm` renders a
 * mismatch warning whenever the stored value differs from the plugin's — the
 * one in-UI signal that a node type is behind the code.
 *
 * Leaving the warning to fire here would be a false alarm: the companion
 * `_hide_appended_output` hook converges this site's outputs on the shipped
 * shape in the same `drush updatedb` run (post_update functions run in name
 * order, so it lands after this one — they touch different keys and neither
 * depends on the other), leaving nothing for an author to review. The stale
 * version is carried forward only by sites that never ran this update at all,
 * which is exactly who the warning is for.
 *
 * Only the exact predecessor is advanced. A site sitting on any other value
 * has a node type this release did not ship — hand-built, or regenerated from
 * a different plugin — and its version is its own to hold. That is also what
 * makes the hook idempotent.
 */
function flowdrop_memory_post_update_bump_conversation_buffer_version(): void {
  $entity = \Drupal::entityTypeManager()
    ->getStorage('flowdrop_node_type')
    ->load('conversation_buffer');
  if (!$entity instanceof FlowDropNodeTypeInterface) {
    return;
  }

  if ($entity->getPluginVersion() !== '1.0.0') {
    return;
  }

  $entity->setPluginVersion('1.1.0');
  $entity->save();

  \Drupal::messenger()->addStatus(
    t('Advanced the conversation_buffer node type to plugin version 1.1.0.')
  );
}

/**
 * Deliver the shipped confirmation policies to existing sites.
 *
 * Every node type this module ships declares its confirmation policy in
 * `config/install` — `skip` for all five, because a memory write is a change
 * to this site's own state, not an external action an operator should be
 * asked to approve before it happens. Install config reaches fresh installs
 * only, so on an existing site those declarations are inert and the types
 * keep deriving from `HasSideEffectsInterface`, which fails closed to "ask".
 *
 * That is what made `conversation_buffer` pause twice per turn in this
 * project's own `flowdrop_chat_processor_v2` workflow from 2.3.0-alpha1: the
 * type postdates the 2.2 grandfather sweep, so nothing had ever supplied it
 * a governance answer. See ShippedConfirmationPolicy for why the sweep can
 * never reach it and why a fresh 2.1/2.2 install was affected too.
 *
 * Only undecided types are touched; an admin's choice always wins.
 */
function flowdrop_memory_post_update_stamp_shipped_confirmation_policies(): string {
  $stamped = ShippedConfirmationPolicy::stampFrom('flowdrop_memory');
  return $stamped === []
    ? 'Every flowdrop_memory node type already had a decided confirmation policy.'
    : 'Applied the shipped confirmation policy to: ' . implode(', ', $stamped) . '.';
}

/**
 * Stop persistently caching memory record entities; drop stale entries.
 *
 * `flowdrop_memory_record` is written several times per run and read back
 * between the writes, so its `cache_entity` rows were refilled and deleted on
 * every save and rarely served a read; two parallel runs doing that for
 * neighbouring ids deadlocked on the shared cache table (#3592449). The entity
 * type now declares `persistent_cache: FALSE`. That is entity-type metadata,
 * not storage schema, so the last-installed definition is refreshed here rather
 * than by `entity:updates`, and the entries the old definition left behind —
 * permanent items nothing would ever evict — are cleared with the bin, which is
 * rebuildable.
 */
function flowdrop_memory_post_update_uncache_memory_record(): void {
  $entityType = \Drupal::entityTypeManager()->getDefinition('flowdrop_memory_record');
  \Drupal::entityDefinitionUpdateManager()->updateEntityType($entityType);
  \Drupal::cache('entity')->deleteAll();
}
