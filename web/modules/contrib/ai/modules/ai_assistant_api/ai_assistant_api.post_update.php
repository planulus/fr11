<?php

/**
 * @file
 * This file contains the post update function detailed below.
 */

use Drupal\ai_assistant_api\AiAssistantInterface;
use Drupal\Core\Config\Entity\ConfigEntityUpdater;

/**
 * Move settings into new fields to handle future restructure on config.
 */
function ai_assistant_api_post_update_settings(): void {
  /** @var \Drupal\ai_assistant_api\Entity\AiAssistant $assistant */
  foreach (\Drupal::entityTypeManager()->getStorage('ai_assistant')->loadMultiple() as $assistant) {

    // Consolidate existing instructions into a single text.
    $instructions = $assistant->get('system_role') . PHP_EOL . $assistant->get('assistant_message') . PHP_EOL . $assistant->get('preprompt_instructions');

    // Empty out the previous fields ready for deletion.
    $assistant->set('system_role', '');
    $assistant->set('assistant_message', '');
    $assistant->set('preprompt_instructions', '');

    // Set the new instructions.
    $assistant->set('instructions', $instructions);

    $path = \Drupal::service('module_handler')->getModule('ai_assistant_api')->getPath() . '/resources/';
    // Move the pre-action-=prompt to its new field, fill with txt file.
    $assistant->set('system_prompt', file_get_contents($path . 'system_prompt.txt'));

    // Clear out the old field.
    $assistant->set('pre_action_prompt', file_get_contents($path . 'pre_action_prompt.txt'));

    // Save the updated config.
    $assistant->save();
  }
}

/**
 * Converts allow_history to a ChatMemory plugin selection.
 */
function ai_assistant_api_post_update_convert_allow_history(&$sandbox): void {
  $config_entity_updater = \Drupal::classResolver(ConfigEntityUpdater::class);
  // AiAssistant::upgradeLegacyChatMemorySettings() converts the legacy
  // allow_history and history_context_length settings while the entity is
  // built, so all that is left to do here is save the assistants to persist
  // that conversion. Assistants that are already in the new shape are simply
  // resaved unchanged.
  $callback = fn (AiAssistantInterface $assistant): bool => TRUE;

  $config_entity_updater->update($sandbox, 'ai_assistant', $callback);
}

/**
 * Clears model and LLM configuration of default-provider assistants.
 */
function ai_assistant_api_post_update_clear_default_provider_configuration(&$sandbox): void {
  $config_entity_updater = \Drupal::classResolver(ConfigEntityUpdater::class);
  // The assistant form never stores a model or LLM configuration together
  // with the "__default__" provider: that provider is only resolved at
  // request time, so stored values could not be known to match it. Config
  // shipped by recipes did store them, and agent-backed assistants now pass
  // the stored configuration on to whichever provider is the default.
  $callback = function (AiAssistantInterface $assistant): bool {
    if ($assistant->get('llm_provider') !== '__default__') {
      return FALSE;
    }
    if (empty($assistant->get('llm_model')) && empty($assistant->get('llm_configuration'))) {
      return FALSE;
    }
    $assistant->set('llm_model', '');
    $assistant->set('llm_configuration', []);
    return TRUE;
  };

  $config_entity_updater->update($sandbox, 'ai_assistant', $callback);
}
