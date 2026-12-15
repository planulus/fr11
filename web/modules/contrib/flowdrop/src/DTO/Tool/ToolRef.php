<?php

declare(strict_types=1);

namespace Drupal\flowdrop\DTO\Tool;

/**
 * A serialisable reference to one tool a consumer may call.
 *
 * Tools are a typed argument of workflow execution: a consumer's tool set is
 * assembled once, when the run's pipeline is created, as a list of these
 * references (see {@see ToolPlan}), and hydrated into live
 * {@see ToolBindingInterface}s only when the consumer runs. A reference must
 * therefore survive a round trip through JSON — queue workers and interrupt
 * resumes rebuild the collection from the persisted plan, never from the
 * canvas.
 *
 * Two sources exist:
 *
 * - `node` — a node in the executing pipeline's own graph. Every tool an
 *   author wires with a tool edge is one of these.
 * - `external_node` — a node in ANOTHER workflow, handed to this run by its
 *   caller (a parent WorkflowNode, an API caller). It executes inside this
 *   run's pipeline like any other tool; only its definition comes from
 *   elsewhere. `pinnedArgs` carries the values of its inputs that were wired
 *   from the caller's graph, snapshotted when the caller bound it — the
 *   child has no upstream to resolve them from.
 *
 * `connected` records, per input port, which nodes feed it by data edge in
 * the ref's HOME graph (the graph the node id is resolved against). For a
 * `node` ref that is the run's own graph; for an `external_node` ref it is
 * the referenced workflow's. Callers that forward a tool into a child use it
 * to know what to snapshot, and the scheduler uses it to order the feeding
 * nodes before the forwarding node.
 *
 * @internal
 *   Plan-shape detail shared by the compiler, the orchestrators and the
 *   pipeline runtime; not a stable API.
 */
final class ToolRef {

  public const SOURCE_NODE = 'node';

  public const SOURCE_EXTERNAL_NODE = 'external_node';

  /**
   * Constructs a ToolRef.
   *
   * @param string $source
   *   One of the SOURCE_* constants.
   * @param string $nodeId
   *   The node id in the source graph.
   * @param string|null $workflowId
   *   The referenced workflow id for `external_node`; NULL for `node`.
   * @param array<string, mixed> $pinnedArgs
   *   Input values frozen by the caller (external refs only). Withheld from
   *   the model and always win at invocation, exactly like a wired input.
   * @param array<string, list<array{node_id: string, port: string}>> $connected
   *   Input ports fed by a data edge in the home graph, each with its feeding
   *   sources in authored order.
   */
  public function __construct(
    public readonly string $source,
    public readonly string $nodeId,
    public readonly ?string $workflowId = NULL,
    public readonly array $pinnedArgs = [],
    public readonly array $connected = [],
  ) {
    if (!in_array($source, [self::SOURCE_NODE, self::SOURCE_EXTERNAL_NODE], TRUE)) {
      throw new \InvalidArgumentException(sprintf('Unknown tool reference source "%s".', $source));
    }
    if ($nodeId === '') {
      throw new \InvalidArgumentException('A tool reference needs a node id.');
    }
    if ($source === self::SOURCE_EXTERNAL_NODE && ($workflowId === NULL || $workflowId === '')) {
      throw new \InvalidArgumentException('An external tool reference needs the workflow id it points into.');
    }
  }

  /**
   * A tool that is a node of the executing graph.
   *
   * @param string $nodeId
   *   The node id.
   * @param array<string, list<array{node_id: string, port: string}>> $connected
   *   The node's data-fed input ports and their sources.
   */
  public static function node(string $nodeId, array $connected = []): self {
    return new self(self::SOURCE_NODE, $nodeId, NULL, [], $connected);
  }

  /**
   * A tool that is a node of another workflow, supplied by a caller.
   *
   * @param string $workflowId
   *   The workflow the node belongs to.
   * @param string $nodeId
   *   The node id in that workflow.
   * @param array<string, mixed> $pinnedArgs
   *   Values snapshotted by the caller for the node's wired inputs.
   * @param array<string, list<array{node_id: string, port: string}>> $connected
   *   The node's data-fed input ports and their sources, in its home graph.
   */
  public static function externalNode(string $workflowId, string $nodeId, array $pinnedArgs = [], array $connected = []): self {
    return new self(self::SOURCE_EXTERNAL_NODE, $nodeId, $workflowId, $pinnedArgs, $connected);
  }

  /**
   * Whether this tool lives in another workflow.
   */
  public function isExternal(): bool {
    return $this->source === self::SOURCE_EXTERNAL_NODE;
  }

  /**
   * The id under which the tool is known to the invoker and the job trail.
   *
   * A node of the executing graph keeps its own id. An external node is
   * qualified with its workflow, so it can never shadow (or be shadowed by)
   * a same-named node of the executing graph, and the job trail names where
   * it came from.
   */
  public function invokerId(): string {
    return $this->isExternal()
      ? $this->workflowId . '::' . $this->nodeId
      : $this->nodeId;
  }

  /**
   * The same reference with the given pinned args.
   *
   * @param array<string, mixed> $pinnedArgs
   *   The values to pin.
   */
  public function withPinnedArgs(array $pinnedArgs): self {
    return new self($this->source, $this->nodeId, $this->workflowId, $pinnedArgs, $this->connected);
  }

  /**
   * The names of the input ports the caller has pinned.
   *
   * @return list<string>
   *   The pinned port names.
   */
  public function pinnedNames(): array {
    return array_map('strval', array_keys($this->pinnedArgs));
  }

  /**
   * Converts to a JSON-safe array.
   *
   * @return array<string, mixed>
   *   The array form; `workflow_id`, `pinned_args` and `connected` are
   *   present only when set, so a plain node ref stays a two-key record.
   */
  public function toArray(): array {
    $out = [
      'source' => $this->source,
      'node_id' => $this->nodeId,
    ];
    if ($this->workflowId !== NULL) {
      $out['workflow_id'] = $this->workflowId;
    }
    if ($this->pinnedArgs !== []) {
      $out['pinned_args'] = $this->pinnedArgs;
    }
    if ($this->connected !== []) {
      $out['connected'] = $this->connected;
    }
    return $out;
  }

  /**
   * Rebuilds a reference from its array form.
   *
   * @param array<string, mixed> $data
   *   The array produced by {@see toArray()}.
   *
   * @throws \InvalidArgumentException
   *   When the record is not a tool reference.
   */
  public static function fromArray(array $data): self {
    $source = $data['source'] ?? NULL;
    $nodeId = $data['node_id'] ?? NULL;
    if (!is_string($source) || !is_string($nodeId)) {
      throw new \InvalidArgumentException('A tool reference needs a string source and node_id.');
    }
    $workflowId = $data['workflow_id'] ?? NULL;
    $pinned = $data['pinned_args'] ?? [];
    $connected = $data['connected'] ?? [];
    return new self(
      $source,
      $nodeId,
      is_string($workflowId) && $workflowId !== '' ? $workflowId : NULL,
      is_array($pinned) ? self::stringKeyed($pinned) : [],
      is_array($connected) ? self::connectedFromArray($connected) : [],
    );
  }

  /**
   * Narrows a decoded `connected` map to its declared shape.
   *
   * @param array<mixed> $raw
   *   The decoded value.
   *
   * @return array<string, list<array{node_id: string, port: string}>>
   *   The narrowed map; malformed entries are dropped.
   */
  private static function connectedFromArray(array $raw): array {
    $out = [];
    foreach ($raw as $port => $sources) {
      if (!is_array($sources)) {
        continue;
      }
      $list = [];
      foreach ($sources as $entry) {
        if (is_array($entry) && is_string($entry['node_id'] ?? NULL) && is_string($entry['port'] ?? NULL)) {
          $list[] = ['node_id' => $entry['node_id'], 'port' => $entry['port']];
        }
      }
      if ($list !== []) {
        $out[(string) $port] = $list;
      }
    }
    return $out;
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
