<?php

/**
 * @file
 * Post-update hooks for the flowdrop_workflow_executor module.
 */

declare(strict_types=1);

/**
 * Stamps the shipped default for sub_workflow_share_session (#3592465).
 *
 * The settings object is new; config/install only applies at install time.
 * The stamped value is TRUE because that is what a site already does: a Run
 * Workflow node running in job mode inside a session runs its sub-workflow
 * in that same session, so the child's rows appear in the parent's chat. A
 * value an administrator already set is kept.
 */
function flowdrop_workflow_executor_post_update_sub_workflow_share_session(): void {
  $config = \Drupal::configFactory()->getEditable('flowdrop_workflow_executor.settings');
  if (!is_bool($config->get('sub_workflow_share_session'))) {
    $config->set('sub_workflow_share_session', TRUE)->save();
  }
}
