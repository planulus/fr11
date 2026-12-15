<?php

/**
 * @file
 * Post-update hooks for the flowdrop_node_type module.
 */

declare(strict_types=1);

use Drupal\Core\Config\FileStorage;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\HasSideEffectsInterface;
use Drupal\flowdrop_node_type\ConfirmationSettings;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;

/**
 * Grandfather existing node types out of the confirmation gate.
 *
 * The gate's derived default is fail-closed: a node type whose confirmation
 * policy is unset gates every instance whose executor plugin implements
 * HasSideEffectsInterface. Correct for NEW node types and fresh installs —
 * but on an updated site it would flip every existing logger / messenger /
 * entity-save / HTTP workflow from "runs unattended" to "pauses for an
 * operator", which is a breaking behavior change shipped in an update.
 *
 * So this one-time pass stamps an explicit skip policy on exactly the node
 * types whose behavior WOULD have flipped: policy undecided (neither the
 * 2.1.x tri-state nor a 2.2 policy set) AND plugin side-effecting. That is
 * the site admin's pre-update reality made explicit — an admin-layer
 * opt-out, not a baked derivation (the staleness trap the design record
 * forbids is baking the DERIVED value so later derivation changes go unseen;
 * here derivation is deliberately overridden to preserve behavior).
 * Everything else is left untouched — not even resaved:
 * - a 2.1.x tri-state or 2.2 policy is the admin's choice — untouched here
 *   (the tri-state is mapped by the migrate pass below, in either order);
 * - undecided types of side-effect-free plugins keep deriving — including
 *   to "ask" if their plugin later adopts the marker;
 * - a node type whose plugin definition or class cannot be resolved keeps
 *   deriving too, and MUST NOT be stamped skip: it cannot execute at all,
 *   so there is no behavior to preserve, and the unset policy keeps it
 *   fail-closed — erroring, never silently ungated — if the plugin's
 *   module comes back (spec RT-GATE-11).
 *
 * Sites that already ran this pass on 2.1.x recorded their reality in the
 * legacy tri-state; the migrate pass carries it over. Admins who WANT the
 * fail-closed default on existing types set the policy back to "Default
 * (derive from plugin)" — or "Ask" — in the node type form afterwards.
 *
 * @param array<string, mixed>|null $sandbox
 *   The update sandbox (unused; the pass is a single cheap sweep).
 *
 * @return string
 *   A summary of what was stamped.
 */
function flowdrop_node_type_post_update_grandfather_requires_confirmation(?array &$sandbox = NULL): string {
  $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_node_type');
  /** @var \Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager $pluginManager */
  $pluginManager = \Drupal::service('flowdrop.node_processor_plugin_manager');

  $stamped = 0;
  foreach ($storage->loadMultiple() as $nodeType) {
    if (!$nodeType instanceof FlowDropNodeTypeInterface) {
      continue;
    }
    $settings = $nodeType->getConfirmation();
    if ($nodeType->getRequiresConfirmation() === NULL
      && $settings->policy === NULL
      && $pluginManager->definitionClassImplements($nodeType->getExecutorPlugin(), HasSideEffectsInterface::class)) {
      $nodeType->setConfirmation(new ConfirmationSettings(
        policy: ConfirmationSettings::POLICY_SKIP,
        authorControls: $settings->authorControls,
        dynamicControls: $settings->dynamicControls,
      ));
      $nodeType->save();
      $stamped++;
    }
  }
  return "Grandfathered $stamped node type(s) out of the confirmation gate with an explicit skip policy.";
}

/**
 * Migrate the 2.1.x requires_confirmation tri-state to the governance map.
 *
 * Requiring confirmation is a governance decision, so 2.2 replaces the bare
 * tri-state with the `confirmation` mapping (policy + per-mode allowed
 * controls). This pass carries every stored legacy value over, preserving
 * its meaning exactly:
 * - TRUE ("Always") becomes policy `ask` with the author `waive` control
 *   withheld — the 2.1.x lock, now expressed as governance;
 * - FALSE ("Never") becomes policy `skip` with the default controls —
 *   instances kept the full choice on 2.1.x;
 * - unset stays unset (the policy keeps deriving from the plugin).
 *
 * Order-independent with the grandfather pass above: this one only touches
 * node types with a stored legacy value, that one only touches node types
 * without. The legacy key itself is shed by the save — it is no longer
 * exported — and instance-level `requiresConfirmation` values in workflows
 * keep working unchanged under the migrated controls.
 *
 * This pass migrates config already stored on the site, without waiting for
 * a save. Config that arrives AFTER it ran — a 2.1-era export imported onto
 * a 2.2 site (new environment builds, site copies) — is folded forward by
 * FlowDropNodeType::preSave() with the same translation
 * (ConfirmationSettings::fromLegacyTriState()), so no import path can leave
 * a hydrated-but-inert legacy value behind.
 *
 * @param array<string, mixed>|null $sandbox
 *   The update sandbox (unused; the pass is a single cheap sweep).
 *
 * @return string
 *   A summary of what was migrated.
 */
function flowdrop_node_type_post_update_migrate_confirmation_governance(?array &$sandbox = NULL): string {
  $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_node_type');

  $migrated = 0;
  foreach ($storage->loadMultiple() as $nodeType) {
    if (!$nodeType instanceof FlowDropNodeTypeInterface) {
      continue;
    }
    $legacy = $nodeType->getRequiresConfirmation();
    if ($legacy !== NULL) {
      $nodeType->setConfirmation(ConfirmationSettings::fromLegacyTriState($legacy));
      $nodeType->setRequiresConfirmation(NULL);
      $nodeType->save();
      $migrated++;
    }
  }
  return "Migrated the legacy requires_confirmation tri-state to the confirmation governance map on $migrated node type(s).";
}

/**
 * Install every shipped node type config missing on an upgraded site.
 *
 * A shipped node type ships as `config/install` YAML, which Drupal imports on
 * module INSTALL only — a module updated in place (not freshly installed)
 * never gains a node type its newer version added. The per-node-type hooks
 * above and in `flowdrop_node_processor.post_update.php`
 * (`_install_text_replace_node_type()` and friends) are the same fix written
 * once per node type; this generalises it into a single sweep so a future
 * shipped node type reaches upgraded sites without a bespoke hook of its own
 * (fddo-webmcp-agent-authoring F8: `html_to_markdown` existed in source but
 * not on an upgraded site).
 *
 * For every currently INSTALLED module, this reads that module's own
 * `config/install/flowdrop_node_type.flowdrop_node_type.*` files and creates
 * whichever entity ids are not already loadable from storage — a site that
 * built or re-imported its own node type of the same id keeps it untouched,
 * which is also what makes this idempotent. Unreadable files are skipped,
 * not fatal.
 *
 * @param array<string, mixed>|null $sandbox
 *   The update sandbox (unused; the pass is a single cheap sweep).
 *
 * @return string
 *   A summary of what was installed.
 */
function flowdrop_node_type_post_update_install_missing_shipped_node_types(?array &$sandbox = NULL): string {
  $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_node_type');
  $moduleHandler = \Drupal::moduleHandler();

  $prefix = 'flowdrop_node_type.flowdrop_node_type.';
  $installed = [];

  foreach ($moduleHandler->getModuleList() as $name => $extension) {
    $installDir = $extension->getPath() . '/config/install';
    if (!is_dir($installDir)) {
      continue;
    }

    $source = new FileStorage($installDir);
    foreach ($source->listAll($prefix) as $configName) {
      if (!is_string($configName)) {
        continue;
      }
      $id = substr($configName, strlen($prefix));
      if ($id === '' || $storage->load($id) !== NULL) {
        continue;
      }

      $data = $source->read($configName);
      if (!is_array($data)) {
        continue;
      }

      // The shipped file carries neither key; strip them defensively so the
      // new entity mints its own uuid rather than colliding with an exported
      // one.
      unset($data['uuid'], $data['_core']);
      $storage->create($data)->save();
      $installed[] = $id;
    }
  }

  if ($installed === []) {
    return 'Every shipped node type is already present.';
  }

  sort($installed);
  return 'Installed the shipped node type(s): ' . implode(', ', $installed) . '.';
}

/**
 * Add the caption visual type to the visual type settings.
 *
 * `caption` is the visual type of the caption node type that
 * flowdrop_node_processor ships in this release. The settings list feeds the
 * node type form's appearance options, and `config/install` reaches existing
 * sites only on module install, so without this an upgraded site's form would
 * not offer the caption node type's own visual type. A site that already has a
 * `caption` entry keeps it.
 *
 * @param array<string, mixed>|null $sandbox
 *   The update sandbox (unused).
 *
 * @return string
 *   What changed.
 */
function flowdrop_node_type_post_update_add_caption_visual_type(?array &$sandbox = NULL): string {
  $config = \Drupal::configFactory()->getEditable('flowdrop_node_type.settings');
  $visualTypes = $config->get('visual_types');
  if (!is_array($visualTypes)) {
    $visualTypes = [];
  }
  if (array_key_exists('caption', $visualTypes)) {
    return 'The caption visual type is already present.';
  }

  $visualTypes['caption'] = [
    'label' => 'Caption',
    'description' => 'Short high-contrast text that names or marks nearby nodes',
  ];
  $config->set('visual_types', $visualTypes)->save();

  return 'Added the caption visual type.';
}
