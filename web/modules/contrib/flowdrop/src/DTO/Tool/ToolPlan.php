<?php

declare(strict_types=1);

namespace Drupal\flowdrop\DTO\Tool;

/**
 * The tool set of every tool-consuming node in one run, decided once.
 *
 * Built when a pipeline is created — from the graph's tool edges, plus
 * whatever a caller bound to an exposed tool port — validated in the same
 * pass (non-consumer targets, passthrough cycles, duplicate leaf names), and
 * persisted on the pipeline. Orchestrators hydrate a consumer's entry into a
 * live {@see ToolCollectionInterface} right before the consumer runs; nothing
 * re-derives the set per job. The plan is the audit truth for the run: it
 * records which tools each consumer actually had and where each came from
 * (`provenance`), which the authored canvas alone can no longer say once a
 * caller can supply tools.
 *
 * Only genuine consumers have entries. A passthrough (ToolBox) forwards and is
 * flattened away; a node with no tool edges has no entry and hydrates to an
 * empty collection.
 *
 * Provenance entries are `{bound_by: edges|parent|api|config|none, ...}`. An
 * exposed tool port the caller left unbound records `bound_by: none` on every
 * consumer it would have fed — the component ran, with an empty set from that
 * port, and the record says so.
 *
 * Versioned (`v`) so a persisted plan from an older release is refused rather
 * than misread.
 *
 * @internal
 *   Plan-shape detail shared by the compiler, the orchestrators and the
 *   pipeline runtime; not a stable API.
 */
final class ToolPlan {

  public const VERSION = 1;

  public const BOUND_BY_EDGES = 'edges';

  public const BOUND_BY_PARENT = 'parent';

  public const BOUND_BY_API = 'api';

  public const BOUND_BY_CONFIG = 'config';

  public const BOUND_BY_NONE = 'none';

  /**
   * Constructs a ToolPlan.
   *
   * @param array<string, array{refs: list<ToolRef>, provenance: list<array<string, mixed>>, waits_for: list<string>}> $consumers
   *   Per-consumer entries keyed by node id.
   */
  public function __construct(
    private readonly array $consumers = [],
  ) {}

  /**
   * The plan with one consumer's entry set (replacing any existing one).
   *
   * @param string $consumerNodeId
   *   The consumer node id.
   * @param list<ToolRef> $refs
   *   The tools the consumer may call.
   * @param list<array<string, mixed>> $provenance
   *   Where the tools came from.
   * @param list<string> $waitsFor
   *   Tool readiness: the nodes of this graph feeding one of the consumer's
   *   tools' wired inputs; they complete before the consumer is scheduled.
   *   Decided once here, so every scheduler orders the same way.
   */
  public function withConsumer(string $consumerNodeId, array $refs, array $provenance, array $waitsFor = []): self {
    $consumers = $this->consumers;
    $consumers[$consumerNodeId] = [
      'refs' => array_values($refs),
      'provenance' => array_values($provenance),
      'waits_for' => array_values(array_unique($waitsFor)),
    ];
    return new self($consumers);
  }

  /**
   * The nodes a consumer waits for before it is schedulable (tool readiness).
   *
   * @return list<string>
   *   Node ids of this graph; empty when it has no entry or nothing to wait
   *   for.
   */
  public function getWaitsFor(string $consumerNodeId): array {
    return $this->consumers[$consumerNodeId]['waits_for'] ?? [];
  }

  /**
   * Whether the plan has an entry for a node.
   */
  public function hasConsumer(string $consumerNodeId): bool {
    return isset($this->consumers[$consumerNodeId]);
  }

  /**
   * The tools a consumer may call (empty when it has no entry).
   *
   * @return list<ToolRef>
   *   The references.
   */
  public function getRefs(string $consumerNodeId): array {
    return $this->consumers[$consumerNodeId]['refs'] ?? [];
  }

  /**
   * Where a consumer's tools came from (empty when it has no entry).
   *
   * @return list<array<string, mixed>>
   *   The provenance entries.
   */
  public function getProvenance(string $consumerNodeId): array {
    return $this->consumers[$consumerNodeId]['provenance'] ?? [];
  }

  /**
   * The node ids that have an entry.
   *
   * @return list<string>
   *   The consumer node ids.
   */
  public function consumerIds(): array {
    return array_map('strval', array_keys($this->consumers));
  }

  /**
   * Whether no consumer has an entry.
   */
  public function isEmpty(): bool {
    return $this->consumers === [];
  }

  /**
   * Converts to a JSON-safe array.
   *
   * @return array{v: int, consumers: array<string, array{refs: list<array<string, mixed>>, provenance: list<array<string, mixed>>, waits_for?: list<string>}>}
   *   The array form; `waits_for` is present only when non-empty.
   */
  public function toArray(): array {
    $consumers = [];
    foreach ($this->consumers as $id => $entry) {
      $consumers[$id] = [
        'refs' => array_map(static fn (ToolRef $ref): array => $ref->toArray(), $entry['refs']),
        'provenance' => $entry['provenance'],
      ];
      if ($entry['waits_for'] !== []) {
        $consumers[$id]['waits_for'] = $entry['waits_for'];
      }
    }
    return ['v' => self::VERSION, 'consumers' => $consumers];
  }

  /**
   * Rebuilds a plan from its array form.
   *
   * @param array<string, mixed> $data
   *   The array produced by {@see toArray()}.
   *
   * @throws \InvalidArgumentException
   *   When the version is not one this code reads, or an entry is malformed.
   */
  public static function fromArray(array $data): self {
    $version = $data['v'] ?? NULL;
    if ($version !== self::VERSION) {
      throw new \InvalidArgumentException(sprintf(
        'Unsupported tool plan version %s (this release reads v%d).',
        is_scalar($version) ? (string) $version : gettype($version),
        self::VERSION,
      ));
    }
    $rawConsumers = $data['consumers'] ?? [];
    if (!is_array($rawConsumers)) {
      throw new \InvalidArgumentException('A tool plan needs a consumers map.');
    }
    $consumers = [];
    foreach ($rawConsumers as $id => $entry) {
      if (!is_array($entry)) {
        throw new \InvalidArgumentException(sprintf('Tool plan entry for "%s" is not a record.', (string) $id));
      }
      $rawRefs = $entry['refs'] ?? [];
      $rawProvenance = $entry['provenance'] ?? [];
      if (!is_array($rawRefs) || !is_array($rawProvenance)) {
        throw new \InvalidArgumentException(sprintf('Tool plan entry for "%s" is malformed.', (string) $id));
      }
      $refs = [];
      foreach ($rawRefs as $rawRef) {
        if (!is_array($rawRef)) {
          throw new \InvalidArgumentException(sprintf('Tool plan entry for "%s" holds a non-record ref.', (string) $id));
        }
        $refs[] = ToolRef::fromArray(self::stringKeyed($rawRef));
      }
      $provenance = [];
      foreach ($rawProvenance as $rawEntry) {
        if (is_array($rawEntry)) {
          $provenance[] = self::stringKeyed($rawEntry);
        }
      }
      $rawWaits = $entry['waits_for'] ?? [];
      if (!is_array($rawWaits)) {
        throw new \InvalidArgumentException(sprintf('Tool plan entry for "%s" has a malformed waits_for list.', (string) $id));
      }
      $waitsFor = [];
      foreach ($rawWaits as $waitId) {
        if (is_string($waitId) && $waitId !== '') {
          $waitsFor[] = $waitId;
        }
      }
      $consumers[(string) $id] = ['refs' => $refs, 'provenance' => $provenance, 'waits_for' => $waitsFor];
    }
    return new self($consumers);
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
