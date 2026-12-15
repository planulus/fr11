<?php

declare(strict_types=1);

namespace Drupal\flowdrop_job\Utility;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_node_category\FlowDropNodeCategoryInterface;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;

/**
 * A job as the run-card component shows it.
 *
 * @internal
 */
final class RunCard {

  /**
   * The run-card fields that name a job's node.
   *
   * The label is the node's title in the workflow (its instanceTitle, else its
   * default name), the suffix whatever the job label adds to it (a loop's
   * "#n"), the code the node type id, and the colour the node category's, as
   * the editor's minimal skin draws it.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Collects the node type and category as dependencies.
   *
   * @return array{label: string, suffix?: string, code?: string, color?: string}
   *   The card's node fields.
   */
  public static function node(FlowDropJobInterface $job, CacheableMetadata $cacheability): array {
    $label = (string) $job->label();
    // The title given in the workflow editor, else the node's default name.
    $config = $job->getMetadataValue('config');
    $config = is_array($config) ? $config : [];
    $node_data = $job->getMetadataValue('node_data');
    $node_data = is_array($node_data) ? $node_data : [];
    $node_config = is_array($node_data['config'] ?? NULL) ? $node_data['config'] : [];
    $title = '';
    foreach ([$config['instanceTitle'] ?? NULL, $node_config['instanceTitle'] ?? NULL, $node_data['label'] ?? NULL] as $candidate) {
      if (is_string($candidate) && trim($candidate) !== '') {
        $title = trim($candidate);
        break;
      }
    }
    $node = ['label' => $label];
    $loops = $job->getMetadataValue('loops');
    if ($title === '' && is_array($loops) && $loops !== [] && preg_match('/^(.+) (#\d+)$/', $label, $match) === 1) {
      // No recorded node name: a looped job's label still ends in " #n".
      [, $node['label'], $node['suffix']] = $match;
    }
    elseif ($title !== '' && $title !== $label) {
      $node['label'] = $title;
      if (str_starts_with($label, $title . ' ')) {
        $node['suffix'] = substr($label, strlen($title) + 1);
      }
    }

    $type_id = (string) $job->get('node_type_id')->target_id;
    if ($type_id !== '') {
      $node['code'] = $type_id;
    }
    $node_type = $job->get('node_type_id')->entity;
    if ($node_type instanceof FlowDropNodeTypeInterface) {
      $cacheability->addCacheableDependency($node_type);
      $category = \Drupal::entityTypeManager()->getStorage('flowdrop_node_category')->load($node_type->getCategory());
      if ($category instanceof FlowDropNodeCategoryInterface) {
        $cacheability->addCacheableDependency($category);
        $color = $category->getColor();
        // The colour goes into a style attribute, so only a plain hex passes.
        if (preg_match('/^#[0-9a-fA-F]{3,8}$/', $color) === 1) {
          $node['color'] = $color;
        }
      }
    }
    return $node;
  }

}
