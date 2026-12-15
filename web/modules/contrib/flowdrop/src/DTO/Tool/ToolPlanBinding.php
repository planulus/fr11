<?php

declare(strict_types=1);

namespace Drupal\flowdrop\DTO\Tool;

/**
 * Tools a caller supplies to ONE exposed tool port of a workflow it executes.
 *
 * The caller does not address consumer nodes inside the workflow; it addresses
 * the port the workflow exposes (by its exposure name), exactly as it addresses
 * an input port when it supplies input data. The plan builder resolves the port
 * to the node behind it — a ToolBox, or a consumer directly — and merges the
 * references into that node's tool set as if they had been wired there.
 *
 * `provenance` records who bound the tools: `{bound_by: parent, workflow_id,
 * node_id, execution_id}` for a parent WorkflowNode forwarding its wired set,
 * `{bound_by: api, uid}` for a permissioned PHP caller, `{bound_by: config,
 * ...}` for site configuration. It lands on every consumer the port feeds, so
 * the run record says where each tool came from.
 *
 * Serialisable: the binding rides on the trigger message of the run it is for
 * and is rebuilt when the pipeline is created, possibly in a queue worker.
 *
 * @internal
 *   Plan-shape detail shared by the execution service, the launcher, the
 *   orchestrators and the plan builder; not a stable API.
 */
final class ToolPlanBinding {

  /**
   * Constructs a ToolPlanBinding.
   *
   * @param string $port
   *   The exposed input port's exposure name.
   * @param list<ToolRef> $refs
   *   The tools to bind. May be empty: an explicit empty binding runs the port
   *   with no tools, exactly like no binding at all, but records that the
   *   caller decided so.
   * @param array<string, mixed> $provenance
   *   Who bound the tools; must carry a string `bound_by`.
   */
  public function __construct(
    public readonly string $port,
    public readonly array $refs,
    public readonly array $provenance,
  ) {
    if ($port === '') {
      throw new \InvalidArgumentException('A tool binding needs the exposed port name it binds to.');
    }
    $boundBy = $provenance['bound_by'] ?? NULL;
    if (!is_string($boundBy) || $boundBy === '') {
      throw new \InvalidArgumentException('A tool binding needs a bound_by provenance.');
    }
  }

  /**
   * The provenance's `bound_by` value.
   */
  public function boundBy(): string {
    $boundBy = $this->provenance['bound_by'] ?? '';
    return is_string($boundBy) ? $boundBy : '';
  }

  /**
   * The same binding with a provenance key set.
   *
   * @param string $key
   *   The provenance key.
   * @param mixed $value
   *   The value.
   */
  public function withProvenance(string $key, mixed $value): self {
    return new self($this->port, $this->refs, [$key => $value] + $this->provenance);
  }

  /**
   * Converts to a JSON-safe array.
   *
   * @return array{port: string, refs: list<array<string, mixed>>, provenance: array<string, mixed>}
   *   The array form.
   */
  public function toArray(): array {
    return [
      'port' => $this->port,
      'refs' => array_map(static fn (ToolRef $ref): array => $ref->toArray(), $this->refs),
      'provenance' => $this->provenance,
    ];
  }

  /**
   * Rebuilds a binding from its array form.
   *
   * @param array<string, mixed> $data
   *   The array produced by {@see toArray()}.
   *
   * @throws \InvalidArgumentException
   *   When the record is not a binding.
   */
  public static function fromArray(array $data): self {
    $port = $data['port'] ?? NULL;
    $rawRefs = $data['refs'] ?? [];
    $provenance = $data['provenance'] ?? NULL;
    if (!is_string($port) || !is_array($rawRefs) || !is_array($provenance)) {
      throw new \InvalidArgumentException('A tool binding needs a string port, a refs list and a provenance record.');
    }
    $refs = [];
    foreach ($rawRefs as $rawRef) {
      if (!is_array($rawRef)) {
        throw new \InvalidArgumentException('A tool binding holds a non-record ref.');
      }
      $refs[] = ToolRef::fromArray(self::stringKeyed($rawRef));
    }
    return new self($port, $refs, self::stringKeyed($provenance));
  }

  /**
   * Re-keys an array with string keys.
   *
   * @param array<mixed> $values
   *   The raw array.
   *
   * @return array<string, mixed>
   *   The same values, string-keyed.
   */
  private static function stringKeyed(array $values): array {
    $out = [];
    foreach ($values as $key => $value) {
      $out[(string) $key] = $value;
    }
    return $out;
  }

}
