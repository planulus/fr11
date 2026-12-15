<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Service;

use Drupal\Core\Config\Entity\ThirdPartySettingsInterface;
use Drupal\flowdrop\Constants\EdgeKeys;
use Drupal\flowdrop\Utility\EdgePortClassifier;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\AddEdge;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\AddExposureEntry;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\ClearExposureTurn;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\InsertNode;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\RemoveEdge;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\RemoveExposureEntry;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\RemoveNode;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\RemoveNodeConfigKey;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\RenamePortHandles;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\ReplaceNodeType;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\RewireEdge;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\RewriteExposureEntry;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\SetExposureTurn;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\SetNodeConfig;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\SetThirdPartySetting;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\WorkflowMutationInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * Default WorkflowMutator implementation.
 *
 * Operates on the RAW STORED node/edge shape (the save/validate/mutate
 * boundary) — never on the enriched or DTO-normalized shape.
 *
 * Mutations are applied in a fixed order, regardless of submission order,
 * so precedence between interacting mutations in the same {@see apply()}
 * call is deterministic:
 *
 * 1. Removals (node/edge/exposure) are computed first, keyed for free dedup.
 * 2. Per-node edits (config/type) are applied while rebuilding the node
 *    list; a node removal supersedes any edit on the same node.
 * 3. Edge rewires and port-handle renames are applied while rebuilding the
 *    edge list, to the (possibly already-rewired) edge.
 * 4. Node inserts and edge adds are appended; each is idempotent (a no-op
 *    when its id already exists), and an added edge is subject to the same
 *    node-removal cascade as any other edge.
 * 5. Exposure removals, port-handle renames' exposure side, and direct
 *    exposure rewrites are applied last, to the workflow's input/output
 *    port maps — followed by chat-turn annotations on existing entries,
 *    their removal and, finally, appended entries (each idempotent by
 *    exposed name). Third-party settings are written after everything else.
 *
 * @phpstan-type ExposureEntryArray array{name: string, node_id: string, port: string, ...<string, mixed>}
 *
 * @internal
 */
final class WorkflowMutator implements WorkflowMutatorInterface {

  /**
   * {@inheritdoc}
   */
  public function apply(WorkflowDefinitionInterface $workflow, array $mutations): void {
    // Partition the mutations into removals (keyed for free dedup), per-node
    // edits, edge rewires/renames, inserts/adds, and exposure rewrites. A
    // node removal supersedes any edit on the same node, so edits on removed
    // nodes are dropped below rather than applied then discarded.
    $removedNodes = [];
    $removedEdges = [];
    // Exposure side ('input'/'output') => exposed name => TRUE.
    $removedExposures = [];
    // Node id => list of SetNodeConfig|RemoveNodeConfigKey|ReplaceNodeType.
    $nodeEdits = [];
    // Edge id => the RewireEdge for it (last submitted wins).
    $edgeRewires = [];
    // Applied to every matching edge and exposure entry, in submission order.
    $portRenames = [];
    // Appended in submission order, each checked for idempotency.
    $nodeInserts = [];
    $edgeAdds = [];
    // Exposure side => exposed name => the RewriteExposureEntry (last wins).
    $exposureRewrites = [];
    // Exposure side => exposed name => the SetExposureTurn (last wins).
    $turnAnnotations = [];
    // Exposure side => list of AddExposureEntry, in submission order.
    $exposureAdds = [];
    // Exposure side => exposed name => the ClearExposureTurn (last wins).
    $turnClears = [];
    // Applied in submission order, after everything else.
    $thirdPartySettings = [];

    foreach ($mutations as $mutation) {
      if ($mutation instanceof RemoveNode) {
        $removedNodes[$mutation->nodeId] = TRUE;
      }
      elseif ($mutation instanceof RemoveEdge) {
        $removedEdges[$mutation->edgeId] = TRUE;
      }
      elseif ($mutation instanceof RemoveExposureEntry) {
        $removedExposures[$mutation->side][$mutation->name] = TRUE;
      }
      elseif (
        $mutation instanceof SetNodeConfig
        || $mutation instanceof RemoveNodeConfigKey
        || $mutation instanceof ReplaceNodeType
      ) {
        $nodeEdits[$mutation->nodeId][] = $mutation;
      }
      elseif ($mutation instanceof RewireEdge) {
        $edgeRewires[$mutation->edgeId] = $mutation;
      }
      elseif ($mutation instanceof RenamePortHandles) {
        $portRenames[] = $mutation;
      }
      elseif ($mutation instanceof InsertNode) {
        $nodeInserts[] = $mutation;
      }
      elseif ($mutation instanceof AddEdge) {
        $edgeAdds[] = $mutation;
      }
      elseif ($mutation instanceof RewriteExposureEntry) {
        $exposureRewrites[$mutation->side][$mutation->name] = $mutation;
      }
      elseif ($mutation instanceof SetExposureTurn) {
        $turnAnnotations[$mutation->side][$mutation->name] = $mutation;
      }
      elseif ($mutation instanceof AddExposureEntry) {
        $exposureAdds[$mutation->side][] = $mutation;
      }
      elseif ($mutation instanceof ClearExposureTurn) {
        $turnClears[$mutation->side][$mutation->name] = $mutation;
      }
      elseif ($mutation instanceof SetThirdPartySetting) {
        $thirdPartySettings[] = $mutation;
      }
      else {
        throw new \InvalidArgumentException(sprintf(
          'Unknown workflow mutation: %s.',
          $mutation instanceof WorkflowMutationInterface ? $mutation::class : get_debug_type($mutation),
        ));
      }
    }

    $nodes = [];
    // Node ids present in the rebuilt list, for InsertNode idempotency.
    $nodeIds = [];
    foreach ($workflow->getNodes() as $node) {
      if (!is_array($node)) {
        $nodes[] = $node;
        continue;
      }
      $id = (string) ($node['id'] ?? '');
      // A removed node supersedes any pending edit on it.
      if ($id !== '' && isset($removedNodes[$id])) {
        continue;
      }
      if ($id !== '' && isset($nodeEdits[$id])) {
        $node = $this->applyNodeEdits($node, $nodeEdits[$id]);
      }
      if ($id !== '') {
        $nodeIds[$id] = TRUE;
      }
      $nodes[] = $node;
    }

    foreach ($nodeInserts as $insert) {
      $id = $this->stringy($insert->node['id'] ?? '');
      // Idempotent: a node with this id already present is a no-op.
      if ($id !== '' && isset($nodeIds[$id])) {
        continue;
      }
      if ($id !== '') {
        $nodeIds[$id] = TRUE;
      }
      $nodes[] = $insert->node;
    }

    $edges = [];
    // Edge ids present in the rebuilt list, for AddEdge idempotency.
    $edgeIds = [];
    foreach ($workflow->getEdges() as $index => $edge) {
      if (!is_array($edge)) {
        $edges[] = $edge;
        continue;
      }
      $id = (string) ($edge['id'] ?? '');

      // Explicit removal by id, or — for an id-less hand-edited edge — by the
      // numeric index the diagnostic fell back to.
      $removeExplicit = ($id !== '' && isset($removedEdges[$id]))
        || ($id === '' && isset($removedEdges[(string) $index]));
      if ($removeExplicit) {
        continue;
      }

      if ($id !== '' && isset($edgeRewires[$id])) {
        $edge = $this->applyEdgeRewire($edge, $edgeRewires[$id]);
      }
      foreach ($portRenames as $rename) {
        $edge = $this->applyPortRenameToEdge($edge, $rename);
      }

      // Cascade: a node removal takes its connected edges with it, so the
      // result never carries a dangling edge. Checked against the edge's
      // final endpoints, after any rewire above.
      $source = $this->stringy($edge[EdgeKeys::SOURCE] ?? '');
      $target = $this->stringy($edge[EdgeKeys::TARGET] ?? '');
      if (isset($removedNodes[$source]) || isset($removedNodes[$target])) {
        continue;
      }

      if ($id !== '') {
        $edgeIds[$id] = TRUE;
      }
      $edges[] = $edge;
    }

    foreach ($edgeAdds as $add) {
      $edge = $add->edge;
      $id = $this->stringy($edge['id'] ?? '');
      // Idempotent: an edge with this id already present is a no-op.
      if ($id !== '' && isset($edgeIds[$id])) {
        continue;
      }
      // Same cascade rule as any other edge: don't add a dangling edge onto
      // a node removed in this same call.
      $source = $this->stringy($edge[EdgeKeys::SOURCE] ?? '');
      $target = $this->stringy($edge[EdgeKeys::TARGET] ?? '');
      if (isset($removedNodes[$source]) || isset($removedNodes[$target])) {
        continue;
      }
      if ($id !== '') {
        $edgeIds[$id] = TRUE;
      }
      $edges[] = $edge;
    }

    $workflow->setNodes($nodes);
    $workflow->setEdges($edges);

    $inputPorts = $workflow->getInputPorts();
    $outputPorts = $workflow->getOutputPorts();
    $inputChanged = FALSE;
    $outputChanged = FALSE;

    if (isset($removedExposures['input'])) {
      $inputPorts = $this->withoutExposureEntries($inputPorts, $removedExposures['input']);
      $inputChanged = TRUE;
    }
    if (isset($removedExposures['output'])) {
      $outputPorts = $this->withoutExposureEntries($outputPorts, $removedExposures['output']);
      $outputChanged = TRUE;
    }

    foreach ($portRenames as $rename) {
      if ($rename->side === 'input') {
        $inputPorts = $this->renamePortsInExposure($inputPorts, $rename->nodeId, $rename->from, $rename->to);
        $inputChanged = TRUE;
      }
      else {
        $outputPorts = $this->renamePortsInExposure($outputPorts, $rename->nodeId, $rename->from, $rename->to);
        $outputChanged = TRUE;
      }
    }

    if (isset($exposureRewrites['input'])) {
      $inputPorts = $this->applyExposureRewrites($inputPorts, $exposureRewrites['input']);
      $inputChanged = TRUE;
    }
    if (isset($exposureRewrites['output'])) {
      $outputPorts = $this->applyExposureRewrites($outputPorts, $exposureRewrites['output']);
      $outputChanged = TRUE;
    }

    if (isset($turnAnnotations['input'])) {
      $inputPorts = $this->applyTurnAnnotations($inputPorts, $turnAnnotations['input']);
      $inputChanged = TRUE;
    }
    if (isset($turnAnnotations['output'])) {
      $outputPorts = $this->applyTurnAnnotations($outputPorts, $turnAnnotations['output']);
      $outputChanged = TRUE;
    }

    if (isset($turnClears['input'])) {
      $inputPorts = $this->withoutTurnAnnotations($inputPorts, $turnClears['input']);
      $inputChanged = TRUE;
    }
    if (isset($turnClears['output'])) {
      $outputPorts = $this->withoutTurnAnnotations($outputPorts, $turnClears['output']);
      $outputChanged = TRUE;
    }

    if (isset($exposureAdds['input'])) {
      $inputPorts = $this->withAddedExposureEntries($inputPorts, $exposureAdds['input']);
      $inputChanged = TRUE;
    }
    if (isset($exposureAdds['output'])) {
      $outputPorts = $this->withAddedExposureEntries($outputPorts, $exposureAdds['output']);
      $outputChanged = TRUE;
    }

    if ($inputChanged) {
      $workflow->setInputPorts($inputPorts);
    }
    if ($outputChanged) {
      $workflow->setOutputPorts($outputPorts);
    }

    if ($workflow instanceof ThirdPartySettingsInterface) {
      foreach ($thirdPartySettings as $setting) {
        if ($setting->value === NULL) {
          $workflow->unsetThirdPartySetting($setting->provider, $setting->key);
        }
        else {
          $workflow->setThirdPartySetting($setting->provider, $setting->key, $setting->value);
        }
      }
    }
  }

  /**
   * Filters one side's exposure map, dropping the named entries.
   *
   * Generic over the exposure entry shape so the input side's author-metadata
   * keys survive the filter with their type intact.
   *
   * @param array<int, T> $entries
   *   The stored exposure entries for the side.
   * @param array<string, true> $removedNames
   *   The exposed names to remove.
   *
   * @return list<T>
   *   The surviving entries, reindexed.
   *
   * @template T of array{name: string, node_id: string, port: string}
   */
  private function withoutExposureEntries(array $entries, array $removedNames): array {
    return array_values(array_filter(
      $entries,
      static fn (mixed $entry): bool => !is_array($entry) || !isset($removedNames[(string) ($entry['name'] ?? '')]),
    ));
  }

  /**
   * Rewrites the `port` field of every exposure entry matching node + port.
   *
   * Not generic over the entry shape (unlike {@see withoutExposureEntries()}):
   * a filter can stay polymorphic in the entry type, but a field write cannot
   * — PHPStan can no longer track the result as "the same T" once one of T's
   * fields is reassigned. The open, unsealed shape below is the concrete
   * common base of both `WorkflowInputPortArray` and `WorkflowOutputPortArray`
   * (see {@see \Drupal\flowdrop_workflow\WorkflowDefinitionInterface}), so
   * author-metadata keys on the input side (`title`/`description`/`examples`)
   * still pass through untouched via the trailing `...`.
   *
   * @param array<int, ExposureEntryArray> $entries
   *   The stored exposure entries for the side.
   * @param string $nodeId
   *   The node id the renamed port belongs to.
   * @param string $from
   *   The current port name.
   * @param string $to
   *   The new port name.
   *
   * @return list<ExposureEntryArray>
   *   The entries with the matching ones renamed, reindexed.
   */
  private function renamePortsInExposure(array $entries, string $nodeId, string $from, string $to): array {
    $result = [];
    foreach ($entries as $entry) {
      if (
        is_array($entry)
        && (string) ($entry['node_id'] ?? '') === $nodeId
        && (string) ($entry['port'] ?? '') === $from
      ) {
        $entry['port'] = $to;
      }
      $result[] = $entry;
    }
    return $result;
  }

  /**
   * Applies pending RewriteExposureEntry mutations to one side's map.
   *
   * See {@see renamePortsInExposure()} for why this is not generic over the
   * entry shape.
   *
   * @param array<int, ExposureEntryArray> $entries
   *   The stored exposure entries for the side.
   * @param array<string, \Drupal\flowdrop_workflow\Diagnostic\Mutation\RewriteExposureEntry> $rewrites
   *   The rewrites for this side, keyed by exposed name.
   *
   * @return list<ExposureEntryArray>
   *   The entries with the matching ones rewritten, reindexed.
   */
  private function applyExposureRewrites(array $entries, array $rewrites): array {
    $result = [];
    foreach ($entries as $entry) {
      if (is_array($entry)) {
        $name = (string) ($entry['name'] ?? '');
        $rewrite = $rewrites[$name] ?? NULL;
        if ($rewrite !== NULL) {
          if ($rewrite->newNodeId !== NULL) {
            $entry['node_id'] = $rewrite->newNodeId;
          }
          if ($rewrite->newPort !== NULL) {
            $entry['port'] = $rewrite->newPort;
          }
        }
      }
      $result[] = $entry;
    }
    return $result;
  }

  /**
   * Writes `turn` (and any missing `meta` keys) onto the named entries.
   *
   * Not generic over the entry shape, for the reason given on
   * {@see renamePortsInExposure()}: a field write loses "the same T".
   *
   * @param array<int, ExposureEntryArray> $entries
   *   The stored exposure entries for the side.
   * @param array<string, \Drupal\flowdrop_workflow\Diagnostic\Mutation\SetExposureTurn> $annotations
   *   Exposed name => the annotation to apply.
   *
   * @return list<ExposureEntryArray>
   *   The entries, annotated.
   */
  private function applyTurnAnnotations(array $entries, array $annotations): array {
    $result = [];
    foreach ($entries as $entry) {
      $annotation = $annotations[$entry['name']] ?? NULL;
      if ($annotation !== NULL) {
        $entry['turn'] = $annotation->turn;
        if ($annotation->meta !== []) {
          $meta = is_array($entry['meta'] ?? NULL) ? $entry['meta'] : [];
          $entry['meta'] = $meta + $annotation->meta;
        }
      }
      $result[] = $entry;
    }
    return $result;
  }

  /**
   * Removes `turn` (and the `meta` keys it owned) from the named entries.
   *
   * Not generic over the entry shape, for the reason given on
   * {@see renamePortsInExposure()}.
   *
   * @param array<int, ExposureEntryArray> $entries
   *   The stored exposure entries for the side.
   * @param array<string, \Drupal\flowdrop_workflow\Diagnostic\Mutation\ClearExposureTurn> $clears
   *   Exposed name => the clearing to apply.
   *
   * @return list<ExposureEntryArray>
   *   The entries, without the annotation.
   */
  private function withoutTurnAnnotations(array $entries, array $clears): array {
    $result = [];
    foreach ($entries as $entry) {
      $clear = $clears[$entry['name']] ?? NULL;
      if ($clear !== NULL && isset($entry['turn'])) {
        unset($entry['turn']);
        if (is_array($entry['meta'] ?? NULL)) {
          $meta = array_diff_key($entry['meta'], array_flip($clear->metaKeys));
          if ($meta === []) {
            unset($entry['meta']);
          }
          else {
            $entry['meta'] = $meta;
          }
        }
      }
      $result[] = $entry;
    }
    return $result;
  }

  /**
   * Appends entries to one side's exposure map, skipping names already taken.
   *
   * @param array<int, ExposureEntryArray> $entries
   *   The stored exposure entries for the side.
   * @param list<\Drupal\flowdrop_workflow\Diagnostic\Mutation\AddExposureEntry> $adds
   *   The entries to append, in order.
   *
   * @return list<ExposureEntryArray>
   *   The entries with the additions appended.
   */
  private function withAddedExposureEntries(array $entries, array $adds): array {
    $result = array_values($entries);
    $names = [];
    foreach ($result as $entry) {
      $names[$entry['name']] = TRUE;
    }
    foreach ($adds as $add) {
      if (isset($names[$add->entry['name']])) {
        continue;
      }
      $names[$add->entry['name']] = TRUE;
      $result[] = $add->entry;
    }
    return $result;
  }

  /**
   * Applies one RewireEdge's non-null fields to an edge.
   *
   * @param array<string, mixed> $edge
   *   The edge to re-anchor (raw stored shape).
   * @param \Drupal\flowdrop_workflow\Diagnostic\Mutation\RewireEdge $rewire
   *   The rewire to apply.
   *
   * @return array<string, mixed>
   *   The re-anchored edge.
   */
  private function applyEdgeRewire(array $edge, RewireEdge $rewire): array {
    if ($rewire->newSource !== NULL) {
      $edge[EdgeKeys::SOURCE] = $rewire->newSource;
    }
    if ($rewire->newSourceHandle !== NULL) {
      $edge[EdgeKeys::SOURCE_HANDLE] = $rewire->newSourceHandle;
    }
    if ($rewire->newTarget !== NULL) {
      $edge[EdgeKeys::TARGET] = $rewire->newTarget;
    }
    if ($rewire->newTargetHandle !== NULL) {
      $edge[EdgeKeys::TARGET_HANDLE] = $rewire->newTargetHandle;
    }
    return $edge;
  }

  /**
   * Rewrites an edge's handle if it references the renamed port.
   *
   * `$rename->from`/`$rename->to` are bare port names (never qualified
   * handle strings): the handle is parsed via
   * {@see EdgePortClassifier::portName()} to recover the bare port name for
   * comparison, and the replacement is built as the canonical
   * `"{nodeId}-{side}-{port}"` handle. 'output' matches the edge's
   * source/sourceHandle; 'input' matches its target/targetHandle. An edge not
   * touching the renamed node/port is returned unchanged.
   *
   * @param array<string, mixed> $edge
   *   The edge to check (raw stored shape; possibly already rewired).
   * @param \Drupal\flowdrop_workflow\Diagnostic\Mutation\RenamePortHandles $rename
   *   The rename to apply.
   *
   * @return array<string, mixed>
   *   The edge, with its handle renamed if it matched.
   */
  private function applyPortRenameToEdge(array $edge, RenamePortHandles $rename): array {
    if ($rename->side === 'output') {
      $source = $this->stringy($edge[EdgeKeys::SOURCE] ?? '');
      $sourceHandle = $this->stringy($edge[EdgeKeys::SOURCE_HANDLE] ?? '');
      if ($source === $rename->nodeId && EdgePortClassifier::portName($sourceHandle, 'output') === $rename->from) {
        $edge[EdgeKeys::SOURCE_HANDLE] = sprintf('%s-output-%s', $rename->nodeId, $rename->to);
      }
    }
    else {
      $target = $this->stringy($edge[EdgeKeys::TARGET] ?? '');
      $targetHandle = $this->stringy($edge[EdgeKeys::TARGET_HANDLE] ?? '');
      if ($target === $rename->nodeId && EdgePortClassifier::portName($targetHandle, 'input') === $rename->from) {
        $edge[EdgeKeys::TARGET_HANDLE] = sprintf('%s-input-%s', $rename->nodeId, $rename->to);
      }
    }
    return $edge;
  }

  /**
   * Narrows a raw-shape value to a string for id/handle comparisons.
   *
   * The raw stored shape is a documented claim, not a checked guarantee (see
   * {@see \Drupal\flowdrop_workflow\WorkflowDefinitionInterface}), so a value
   * read back off an already-rewritten node/edge array is `mixed` again as
   * far as static analysis is concerned. Non-scalar values narrow to the
   * empty string, matching every other id/handle comparison in this class.
   *
   * @param mixed $value
   *   The raw value.
   *
   * @return string
   *   The value cast to string, or '' if it is not scalar.
   */
  private function stringy(mixed $value): string {
    return is_scalar($value) ? (string) $value : '';
  }

  /**
   * Applies the edits accumulated for a single node.
   *
   * @param array<string, mixed> $node
   *   The node to edit (raw stored shape).
   * @param list<\Drupal\flowdrop_workflow\Diagnostic\Mutation\WorkflowMutationInterface> $edits
   *   The node-scoped edits, in submission order.
   *
   * @return array<string, mixed>
   *   The edited node.
   */
  private function applyNodeEdits(array $node, array $edits): array {
    $node['data'] = is_array($node['data'] ?? NULL) ? $node['data'] : [];

    foreach ($edits as $edit) {
      if ($edit instanceof ReplaceNodeType) {
        $node['data']['metadata'] = is_array($node['data']['metadata'] ?? NULL) ? $node['data']['metadata'] : [];
        $node['data']['metadata']['node_type_id'] = $edit->newNodeTypeId;
        continue;
      }

      $config = is_array($node['data']['config'] ?? NULL) ? $node['data']['config'] : [];
      if ($edit instanceof SetNodeConfig) {
        $config[$edit->key] = $edit->value;
      }
      elseif ($edit instanceof RemoveNodeConfigKey) {
        unset($config[$edit->key]);
      }
      $node['data']['config'] = $config;
    }

    return $node;
  }

}
