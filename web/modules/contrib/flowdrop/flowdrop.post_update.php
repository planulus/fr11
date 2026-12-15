<?php

/**
 * @file
 * Post-update hooks for the flowdrop module.
 */

declare(strict_types=1);

/**
 * Removes configuration keys no runtime code ever read.
 *
 * `execution.max_execution_time` and the whole `realtime` group (`enabled`,
 * `polling_interval`) were settable on the FlowDrop settings form and
 * schema-validated, but no execution or broadcasting code consulted them. The
 * keys are gone from the schema, so saved config has to shed them too or
 * strict config-schema validation fails on existing sites.
 */
function flowdrop_post_update_remove_unread_settings(): void {
  $config = \Drupal::configFactory()->getEditable('flowdrop.settings');
  $changed = FALSE;

  foreach (['execution.max_execution_time', 'realtime'] as $key) {
    if ($config->get($key) !== NULL) {
      $config->clear($key);
      $changed = TRUE;
    }
  }

  if ($changed) {
    $config->save();
  }
}

/**
 * Stamps the retention defaults into flowdrop.settings on existing sites.
 *
 * `config/install` only runs on a fresh install, so a site that installed
 * FlowDrop before this release has no `retention:` group at all. Strict
 * config-schema validation tolerates a missing key, but the settings form and
 * the retention report would both have to invent defaults per read, and the
 * key would stay absent until someone saved the form. Stamping it once here
 * keeps stored config and shipped config the same shape.
 *
 * Only absent keys are written: a site that has already chosen a mode or an
 * age keeps it, and the update is safe to run twice.
 */
function flowdrop_post_update_add_retention_settings(): void {
  $defaults = [
    'flowdrop_session' => ['mode' => 'off', 'max_age' => 2592000, 'failure_max_age' => 31536000],
    'flowdrop_pipeline' => ['mode' => 'off', 'max_age' => 2592000, 'failure_max_age' => 31536000],
    'flowdrop_job' => ['mode' => 'off', 'max_age' => 2592000, 'failure_max_age' => 31536000],
    'flowdrop_session_message' => ['mode' => 'off', 'max_age' => 2592000, 'failure_max_age' => 31536000],
    'state_checkpoint' => ['mode' => 'off', 'max_age' => 2592000],
  ];

  $config = \Drupal::configFactory()->getEditable('flowdrop.settings');
  $changed = FALSE;

  foreach ($defaults as $entityTypeId => $policy) {
    foreach ($policy as $setting => $value) {
      $key = "retention.$entityTypeId.$setting";
      if ($config->get($key) === NULL) {
        $config->set($key, $value);
        $changed = TRUE;
      }
    }
  }

  if ($changed) {
    $config->save();
  }
}

/**
 * Rewrites the retention mode `slim` to `off`.
 *
 * 2.6.0-alpha2 accepted three retention modes. `slim` — null the payload
 * columns, keep the row — was never implemented, and the plan that would have
 * implemented it dropped it: a slim is a write to a live, readable row, so it
 * needed a marker field, a `setChangedTime()` restore on every save and a UI
 * string saying *payload removed by retention*, three pieces of machinery each
 * silent when wrong, to recover a fraction of what deleting the row recovers.
 *
 * Leaving the value in the schema would be worse than never having shipped it.
 * An operator sets `slim`, config validation passes, and nothing whatsoever
 * happens: data they believe is governed by a retention policy is kept
 * forever, silently. The value is gone from `flowdrop.retention_policy` and
 * `flowdrop.retention_policy_age_only`, so a site that stored it has to shed
 * it or strict config-schema validation fails.
 *
 * `off` is the honest translation, because `off` is exactly what `slim` did.
 */
function flowdrop_post_update_drop_slim_retention_mode(): void {
  $config = \Drupal::configFactory()->getEditable('flowdrop.settings');
  $retention = $config->get('retention');

  if (!is_array($retention)) {
    return;
  }

  $changed = FALSE;

  foreach ($retention as $entityTypeId => $policy) {
    if (is_array($policy) && ($policy['mode'] ?? NULL) === 'slim') {
      $config->set("retention.$entityTypeId.mode", 'off');
      $changed = TRUE;
    }
  }

  if ($changed) {
    $config->save();
  }
}
