<?php

/**
 * @file
 * Post-update hooks for the flowdrop_node_category module.
 */

declare(strict_types=1);

/**
 * Drop the dead 'enabled' key from saved category config.
 *
 * `config_export` declared an 'enabled' entry that no property on
 * FlowDropNodeCategory ever backed, while the real enabled/disabled state is
 * ConfigEntityBase::status() — which is what CategoriesController gates the
 * served list on, and what the category form has always written. The shipped
 * configs set 'enabled' and never 'status', so the key the examples taught was
 * not the key that worked.
 *
 * Nothing read 'enabled', so stripping it changes no behaviour: 'status' is
 * already present on every saved category (core's ConfigEntityType always
 * exports it) and keeps whatever value the site set through the form.
 * Removing the key keeps existing sites' config valid against the slimmed
 * schema.
 *
 * @see https://git.drupalcode.org/project/flowdrop/-/work_items/3592395
 */
function flowdrop_node_category_post_update_remove_dead_enabled_key(): void {
  $configFactory = \Drupal::configFactory();

  $names = $configFactory->listAll('flowdrop_node_category.flowdrop_node_category.');

  foreach ($names as $name) {
    if (!is_string($name)) {
      continue;
    }
    $config = $configFactory->getEditable($name);
    if (!array_key_exists('enabled', $config->getRawData())) {
      continue;
    }
    $config->clear('enabled')->save();
  }
}
