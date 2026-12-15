<?php

/**
 * @file
 * Post-update functions for flowdrop_ai_provider.
 */

declare(strict_types=1);

use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Config\FileStorage;

/**
 * Import Summarize, Object Detection, and Rerank node type configs.
 */
function flowdrop_ai_provider_post_update_add_summarize_object_detection_rerank(): string {
  $config_path = \Drupal::service('extension.path.resolver')->getPath('module', 'flowdrop_ai_provider') . '/config/install';
  $source = new FileStorage($config_path);
  $config_factory = \Drupal::configFactory();

  $new_types = [
    'flowdrop_ai_provider_summarize',
    'flowdrop_ai_provider_object_detection',
    'flowdrop_ai_provider_rerank',
  ];

  $imported = [];
  foreach ($new_types as $id) {
    $config_name = "flowdrop_node_type.flowdrop_node_type.{$id}";
    $config = $config_factory->getEditable($config_name);
    if (!$config->isNew()) {
      continue;
    }
    $data = $source->read($config_name);
    if (!$data) {
      continue;
    }
    foreach ($data as $key => $value) {
      $config->set($key, $value);
    }
    $config->save();
    $imported[] = $id;
  }

  return empty($imported)
    ? 'No changes needed.'
    : 'Imported node types: ' . implode(', ', $imported) . '.';
}

/**
 * Import Text Classification, Extractive QA, and Decision node type configs.
 */
function flowdrop_ai_provider_post_update_add_text_classification_extractive_qa_decision(): string {
  $config_path = \Drupal::service('extension.path.resolver')->getPath('module', 'flowdrop_ai_provider') . '/config/install';
  $source = new FileStorage($config_path);
  $config_factory = \Drupal::configFactory();

  $new_types = [
    'flowdrop_ai_provider_text_classification',
    'flowdrop_ai_provider_extractive_question_answering',
    'flowdrop_ai_provider_decision',
  ];

  $imported = [];
  foreach ($new_types as $id) {
    $config_name = "flowdrop_node_type.flowdrop_node_type.{$id}";
    $config = $config_factory->getEditable($config_name);
    if (!$config->isNew()) {
      continue;
    }
    $data = $source->read($config_name);
    if (!$data) {
      continue;
    }
    foreach ($data as $key => $value) {
      $config->set($key, $value);
    }
    $config->save();
    $imported[] = $id;
  }

  return empty($imported)
    ? 'No changes needed.'
    : 'Imported node types: ' . implode(', ', $imported) . '.';
}

/**
 * Rename chat_model node type to flowdrop_ai_provider_chat.
 *
 * Idempotent post_update that handles all possible states:
 * - Old config (flowdrop_ai_provider_chat_model) still exists.
 * - update_10001() already renamed to "chat" (wrong short name).
 * - Config already correct (flowdrop_ai_provider_chat) but executor_plugin
 *   still references the old chat_model plugin ID.
 */
function flowdrop_ai_provider_post_update_rename_chat_model(): string {
  $config_factory = \Drupal::configFactory();
  $updated_workflows = 0;
  $node_type_renamed = FALSE;

  $target_config_name = 'flowdrop_node_type.flowdrop_node_type.flowdrop_ai_provider_chat';
  $target_executor = 'flowdrop_ai_provider:chat';

  // Sources to migrate from, in priority order.
  $old_sources = [
    'flowdrop_node_type.flowdrop_node_type.flowdrop_ai_provider_chat_model',
    'flowdrop_node_type.flowdrop_node_type.chat',
  ];

  foreach ($old_sources as $old_config_name) {
    $old_config = $config_factory->getEditable($old_config_name);
    if ($old_config->isNew()) {
      continue;
    }

    $data = $old_config->getRawData();
    $data['id'] = 'flowdrop_ai_provider_chat';
    $data['label'] = 'Chat';
    $data['executor_plugin'] = $target_executor;

    // Create new config with updated ID.
    $new_config = $config_factory->getEditable($target_config_name);
    foreach ($data as $key => $value) {
      $new_config->set($key, $value);
    }
    $new_config->save();

    // Delete old config.
    $old_config->delete();
    $node_type_renamed = TRUE;
    break;
  }

  // Fix existing target config if executor_plugin is still wrong.
  $chat_config = $config_factory->getEditable($target_config_name);
  if (!$chat_config->isNew() && $chat_config->get('executor_plugin') !== $target_executor) {
    $chat_config->set('executor_plugin', $target_executor)->save();
    $node_type_renamed = TRUE;
  }

  // Update all workflow config entities that reference old node type IDs.
  $old_executor_plugin = 'flowdrop_ai_provider:chat_model';
  $old_node_type_ids = ['flowdrop_ai_provider_chat_model', 'chat'];
  $new_node_type_id = 'flowdrop_ai_provider_chat';

  foreach ($config_factory->listAll('flowdrop_workflow.flowdrop_workflow.') as $config_name) {
    $config = $config_factory->getEditable($config_name);
    $nodes = $config->get('nodes');
    $edges = $config->get('edges');

    if (!is_array($nodes)) {
      continue;
    }

    $changed = FALSE;
    $node_id_map = [];

    foreach ($nodes as &$node) {
      // Fix executor_plugin.
      $executor = $node['data']['metadata']['executor_plugin'] ?? '';
      if ($executor === $old_executor_plugin) {
        $node['data']['metadata']['executor_plugin'] = $target_executor;
        $changed = TRUE;
      }

      // Fix metadata.id.
      $metadata_id = $node['data']['metadata']['id'] ?? '';
      if (in_array($metadata_id, $old_node_type_ids, TRUE)) {
        $node['data']['metadata']['id'] = $new_node_type_id;
        $changed = TRUE;
      }

      // Fix node id (e.g., "chat_model.1" → "flowdrop_ai_provider_chat.1").
      $node_id = $node['id'] ?? '';
      foreach ($old_node_type_ids as $old_type_id) {
        if (str_starts_with($node_id, $old_type_id . '.')) {
          $suffix = substr($node_id, strlen($old_type_id));
          $new_node_id = $new_node_type_id . $suffix;
          $node_id_map[$node_id] = $new_node_id;
          $node['id'] = $new_node_id;
          if (isset($node['data']['nodeId'])) {
            $node['data']['nodeId'] = $new_node_id;
          }
          $changed = TRUE;
          break;
        }
      }
    }
    unset($node);

    // Fix edge references (source, target, handles, edge ID).
    if (!empty($node_id_map) && is_array($edges)) {
      foreach ($edges as &$edge) {
        foreach ($node_id_map as $old_node_id => $new_node_id) {
          if (($edge['source'] ?? '') === $old_node_id) {
            $edge['source'] = $new_node_id;
            $changed = TRUE;
          }
          if (($edge['target'] ?? '') === $old_node_id) {
            $edge['target'] = $new_node_id;
            $changed = TRUE;
          }
          if (isset($edge['sourceHandle']) && str_starts_with($edge['sourceHandle'], $old_node_id . '-')) {
            $edge['sourceHandle'] = $new_node_id . substr($edge['sourceHandle'], strlen($old_node_id));
            $changed = TRUE;
          }
          if (isset($edge['targetHandle']) && str_starts_with($edge['targetHandle'], $old_node_id . '-')) {
            $edge['targetHandle'] = $new_node_id . substr($edge['targetHandle'], strlen($old_node_id));
            $changed = TRUE;
          }
          if (isset($edge['id'])) {
            $new_edge_id = str_replace($old_node_id, $new_node_id, $edge['id']);
            if ($new_edge_id !== $edge['id']) {
              $edge['id'] = $new_edge_id;
              $changed = TRUE;
            }
          }
        }
      }
      unset($edge);
    }

    if ($changed) {
      $config->set('nodes', $nodes);
      if (is_array($edges)) {
        $config->set('edges', $edges);
      }
      $config->save();
      $updated_workflows++;
    }
  }

  $messages = [];
  if ($node_type_renamed) {
    $messages[] = 'Renamed node type to flowdrop_ai_provider_chat.';
  }
  if ($updated_workflows > 0) {
    $messages[] = "Updated {$updated_workflows} workflow(s) with new chat plugin ID.";
  }

  return !empty($messages) ? implode(' ', $messages) : 'No changes needed.';
}

/**
 * Add the "usage" output to the Chat and Simple Chat nodes on existing sites.
 *
 * FlowDrop already treats an output missing from the node type as exposed, so
 * usage reaches the next node without this update. It adds the output, as
 * exposed, so the node type config matches the shipped config. Only these two
 * node types change, and only when they lack the output; the other outputs
 * and parameters of a site are left as they are.
 */
function flowdrop_ai_provider_post_update_add_usage_output(): string {
  $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_node_type');
  $updated = [];

  foreach (['flowdrop_ai_provider_chat', 'flowdrop_ai_provider_simple_chat'] as $id) {
    $node_type = $storage->load($id);
    if (!$node_type instanceof ConfigEntityInterface) {
      continue;
    }
    $outputs = $node_type->get('outputs') ?? [];
    if (!is_array($outputs) || array_key_exists('usage', $outputs)) {
      continue;
    }

    $outputs['usage'] = ['exposed' => TRUE];
    $node_type->set('outputs', $outputs)->save();
    $updated[] = $id;
  }

  return $updated
    ? 'Added the usage output to: ' . implode(', ', $updated) . '.'
    : 'No changes needed.';
}
