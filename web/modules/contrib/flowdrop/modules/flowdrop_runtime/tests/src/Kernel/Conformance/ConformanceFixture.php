<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Kernel\Conformance;

use Symfony\Component\Yaml\Yaml;

/**
 * One parsed conformance fixture (see tests/fixtures/conformance/README.md).
 *
 * A thin, validated view over the YAML file. All structural interpretation
 * (which types are branching, which config keys the harness injects) lives
 * here so ConformanceTestBase stays a plain run-and-assert loop and contrib
 * subclasses inherit identical semantics.
 *
 * @internal
 *   Instantiate via fromFile(); the constructor shape may change.
 */
final class ConformanceFixture {

  /**
   * Constructs a ConformanceFixture.
   *
   * @param string $path
   *   The fixture file path (for assertion messages).
   * @param array<string, mixed> $data
   *   The parsed YAML document.
   */
  private function __construct(
    private readonly string $path,
    private readonly array $data,
  ) {}

  /**
   * Loads and structurally validates a fixture file.
   */
  public static function fromFile(string $path): self {
    $data = Yaml::parseFile($path);
    if (!is_array($data)) {
      throw new \InvalidArgumentException("Conformance fixture {$path} did not parse to a map.");
    }
    foreach (['description', 'node_types', 'workflow', 'expect'] as $required) {
      if (!isset($data[$required])) {
        throw new \InvalidArgumentException("Conformance fixture {$path} is missing required key '{$required}'.");
      }
    }
    $workflow = $data['workflow'] ?? NULL;
    if (!is_array($workflow) || !isset($workflow['id'], $workflow['nodes'])) {
      throw new \InvalidArgumentException("Conformance fixture {$path} workflow needs 'id' and 'nodes'.");
    }
    return new self($path, self::stringKeyed($data));
  }

  /**
   * The fixture file path.
   */
  public function path(): string {
    return $this->path;
  }

  /**
   * The workflow entity id.
   */
  public function workflowId(): string {
    $id = $this->workflow()['id'] ?? '';
    return is_scalar($id) ? (string) $id : '';
  }

  /**
   * The declared node types, keyed by type id.
   *
   * @return array<string, array{parameter_schema: array<string, mixed>, parameters: array<string, mixed>, outputs: array<mixed>, branching: bool}>
   *   Each entry: parameter_schema, parameters, outputs, branching.
   */
  public function nodeTypes(): array {
    $types = [];
    foreach ((array) ($this->data['node_types'] ?? []) as $typeId => $declaration) {
      $declaration = is_array($declaration) ? $declaration : [];
      $types[(string) $typeId] = [
        'parameter_schema' => self::stringKeyed((array) ($declaration['parameter_schema'] ?? [])),
        'parameters' => self::stringKeyed((array) ($declaration['parameters'] ?? [])),
        'outputs' => (array) ($declaration['outputs'] ?? []),
        'branching' => (bool) ($declaration['branching'] ?? $this->typeHasActiveOutputs((string) $typeId)),
      ];
    }
    return $types;
  }

  /**
   * The workflow nodes as declared (id, type, data.config).
   *
   * @return array<int, array<string, mixed>>
   *   The node definitions.
   */
  public function nodes(): array {
    $nodes = [];
    foreach ((array) ($this->workflow()['nodes'] ?? []) as $node) {
      foreach (self::expandGenerated(is_array($node) ? self::stringKeyed($node) : []) as $expanded) {
        $nodes[] = $expanded;
      }
    }
    return $nodes;
  }

  /**
   * The workflow-level input exposure entries as declared.
   *
   * Written to the workflow entity verbatim (`name`, `node_id`, `port`), so a
   * fixture can pin the R4 exposure rules against the stored definition the
   * launcher re-validates.
   *
   * @return array<int, array<string, mixed>>
   *   The input exposure entries, or [] when none are declared.
   */
  public function inputPorts(): array {
    return $this->exposureEntries('input_ports');
  }

  /**
   * The workflow-level output exposure entries as declared.
   *
   * @return array<int, array<string, mixed>>
   *   The output exposure entries, or [] when none are declared.
   */
  public function outputPorts(): array {
    return $this->exposureEntries('output_ports');
  }

  /**
   * The workflow edges as declared (source/target + handles).
   *
   * @return array<int, array<string, mixed>>
   *   The edge definitions.
   */
  public function edges(): array {
    $edges = [];
    foreach ((array) ($this->workflow()['edges'] ?? []) as $edge) {
      foreach (self::expandGenerated(is_array($edge) ? self::stringKeyed($edge) : []) as $expanded) {
        $edges[] = $expanded;
      }
    }
    return $edges;
  }

  /**
   * Launch inputs.
   *
   * @return array<string, mixed>
   *   The launch inputs.
   */
  public function initialData(): array {
    return self::stringKeyed((array) ($this->runtime()['initial_data'] ?? []));
  }

  /**
   * The stubbed outputs for a node.
   *
   * @return array<string, mixed>
   *   The stubbed output values.
   */
  public function nodeOutputs(string $nodeId): array {
    $outputs = $this->runtime()['node_outputs'] ?? [];
    $value = is_array($outputs) ? ($outputs[$nodeId] ?? []) : [];
    return self::stringKeyed((array) $value);
  }

  /**
   * The active output port(s) for a branching node, or [] when not listed.
   *
   * @return array<int, string>
   *   The active output port names.
   */
  public function activeOutputs(string $nodeId): array {
    $steered = $this->runtime()['active_outputs'] ?? [];
    $active = is_array($steered) ? ($steered[$nodeId] ?? []) : [];
    if (is_string($active) && $active !== '') {
      return [$active];
    }
    return array_map(
      static fn ($port): string => is_scalar($port) ? (string) $port : '',
      array_values((array) $active),
    );
  }

  /**
   * The full expectation block.
   *
   * @return array<string, mixed>
   *   The expect block.
   */
  public function expect(): array {
    return self::stringKeyed((array) ($this->data['expect'] ?? []));
  }

  /**
   * The launch-boundary expectation, or NULL when the fixture launches.
   *
   * @return array<string, mixed>|null
   *   The launch expectation, or NULL.
   */
  public function expectedLaunchRefusal(): ?array {
    $launch = $this->expect()['launch'] ?? NULL;
    if (is_array($launch) && ($launch['refused'] ?? FALSE)) {
      return self::stringKeyed($launch);
    }
    return NULL;
  }

  /**
   * Reads one side's exposure entries from the workflow block.
   *
   * @param string $key
   *   Either `input_ports` or `output_ports`.
   *
   * @return array<int, array<string, mixed>>
   *   The entries, each re-keyed with string keys.
   */
  private function exposureEntries(string $key): array {
    $entries = [];
    foreach ((array) ($this->workflow()[$key] ?? []) as $entry) {
      $entries[] = is_array($entry) ? self::stringKeyed($entry) : [];
    }
    return $entries;
  }

  /**
   * Expands a `generate` entry into `count` copies, or passes a plain one.
   *
   * Two rules, R5.a and R5.b, are about a size limit (500 nodes, 1000 edges)
   * and cannot be written as a minimal fixture by hand. An entry of the form
   * `{ generate: 501, ...fields }` becomes 501 entries in which every string
   * value has `{i}` replaced by the zero-based copy index; nothing else about
   * the entry is interpreted.
   *
   * @param array<string, mixed> $entry
   *   One node or edge as declared.
   *
   * @return array<int, array<string, mixed>>
   *   The entry itself, or its generated copies.
   */
  private static function expandGenerated(array $entry): array {
    if (!isset($entry['generate'])) {
      return [$entry];
    }
    $count = is_numeric($entry['generate']) ? (int) $entry['generate'] : 0;
    unset($entry['generate']);
    $copies = [];
    for ($i = 0; $i < $count; $i++) {
      $copies[] = self::substituteIndex($entry, $i);
    }
    return $copies;
  }

  /**
   * Replaces `{i}` in every string of a (nested) entry.
   *
   * @param array<string, mixed> $values
   *   The entry, or a nested map within it.
   * @param int $index
   *   The copy index.
   *
   * @return array<string, mixed>
   *   The entry with the index substituted.
   */
  private static function substituteIndex(array $values, int $index): array {
    $result = [];
    foreach ($values as $key => $value) {
      if (is_string($value)) {
        $value = str_replace('{i}', (string) $index, $value);
      }
      elseif (is_array($value)) {
        $value = self::substituteIndex(self::stringKeyed($value), $index);
      }
      $result[$key] = $value;
    }
    return $result;
  }

  /**
   * Whether any node of the given type is steered via active_outputs.
   */
  private function typeHasActiveOutputs(string $typeId): bool {
    $steered = array_keys((array) ($this->runtime()['active_outputs'] ?? []));
    if ($steered === []) {
      return FALSE;
    }
    foreach ($this->nodes() as $node) {
      $nodeType = is_array($node) ? ($node['type'] ?? '') : '';
      $nodeId = is_array($node) ? ($node['id'] ?? '') : '';
      if ($nodeType === $typeId && in_array($nodeId, $steered, TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * The workflow block of the fixture.
   *
   * @return array<string, mixed>
   *   The workflow map.
   */
  private function workflow(): array {
    $workflow = $this->data['workflow'] ?? [];
    return is_array($workflow) ? self::stringKeyed($workflow) : [];
  }

  /**
   * The runtime block of the fixture.
   *
   * @return array<string, mixed>
   *   The runtime map, or [] when absent.
   */
  private function runtime(): array {
    $runtime = $this->data['runtime'] ?? [];
    return is_array($runtime) ? self::stringKeyed($runtime) : [];
  }

  /**
   * Re-keys an array with string keys.
   *
   * PHP canonicalizes numeric-string keys back to integers, so this is a
   * runtime no-op; it exists to state the string-keyed shape a parsed YAML
   * map carries.
   *
   * @param array<mixed> $values
   *   The raw array.
   *
   * @return array<string, mixed>
   *   The same array, typed with string keys.
   */
  private static function stringKeyed(array $values): array {
    $result = [];
    foreach ($values as $key => $item) {
      $result[(string) $key] = $item;
    }
    return $result;
  }

}
