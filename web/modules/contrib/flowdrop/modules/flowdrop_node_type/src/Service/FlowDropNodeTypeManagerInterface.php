<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type\Service;

/**
 * Interface for the FlowDrop node type manager service.
 *
 * Serves the enabled node-type catalogue and the option lists the node-type
 * admin form needs. Node metadata itself comes from
 * {@see \Drupal\flowdrop_node_type\Service\NodeMetadataResolver}, the single
 * source of truth for ports, config schema and defaults; this service only
 * enumerates node types and passes that metadata through.
 *
 * @internal
 */
interface FlowDropNodeTypeManagerInterface {

  /**
   * Get all enabled node types as metadata arrays.
   *
   * Each entry is a
   * {@see \Drupal\flowdrop\DTO\NodeMetadata\NodeMetadata::toArray()} payload —
   * the same shape the editor's node catalog API serves.
   *
   * @return array<int, array<string, mixed>>
   *   Array of node type metadata arrays.
   */
  public function getAllNodeTypes(): array;

  /**
   * Get the visual types available for node rendering.
   *
   * @return array<string, string>
   *   Visual type options keyed by machine name with human-readable labels.
   */
  public function getAvailableVisualTypes(): array;

  /**
   * Get available node categories.
   *
   * @return array<string, string>
   *   Categories keyed by machine name with human-readable labels.
   */
  public function getAvailableCategories(): array;

}
