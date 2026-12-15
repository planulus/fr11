<?php

/**
 * @file
 * Post-update hooks for the flowdrop_workflow module.
 */

declare(strict_types=1);

use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\DTO\JsApi\Edge as TransportEdge;
use Drupal\flowdrop\Utility\EdgePortClassifier;
use Drupal\flowdrop\Utility\NodeAnchor;
use Drupal\flowdrop\Utility\PortExposure;
use Drupal\flowdrop_workflow\Entity\FlowDropWorkflow;
use Drupal\flowdrop_workflow\FlowDropWorkflowInterface;

/**
 * Materialise schema-related defaults on existing workflow entities.
 *
 * Adds five new config properties — input_ports, output_ports,
 * parameter_schema, output_schema, schema_version — with their declared
 * defaults so existing config doesn't trip "config schema mismatch" warnings
 * or produce misleading config:export diffs.
 *
 * Each entity is saved with setSyncing(TRUE) so preSave() skips the new
 * snapshot rebuild path — no plugin lookups, no version bumps during the
 * upgrade itself.
 *
 * @param array<string, mixed>|null $sandbox
 *   The batch sandbox.
 *
 * @param-out array<string, mixed> $sandbox
 */
function flowdrop_workflow_post_update_add_schema_fields(?array &$sandbox = NULL): void {
  $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_workflow');

  if (!isset($sandbox['ids'])) {
    $sandbox['ids'] = $storage->getQuery()->accessCheck(FALSE)->execute();
    $sandbox['total'] = count($sandbox['ids']);
    $sandbox['progress'] = 0;
  }

  $ids = is_array($sandbox['ids']) ? $sandbox['ids'] : [];
  $progress = is_int($sandbox['progress'] ?? NULL) ? $sandbox['progress'] : 0;
  $total = is_int($sandbox['total'] ?? NULL) ? $sandbox['total'] : 0;

  $batch = array_splice($ids, 0, 25);
  $sandbox['ids'] = $ids;
  foreach ($batch as $id) {
    $entity = is_int($id) || is_string($id) ? $storage->load($id) : NULL;
    if (!$entity instanceof FlowDropWorkflow) {
      continue;
    }
    $entity->setInputPorts(NULL);
    $entity->setOutputPorts(NULL);
    $entity->setSyncing(TRUE);
    $entity->save();
    $progress++;
  }
  $sandbox['progress'] = $progress;

  $sandbox['#finished'] = $total === 0
    ? 1
    : ($progress / $total);
}

/**
 * Drop editor bookkeeping from stored edges and workflow metadata.
 *
 * Removes the transient `selected` flag from every edge, the top-level
 * `nodeId` duplicate from every node, and six editor-written metadata keys
 * (format, schemaVersion, versionId, updateNumber, created, changed). None
 * are read by Drupal, and none were ever declared in
 * flowdrop_workflow.schema.yml — so any test installing a workflow that
 * carried them tripped Drupal's strict config-schema check.
 *
 * Like the node-identity migration above, this saves WITHOUT setSyncing(TRUE)
 * on purpose: FlowDropWorkflow::preSave() → slimEdgesForStorage() /
 * slimMetadataForStorage() perform the drop. A plain resave is the whole
 * migration. Idempotent. Batched 25 per pass.
 *
 * @param array<string, mixed>|null $sandbox
 *   The batch sandbox.
 *
 * @param-out array<string, mixed> $sandbox
 */
function flowdrop_workflow_post_update_slim_edge_and_metadata(?array &$sandbox = NULL): void {
  $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_workflow');

  if (!isset($sandbox['ids'])) {
    $sandbox['ids'] = $storage->getQuery()->accessCheck(FALSE)->execute();
    $sandbox['total'] = count($sandbox['ids']);
    $sandbox['progress'] = 0;
  }

  $ids = is_array($sandbox['ids']) ? $sandbox['ids'] : [];
  $progress = is_int($sandbox['progress'] ?? NULL) ? $sandbox['progress'] : 0;
  $total = is_int($sandbox['total'] ?? NULL) ? $sandbox['total'] : 0;

  $batch = array_splice($ids, 0, 25);
  $sandbox['ids'] = $ids;
  foreach ($batch as $id) {
    $entity = is_int($id) || is_string($id) ? $storage->load($id) : NULL;
    if (!$entity instanceof FlowDropWorkflow) {
      continue;
    }
    // No setSyncing(): let preSave slim the stored edges and metadata.
    $entity->save();
    $progress++;
  }
  $sandbox['progress'] = $progress;

  $sandbox['#finished'] = $total === 0
    ? 1
    : ($progress / $total);
}

/**
 * Migrate stored nodes to the slim node-identity format.
 *
 * Two storage-format changes land together:
 *  - data.nodeId is removed (it only ever duplicated the top-level node id).
 *  - the node-type anchor data.metadata.id is renamed to
 *    data.metadata.node_type_id (matching the engine's node_type_id vocabulary
 *    and disambiguating it from the top-level node id).
 *
 * Unlike the schema-fields backfill above, this hook saves each workflow
 * WITHOUT setSyncing(TRUE) on purpose: FlowDropWorkflow::preSave() →
 * slimNodesForStorage() performs the rename-and-drop, reading the legacy
 * `metadata.id` and writing `metadata.node_type_id`. A plain resave is all the
 * migration needs. Idempotent — an already-slim workflow resaves unchanged.
 * Batched 25 per pass.
 *
 * @param array<string, mixed>|null $sandbox
 *   The batch sandbox.
 *
 * @param-out array<string, mixed> $sandbox
 */
function flowdrop_workflow_post_update_slim_node_identity(?array &$sandbox = NULL): void {
  $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_workflow');

  if (!isset($sandbox['ids'])) {
    $sandbox['ids'] = $storage->getQuery()->accessCheck(FALSE)->execute();
    $sandbox['total'] = count($sandbox['ids']);
    $sandbox['progress'] = 0;
  }

  $ids = is_array($sandbox['ids']) ? $sandbox['ids'] : [];
  $progress = is_int($sandbox['progress'] ?? NULL) ? $sandbox['progress'] : 0;
  $total = is_int($sandbox['total'] ?? NULL) ? $sandbox['total'] : 0;

  $batch = array_splice($ids, 0, 25);
  $sandbox['ids'] = $ids;
  foreach ($batch as $id) {
    $entity = is_int($id) || is_string($id) ? $storage->load($id) : NULL;
    if (!$entity instanceof FlowDropWorkflow) {
      continue;
    }
    // No setSyncing(): let preSave slim and rename the stored nodes.
    $entity->save();
    $progress++;
  }
  $sandbox['progress'] = $progress;

  $sandbox['#finished'] = $total === 0
    ? 1
    : ($progress / $total);
}

/**
 * Expose the loopback input on nodes whose stored loopback edges need it.
 *
 * The reserved `loop_back` input is now injected on every re-enterable node
 * type instead of being hand-declared by three of them (ForEach, Reason,
 * MemoryRead). The loop machinery was already node-agnostic, so the edges kept
 * running — but the port moved from metadata-UNDECLARED (out of R7's scope by
 * R7.d) to declared-and-hidden, and R7.a rejects an edge into a hidden input.
 * A stored workflow that wires a loopback edge into any other node type would
 * therefore stop validating: refused at the next save and, worse, refused at
 * launch by the defense-in-depth re-validation, so a workflow nobody touched
 * would stop running.
 *
 * The fix is R7.c's own escape hatch: an instance-level `data.config.ports`
 * override legalizes the edge. This walks every stored workflow, finds each
 * edge landing on a `{nodeId}-input-loop_back` handle, and marks that node's
 * `loop_back` input exposed — which is also the honest reading of the canvas,
 * since a wired port is a visible port.
 *
 * Deliberately narrow, and decided from live metadata rather than a hardcoded
 * type list:
 * - a node type that declares its own `loop_back` (the three above) already
 *   resolves to exposed, so it is skipped;
 * - a node type that gets no injection at all (Start, Terminal and
 *   NonExecutable processors) has no metadata entry for the port, leaving the
 *   edge in R7.d's undeclared-and-out-of-scope arm — also skipped;
 * - a node whose override already exposes the port is left alone, so an
 *   author's explicit choice survives and re-running the hook is a no-op.
 *
 * An override that explicitly HIDES a wired loopback port is overwritten, not
 * preserved: it cannot predate this change (before the injection there was no
 * such port to toggle in the first place), and honouring it would leave the
 * stored workflow permanently un-launchable — the exact failure this repairs.
 *
 * Uses the same resolution chain as the validator itself
 * (`NodeMetadataResolver` → `PortExposure`), so the two can never disagree
 * about which edges this needed to repair.
 *
 * Batched 25 per pass, like the other post_update walks in this file:
 * workflow entities are large, and an unbatched walk over hundreds of them can
 * exhaust memory or max_execution_time mid-updatedb. The exposed-already skip
 * makes every workflow safe to re-process, so a run interrupted between
 * passes resumes (or restarts) without harm.
 *
 * @param array<string, mixed>|null $sandbox
 *   The batch sandbox.
 *
 * @param-out array<string, mixed> $sandbox
 */
function flowdrop_workflow_post_update_legalize_loopback_edges(?array &$sandbox = NULL): void {
  $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_workflow');
  /** @var \Drupal\flowdrop_node_type\Service\NodeMetadataResolver $resolver */
  $resolver = \Drupal::service('flowdrop_node_type.metadata_resolver');

  if (!isset($sandbox['ids'])) {
    $sandbox['ids'] = $storage->getQuery()->accessCheck(FALSE)->execute();
    $sandbox['total'] = count($sandbox['ids']);
    $sandbox['progress'] = 0;
    $sandbox['updated'] = 0;
  }

  $ids = is_array($sandbox['ids']) ? $sandbox['ids'] : [];
  $progress = is_int($sandbox['progress'] ?? NULL) ? $sandbox['progress'] : 0;
  $total = is_int($sandbox['total'] ?? NULL) ? $sandbox['total'] : 0;
  $updated = is_int($sandbox['updated'] ?? NULL) ? $sandbox['updated'] : 0;

  // Node type id => the loopback input's metadata default exposure, or NULL
  // when the type declares no loopback port (or cannot be resolved at all).
  // Memoized per pass only; recomputing across passes is cheap and safe.
  $defaults = [];

  $batch = array_splice($ids, 0, 25);
  $sandbox['ids'] = $ids;
  foreach ($batch as $id) {
    $progress++;
    $workflow = is_int($id) || is_string($id) ? $storage->load($id) : NULL;
    if (!$workflow instanceof FlowDropWorkflowInterface) {
      continue;
    }

    $nodes = $workflow->getNodes();
    $indexById = [];
    foreach ($nodes as $index => $node) {
      $nodeId = $node['id'] ?? NULL;
      if (is_string($nodeId) && $nodeId !== '') {
        $indexById[$nodeId] = $index;
      }
    }

    $changed = FALSE;
    foreach ($workflow->getEdges() as $edge) {
      $transportEdge = TransportEdge::fromArray($edge);
      if (!EdgePortClassifier::isLoopbackTarget($transportEdge->getTargetHandle())) {
        continue;
      }
      $index = $indexById[$transportEdge->getTarget()] ?? NULL;
      if ($index === NULL) {
        // A dangling edge; R8 owns it and there is no node to repair.
        continue;
      }

      $node = $nodes[$index];
      $nodeTypeId = NodeAnchor::read($node);
      if ($nodeTypeId === '') {
        continue;
      }

      if (!array_key_exists($nodeTypeId, $defaults)) {
        $defaults[$nodeTypeId] = NULL;
        $metadata = $resolver->buildForNodeTypeId($nodeTypeId);
        if ($metadata !== NULL) {
          foreach ($metadata->inputs as $port) {
            if ($port->id === ReservedName::PORT_LOOPBACK) {
              $defaults[$nodeTypeId] = $port->exposedByDefault;
              break;
            }
          }
        }
      }
      $exposedByDefault = $defaults[$nodeTypeId];
      if ($exposedByDefault === NULL) {
        continue;
      }

      $instancePorts = PortExposure::instancePorts($node);
      if (PortExposure::isExposed($instancePorts, ReservedName::PORT_INPUT, ReservedName::PORT_LOOPBACK, $exposedByDefault)) {
        continue;
      }

      $nodes[$index] = _flowdrop_workflow_with_loopback_exposed($node, $instancePorts);
      $changed = TRUE;
    }

    if ($changed) {
      $workflow->setNodes($nodes);
      $workflow->save();
      $updated++;
    }
  }

  $sandbox['progress'] = $progress;
  $sandbox['updated'] = $updated;
  $sandbox['#finished'] = ($ids === [] || $total === 0) ? 1 : $progress / $total;

  if ($sandbox['#finished'] === 1) {
    \Drupal::messenger()->addStatus(
      t('Exposed the loopback input on @count workflow(s) carrying loopback edges.', ['@count' => $updated])
    );
  }
}

/**
 * Returns a stored node with its `loop_back` input marked exposed.
 *
 * Writes the same `data.config.ports` shape the R7 doctor's expose-port
 * mutation writes (`{inputs: [{id, exposed}], outputs: [...]}`), so a workflow
 * repaired here is indistinguishable from one an author repaired in the editor.
 *
 * @param array<string, mixed> $node
 *   The stored workflow node.
 * @param array<string, mixed> $instancePorts
 *   The node's existing `data.config.ports` value, already located by
 *   PortExposure::instancePorts(). Entries are carried over untouched.
 *
 * @return array<string, mixed>
 *   The node with the override written.
 */
function _flowdrop_workflow_with_loopback_exposed(array $node, array $instancePorts): array {
  $ports = [
    'inputs' => is_array($instancePorts['inputs'] ?? NULL) ? array_values($instancePorts['inputs']) : [],
    'outputs' => is_array($instancePorts['outputs'] ?? NULL) ? array_values($instancePorts['outputs']) : [],
  ];

  $found = FALSE;
  foreach ($ports['inputs'] as &$entry) {
    if (is_array($entry) && ($entry['id'] ?? NULL) === ReservedName::PORT_LOOPBACK) {
      $entry['exposed'] = TRUE;
      $found = TRUE;
      break;
    }
  }
  unset($entry);
  if (!$found) {
    $ports['inputs'][] = ['id' => ReservedName::PORT_LOOPBACK, 'exposed' => TRUE];
  }

  $data = is_array($node['data'] ?? NULL) ? $node['data'] : [];
  $config = is_array($data['config'] ?? NULL) ? $data['config'] : [];
  $config[ReservedName::PORTS] = $ports;
  $data['config'] = $config;
  $node['data'] = $data;

  return $node;
}
