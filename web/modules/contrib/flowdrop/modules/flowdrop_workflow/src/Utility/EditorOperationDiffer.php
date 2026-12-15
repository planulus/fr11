<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Utility;

use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * Describes the difference between two workflows as editor operations.
 *
 * The Doctor's remedies are mutations on a workflow. The editor does not take
 * a replacement workflow: it takes operations it can run through its own
 * undoable mutations. This class turns "the draft" and "the draft with the
 * remedy applied" into that list, so every mutation the Doctor can build
 * (present and future) reaches the editor without a mapping per mutation.
 *
 * The vocabulary (documented in full in the API contract):
 *
 * - `removeEdge {edgeId}`
 * - `removeNode {nodeId}` (its edges are removed first, by `removeEdge`)
 * - `addNode {node}`
 * - `updateNodeConfig {nodeId, patch, unset}`: `data.config` keys to assign
 *   and to remove.
 * - `updateNodeData {nodeId, patch, unset}`: other `data` keys (for example
 *   `metadata`) to assign (whole value) and to remove.
 * - `updateNode {nodeId, patch, unset}`: other top-level node keys.
 * - `updateEdge {edgeId, patch, unset}`: top-level edge keys (`source`,
 *   `target`, `sourceHandle`, `targetHandle`, ...).
 * - `addEdge {edge}`
 * - `setInterface {interface}`: the workflow interface, `{inputs, outputs}`
 *   as the editor reads it (the shape of `interface` in the workflow API).
 * - `setWorkflowPayload {key, value}`: a key of the workflow payload another
 *   module publishes (`playground`); `value` NULL removes it.
 *
 * Operations come in that order: removals first, then additions and updates,
 * the interface and payload last.
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
final class EditorOperationDiffer {

  /**
   * Diffs two workflows.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $before
   *   The workflow as it is.
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $after
   *   The workflow with the change applied.
   * @param array<string, mixed> $payloadBefore
   *   The keys other modules publish for $before (WorkflowPayloadEvent).
   * @param array<string, mixed> $payloadAfter
   *   The same for $after.
   *
   * @return list<array<string, mixed>>
   *   The operations, in application order. Empty when nothing differs.
   */
  public static function diff(WorkflowDefinitionInterface $before, WorkflowDefinitionInterface $after, array $payloadBefore = [], array $payloadAfter = []): array {
    $nodesBefore = self::byId($before->getNodes(), 'id');
    $nodesAfter = self::byId($after->getNodes(), 'id');
    $edgesBefore = self::byId($before->getEdges(), 'id');
    $edgesAfter = self::byId($after->getEdges(), 'id');

    $removeEdges = [];
    $removeNodes = [];
    $addNodes = [];
    $updates = [];
    $updateEdges = [];
    $addEdges = [];

    foreach ($edgesBefore as $id => $edge) {
      if (!isset($edgesAfter[$id])) {
        $removeEdges[] = ['op' => 'removeEdge', 'edgeId' => (string) $id];
      }
    }
    foreach ($nodesBefore as $id => $node) {
      if (!isset($nodesAfter[$id])) {
        $removeNodes[] = ['op' => 'removeNode', 'nodeId' => (string) $id];
      }
    }
    foreach ($nodesAfter as $id => $node) {
      if (!isset($nodesBefore[$id])) {
        $addNodes[] = ['op' => 'addNode', 'node' => $node];
        continue;
      }
      foreach (self::nodeUpdates((string) $id, $nodesBefore[$id], $node) as $update) {
        $updates[] = $update;
      }
    }
    foreach ($edgesAfter as $id => $edge) {
      if (!isset($edgesBefore[$id])) {
        $addEdges[] = ['op' => 'addEdge', 'edge' => $edge];
        continue;
      }
      [$patch, $unset] = self::keyDiff($edgesBefore[$id], $edge);
      if ($patch !== [] || $unset !== []) {
        $updateEdges[] = [
          'op' => 'updateEdge',
          'edgeId' => (string) $id,
          'patch' => self::object($patch),
          'unset' => $unset,
        ];
      }
    }

    $operations = array_merge($removeEdges, $removeNodes, $addNodes, $updates, $updateEdges, $addEdges);

    $interfaceBefore = WorkflowInterfaceProjection::fromWorkflow($before) ?? [];
    $interfaceAfter = WorkflowInterfaceProjection::fromWorkflow($after) ?? [];
    if (self::canonical($interfaceBefore) !== self::canonical($interfaceAfter)) {
      $operations[] = [
        'op' => 'setInterface',
        'interface' => [
          'inputs' => $interfaceAfter['inputs'] ?? [],
          'outputs' => $interfaceAfter['outputs'] ?? [],
        ],
      ];
    }

    $keys = array_unique(array_merge(array_keys($payloadBefore), array_keys($payloadAfter)));
    foreach ($keys as $key) {
      $old = $payloadBefore[$key] ?? NULL;
      $new = $payloadAfter[$key] ?? NULL;
      if (self::canonical($old) !== self::canonical($new)) {
        $operations[] = ['op' => 'setWorkflowPayload', 'key' => (string) $key, 'value' => $new];
      }
    }

    return $operations;
  }

  /**
   * The update operations for one node present on both sides.
   *
   * @param string $id
   *   The node id.
   * @param array<string, mixed> $before
   *   The node as it is.
   * @param array<string, mixed> $after
   *   The node with the change applied.
   *
   * @return list<array<string, mixed>>
   *   Zero to three operations.
   */
  private static function nodeUpdates(string $id, array $before, array $after): array {
    $operations = [];

    $configBefore = self::arrayAt($before, ['data', 'config']);
    $configAfter = self::arrayAt($after, ['data', 'config']);
    [$patch, $unset] = self::keyDiff($configBefore, $configAfter);
    if ($patch !== [] || $unset !== []) {
      $operations[] = ['op' => 'updateNodeConfig', 'nodeId' => $id, 'patch' => self::object($patch), 'unset' => $unset];
    }

    $dataBefore = self::arrayAt($before, ['data']);
    $dataAfter = self::arrayAt($after, ['data']);
    unset($dataBefore['config'], $dataAfter['config']);
    [$patch, $unset] = self::keyDiff($dataBefore, $dataAfter);
    if ($patch !== [] || $unset !== []) {
      $operations[] = ['op' => 'updateNodeData', 'nodeId' => $id, 'patch' => self::object($patch), 'unset' => $unset];
    }

    unset($before['data'], $after['data']);
    [$patch, $unset] = self::keyDiff($before, $after);
    if ($patch !== [] || $unset !== []) {
      $operations[] = ['op' => 'updateNode', 'nodeId' => $id, 'patch' => self::object($patch), 'unset' => $unset];
    }

    return $operations;
  }

  /**
   * The top-level keys that differ between two maps.
   *
   * @param array<mixed, mixed> $before
   *   The map as it is.
   * @param array<mixed, mixed> $after
   *   The map with the change applied.
   *
   * @return array{0: array<string, mixed>, 1: list<string>}
   *   The keys to assign (with their whole new value) and the keys to remove.
   */
  private static function keyDiff(array $before, array $after): array {
    $patch = [];
    foreach ($after as $key => $value) {
      if (!array_key_exists($key, $before) || self::canonical($before[$key]) !== self::canonical($value)) {
        $patch[(string) $key] = $value;
      }
    }
    $unset = [];
    foreach (array_keys($before) as $key) {
      if (!array_key_exists($key, $after)) {
        $unset[] = (string) $key;
      }
    }
    return [$patch, $unset];
  }

  /**
   * A map that serializes as a JSON object even when it is empty.
   *
   * @param array<string, mixed> $map
   *   The map.
   *
   * @return array<string, mixed>|\stdClass
   *   The map, or an empty object.
   */
  private static function object(array $map): array|\stdClass {
    return $map === [] ? new \stdClass() : $map;
  }

  /**
   * Indexes a list of raw nodes or edges by id.
   *
   * An entry without an id is addressed by its position as "#<index>", the
   * same fallback the Doctor's diagnostics use.
   *
   * @param array<mixed, mixed> $items
   *   The raw list.
   * @param string $key
   *   The id key.
   *
   * @return array<string, array<string, mixed>>
   *   The array items, keyed by id.
   */
  private static function byId(array $items, string $key): array {
    $indexed = [];
    foreach (array_values($items) as $index => $item) {
      if (!is_array($item)) {
        continue;
      }
      $id = is_scalar($item[$key] ?? NULL) ? (string) $item[$key] : '';
      $mapped = [];
      foreach ($item as $k => $v) {
        $mapped[(string) $k] = $v;
      }
      $indexed[$id !== '' ? $id : '#' . $index] = $mapped;
    }
    return $indexed;
  }

  /**
   * Reads a nested array, or [] when the path is not an array.
   *
   * @param array<mixed, mixed> $array
   *   The array.
   * @param list<string> $path
   *   The keys to walk.
   *
   * @return array<mixed, mixed>
   *   The nested array.
   */
  private static function arrayAt(array $array, array $path): array {
    $value = $array;
    foreach ($path as $key) {
      $value = is_array($value) ? ($value[$key] ?? NULL) : NULL;
    }
    return is_array($value) ? $value : [];
  }

  /**
   * A comparison form that ignores the key order of maps.
   *
   * @param mixed $value
   *   Any value.
   *
   * @return string
   *   A canonical JSON string.
   */
  private static function canonical(mixed $value): string {
    $sort = static function (mixed $v) use (&$sort): mixed {
      if (!is_array($v)) {
        return $v;
      }
      $v = array_map($sort, $v);
      if (!array_is_list($v)) {
        ksort($v);
      }
      return $v;
    };
    return json_encode($sort($value), JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '';
  }

}
