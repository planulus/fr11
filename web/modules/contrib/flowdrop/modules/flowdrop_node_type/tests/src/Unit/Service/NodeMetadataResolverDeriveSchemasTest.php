<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_type\Unit\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use PHPUnit\Framework\TestCase;

/**
 * Tests deriveSchemas() gating of reserved config-schema-only params.
 *
 * A reserved config-schema-only param (dynamicInputs, dynamicOutputs, branches)
 * must be surfaced in configSchema ONLY when the node type entity opts in by
 * declaring the param configurable — so the editor stays in step with
 * ParameterResolver, which resolves those definitions only when the entity
 * marks them configurable. A plugin merely offering the capability in its
 * getParameterSchema() is not enough.
 *
 * deriveSchemas() uses no injected services, so it is exercised via reflection
 * on an instance built without the constructor.
 *
 * Covers spec-registry: SCH-2 (gate flags read from the entity only).
 * Covers spec-registry: SCH-3 (connectable/configurable schema split).
 *
 * @group flowdrop_node_type
 *
 * @phpstan-import-type PortSchema from NodeMetadataResolver
 * @phpstan-import-type SchemaPropertyMap from NodeMetadataResolver
 */
#[Group('flowdrop_node_type')]
#[CoversClass(NodeMetadataResolver::class)]
class NodeMetadataResolverDeriveSchemasTest extends TestCase {

  /**
   * Invokes the protected deriveSchemas() on a constructor-less instance.
   *
   * @param array<string, mixed> $parameterSchema
   *   The plugin parameter schema.
   * @param array<string, array<string, mixed>> $entityParameters
   *   The entity parameter configuration.
   *
   * @return array{inputSchema: PortSchema, configSchema: PortSchema, configDefaults: array<string, mixed>}
   *   The derived schemas, in deriveSchemas()'s own declared shape — the
   *   reflection boundary erases it, so the top-level keys are re-asserted
   *   here before the contract is restated for the analyser.
   */
  private function derive(array $parameterSchema, array $entityParameters): array {
    $resolver = (new \ReflectionClass(NodeMetadataResolver::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($resolver, 'deriveSchemas');
    $derived = $method->invoke($resolver, $parameterSchema, $entityParameters);
    $this->assertIsArray($derived);
    $this->assertArrayHasKey('inputSchema', $derived);
    $this->assertArrayHasKey('configSchema', $derived);
    $this->assertArrayHasKey('configDefaults', $derived);
    /** @var array{inputSchema: PortSchema, configSchema: PortSchema, configDefaults: array<string, mixed>} $derived */
    return $derived;
  }

  /**
   * A plugin schema offering dynamicInputs. Mirrors DynamicPortTrait output.
   *
   * @return array{type: 'object', properties: SchemaPropertyMap}
   *   A parameter schema with a dynamicInputs property.
   */
  private function schemaWithDynamicInputs(): array {
    return [
      'type' => 'object',
      'properties' => [
        'template' => ['type' => 'string', 'default' => ''],
        'dynamicInputs' => [
          'type' => 'array',
          'title' => 'Input Ports',
          'default' => [],
        ],
      ],
    ];
  }

  /**
   * The dynamicInputs param is not surfaced when not declared.
   *
   * The entity does not declare the param configurable.
   *
   * Covers spec-registry: SCH-5 (reserved param needs configurable opt-in).
   * Covers spec-registry: DYN-7 (dynamic port defs surface on opt-in only).
   */
  public function testDynamicInputsHiddenWhenEntityDoesNotOptIn(): void {
    $derived = $this->derive($this->schemaWithDynamicInputs(), [
      'template' => ['configurable' => TRUE, 'connectable' => FALSE],
      // No dynamicInputs entry: node type has not opted in.
    ]);

    $this->assertArrayNotHasKey(
      'dynamicInputs',
      $derived['configSchema']['properties'],
    );
    $this->assertArrayNotHasKey('dynamicInputs', $derived['configDefaults']);
    // A non-reserved param still resolves normally.
    $this->assertArrayHasKey('template', $derived['configSchema']['properties']);
  }

  /**
   * The dynamicInputs param is surfaced when declared configurable.
   *
   * Covers spec-registry: SCH-5 (reserved param never an input port).
   * Covers spec-registry: DYN-7 (dynamic port defs surface on opt-in only).
   */
  public function testDynamicInputsShownWhenEntityOptsIn(): void {
    $derived = $this->derive($this->schemaWithDynamicInputs(), [
      'template' => ['configurable' => TRUE, 'connectable' => FALSE],
      'dynamicInputs' => ['configurable' => TRUE, 'connectable' => FALSE, 'default' => []],
    ]);

    $this->assertArrayHasKey(
      'dynamicInputs',
      $derived['configSchema']['properties'],
    );
    // Reserved config-schema-only params never become input ports.
    $this->assertArrayNotHasKey(
      'dynamicInputs',
      $derived['inputSchema']['properties'],
    );
  }

  /**
   * A declared-but-not-configurable reserved param stays hidden.
   *
   * Covers spec-registry: SCH-5 (configurable FALSE keeps param hidden).
   * Covers spec-registry: DYN-7 (dynamic port defs surface on opt-in only).
   */
  public function testDynamicInputsHiddenWhenDeclaredNotConfigurable(): void {
    $derived = $this->derive($this->schemaWithDynamicInputs(), [
      'dynamicInputs' => ['configurable' => FALSE, 'connectable' => FALSE],
    ]);

    $this->assertArrayNotHasKey(
      'dynamicInputs',
      $derived['configSchema']['properties'],
    );
  }

  /**
   * A hidden reserved param is still surfaced when the entity opts in.
   *
   * The reserved config-only branch runs BEFORE the hidden check, so the
   * hidden marker never reaches a reserved param: an opted-in
   * `dynamicInputs` carrying `hidden: TRUE` still lands in configSchema. This
   * pins the precedence between SCH-4 and SCH-5 in the one direction where
   * they disagree.
   *
   * Covers spec-registry: SCH-4 (the hidden check runs after the reserved
   * branch, so it cannot suppress a reserved param).
   */
  public function testHiddenReservedParamStillSurfacedOnEntityOptIn(): void {
    $schema = $this->schemaWithDynamicInputs();
    $schema['properties']['dynamicInputs']['hidden'] = TRUE;
    $schema['properties']['dynamicInputs']['format'] = 'hidden';

    $derived = $this->derive($schema, [
      'dynamicInputs' => ['configurable' => TRUE, 'connectable' => FALSE],
    ]);

    $this->assertArrayHasKey(
      'dynamicInputs',
      $derived['configSchema']['properties'],
      'The hidden marker does not suppress an opted-in reserved param.',
    );
    // Still never an input port, hidden or not.
    $this->assertArrayNotHasKey('dynamicInputs', $derived['inputSchema']['properties']);
  }

  /**
   * An opted-in reserved param always gets a configDefaults entry.
   *
   * With no default on the entity and none in the plugin schema the entry is
   * still written, as `[]` — never omitted and never NULL, unlike an ordinary
   * configurable param (see testConfigDefaultsSkippedWhenEffectiveDefaultNull).
   *
   * Covers spec-registry: SCH-5 (reserved param default falls back to `[]`).
   */
  public function testReservedParamConfigDefaultFallsBackToEmptyArray(): void {
    $schema = [
      'type' => 'object',
      'properties' => [
        // No `default` key anywhere: not on the schema, not on the entity.
        'branches' => ['type' => 'array', 'title' => 'Branches'],
      ],
    ];

    $derived = $this->derive($schema, [
      'branches' => ['configurable' => TRUE, 'connectable' => FALSE],
    ]);

    $this->assertArrayHasKey('branches', $derived['configDefaults']);
    $this->assertSame([], $derived['configDefaults']['branches']);
  }

  /**
   * Plugin-declared gate flags are never read — but are not stripped either.
   *
   * A param whose plugin schema declares `connectable`/`required` but which
   * the entity does not declare at all appears in neither derived schema and
   * in neither required list: every gate flag defaults FALSE from the entity's
   * side. And because cleanPropertySchema() is a pass-through, the same keys
   * on a param the entity DOES surface survive verbatim into the served
   * schema — inert decoration no consumer may read.
   *
   * Covers spec-registry: SCH-2 (gate flags read from the entity only; plugin
   * copies are ignored, not stripped).
   */
  public function testPluginDeclaredGateFlagsAreIgnoredButNotStripped(): void {
    $schema = [
      'type' => 'object',
      'properties' => [
        'undeclared' => [
          'type' => 'string',
          'connectable' => TRUE,
          'required' => TRUE,
        ],
        'surfaced' => [
          'type' => 'string',
          'connectable' => TRUE,
          'configurable' => TRUE,
          'required' => TRUE,
        ],
      ],
    ];

    $derived = $this->derive($schema, [
      // No 'undeclared' entry at all; 'surfaced' is config-only per the entity.
      'surfaced' => ['configurable' => TRUE, 'connectable' => FALSE],
    ]);

    // The plugin's own claims buy the param nothing.
    $this->assertArrayNotHasKey('undeclared', $derived['inputSchema']['properties']);
    $this->assertArrayNotHasKey('undeclared', $derived['configSchema']['properties']);
    $this->assertNotContains('undeclared', $derived['inputSchema']['required']);
    $this->assertNotContains('undeclared', $derived['configSchema']['required']);

    // The entity's word alone decides: config-only, and not required.
    $this->assertArrayHasKey('surfaced', $derived['configSchema']['properties']);
    $this->assertArrayNotHasKey('surfaced', $derived['inputSchema']['properties']);
    $this->assertNotContains('surfaced', $derived['configSchema']['required']);

    // The ignored keys are carried through verbatim, not removed.
    $served = $derived['configSchema']['properties']['surfaced'];
    $this->assertTrue($served['connectable'] ?? NULL);
    $this->assertTrue($served['required'] ?? NULL);
  }

  /**
   * A plain connectable param with no exposure config stays exposed (no flag).
   *
   * Covers spec-registry: EXPO-7 (divergent-only, no flag when exposed).
   */
  public function testConnectableParamExposedByDefaultWhenUnset(): void {
    $schema = [
      'type' => 'object',
      'properties' => ['value' => ['type' => 'string']],
    ];
    $derived = $this->derive($schema, [
      'value' => ['connectable' => TRUE],
    ]);

    $this->assertArrayHasKey('value', $derived['inputSchema']['properties']);
    // Exposed is the default, so the lean schema carries no flag.
    $this->assertArrayNotHasKey(
      'x-exposed-by-default',
      $derived['inputSchema']['properties']['value'],
    );
  }

  /**
   * Entity `exposed_by_default => FALSE` writes the schema flag on the port.
   *
   * Covers spec-registry: EXPO-7 (config FALSE materializes the x-flag).
   */
  public function testConnectableParamNotExposedWritesSchemaFlag(): void {
    $schema = [
      'type' => 'object',
      'properties' => ['value' => ['type' => 'string']],
    ];
    $derived = $this->derive($schema, [
      'value' => ['connectable' => TRUE, 'exposed_by_default' => FALSE],
    ]);

    $this->assertFalse(
      $derived['inputSchema']['properties']['value']['x-exposed-by-default'] ?? NULL,
    );
  }

  /**
   * The entity exposure setting decides; a plugin declaration is ignored.
   *
   * Exposure is config-only: with the node type entity setting
   * `exposed_by_default => TRUE`, the port is exposed (no flag) even though the
   * plugin schema ships `x-exposed-by-default: false`.
   *
   * Covers spec-registry: EXPO-7 (destructive-on-TRUE unsets the x-flag).
   */
  public function testEntityExposureOverridesSchemaDeclaration(): void {
    $schema = [
      'type' => 'object',
      'properties' => [
        'value' => ['type' => 'string', 'x-exposed-by-default' => FALSE],
      ],
    ];
    $derived = $this->derive($schema, [
      'value' => ['connectable' => TRUE, 'exposed_by_default' => TRUE],
    ]);

    $this->assertArrayNotHasKey(
      'x-exposed-by-default',
      $derived['inputSchema']['properties']['value'],
    );
  }

  /**
   * With no entity override, a plugin exposure declaration is ignored.
   *
   * The plugin schema's `x-exposed-by-default` is a form-time suggestion only;
   * derived metadata resolves exposure from config alone, so an unset entity
   * flag leaves the port exposed (no flag) regardless of the plugin schema.
   *
   * Covers spec-registry: EXPO-7 (anything but config FALSE unsets flag).
   */
  public function testSchemaExposureIgnoredWhenEntityUnset(): void {
    $schema = [
      'type' => 'object',
      'properties' => [
        'value' => ['type' => 'string', 'x-exposed-by-default' => FALSE],
      ],
    ];
    $derived = $this->derive($schema, [
      'value' => ['connectable' => TRUE],
    ]);

    $this->assertArrayNotHasKey(
      'x-exposed-by-default',
      $derived['inputSchema']['properties']['value'],
    );
  }

  /**
   * A `format: hidden` param is dropped from both derived schemas.
   *
   * Hidden parameters are injected by the runtime and must never surface as
   * input ports or config options — even when the entity marks them
   * connectable and configurable, the hidden marker wins.
   *
   * Covers spec-registry: SCH-4 (format hidden dropped from both schemas).
   */
  public function testFormatHiddenParamDroppedFromBothSchemas(): void {
    $schema = [
      'type' => 'object',
      'properties' => [
        'visible' => ['type' => 'string'],
        'secret' => ['type' => 'string', 'format' => 'hidden', 'default' => 'x'],
      ],
    ];
    $derived = $this->derive($schema, [
      'visible' => ['connectable' => TRUE, 'configurable' => TRUE],
      'secret' => ['connectable' => TRUE, 'configurable' => TRUE],
    ]);

    $this->assertArrayNotHasKey('secret', $derived['inputSchema']['properties']);
    $this->assertArrayNotHasKey('secret', $derived['configSchema']['properties']);
    $this->assertArrayNotHasKey('secret', $derived['configDefaults']);
    // The sibling param resolves normally into both schemas.
    $this->assertArrayHasKey('visible', $derived['inputSchema']['properties']);
    $this->assertArrayHasKey('visible', $derived['configSchema']['properties']);
  }

  /**
   * A `hidden: TRUE` param is dropped from both derived schemas.
   *
   * The boolean marker is the second spelling of the same contract as
   * `format: hidden`; a falsy marker does not hide.
   *
   * Covers spec-registry: SCH-4 (hidden TRUE dropped from both schemas).
   */
  public function testHiddenTrueParamDroppedFromBothSchemas(): void {
    $schema = [
      'type' => 'object',
      'properties' => [
        'ghost' => ['type' => 'string', 'hidden' => TRUE],
        'declared' => ['type' => 'string', 'hidden' => FALSE],
      ],
    ];
    $derived = $this->derive($schema, [
      'ghost' => ['connectable' => TRUE, 'configurable' => TRUE],
      'declared' => ['connectable' => TRUE, 'configurable' => TRUE],
    ]);

    $this->assertArrayNotHasKey('ghost', $derived['inputSchema']['properties']);
    $this->assertArrayNotHasKey('ghost', $derived['configSchema']['properties']);
    // `hidden: FALSE` is not hidden.
    $this->assertArrayHasKey('declared', $derived['inputSchema']['properties']);
    $this->assertArrayHasKey('declared', $derived['configSchema']['properties']);
  }

  /**
   * A required connectable-only param is required via the input schema.
   *
   * With no config fallback (not configurable), the wire is the only way to
   * satisfy the param, so it lands in inputSchema.required — and nothing lands
   * in configSchema.required.
   *
   * Covers spec-registry: SCH-6 (required && !configurable → input required).
   */
  public function testRequiredConnectableOnlyParamRequiredViaInput(): void {
    $schema = [
      'type' => 'object',
      'properties' => ['value' => ['type' => 'string']],
    ];
    $derived = $this->derive($schema, [
      'value' => ['connectable' => TRUE, 'required' => TRUE],
    ]);

    $this->assertSame(['value'], $derived['inputSchema']['required']);
    $this->assertSame([], $derived['configSchema']['required']);
  }

  /**
   * A required configurable-only param is required via the config schema.
   *
   * With no wire fallback (not connectable), the config form is the only way
   * to satisfy the param, so it lands in configSchema.required only.
   *
   * Covers spec-registry: SCH-6 (required && !connectable → config required).
   */
  public function testRequiredConfigurableOnlyParamRequiredViaConfig(): void {
    $schema = [
      'type' => 'object',
      'properties' => ['value' => ['type' => 'string']],
    ];
    $derived = $this->derive($schema, [
      'value' => ['configurable' => TRUE, 'required' => TRUE],
    ]);

    $this->assertSame([], $derived['inputSchema']['required']);
    $this->assertSame(['value'], $derived['configSchema']['required']);
  }

  /**
   * A required both-ways param is required in NEITHER derived schema.
   *
   * Each side sees the other as a fallback: the input requirement is waived
   * because config can supply the value, and the config requirement is waived
   * because a wire can. The param still appears in both property sets.
   *
   * Covers spec-registry: SCH-6 (both flags waive both required lists).
   */
  public function testRequiredBothWaysParamRequiredNowhere(): void {
    $schema = [
      'type' => 'object',
      'properties' => ['value' => ['type' => 'string']],
    ];
    $derived = $this->derive($schema, [
      'value' => [
        'connectable' => TRUE,
        'configurable' => TRUE,
        'required' => TRUE,
      ],
    ]);

    $this->assertArrayHasKey('value', $derived['inputSchema']['properties']);
    $this->assertArrayHasKey('value', $derived['configSchema']['properties']);
    $this->assertSame([], $derived['inputSchema']['required']);
    $this->assertSame([], $derived['configSchema']['required']);
  }

  /**
   * A non-required param never enters either required list.
   *
   * Covers spec-registry: SCH-6 (required FALSE emits nothing).
   */
  public function testNonRequiredParamEntersNeitherRequiredList(): void {
    $schema = [
      'type' => 'object',
      'properties' => ['value' => ['type' => 'string']],
    ];
    $derived = $this->derive($schema, [
      'value' => ['connectable' => TRUE, 'configurable' => TRUE],
    ]);

    $this->assertSame([], $derived['inputSchema']['required']);
    $this->assertSame([], $derived['configSchema']['required']);
  }

  /**
   * ConfigDefaults carries configurable params with a non-NULL default.
   *
   * The effective default follows the entity-wins chain: the entity default
   * shadows the schema default, and a schema-only default still qualifies.
   *
   * Covers spec-registry: CFG-18 (configurable + non-NULL default emits).
   */
  public function testConfigDefaultsEmittedForConfigurableNonNullDefault(): void {
    $schema = [
      'type' => 'object',
      'properties' => [
        'entity_wins' => ['type' => 'string', 'default' => 'schema_loses'],
        'schema_only' => ['type' => 'string', 'default' => 'schema_wins'],
      ],
    ];
    $derived = $this->derive($schema, [
      'entity_wins' => ['configurable' => TRUE, 'default' => 'entity_wins'],
      'schema_only' => ['configurable' => TRUE],
    ]);

    $this->assertSame(
      ['entity_wins' => 'entity_wins', 'schema_only' => 'schema_wins'],
      $derived['configDefaults'],
    );
  }

  /**
   * A configurable param with a NULL effective default emits no entry.
   *
   * The bag key is written only when the effective default is non-NULL —
   * a param with no default anywhere stays out of `configDefaults` even
   * though it appears in the config schema.
   *
   * Covers spec-registry: CFG-18 (NULL effective default emits nothing).
   */
  public function testConfigDefaultsSkippedWhenEffectiveDefaultNull(): void {
    $schema = [
      'type' => 'object',
      'properties' => ['no_default' => ['type' => 'string']],
    ];
    $derived = $this->derive($schema, [
      'no_default' => ['configurable' => TRUE],
    ]);

    $this->assertArrayHasKey('no_default', $derived['configSchema']['properties']);
    $this->assertSame([], $derived['configDefaults']);
  }

  /**
   * A non-configurable param never emits a `configDefaults` entry.
   *
   * A connectable-only param can carry a default for the runtime cascade,
   * but `configDefaults` seeds the CONFIG form — no config surface, no
   * entry, regardless of the default's value.
   *
   * Covers spec-registry: CFG-18 (configurable gate, default alone not enough).
   */
  public function testConfigDefaultsSkippedWhenNotConfigurable(): void {
    $schema = [
      'type' => 'object',
      'properties' => ['wire_only' => ['type' => 'string', 'default' => 'has_default']],
    ];
    $derived = $this->derive($schema, [
      'wire_only' => ['connectable' => TRUE, 'default' => 'entity_default'],
    ]);

    $this->assertArrayHasKey('wire_only', $derived['inputSchema']['properties']);
    $this->assertSame([], $derived['configDefaults']);
  }

  /**
   * Regression guard: gateway `branches` still surface when opted in.
   *
   * Covers spec-registry: SCH-5 (branches follow the same opt-in gate).
   */
  public function testBranchesShownForGatewayNodeType(): void {
    $schema = [
      'type' => 'object',
      'properties' => [
        'branches' => ['type' => 'array', 'title' => 'Branches', 'default' => []],
      ],
    ];
    $derived = $this->derive($schema, [
      'branches' => ['configurable' => TRUE, 'connectable' => FALSE, 'default' => []],
    ]);

    $this->assertArrayHasKey('branches', $derived['configSchema']['properties']);
  }

}
