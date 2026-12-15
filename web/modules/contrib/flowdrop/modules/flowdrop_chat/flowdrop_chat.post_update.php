<?php

/**
 * @file
 * Post-update hooks for the flowdrop_chat module.
 */

declare(strict_types=1);

use Drupal\flowdrop_chat\Service\ChatService;

/**
 * Normalizes processing_mode to one of the two modes the code knows.
 *
 * Sites have been found storing values such as `legacy`; they behaved as
 * builtin only because the sole check was `=== 'workflow'`. The service now
 * maps every unknown value to builtin explicitly, and stored config should
 * agree with what the settings form offers.
 */
function flowdrop_chat_post_update_normalize_processing_mode(): void {
  $config = \Drupal::configFactory()->getEditable('flowdrop_chat.settings');
  $stored = $config->get('processing_mode');
  $normalized = ChatService::normalizeProcessingMode($stored);
  if ($stored !== $normalized) {
    $config->set('processing_mode', $normalized)->save();
  }
}

/**
 * Stamps the shipped default for node_type_index_threshold.
 *
 * The key was introduced after the module's initial release; config/install
 * only applies at install time, so existing sites would otherwise have no
 * value and fail strict config-schema validation on the settings form.
 */
function flowdrop_chat_post_update_default_node_type_index_threshold(): void {
  $config = \Drupal::configFactory()->getEditable('flowdrop_chat.settings');
  if ($config->get('node_type_index_threshold') === NULL) {
    $config->set('node_type_index_threshold', 30)->save();
  }
}

/**
 * Stamps the defaults of the tool-calling turn settings (#3592451).
 *
 * Sets chat_mode, max_tool_rounds 8, agent_prompt_template '' on sites
 * installed before the keys existed, so the settings form validates. New
 * installs get chat_mode 'tools'; an upgraded site keeps the behaviour it had:
 * a site whose processing_mode is 'workflow' runs its own processing workflow
 * for every message, and the tool-calling turn would bypass that workflow, so
 * such a site is stamped 'dsl' (the text mode) and may switch to 'tools' on
 * the settings form once it no longer needs the workflow.
 */
function flowdrop_chat_post_update_default_tool_turn_settings(): void {
  $config = \Drupal::configFactory()->getEditable('flowdrop_chat.settings');
  $changed = FALSE;
  $chatMode = ChatService::normalizeProcessingMode($config->get('processing_mode')) === ChatService::MODE_WORKFLOW
    ? ChatService::CHAT_MODE_DSL
    : ChatService::CHAT_MODE_TOOLS;
  foreach (['chat_mode' => $chatMode, 'max_tool_rounds' => 8, 'agent_prompt_template' => ''] as $key => $default) {
    if ($config->get($key) === NULL) {
      $config->set($key, $default);
      $changed = TRUE;
    }
  }
  if ($changed) {
    $config->save();
  }
}

/**
 * Stamps the shipped default for run_tools.
 *
 * The key was introduced with the Assistant's run tools; config/install only
 * applies at install time, so existing sites would otherwise have no value and
 * fail strict config-schema validation on the settings form. The default is
 * on, the same as a fresh install: only a run the user attaches to a message
 * is named to the model, and the tools check that user's own access. A site
 * that does not want run data sent to its model provider clears "Run tools"
 * on the chat settings form (or sets run_tools: false).
 */
function flowdrop_chat_post_update_default_run_tools(): void {
  $config = \Drupal::configFactory()->getEditable('flowdrop_chat.settings');
  if ($config->get('run_tools') === NULL) {
    $config->set('run_tools', TRUE)->save();
  }
}
