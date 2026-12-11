<?php

/**
 * @file
 * Contains post_update hooks for ai_agents.
 */

use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Config\Entity\ConfigEntityStorageInterface;

/**
 * Re-run update hook 10307 as it was skipped when updating from 1.1.x to 1.2.x.
 */
function ai_agents_post_update_10001() {
  $entity_type_manager = \Drupal::entityTypeManager();
  $storage = $entity_type_manager->getStorage('ai_agent');

  // Load all agents.
  $agents = $storage->loadMultiple();

  foreach ($agents as $agent) {
    $tool_usage_limits = $agent->get('tool_usage_limits') ?? [];
    $changed = FALSE;
    foreach ($tool_usage_limits as $tool_id => $properties) {
      // Clean up property restrictions.
      if (!is_array($properties) || empty($properties)) {
        continue;
      }
      foreach ($properties as $property_name => $values) {
        // Check if values exists.
        if (!empty($values['values']) && is_array($values['values'])) {
          foreach ($values['values'] as $key => $value) {
            // If the value ends with a \r, remove it.
            if (substr($value, -1) === "\r") {
              $tool_usage_limits[$tool_id][$property_name]['values'][$key] = rtrim($value, "\r");
              $changed = TRUE;
            }
            // Remove empty values.
            elseif ($value === '') {
              unset($tool_usage_limits[$tool_id][$property_name]['values'][$key]);
              $changed = TRUE;
            }
          }
        }
      }
    }
    // Set the cleaned tool usage limits back to the agent.
    if ($changed) {
      $agent->set('tool_usage_limits', $tool_usage_limits);
      $agent->save();
    }
  }
}

/**
 * Update to set the value for the new hostname_filter_disabled property.
 */
function ai_agents_post_update_10002() {
  $entity_type_manager = \Drupal::entityTypeManager();
  $storage = $entity_type_manager->getStorage('ai_agent');

  // Load all agents.
  $agents = $storage->loadMultiple();

  foreach ($agents as $agent) {
    // Set the default value for hostname_filter_disabled to FALSE if not set.
    if ($agent->get('hostname_filter_disabled') === NULL) {
      $agent->set('hostname_filter_disabled', FALSE);
      $agent->save();
    }
  }
}

/**
 * Set max_loops_message to an empty string on existing agents where it is NULL.
 *
 * @see https://git.drupalcode.org/project/ai_agents/-/work_items/3547457
 */
function ai_agents_post_update_10003() {
  $storage = \Drupal::entityTypeManager()->getStorage('ai_agent');
  foreach ($storage->loadMultiple() as $agent) {
    if ($agent->get('max_loops_message') === NULL) {
      $agent->set('max_loops_message', '');
      $agent->save();
    }
  }
}

/**
 * Add the module dependencies of all tools to agents and agent overrides.
 *
 * Agents now also depend on the modules of their default information tools
 * and of the tools that have tool settings, and agent overrides on the
 * modules of the tools that they add or that have tool settings.
 * Uninstalling one of these modules then removes the tools and keeps the
 * agent or override.
 *
 * @see https://git.drupalcode.org/project/ai_agents/-/work_items/3586090
 */
function ai_agents_post_update_tool_dependencies() {
  $entity_type_manager = \Drupal::entityTypeManager();
  foreach (['ai_agent', 'ai_agent_override'] as $entity_type_id) {
    if (!$entity_type_manager->hasDefinition($entity_type_id)) {
      continue;
    }
    $storage = $entity_type_manager->getStorage($entity_type_id);
    assert($storage instanceof ConfigEntityStorageInterface);
    // Load without config overrides, so that the save does not write them
    // into the active configuration.
    foreach ($storage->loadMultipleOverrideFree() as $entity) {
      assert($entity instanceof ConfigEntityInterface);
      $dependencies = $entity->getDependencies();
      if ($entity->calculateDependencies()->getDependencies() == $dependencies) {
        continue;
      }
      try {
        $entity->save();
      }
      catch (\Exception $e) {
        // For example an override whose parent agent is missing.
        \Drupal::logger('ai_agents')->warning('Could not update the dependencies of @type @id: @message', [
          '@type' => $entity_type_id,
          '@id' => $entity->id(),
          '@message' => $e->getMessage(),
        ]);
      }
    }
  }
}
