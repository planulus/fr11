<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type;

use Drupal\Core\Config\FileStorage;
use Drupal\Core\Config\InstallStorage;

/**
 * Carries a module's shipped confirmation policies onto existing sites.
 *
 * A node type's `confirmation` mapping is governance, and the module that
 * ships the node type is the first party to that decision: its
 * `config/install` file declares the policy every FRESH install gets. But
 * install config reaches fresh installs only, so on every existing site the
 * declaration is inert — the node type sits with an undecided policy and
 * keeps deriving from `HasSideEffectsInterface` at gate time.
 *
 * That divergence is how `conversation_buffer` shipped in 2.3.0-alpha1
 * gating every append in the module's own reference chat workflow: the
 * derived default is the fail-closed one, and the only pass that had ever
 * supplied a governance answer —
 * flowdrop_node_type_post_update_grandfather_requires_confirmation() — is a
 * one-shot sweep from 2.2 over the node types that existed when it ran. It
 * can never reach a type introduced afterwards, and on a site installed
 * fresh it never ran at all: core registers every post_update of a newly
 * installed extension as already invoked
 * (\Drupal\Core\Update\UpdateRegistry::registerInvokedUpdates(), called from
 * its own onConfigSave() install path), so a fresh 2.1/2.2 install has been
 * gating `logger`, `messenger`,
 * `entity_save` and `http_request` while every UPGRADED site of the same
 * version has them stamped `skip`.
 *
 * So this reads the module's own install file rather than a hardcoded list:
 * a release that adds a side-effecting node type declares its policy in
 * `config/install` and re-issues the owning module's post_update, and the
 * new type is carried to existing sites by the same code path that carried
 * the last one. Nothing here decides a policy — it only delivers the one the
 * module already shipped.
 *
 * Governance is never overwritten. A type is stamped only when it has NO
 * policy and NO legacy 2.1.x tri-state — the grandfather's predicate, minus
 * its side-effect probe, which is unnecessary here: the value applied is the
 * module's own declaration, not a derivation. A type an admin has decided,
 * a type this module does not ship, and a type whose shipped file declares
 * no policy are all left exactly as found.
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
final class ShippedConfirmationPolicy {

  /**
   * The config prefix of the node type entity type.
   */
  private const PREFIX = 'flowdrop_node_type.flowdrop_node_type.';

  /**
   * Stamps a module's shipped policies onto its undecided node types.
   *
   * Idempotent: a second run finds every target decided and stamps nothing.
   *
   * @param string $module
   *   The machine name of the module whose `config/install` declarations are
   *   to be delivered.
   *
   * @return list<string>
   *   The ids of the node types stamped, for the caller's update summary.
   */
  public static function stampFrom(string $module): array {
    $path = \Drupal::service('extension.list.module')->getPath($module);
    $source = new FileStorage($path . '/' . InstallStorage::CONFIG_INSTALL_DIRECTORY);
    $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_node_type');

    $stamped = [];
    foreach ($source->listAll(self::PREFIX) as $name) {
      if (!is_string($name)) {
        continue;
      }
      $shipped = $source->read($name);
      $confirmation = is_array($shipped) ? ($shipped['confirmation'] ?? NULL) : NULL;
      $policy = is_array($confirmation) ? ($confirmation['policy'] ?? NULL) : NULL;
      if ($policy !== ConfirmationSettings::POLICY_ASK && $policy !== ConfirmationSettings::POLICY_SKIP) {
        continue;
      }

      $id = substr($name, strlen(self::PREFIX));
      $nodeType = $storage->load($id);
      if (!$nodeType instanceof FlowDropNodeTypeInterface) {
        continue;
      }

      // Governance already spoke — by admin choice, by the grandfather, or
      // by a legacy tri-state the migrate pass will translate. Leave it.
      $settings = $nodeType->getConfirmation();
      if ($settings->policy !== NULL || $nodeType->getRequiresConfirmation() !== NULL) {
        continue;
      }

      // Only the policy is delivered. The control lists are the admin's
      // surface, and a site that has narrowed them keeps its narrowing.
      $nodeType->setConfirmation(new ConfirmationSettings(
        policy: $policy,
        authorControls: $settings->authorControls,
        dynamicControls: $settings->dynamicControls,
      ));
      $nodeType->save();
      $stamped[] = $id;
    }

    sort($stamped);
    return $stamped;
  }

}
