<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Service;

use Drupal\Core\Config\Entity\ThirdPartySettingsInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * What a workflow looked like when a run started: a version and a node map.
 *
 * A run is stamped at its creation, so "which version ran" and "which nodes
 * were edited since" can be answered later without keeping a copy of the
 * workflow. The stamp is two things:
 *
 * - `version`: sixteen hex characters over everything that changes what a run
 *   does or how it is started: every node's type, config and metadata
 *   (instance ports among them), the edges, the declared interface ports and
 *   the workflow's third-party settings (the Playground's chat binding among
 *   them). Positions, sizes, selection and
 *   labels are left out, so moving a node or renaming it does not make a
 *   run "stale". It is NOT the structural hash `computeWorkflowVersion()`
 *   uses to refuse a stale resume: that one ignores config on purpose, this
 *   one must not.
 * - `nodes`: node id => eight hex characters of that node's type and config.
 *   Comparing two maps names the nodes edited, added or removed.
 *
 * The stamp is stored in the pipeline's execution context under
 * {@see self::CONTEXT_KEY}. That key is not in the published allowlist
 * (ExecutionContextKeys), so it never reaches the pipeline API.
 *
 * @phpstan-type Stamp array{version: string, nodes: array<string, string>}
 * @phpstan-type Change array{edited: list<string>, added: list<string>, removed: list<string>}
 *
 * @internal
 */
final class WorkflowStamp {

  /**
   * The execution-context key holding the stamp.
   */
  public const string CONTEXT_KEY = 'workflow_stamp';

  /**
   * The stamp of a workflow as it is now.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   *
   * @return array{version: string, nodes: array<string, string>}
   *   The stamp.
   */
  public static function of(WorkflowDefinitionInterface $workflow): array {
    return self::fromParts(
      $workflow->getNodes(),
      $workflow->getEdges(),
      $workflow->getInputPorts(),
      $workflow->getOutputPorts(),
      $workflow instanceof ThirdPartySettingsInterface ? self::thirdParty($workflow) : [],
    );
  }

  /**
   * The stamp of a workflow given as its parts.
   *
   * @param array<int|string, mixed> $nodes
   *   The workflow nodes, as stored.
   * @param array<int|string, mixed> $edges
   *   The workflow edges, as stored.
   * @param array<int|string, mixed> $inputPorts
   *   The declared input ports.
   * @param array<int|string, mixed> $outputPorts
   *   The declared output ports.
   * @param array<string, mixed> $thirdParty
   *   The third-party settings, module => settings.
   *
   * @return array{version: string, nodes: array<string, string>}
   *   The stamp.
   */
  public static function fromParts(array $nodes, array $edges, array $inputPorts = [], array $outputPorts = [], array $thirdParty = []): array {
    $nodeMap = [];
    foreach ($nodes as $node) {
      if (!is_array($node) || !is_string($node['id'] ?? NULL) || $node['id'] === '') {
        continue;
      }
      $data = is_array($node['data'] ?? NULL) ? $node['data'] : [];
      $metadata = is_array($data['metadata'] ?? NULL) ? $data['metadata'] : [];
      $nodeMap[$node['id']] = substr(self::hash([
        'type' => $metadata['node_type_id'] ?? ($data['type'] ?? ''),
        'config' => $data['config'] ?? [],
        'metadata' => $metadata,
        'extensions' => $data['extensions'] ?? NULL,
      ]), 0, 8);
    }
    ksort($nodeMap);

    $edgeList = [];
    foreach ($edges as $edge) {
      if (!is_array($edge)) {
        continue;
      }
      $edgeList[] = [
        $edge['source'] ?? '',
        $edge['target'] ?? '',
        $edge['sourceHandle'] ?? '',
        $edge['targetHandle'] ?? '',
      ];
    }
    sort($edgeList);

    return [
      'version' => substr(self::hash([
        'nodes' => $nodeMap,
        'edges' => $edgeList,
        'in' => $inputPorts,
        'out' => $outputPorts,
        'third_party' => $thirdParty,
      ]), 0, 16),
      'nodes' => $nodeMap,
    ];
  }

  /**
   * Reads the stamp a run carries from its execution context.
   *
   * @param array<string, mixed> $context
   *   The pipeline's execution context.
   *
   * @return array{version: string, nodes: array<string, string>}|null
   *   The stamp, or NULL for a run started before stamping existed (or one
   *   whose stamp is malformed).
   */
  public static function fromContext(array $context): ?array {
    $raw = $context[self::CONTEXT_KEY] ?? NULL;
    if (!is_array($raw) || !is_string($raw['version'] ?? NULL) || !is_array($raw['nodes'] ?? NULL)) {
      return NULL;
    }
    $nodes = [];
    foreach ($raw['nodes'] as $id => $hash) {
      if (is_string($hash)) {
        $nodes[(string) $id] = $hash;
      }
    }
    return ['version' => $raw['version'], 'nodes' => $nodes];
  }

  /**
   * The nodes that differ between a run's stamp and the workflow now.
   *
   * @param array{version: string, nodes: array<string, string>} $then
   *   The run's stamp.
   * @param array{version: string, nodes: array<string, string>} $now
   *   The workflow's stamp today.
   *
   * @return array{edited: list<string>, added: list<string>, removed: list<string>}
   *   Node ids, sorted.
   */
  public static function changes(array $then, array $now): array {
    $edited = [];
    $removed = [];
    foreach ($then['nodes'] as $id => $hash) {
      if (!isset($now['nodes'][$id])) {
        $removed[] = $id;
      }
      elseif ($now['nodes'][$id] !== $hash) {
        $edited[] = $id;
      }
    }
    $added = array_values(array_diff(array_keys($now['nodes']), array_keys($then['nodes'])));
    sort($edited);
    sort($removed);
    sort($added);
    return ['edited' => $edited, 'added' => $added, 'removed' => $removed];
  }

  /**
   * Every module's third-party settings on the workflow.
   *
   * @return array<string, mixed>
   *   Module => settings, sorted by module.
   */
  private static function thirdParty(ThirdPartySettingsInterface $workflow): array {
    $all = [];
    foreach ($workflow->getThirdPartyProviders() as $module) {
      if (is_string($module)) {
        $all[$module] = $workflow->getThirdPartySettings($module);
      }
    }
    ksort($all);
    return $all;
  }

  /**
   * A stable hash of a value: key order never matters.
   */
  private static function hash(mixed $value): string {
    return hash('sha256', (string) json_encode(self::canonical($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
  }

  /**
   * Sorts associative keys recursively; lists keep their order.
   */
  private static function canonical(mixed $value): mixed {
    if (!is_array($value)) {
      return $value;
    }
    $out = array_map(self::canonical(...), $value);
    if (!array_is_list($out)) {
      ksort($out);
    }
    return $out;
  }

}
