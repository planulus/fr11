<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Service;

use Drupal\flowdrop_workflow\FlowDropWorkflowInterface;

/**
 * Default WorkflowDriftDetector implementation.
 *
 * @internal
 */
final class WorkflowDriftDetector implements WorkflowDriftDetectorInterface {

  /**
   * Per-request cache keyed by entity object identity.
   *
   * Drift detection re-loads source plugins on each call; for hot paths
   * (form load + form rebuild on AJAX) caching avoids redundant work within
   * a single request.
   *
   * Keyed by spl_object_hash, not workflow ID, so that a mutated entity
   * instance (e.g. exposure map changed in form state before save) is not
   * served a stale result from an earlier call with different state.
   *
   * @var array<string, list<array{side: 'input'|'output', name: string, node_id: string, port: string, stored: mixed, live: mixed}>>
   */
  private array $cache = [];

  public function __construct(
    private readonly WorkflowSchemaBuilderInterface $builder,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function detectDrift(FlowDropWorkflowInterface $workflow): array {
    $key = spl_object_hash($workflow);
    if (isset($this->cache[$key])) {
      return $this->cache[$key];
    }
    $drifted = [];

    $live = [
      'input' => $workflow->getInputPorts() === []
        ? NULL
        : $this->buildLive($workflow, $workflow->getInputPorts(), 'input'),
      'output' => $workflow->getOutputPorts() === []
        ? NULL
        : $this->buildLive($workflow, $workflow->getOutputPorts(), 'output'),
    ];

    $stored = [
      'input' => $workflow->getParameterSchema(),
      'output' => $workflow->getOutputSchema(),
    ];

    foreach (['input', 'output'] as $side) {
      $sideExposures = $side === 'input' ? $workflow->getInputPorts() : $workflow->getOutputPorts();
      $liveProps = is_array($live[$side]['properties'] ?? NULL) ? $live[$side]['properties'] : [];
      $storedProps = is_array($stored[$side]['properties'] ?? NULL) ? $stored[$side]['properties'] : [];

      foreach ($sideExposures as $entry) {
        $name = $entry['name'] ?? '';
        if ($name === '') {
          continue;
        }
        $liveFragment = $liveProps[$name] ?? NULL;
        $storedFragment = $storedProps[$name] ?? NULL;
        if (self::normalize($liveFragment) !== self::normalize($storedFragment)) {
          $drifted[] = [
            'side' => $side,
            'name' => $name,
            'node_id' => $entry['node_id'] ?? '',
            'port' => $entry['port'] ?? '',
            'stored' => $storedFragment,
            'live' => $liveFragment,
          ];
        }
      }
    }

    return $this->cache[$key] = $drifted;
  }

  /**
   * Sorts associative arrays by key, recursively, so key order is not drift.
   *
   * List order stays significant (`enum`), except for the `required` list of a
   * schema object, which is a set and is sorted.
   *
   * @param mixed $value
   *   A schema fragment or any nested value.
   *
   * @return mixed
   *   The value with every associative array key-sorted.
   */
  private static function normalize(mixed $value): mixed {
    if (!is_array($value)) {
      return $value;
    }
    if (!array_is_list($value)) {
      ksort($value);
      // JSON Schema `required` is a set, so its order is not drift. Sort it
      // only where the array looks like a schema object (it has `type` or
      // `properties`) and the value is a list of strings. A port that is
      // literally named "required" sits inside a `properties` map and holds a
      // schema (an array), not a list of strings, so it is left alone.
      if (
        isset($value['required'])
        && is_array($value['required'])
        && array_is_list($value['required'])
        && (array_key_exists('type', $value) || array_key_exists('properties', $value))
        && array_filter($value['required'], 'is_string') === $value['required']
      ) {
        sort($value['required']);
      }
    }
    return array_map([self::class, 'normalize'], $value);
  }

  /**
   * Builds the live schema for the given ports.
   *
   * @param \Drupal\flowdrop_workflow\FlowDropWorkflowInterface $workflow
   *   The owning workflow.
   * @param list<array{name: string, node_id: string, port: string}> $ports
   *   The ports to build.
   * @param 'input'|'output' $direction
   *   The direction.
   *
   * @return array<string, mixed>
   *   The live schema.
   */
  private function buildLive(FlowDropWorkflowInterface $workflow, array $ports, string $direction): array {
    $visited = [];
    return $this->builder->build($workflow, $ports, $direction, $visited);
  }

}
