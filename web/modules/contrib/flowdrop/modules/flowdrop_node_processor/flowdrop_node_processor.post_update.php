<?php

/**
 * @file
 * Post-update hooks for the flowdrop_node_processor module.
 */

declare(strict_types=1);

use Drupal\Core\Config\FileStorage;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use Drupal\flowdrop_node_type\ShippedConfirmationPolicy;

/**
 * Install the message_assemble and conversation_normalize node types.
 *
 * Both node types ship as `config/install` YAML, which Drupal imports on module
 * INSTALL only. An existing site therefore gains the two processor plugins with
 * no node type entity to drive them: the editor catalog never offers them, and
 * a workflow anchored to either id fails R9. This creates the missing entities
 * from the shipped files, byte-for-byte, so an upgraded site converges on the
 * fresh-install shape.
 *
 * Only a genuinely absent entity is created — a site that already has one (it
 * built the node type by hand, or re-imported the shipped config) keeps it
 * untouched, which also makes the hook idempotent.
 */
function flowdrop_node_processor_post_update_install_message_node_types(): void {
  $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_node_type');
  /** @var \Drupal\Core\Extension\ModuleExtensionList $moduleList */
  $moduleList = \Drupal::service('extension.list.module');
  $source = new FileStorage($moduleList->getPath('flowdrop_node_processor') . '/config/install');

  $created = 0;
  foreach (['message_assemble', 'conversation_normalize'] as $id) {
    if ($storage->load($id) !== NULL) {
      continue;
    }
    $data = $source->read('flowdrop_node_type.flowdrop_node_type.' . $id);
    if (!is_array($data)) {
      continue;
    }
    // The shipped file carries neither key; strip them defensively so the new
    // entity mints its own uuid rather than colliding with an exported one.
    unset($data['uuid'], $data['_core']);
    $storage->create($data)->save();
    $created++;
  }

  \Drupal::messenger()->addStatus(
    t('Installed @count missing FlowDrop node type(s).', ['@count' => $created])
  );
}

/**
 * Declare the tool_invoke `tool_artifacts` output as shipped-hidden.
 *
 * The `tool_artifacts` output is new, so an upgraded site's stored config for
 * `tool_invoke` has no entry for it — and a MISSING output entry reads exposed
 * (`NodeMetadataResolver::filterOutputSchema()` defaults both `exposed` and
 * `exposed_by_default` to TRUE). A fresh install imports the shipped
 * `exposed: true` / `exposed_by_default: false` pair and hides the port. Same
 * code, two canvases: the drift update_10004/10005 exist to prevent.
 *
 * This writes the shipped pair onto an existing site so both converge on
 * hidden-by-default. Only an ABSENT entry is written: any stored entry is the
 * site's own decision (an author who exposed or hid the port through the node
 * type form) and is left alone, which is also what makes the hook idempotent —
 * the second run finds the entry it wrote.
 */
function flowdrop_node_processor_post_update_hide_tool_artifacts_output(): void {
  $entity = \Drupal::entityTypeManager()
    ->getStorage('flowdrop_node_type')
    ->load('tool_invoke');
  if (!$entity instanceof FlowDropNodeTypeInterface) {
    return;
  }

  $outputs = $entity->getOutputs();
  if (array_key_exists('tool_artifacts', $outputs)) {
    return;
  }

  $outputs['tool_artifacts'] = [
    'exposed' => TRUE,
    'exposed_by_default' => FALSE,
  ];
  $entity->setOutputs($outputs);
  $entity->save();

  \Drupal::messenger()->addStatus(
    t('Hid the tool_invoke "tool_artifacts" output port by default, matching a fresh install.')
  );
}

/**
 * Declare the tool_invoke `executed` output as shipped-hidden.
 *
 * Same drift as the `tool_artifacts` hook above: `executed` is new, a missing
 * output entry reads exposed, and the shipped config hides it — the id list is
 * diagnostic, while its companion `executed_any` is the port loop control
 * actually wires and is exposed by default (so it needs no hook: exposed is
 * already what a missing entry resolves to).
 *
 * Only an ABSENT entry is written, which leaves a site's own decision alone and
 * makes the hook idempotent.
 */
function flowdrop_node_processor_post_update_hide_executed_output(): void {
  $entity = \Drupal::entityTypeManager()
    ->getStorage('flowdrop_node_type')
    ->load('tool_invoke');
  if (!$entity instanceof FlowDropNodeTypeInterface) {
    return;
  }

  $outputs = $entity->getOutputs();
  if (array_key_exists('executed', $outputs)) {
    return;
  }

  $outputs['executed'] = [
    'exposed' => TRUE,
    'exposed_by_default' => FALSE,
  ];
  $entity->setOutputs($outputs);
  $entity->save();

  \Drupal::messenger()->addStatus(
    t('Hid the tool_invoke "executed" output port by default, matching a fresh install.')
  );
}

/**
 * Advance the stored tool_invoke plugin version to 1.1.0.
 *
 * The plugin gained the `executed`/`executed_any` outputs, so its attribute
 * and its shipped node type both moved 1.0.0 -> 1.1.0. An upgraded site keeps
 * whatever `plugin_version` it stored, and `FlowDropNodeTypeForm` renders a
 * mismatch warning whenever the stored value differs from the plugin's — the
 * one in-UI signal that a node type is behind the code.
 *
 * Leaving the warning to fire here would be a false alarm: the companion
 * `_hide_executed_output` hook converges this site's outputs on the shipped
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
function flowdrop_node_processor_post_update_bump_tool_invoke_version(): void {
  $entity = \Drupal::entityTypeManager()
    ->getStorage('flowdrop_node_type')
    ->load('tool_invoke');
  if (!$entity instanceof FlowDropNodeTypeInterface) {
    return;
  }

  if ($entity->getPluginVersion() !== '1.0.0') {
    return;
  }

  $entity->setPluginVersion('1.1.0');
  $entity->save();

  \Drupal::messenger()->addStatus(
    t('Advanced the tool_invoke node type to plugin version 1.1.0.')
  );
}

/**
 * Deliver the shipped confirmation policies to existing sites.
 *
 * The four side-effecting node types this module ships now declare their
 * policy in `config/install` rather than leaving it to be derived, and the
 * declaration splits on whether the effect leaves the site:
 * - `logger`, `messenger` and `entity_save` are `skip`. They mutate this
 *   site's own state, which Drupal's permission system already governs;
 *   asking an operator to approve each one is the imprecision of
 *   `HasSideEffectsInterface` showing through, not a governance decision
 *   anyone made.
 * - `http_request` is `ask`. It reaches a third party, which is exactly the
 *   question the gate exists to put to an operator.
 *
 * Neither value tightens anything anywhere. `ask` is what an undecided type
 * already derived to, and `skip` is what the 2.2 grandfather stamped on
 * every site that upgraded through it — the sites this pass changes are the
 * ones installed FRESH on 2.1/2.2, which the grandfather never ran on and
 * which have been gating these four ever since. They converge here on the
 * behaviour their upgraded peers have had all along.
 *
 * On a site coming from 2.0 the grandfather runs in this same `updatedb` and
 * decides all four as `skip` first, `http_request` included; this pass then
 * finds them decided and leaves them. That is deliberate — an operator who
 * has never seen the gate should not have it switched on by an update.
 *
 * Only undecided types are touched; an admin's choice always wins.
 */
function flowdrop_node_processor_post_update_stamp_shipped_confirmation_policies(): string {
  $stamped = ShippedConfirmationPolicy::stampFrom('flowdrop_node_processor');
  return $stamped === []
    ? 'Every flowdrop_node_processor node type already had a decided confirmation policy.'
    : 'Applied the shipped confirmation policy to: ' . implode(', ', $stamped) . '.';
}

/**
 * Realign the idea node type with the parameter and output names it plugs into.
 *
 * The shipped `idea` node type named two parameters and two outputs `title` and
 * `description`, but the plugin has always called them `instanceTitle` and
 * `instanceDescription` (parameters) and never emitted `title`/`description` as
 * outputs at all. Both resolvers key entity config off the PLUGIN's schema —
 * `buildParameterSchemas()` reads `$entityParameters[$paramName]` and
 * `filterOutputSchema()` iterates the plugin's output properties — so all four
 * entries named nothing and were inert. The visible cost was on the parameter
 * side: with no `instanceTitle`/`instanceDescription` entry the pair resolved
 * to `configurable: FALSE`, which dropped the plugin's idea-specific labels and
 * defaults and let `injectReservedConfigProperties()` fall back to the generic
 * Title/Description fields every node gets.
 *
 * So this hook is a rename, not a policy change: it writes the two parameter
 * entries under the names the plugin declares, carrying the values the stale
 * keys held, and drops the four keys that match nothing. Unlike the exposure
 * hooks above it removes stored entries — safe here precisely because they are
 * inert: a key no schema declares cannot encode a site's decision about a real
 * parameter or port.
 *
 * The plugin's version moved 1.0.0 -> 1.1.0 in the same release (its output
 * schema now declares the seven non-reserved keys `process()` emits, closing an
 * exposure hole — an empty properties list short-circuits output filtering, so
 * the `exposed: false` entries below governed nothing). Advancing the stored
 * value here keeps `FlowDropNodeTypeForm`'s mismatch warning for the sites it
 * is actually for: the ones that never ran this update. Only the exact
 * predecessor is advanced — any other value is a node type this release did not
 * ship, and its version is its own to hold.
 *
 * Every step is guarded on the state it changes, so the hook is idempotent.
 */
function flowdrop_node_processor_post_update_realign_idea_node_type(): string {
  $entity = \Drupal::entityTypeManager()
    ->getStorage('flowdrop_node_type')
    ->load('idea');
  if (!$entity instanceof FlowDropNodeTypeInterface) {
    return 'No idea node type on this site; nothing to realign.';
  }

  $changed = [];

  $parameters = $entity->getParameters();
  foreach (['title' => 'instanceTitle', 'description' => 'instanceDescription'] as $stale => $actual) {
    if (!array_key_exists($stale, $parameters)) {
      continue;
    }
    // The stale entry's own values move across: an author who edited the
    // default or the required flag edited THIS pair, under the only name the
    // node type form ever showed them.
    if (!array_key_exists($actual, $parameters)) {
      $parameters[$actual] = $parameters[$stale];
    }
    unset($parameters[$stale]);
    $changed[] = sprintf('parameter %s -> %s', $stale, $actual);
  }
  if ($changed !== []) {
    ksort($parameters);
    $entity->setParameters($parameters);
  }

  $outputs = $entity->getOutputs();
  $dropped = FALSE;
  foreach (['title', 'description'] as $stale) {
    if (!array_key_exists($stale, $outputs)) {
      continue;
    }
    unset($outputs[$stale]);
    $dropped = TRUE;
    $changed[] = sprintf('dropped output %s', $stale);
  }
  if ($dropped) {
    $entity->setOutputs($outputs);
  }

  if ($entity->getPluginVersion() === '1.0.0') {
    $entity->setPluginVersion('1.1.0');
    $changed[] = 'plugin version 1.0.0 -> 1.1.0';
  }

  if ($changed === []) {
    return 'The idea node type already matched its plugin.';
  }

  $entity->save();

  return 'Realigned the idea node type: ' . implode(', ', $changed) . '.';
}

/**
 * Install the message_from_text node type.
 *
 * Same shape as the `_install_message_node_types` hook above, for the node type
 * this release adds: `config/install` YAML is imported on module INSTALL only,
 * so an existing site would gain the processor plugin with no node type entity
 * to drive it — the editor catalog never offers it, and a workflow anchored to
 * the id fails R9.
 *
 * The entity is created from the shipped file byte-for-byte, and only when
 * genuinely absent: a site that built the node type by hand or re-imported the
 * shipped config keeps its own, which is also what makes the hook idempotent.
 */
function flowdrop_node_processor_post_update_install_message_from_text_node_type(): string {
  $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_node_type');
  if ($storage->load('message_from_text') !== NULL) {
    return 'The message_from_text node type is already present.';
  }

  /** @var \Drupal\Core\Extension\ModuleExtensionList $moduleList */
  $moduleList = \Drupal::service('extension.list.module');
  $source = new FileStorage($moduleList->getPath('flowdrop_node_processor') . '/config/install');
  $data = $source->read('flowdrop_node_type.flowdrop_node_type.message_from_text');
  if (!is_array($data)) {
    return 'The shipped message_from_text node type config is unreadable; nothing installed.';
  }

  // The shipped file carries neither key; strip them defensively so the new
  // entity mints its own uuid rather than colliding with an exported one.
  unset($data['uuid'], $data['_core']);
  $storage->create($data)->save();

  return 'Installed the message_from_text node type.';
}

/**
 * Install the text_replace node type.
 *
 * `text_replace` is the find-and-replace node this release adds, and its node
 * type ships as `config/install` YAML — which Drupal imports on module INSTALL
 * only. Without this hook an existing site gains the processor plugin with no
 * node type entity to drive it: the editor catalog never offers the node, and
 * a workflow anchored to the id fails R9.
 *
 * The entity is created from the shipped file byte-for-byte, and only when
 * genuinely absent: a site that built the node type by hand or re-imported the
 * shipped config keeps its own, which is also what makes the hook idempotent.
 */
function flowdrop_node_processor_post_update_install_text_replace_node_type(): string {
  $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_node_type');
  if ($storage->load('text_replace') !== NULL) {
    return 'The text_replace node type is already present.';
  }

  /** @var \Drupal\Core\Extension\ModuleExtensionList $moduleList */
  $moduleList = \Drupal::service('extension.list.module');
  $source = new FileStorage($moduleList->getPath('flowdrop_node_processor') . '/config/install');
  $data = $source->read('flowdrop_node_type.flowdrop_node_type.text_replace');
  if (!is_array($data)) {
    return 'The shipped text_replace node type config is unreadable; nothing installed.';
  }

  // The shipped file carries neither key; strip them defensively so the new
  // entity mints its own uuid rather than colliding with an exported one.
  unset($data['uuid'], $data['_core']);
  $storage->create($data)->save();

  return 'Installed the text_replace node type.';
}

/**
 * Install the caption node type.
 *
 * `caption` is the short canvas label the editor adds from its context menu
 * (@flowdrop/flowdrop 2.10). The editor offers "Add caption" only when the
 * node-type list carries a caption entry, and its node type ships as
 * `config/install` YAML — which Drupal imports on module INSTALL only. Without
 * this hook an upgraded site never shows the menu item, and a workflow holding
 * a caption fails R9.
 *
 * The entity is created from the shipped file byte-for-byte, and only when
 * genuinely absent: a site that built the node type by hand or re-imported the
 * shipped config keeps its own, which is also what makes the hook idempotent.
 */
function flowdrop_node_processor_post_update_install_caption_node_type(): string {
  $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_node_type');
  if ($storage->load('caption') !== NULL) {
    return 'The caption node type is already present.';
  }

  /** @var \Drupal\Core\Extension\ModuleExtensionList $moduleList */
  $moduleList = \Drupal::service('extension.list.module');
  $source = new FileStorage($moduleList->getPath('flowdrop_node_processor') . '/config/install');
  $data = $source->read('flowdrop_node_type.flowdrop_node_type.caption');
  if (!is_array($data)) {
    return 'The shipped caption node type config is unreadable; nothing installed.';
  }

  // The shipped file carries neither key; strip them defensively so the new
  // entity mints its own uuid rather than colliding with an exported one.
  unset($data['uuid'], $data['_core']);
  $storage->create($data)->save();

  return 'Installed the caption node type.';
}
