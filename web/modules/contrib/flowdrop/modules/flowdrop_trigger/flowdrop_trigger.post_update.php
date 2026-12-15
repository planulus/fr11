<?php

/**
 * @file
 * Post-update hooks for the flowdrop_trigger module.
 */

declare(strict_types=1);

use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\Constants\WhenMissing;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\TriggerNodeProcessorInterface;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;

/**
 * Removes trigger configuration keys no runtime code ever read.
 *
 * The category settings objects carried seven toggles that the event
 * subscribers never consulted, and every trigger's orchestrator settings
 * carried `enable_realtime_updates` / `log_level`, which travelled as far as
 * the orchestration request options and stopped there. All of them are gone
 * from the schema, so saved config has to shed them too or strict
 * config-schema validation fails on existing sites.
 */
function flowdrop_trigger_post_update_remove_unread_settings(): void {
  $configFactory = \Drupal::configFactory();

  $settingsKeys = [
    'flowdrop_trigger.settings.entity' => ['log_entity_changes'],
    'flowdrop_trigger.settings.form' => [
      'include_form_values',
      'include_form_state',
    ],
    'flowdrop_trigger.settings.user' => [
      'track_login_history',
      'include_ip_address',
    ],
    'flowdrop_trigger.settings.cron' => [
      'log_cron_triggers',
      'min_interval',
    ],
  ];

  foreach ($settingsKeys as $name => $keys) {
    $config = $configFactory->getEditable($name);
    $changed = FALSE;
    foreach ($keys as $key) {
      if ($config->get($key) !== NULL) {
        $config->clear($key);
        $changed = TRUE;
      }
    }
    if ($changed) {
      $config->save();
    }
  }

  // The two orchestrator options live inside every trigger configuration
  // entity, so they need clearing per entity.
  foreach ($configFactory->listAll('flowdrop_trigger.trigger_config.') as $name) {
    if (!is_string($name)) {
      continue;
    }
    $config = $configFactory->getEditable($name);
    $changed = FALSE;
    foreach (['enable_realtime_updates', 'log_level'] as $key) {
      if ($config->get('orchestrator_settings.' . $key) !== NULL) {
        $config->clear('orchestrator_settings.' . $key);
        $changed = TRUE;
      }
    }
    if ($changed) {
      $config->save();
    }
  }
}

/**
 * Gives every trigger node type its reserved `event` input (SCH-47).
 *
 * A firing now delivers its event on the trigger node's `event` input, and a
 * trigger that did not fire skips itself because that required input has
 * nothing on it (CFG-21). The input's gate flags live on the node type, so
 * every node type backed by a trigger processor gets them; one that already
 * declares `event` is left alone.
 */
function flowdrop_trigger_post_update_trigger_event_input(): string {
  $manager = \Drupal::service('flowdrop.node_processor_plugin_manager');
  $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_node_type');
  $updated = [];
  foreach ($storage->loadMultiple() as $nodeType) {
    if (!$nodeType instanceof FlowDropNodeTypeInterface) {
      continue;
    }
    $definition = $manager->getDefinition($nodeType->getExecutorPlugin(), FALSE);
    $class = is_array($definition) ? ($definition['class'] ?? NULL) : NULL;
    if (!is_string($class) || !is_subclass_of($class, TriggerNodeProcessorInterface::class)) {
      continue;
    }
    $parameters = $nodeType->getParameters();
    if (isset($parameters[ReservedName::PORT_EVENT])) {
      continue;
    }
    $parameters = [
      ReservedName::PORT_EVENT => [
        'configurable' => FALSE,
        'connectable' => TRUE,
        'exposed_by_default' => TRUE,
        'required' => TRUE,
        WhenMissing::KEY => WhenMissing::SKIP,
      ],
    ] + $parameters;
    $nodeType->setParameters($parameters)->save();
    $updated[] = (string) $nodeType->id();
  }
  return $updated === []
    ? (string) t('No trigger node type needed the event input.')
    : (string) t('Added the event input to trigger node types: @ids.', ['@ids' => implode(', ', $updated)]);
}

/**
 * Declares the trigger's payload ports on existing trigger node types.
 *
 * The trigger now also delivers the payload's own fields (entity, original,
 * ref, changed_fields, is_new, actor) on ports of their own. Exposure is
 * read from the node type only, so a port it does not declare would deliver
 * by default; each one is declared hidden, as the shipped config does, and
 * an author reveals the ones a workflow needs.
 */
function flowdrop_trigger_post_update_trigger_payload_ports(): string {
  $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_node_type');
  $updated = [];
  foreach ($storage->loadMultiple() as $nodeType) {
    if (!$nodeType instanceof FlowDropNodeTypeInterface || $nodeType->getExecutorPlugin() !== 'flowdrop_trigger:trigger') {
      continue;
    }
    $outputs = $nodeType->getOutputs();
    $changed = FALSE;
    foreach (['actor', 'changed_fields', 'entity', 'is_new', 'original', 'ref'] as $port) {
      if (!isset($outputs[$port])) {
        $outputs[$port] = ['exposed' => TRUE, 'exposed_by_default' => FALSE];
        $changed = TRUE;
      }
    }
    if ($changed) {
      ksort($outputs);
      $nodeType->setOutputs($outputs)->save();
      $updated[] = (string) $nodeType->id();
    }
  }
  return $updated === []
    ? (string) t('No trigger node type needed the payload ports.')
    : (string) t('Declared the payload ports on: @ids.', ['@ids' => implode(', ', $updated)]);
}
