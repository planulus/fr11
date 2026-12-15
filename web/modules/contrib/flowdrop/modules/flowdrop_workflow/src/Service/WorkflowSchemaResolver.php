<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Service;

use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * Default WorkflowSchemaResolver implementation.
 *
 * @internal
 */
final class WorkflowSchemaResolver implements WorkflowSchemaResolverInterface {

  public function __construct(
    private readonly LoggerChannelInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function resolveInputs(
    WorkflowDefinitionInterface $workflow,
    array $namedInputs,
    bool $strict = FALSE,
  ): array {
    $exposures = $this->indexByName($workflow->getInputPorts());
    $nodesById = $this->indexNodes($workflow->getNodes());
    $initialData = [];

    foreach ($namedInputs as $key => $value) {
      if (!is_string($key)) {
        continue;
      }

      // Declared names win. The manifest lookup must run before the
      // node-keyed pass-through: a node whose id collides with a declared
      // input name would otherwise hijack the entry as raw initialData
      // whenever the supplied value is an array.
      if (!isset($exposures[$key])) {
        // Pass-through: callers already supplying node-keyed initialData
        // bypass the named-input translation. Internal contract only — the
        // public launch boundary refuses undeclared keys before reaching
        // this resolver.
        if (isset($nodesById[$key]) && is_array($value)) {
          $row = [];
          foreach ($value as $portKey => $portValue) {
            $row[(string) $portKey] = $portValue;
          }
          $initialData[$key] = isset($initialData[$key])
            ? array_merge($initialData[$key], $row)
            : $row;
          continue;
        }

        // Unknown name — caller passed an input the workflow doesn't
        // declare. Never written into initialData; strict callers get an
        // exception, lenient ones a warning so a typoed name leaves a
        // trace instead of vanishing.
        if ($strict) {
          throw new \InvalidArgumentException(sprintf(
            'Unknown input "%s" for workflow %s: not a declared input name.',
            $key,
            $workflow->id() ?? '(new)',
          ));
        }
        $this->logger->warning(
          'Named input @name dropped on workflow @workflow_id: not a declared input name',
          [
            '@name' => $key,
            '@workflow_id' => $workflow->id() ?? '(new)',
          ]
        );
        continue;
      }

      $entry = $exposures[$key];
      $nodeId = $entry['node_id'] ?? '';
      $portName = $entry['port'] ?? '';
      if ($nodeId === '' || $portName === '' || !isset($nodesById[$nodeId])) {
        $this->logger->warning(
          'Named input @name dropped on workflow @workflow_id: node @node missing',
          [
            '@name' => $key,
            '@workflow_id' => $workflow->id() ?? '(new)',
            '@node' => $nodeId,
          ]
        );
        continue;
      }

      $initialData[$nodeId][$portName] = $value;
    }

    return $initialData;
  }

  /**
   * {@inheritdoc}
   */
  public function extractOutputs(
    WorkflowDefinitionInterface $workflow,
    array $results,
  ): array {
    $outputs = [];
    foreach ($workflow->getOutputPorts() as $entry) {
      $name = $entry['name'] ?? '';
      $nodeId = $entry['node_id'] ?? '';
      $portName = $entry['port'] ?? '';
      if ($name === '' || $nodeId === '' || $portName === '') {
        continue;
      }
      $nodeResults = $results[$nodeId] ?? NULL;
      if (!is_array($nodeResults) || !array_key_exists($portName, $nodeResults)) {
        $this->logger->warning(
          'Declared output @name on workflow @workflow_id: node @node port @port produced no value',
          [
            '@name' => $name,
            '@workflow_id' => $workflow->id() ?? '(new)',
            '@node' => $nodeId,
            '@port' => $portName,
          ]
        );
        continue;
      }
      $outputs[$name] = $nodeResults[$portName];
    }
    return $outputs;
  }

  /**
   * Indexes exposure entries by their name.
   *
   * @param list<array{name: string, node_id: string, port: string}> $entries
   *   The entries to index.
   *
   * @return array<string, array{name: string, node_id: string, port: string}>
   *   Entries keyed by name.
   */
  private function indexByName(array $entries): array {
    $indexed = [];
    foreach ($entries as $entry) {
      $name = $entry['name'] ?? '';
      if ($name !== '') {
        $indexed[$name] = $entry;
      }
    }
    return $indexed;
  }

  /**
   * Indexes nodes by their identifier.
   *
   * @param array<int, array<string, mixed>> $nodes
   *   The nodes to index.
   *
   * @return array<string, array<string, mixed>>
   *   Nodes keyed by identifier.
   */
  private function indexNodes(array $nodes): array {
    $indexed = [];
    foreach ($nodes as $node) {
      $id = $node['id'] ?? NULL;
      if (is_string($id) && $id !== '') {
        $indexed[$id] = $node;
      }
    }
    return $indexed;
  }

}
