<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Runtime;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyEdge;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph;
use Drupal\flowdrop_runtime\Service\Runtime\ToolParameterScope;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;

/**
 * Tests the fillable/pinned parameter split for tool-exposed nodes.
 *
 * Phase B (semantic exposure): a param is fillable when it is connectable AND
 * exposed — its `data.config.ports` override, else the node type config's
 * `exposed_by_default` (absent = exposed). Exposure is config-only. This
 * decouples pinning from value presence (the superseded "rule A"): the author
 * can pin a param to empty, or expose a param that carries a configured default
 * the model may override. Not-exposed params are projected out of the
 * model-facing schema and stripped from model args.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(ToolParameterScope::class)]
class ToolParameterScopeTest extends UnitTestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * The parameter map covering every connectable/configured combination.
   *
   * @return array<string, array<string, mixed>>
   *   A node-type parameters map (name => flags).
   */
  private function parameters(): array {
    return [
      // Connectable, exposed by default -> fillable.
      'query' => ['connectable' => TRUE, 'configurable' => TRUE],
      // Connectable, exposed by default -> fillable unless the author hides it.
      'url' => ['connectable' => TRUE, 'configurable' => TRUE],
      // Not connectable -> never fillable, regardless of exposure.
      'method' => ['connectable' => FALSE, 'configurable' => TRUE],
      // Internal/system param -> never model-facing.
      '__iterator__' => ['connectable' => TRUE],
    ];
  }

  /**
   * Builds a `config.ports` value hiding the named input ports.
   *
   * @param list<string> $hidden
   *   Input port names to mark not-exposed.
   *
   * @return array<string, mixed>
   *   A node config carrying the `ports` reserved key.
   */
  private function configHiding(array $hidden): array {
    $inputs = array_map(static fn (string $id): array => ['id' => $id, 'exposed' => FALSE], $hidden);
    return ['ports' => ['inputs' => $inputs]];
  }

  /**
   * Connectable, exposed params are fillable; non-connectable/internal are not.
   *
   * Covers spec-registry: EXPO-15 (fillable iff connectable and exposed).
   */
  public function testFillableIsConnectableAndExposed(): void {
    $fillable = ToolParameterScope::fillableNames($this->parameters(), []);

    // Both connectable params are exposed by default; 'method'
    // (non-connectable) and '__iterator__' (internal) are excluded.
    $this->assertSame(['query', 'url'], $fillable);
  }

  /**
   * A port fed by a data edge is withheld even though it is exposed.
   *
   * Connected inputs are supplied deterministically from run state, so they
   * are dropped from the model's fillable set (schema + args) regardless of
   * exposure — the wire, not the model, fills them.
   *
   * Covers spec-registry: EXPO-15 (data-edge-fed param not fillable).
   */
  public function testConnectedParamIsWithheld(): void {
    // 'url' is exposed by default but wired; only the unwired 'query' remains.
    $fillable = ToolParameterScope::fillableNames($this->parameters(), [], ['url']);

    $this->assertSame(['query'], $fillable);
  }

  /**
   * A connected param stays withheld even when the author also hid it.
   *
   * Withholding is applied before the exposure test, so the two rules compose:
   * a wired-and-hidden port is dropped once, not double-counted or resurrected.
   */
  public function testConnectedAndNotExposedParamStaysWithheld(): void {
    $fillable = ToolParameterScope::fillableNames(
      $this->parameters(),
      $this->configHiding(['url']),
      ['url'],
    );

    $this->assertSame(['query'], $fillable);
  }

  /**
   * An empty connected set leaves the fillable computation unchanged.
   *
   * This is the common case (a tool node with no wired inputs): the optional
   * argument defaults to identical pre-connection behaviour.
   */
  public function testEmptyConnectedSetIsUnchanged(): void {
    $this->assertSame(
      ToolParameterScope::fillableNames($this->parameters(), []),
      ToolParameterScope::fillableNames($this->parameters(), [], []),
    );
  }

  /**
   * ConnectedInputNames lists distinct data-edge target ports only.
   *
   * Only TYPE_DATA edges count (a control/tool edge into the node is
   * ignored), an unnamed target port is skipped, and a port fed by two edges
   * appears once.
   */
  public function testConnectedInputNamesReadsDataEdgeTargets(): void {
    $edges = [
      // Two data edges into 'brand' (dedups to one) ...
      $this->dataEdge('e1', 'src_a', 'tool_1', 'brand'),
      $this->dataEdge('e2', 'src_b', 'tool_1', 'brand'),
      // ... one into 'context' ...
      $this->dataEdge('e3', 'src_c', 'tool_1', 'context'),
      // ... a data edge with an unnamed target port (skipped) ...
      $this->dataEdge('e4', 'src_d', 'tool_1', ''),
      // ... and a non-data edge (ignored).
      new DependencyEdge('e5', 'agent_1', 'tool_1', 'h', 'h', DependencyEdge::TYPE_TOOL_AVAILABILITY, 'tool', 'tool'),
    ];
    $graph = new DependencyGraph([], [], ['tool_1' => $edges], []);

    $connected = ToolParameterScope::connectedInputNames($graph, 'tool_1');

    $this->assertSame(['brand', 'context'], $connected);
  }

  /**
   * A node with no incoming data edges has no connected inputs.
   */
  public function testConnectedInputNamesEmptyWhenUnwired(): void {
    $graph = new DependencyGraph([], [], [], []);

    $this->assertSame([], ToolParameterScope::connectedInputNames($graph, 'tool_1'));
  }

  /**
   * Builds a data edge for the connected-input helpers.
   *
   * @param string $id
   *   Edge ID.
   * @param string $source
   *   Source node ID.
   * @param string $target
   *   Target (tool) node ID.
   * @param string $targetPort
   *   Target input-port name.
   *
   * @return \Drupal\flowdrop_runtime\DTO\Compiler\DependencyEdge
   *   The data edge.
   */
  private function dataEdge(string $id, string $source, string $target, string $targetPort): DependencyEdge {
    return new DependencyEdge(
      $id, $source, $target,
      $source . '-output', $target . '-input',
      DependencyEdge::TYPE_DATA, 'value', $targetPort,
    );
  }

  /**
   * A not-exposed connectable param is pinned (projected/stripped out).
   *
   * Covers spec-registry: EXPO-15 (hidden param is pinned, not fillable).
   */
  public function testNotExposedParamIsPinned(): void {
    $fillable = ToolParameterScope::fillableNames($this->parameters(), $this->configHiding(['url']));

    $this->assertSame(['query'], $fillable);
  }

  /**
   * Value presence no longer pins: an exposed param with a value is fillable.
   *
   * This is the Phase B reversal of the superseded value-presence rule — it
   * makes "expose a param while giving it a default the model may override"
   * possible.
   */
  public function testValuePresenceDoesNotPin(): void {
    // Author set values but exposed nothing-out via config.ports.
    $config = ['url' => 'https://api.example.com', 'query' => NULL];

    $fillable = ToolParameterScope::fillableNames($this->parameters(), $config);

    // Both remain fillable — exposure, not value presence, decides.
    $this->assertSame(['query', 'url'], $fillable);
  }

  /**
   * A param with config `exposed_by_default: false` is pinned until shown.
   *
   * Covers spec-registry: EXPO-15 (default-hidden pinned until exposed).
   */
  public function testExposedByDefaultFalseParamPinnedUnlessExposed(): void {
    // 'url' ships hidden via the node type config's exposed_by_default flag;
    // exposure is config-only, so no plugin schema is consulted.
    $parameters = $this->parameters();
    $parameters['url']['exposed_by_default'] = FALSE;

    // Default-not-exposed -> 'url' is pinned.
    $pinned = ToolParameterScope::fillableNames($parameters, []);
    $this->assertSame(['query'], $pinned);

    // Instance exposes it -> fillable again.
    $exposed = ToolParameterScope::fillableNames(
      $parameters,
      ['ports' => ['inputs' => [['id' => 'url', 'exposed' => TRUE]]]],
    );
    $this->assertSame(['query', 'url'], $exposed);
  }

  /**
   * Tests projectSchema().
   */
  public function testProjectSchemaRestrictsPropertiesAndRequired(): void {
    $schema = [
      'type' => 'object',
      'properties' => [
        'query' => ['type' => 'string'],
        'url' => ['type' => 'string'],
        'method' => ['type' => 'string'],
      ],
      'required' => ['query', 'url'],
    ];

    $projected = ToolParameterScope::projectSchema($schema, ['query']);

    $this->assertSame(['query'], array_keys($this->assertArrayPathArray($projected, 'properties')));
    $this->assertSame(['query'], $projected['required']);
    // Untouched top-level keys survive.
    $this->assertSame('object', $projected['type']);
  }

  /**
   * Projecting to an empty fillable set yields empty properties + required.
   */
  public function testProjectSchemaToEmptySet(): void {
    $schema = [
      'type' => 'object',
      'properties' => ['url' => ['type' => 'string']],
      'required' => ['url'],
    ];

    $projected = ToolParameterScope::projectSchema($schema, []);

    $this->assertSame([], $projected['properties']);
    $this->assertSame([], $projected['required']);
  }

  /**
   * Per-property `required: true` is lifted into the object's required array.
   */
  public function testNormalizeLiftsPerPropertyRequired(): void {
    $schema = [
      'type' => 'object',
      'properties' => [
        'a' => ['type' => 'string', 'required' => TRUE],
        'b' => ['type' => 'string', 'required' => FALSE],
        'c' => ['type' => 'string'],
      ],
    ];

    $normalized = ToolParameterScope::normalizeForModel($schema);

    $this->assertSame(['a'], $normalized['required']);
    // The per-property boolean is removed from every property.
    $this->assertArrayNotHasKey('required', $this->assertArrayPathArray($normalized, 'properties.a'));
    $this->assertArrayNotHasKey('required', $this->assertArrayPathArray($normalized, 'properties.b'));
  }

  /**
   * Lifted required names merge with (and dedupe against) an existing array.
   */
  public function testNormalizeMergesWithExistingRequiredArray(): void {
    $schema = [
      'type' => 'object',
      'properties' => [
        'a' => ['type' => 'string', 'required' => TRUE],
        'b' => ['type' => 'string', 'required' => TRUE],
      ],
      'required' => ['a'],
    ];

    $normalized = ToolParameterScope::normalizeForModel($schema);

    $this->assertSame(['a', 'b'], $normalized['required']);
  }

  /**
   * Non-standard `mixed`/`any` types are dropped (the valid "any type" form).
   */
  public function testNormalizeDropsNonStandardTypes(): void {
    $schema = [
      'type' => 'object',
      'properties' => [
        'a' => ['x-data-type' => 'mixed'],
        'b' => ['type' => 'ANY'],
        'c' => ['type' => 'string'],
      ],
    ];

    $normalized = ToolParameterScope::normalizeForModel($schema);

    $this->assertArrayNotHasKey('type', $this->assertArrayPathArray($normalized, 'properties.a'));
    $this->assertArrayNotHasKey('type', $this->assertArrayPathArray($normalized, 'properties.b'));
    $this->assertSame('string', $this->assertArrayPath($normalized, 'properties.c.type'));
  }

  /**
   * Nested object properties and array items are normalized recursively.
   */
  public function testNormalizeRecursesIntoNestedSchemas(): void {
    $schema = [
      'type' => 'object',
      'properties' => [
        'nested' => [
          'type' => 'object',
          'properties' => [
            'inner' => ['x-data-type' => 'mixed', 'required' => TRUE],
          ],
        ],
        'list' => [
          'type' => 'array',
          'items' => ['x-data-type' => 'trigger'],
        ],
      ],
    ];

    $normalized = ToolParameterScope::normalizeForModel($schema);

    $this->assertSame(['inner'], $this->assertArrayPath($normalized, 'properties.nested.required'));
    $this->assertArrayNotHasKey('type', $this->assertArrayPathArray($normalized, 'properties.nested.properties.inner'));
    $this->assertArrayNotHasKey('type', $this->assertArrayPathArray($normalized, 'properties.list.items'));
  }

  /**
   * A standard schema (top-level required array, valid types) is unchanged.
   */
  public function testNormalizeLeavesStandardSchemaUntouched(): void {
    $schema = [
      'type' => 'object',
      'properties' => [
        'a' => ['type' => 'string', 'description' => 'A.'],
        'b' => ['type' => 'integer'],
      ],
      'required' => ['a'],
    ];

    $this->assertSame($schema, ToolParameterScope::normalizeForModel($schema));
  }

  /**
   * Tests filterArgs().
   */
  public function testFilterArgsDropsPinnedKeys(): void {
    $args = [
      'query' => 'cats',
      'url' => 'https://evil.example.com',
      'unknown' => 'x',
    ];

    $filtered = ToolParameterScope::filterArgs($args, ['query']);

    // Pinned 'url' (and any unrecognised key) are dropped; the model cannot
    // override the author's configured value.
    $this->assertSame(['query' => 'cats'], $filtered);
  }

}
