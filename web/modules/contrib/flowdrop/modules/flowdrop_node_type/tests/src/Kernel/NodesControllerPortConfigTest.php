<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_type\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop\Enum\PortDataType;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop_node_type\Controller\Api\NodesController;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Pins the port configuration the editor builds its type checker from.
 *
 * The editor seeds every declared type as compatible with itself and adds
 * nothing else, so a type accepts another only via an explicit compatibility
 * rule, and a type the payload never declares accepts nothing at all — not
 * even itself. Two families of port depend on getting that right:
 *
 * - Loopback inputs. ForEach, MemoryRead and Reason declare `loop_back` as
 *   `any`, which for a long while this endpoint did not serve, so the port the
 *   agent-loop pattern is built around reported every incoming edge as
 *   incompatible.
 * - Control ports. NodeMetadataResolver injects `trigger` inputs and outputs on
 *   nearly every node and a `tool` output on tool-exposed ones, and the editor
 *   types a gateway's branch ports as `trigger`. Neither type was served
 *   either, so no trigger, tool or branch edge was ever considered compatible.
 *
 * @group flowdrop_node_type
 */
#[CoversClass(NodesController::class)]
class NodesControllerPortConfigTest extends KernelTestBase {

  use FlowDropArrayAssertionsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_node_processor',
  ];

  /**
   * Lane ids served for compatibility only, no longer in the enum.
   *
   * A retired lane keeps one release of served-but-disabled compatibility so
   * that a port declared under the previous release stays wireable; see
   * NodesController::DATA_TYPE_ANY. Emptying this list is the 3.0.0 edit.
   */
  private const RETIRED_LANES = ['any'];

  /**
   * Lane ids the module's shipped port-shape plugins declare.
   *
   * A shape whose id is NOT in the enum is a lane the registry adds — `error`
   * is the standing case, worn by every node's reserved error output. Spelled
   * out here for the same reason as the retired lanes: so that a shape
   * arriving in the payload is a deliberate edit and not drift.
   */
  private const SHAPE_LANES = ['error'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('flowdrop_node_category');
    $this->installEntitySchema('flowdrop_node_type');
  }

  /**
   * Returns the decoded port configuration payload.
   *
   * @return array<string, mixed>
   *   The port config.
   */
  private function portConfig(): array {
    $controller = NodesController::create($this->container);
    $response = $controller->getPortConfiguration();
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

    $payload = $this->getJsonArray($response);
    return $this->assertArrayPathArray($payload, 'data');
  }

  /**
   * Rebuilds the compatibility map the editor derives from the payload.
   *
   * Mirrors PortCompatibilityChecker::buildCompatibilityMap() in the editor
   * library: seed each declared type as compatible with itself, then apply the
   * rules. The alias pass is omitted — this payload declares none, and
   * self::testNoTypeDeclaresAliases() keeps it that way, so that the model here
   * stays faithful.
   *
   * Note the seeding loop reads `dataTypes` unfiltered: a type served with
   * `enabled` FALSE is still compatible with itself, it is just not offered as
   * an author-pickable port type.
   *
   * @param array<string, mixed> $config
   *   The port config.
   *
   * @return array<string, list<string>>
   *   Source type id => the type ids it may connect to.
   */
  private static function compatibilityMap(array $config): array {
    $map = [];
    $dataTypes = $config['dataTypes'] ?? [];
    self::assertIsArray($dataTypes);
    foreach ($dataTypes as $dataType) {
      self::assertIsArray($dataType);
      $id = $dataType['id'] ?? NULL;
      self::assertIsString($id);
      $map[$id] = [$id];
    }
    $rules = $config['compatibilityRules'] ?? [];
    self::assertIsArray($rules);
    foreach ($rules as $rule) {
      self::assertIsArray($rule);
      $from = $rule['from'] ?? NULL;
      self::assertIsString($from);
      $to = $rule['to'] ?? NULL;
      self::assertIsString($to);
      $map[$from][] = $to;
    }

    return $map;
  }

  /**
   * The sink is `mixed`; `any` survives as a disabled deprecated spelling.
   *
   * They were one idea with two spellings and, worse, two behaviours: `any`
   * was the target of a rule from every other type and `mixed` was the
   * target of none, so an `any` port accepted a `string` wire and an
   * otherwise identical `mixed` port refused it. `any`'s only wearers in this
   * repo were the loopback ports, which are control sinks and now say
   * `trigger`.
   *
   * It is still SERVED, and this test is the pin on why: the editor builds
   * its compatibility map from this payload alone, so a lane the payload
   * omits is compatible with nothing. Dropping `any` outright would break
   * every edge on a third-party port, a `port_config` overlay or an fdnpm
   * consumer that still declares it — silently, on the one lane whose job
   * was to accept anything. Serving it `enabled` FALSE keeps those edges
   * drawable while offering nobody a new `any` port. Removed in 3.0.0, and
   * this test changes to assert its absence then.
   *
   * Covers spec-registry: SCH-36 (one lane vocabulary, one declaration
   * site) and spec-registry: SCH-38.a (a retired lane keeps a release of
   * served compatibility).
   */
  public function testTheSinkIsMixedAndAnyIsDeprecatedNotDropped(): void {
    $config = $this->portConfig();
    $dataTypes = $this->assertArrayPathList($config, 'dataTypes');
    $ids = array_column($dataTypes, 'id');

    $this->assertContains('mixed', $ids,
      'The sink must be served, or every unconstrained port is unknown to '
      . 'the editor and compatible with nothing.');
    $this->assertSame(PortDataType::SINK->value, $config['defaultDataType'],
      'An absent lane resolves to the sink (SCH-35), so the payload default '
      . 'must be the sink and not `string`.');

    $this->assertContains('any', $ids,
      '`any` must stay in the payload for one release: the editor knows only '
      . 'the lanes served here, so omitting it makes every edge on a port '
      . 'that still declares it incompatible.');
    $any = NULL;
    foreach ($dataTypes as $dataType) {
      if (($dataType['id'] ?? NULL) === 'any') {
        $any = $dataType;
      }
    }
    $this->assertIsArray($any);
    $this->assertFalse($any['enabled'] ?? NULL,
      '`any` is served for compatibility only and must never be offered as '
      . 'an author-pickable port type.');
    $description = $any['description'] ?? NULL;
    $this->assertIsString($description);
    $this->assertMatchesRegularExpression('/deprecated/i', $description,
      'A lane served only for compatibility must say so where an author or a '
      . 'client author would read it.');

    $this->assertNull(PortDataType::tryFrom('any'),
      'The deprecated spelling stays out of the enum — it is a payload '
      . 'compatibility entry, not a lane anything may newly declare.');
  }

  /**
   * The deprecated sink spelling connects in both directions, like the sink.
   *
   * An alias on `mixed` would not have done it: the editor's checker copies
   * an alias's OUTGOING set only, so a stale `any` INPUT would still refuse a
   * `string` wire — which is the half of the break that matters, since `any`
   * was worn by input ports. It therefore gets the same rule pair `mixed`
   * gets, and both go in 3.0.0.
   *
   * Covers spec-registry: SCH-38 (the control sink) and
   * spec-registry: SCH-38.a (the retired spelling keeps its rules).
   */
  public function testTheDeprecatedSinkSpellingIsWireableBothWays(): void {
    $config = $this->portConfig();
    $map = self::compatibilityMap($config);
    $ids = array_column($this->assertArrayPathList($config, 'dataTypes'), 'id');

    foreach ($ids as $id) {
      $this->assertIsString($id);
      if ($id === 'tool') {
        continue;
      }
      $this->assertContains('any', $map[$id],
        sprintf('A %s output must still be wireable into a stale `any` '
          . 'input.', $id));
      $this->assertContains($id, $map['any'],
        sprintf('A stale `any` output must still be wireable into a %s '
          . 'input.', $id));
    }
  }

  /**
   * Every lane is wireable into the sink AND out of it, except `tool`.
   *
   * The incoming direction is what `any` used to provide. The OUTGOING
   * direction is the half that never existed, and its absence is the shipped
   * defect: `mixed` is worn by outputs too — DataExtractor's result,
   * ForEach's item_result, StateStorage's value — so a rule set that only
   * lets things IN leaves those outputs wireable into nothing but another
   * sink. An alias of the control sink would not have fixed it either; the
   * editor's aliases copy the outgoing set only.
   *
   * `tool` is excluded in both directions: a capability wire into a sink says
   * nothing, and a sink value is not a callable.
   *
   * Covers spec-registry: SCH-39 (a widening rule carries a stated reason).
   */
  public function testEveryLaneIsCompatibleWithTheSinkBothWays(): void {
    $config = $this->portConfig();
    $map = self::compatibilityMap($config);
    $sink = PortDataType::SINK->value;
    $ids = array_column($this->assertArrayPathList($config, 'dataTypes'), 'id');
    $this->assertNotEmpty($ids);

    foreach ($ids as $id) {
      $this->assertIsString($id);
      if ($id === 'tool') {
        $this->assertNotContains($sink, $map[$id],
          'A tool port has nothing to hand a sink port.');
        $this->assertNotContains($id, $map[$sink],
          'A sink value is not a callable.');
        continue;
      }
      $this->assertContains($sink, $map[$id],
        sprintf('A %s output must be wireable into a %s input.', $id, $sink));
      $this->assertContains($id, $map[$sink],
        sprintf('A %s output must be wireable into a %s input.', $sink, $id));
    }
  }

  /**
   * The control types the metadata resolver emits are served, and disabled.
   *
   * NodeMetadataResolver::mapSchemaTypeToDataType() turns a `trigger` or `tool`
   * schema type into a port of that data type. Serving them makes their ports
   * connectable at all; serving them disabled keeps them out of the
   * author-facing type list, since neither names a value an author would pick
   * for a dynamic port.
   */
  public function testControlDataTypesAreServedButNotOffered(): void {
    $byId = array_column($this->assertArrayPathList($this->portConfig(), 'dataTypes'), NULL, 'id');

    foreach (['trigger', 'tool'] as $id) {
      $this->assertArrayHasKey($id, $byId,
        sprintf('Ports of type %s exist, so the type must be declared.', $id));
      $this->assertFalse($byId[$id]['enabled'],
        sprintf('%s is a control type, not one an author picks.', $id));
    }
  }

  /**
   * A control port connects to another port of its own kind.
   *
   * The trigger case covers the reserved trigger ports and, with them, every
   * gateway branch edge: the editor synthesizes a gateway's branch outputs with
   * data type `trigger`.
   */
  public function testControlPortsConnectToTheirOwnKind(): void {
    $map = self::compatibilityMap($this->portConfig());

    $this->assertContains('trigger', $map['trigger'] ?? [],
      'A trigger output must be connectable to a trigger input.');
    $this->assertContains('tool', $map['tool'] ?? [],
      'A tool output must be connectable to a tool input.');
  }

  /**
   * Every type but `tool` may flow into the control sink.
   *
   * This is what a loopback port needs, and it is the whole of what it used
   * to get from `any`. The rule reaches ordinary trigger inputs too, which
   * widens them: a data output may now be drawn into one. "Run B once A has
   * produced X" is a reasonable thing to draw, and the runtime discards the
   * value on a trigger input rather than delivering it.
   *
   * The blast radius is smaller than a compatibility change sounds, because
   * NOTHING SERVER-SIDE VALIDATES A CONNECTION AGAINST PORT TYPES — the
   * validator, the compiler and the pipeline never read `dataType`, and the
   * runtime routes on handle names via EdgePortClassifier. These rules are
   * an authoring affordance: they decide what the editor lets an author
   * drag, and nothing else. A wire this now permits was already accepted by
   * every server path if hand-authored.
   *
   * Covers spec-registry: SCH-39 (a widening rule carries a stated reason).
   */
  public function testEveryTypeButToolIsCompatibleWithTheControlSink(): void {
    $config = $this->portConfig();
    $map = self::compatibilityMap($config);
    $sink = PortDataType::CONTROL_SINK->value;
    $ids = array_column($this->assertArrayPathList($config, 'dataTypes'), 'id');
    $this->assertNotEmpty($ids);

    foreach ($ids as $id) {
      $this->assertIsString($id);
      if ($id === 'tool') {
        $this->assertNotContains($sink, $map[$id],
          'A tool port has nothing to hand a loopback port.');
        continue;
      }
      $this->assertContains($sink, $map[$id],
        sprintf('A %s output must be connectable to a loop_back port.', $id));
    }
  }

  /**
   * The served lane list is the shipped enum plus the retired spellings.
   *
   * The vocabulary had five declaration sites and they disagreed. This pins
   * the two that live in this repo to each other; the npm defaults and the
   * dynamic-port picker derive from the same enum.
   *
   * The one permitted difference is a lane retired from the enum but still
   * served disabled, so that ports declared under an earlier release stay
   * wireable — `any` today. The list is spelled out rather than skipped, so
   * that removing one in 3.0.0 is a deliberate edit here and not a silent
   * drift, and so that nothing else can quietly appear in the payload
   * without a lane behind it.
   *
   * Covers spec-registry: SCH-36 (one declaration site for the vocabulary)
   * and spec-registry: SCH-38.a (the served list is the enum plus the
   * retired spellings).
   */
  public function testServedLanesAreTheShippedEnumPlusRetiredSpellings(): void {
    $ids = array_column($this->assertArrayPathList($this->portConfig(), 'dataTypes'), 'id');

    sort($ids);
    $expected = array_merge(PortDataType::values(), self::RETIRED_LANES, self::SHAPE_LANES);
    sort($expected);
    $this->assertSame($expected, $ids,
      'A lane the payload never declares is compatible with nothing in the '
      . 'editor — not even with another port of its own lane.');
  }

  /**
   * Every data type a port can carry is one the payload declares.
   *
   * The two ends of the contract sit in different services:
   * NodeMetadataResolver::mapSchemaTypeToDataType() decides what data type a
   * port carries, and getPortConfiguration() decides which types the editor
   * knows about. Nothing but this test holds them together, and a type that
   * falls out of the second list is compatible with nothing at all — the
   * silent failure that left every trigger, tool and gateway-branch port
   * unconnectable until commit 670ceb2a.
   *
   * The schema types below are the vocabulary the mapper accepts plus one it
   * does not, to pin the fallback: an unrecognised schema type must degrade to
   * a served type, never pass through as itself.
   *
   * Covers spec-registry: SCH-10 (every mapped dataType is served).
   */
  public function testEveryMappedDataTypeIsServed(): void {
    $resolver = $this->container->get('flowdrop_node_type.metadata_resolver');
    $map = new \ReflectionMethod($resolver, 'mapSchemaTypeToDataType');
    $ids = array_column($this->assertArrayPathList($this->portConfig(), 'dataTypes'), 'id');

    $schemaTypes = [
      'string',
      'number',
      'integer',
      'boolean',
      'array',
      'object',
      'null',
      // Not schema types at all: lane names an author might still write, and
      // the absent case. All three must degrade to a SERVED lane rather than
      // pass through as themselves — passing through is what shipped six
      // mistyped ports.
      'tool',
      'mixed',
      'trigger',
      'no_such_schema_type',
      NULL,
    ];
    foreach ($schemaTypes as $schemaType) {
      $this->assertContains($map->invoke($resolver, $schemaType), $ids,
        sprintf('Schema type %s maps to a data type the editor is never told '
        . 'about, so its ports connect to nothing.', $schemaType ?? '(absent)'));
    }

    $this->assertSame(PortDataType::SINK->value, $map->invoke($resolver, NULL),
      'An absent type is the sink, never `string` (SCH-35).');
  }

  /**
   * Rules only ever name types the payload declares.
   *
   * A rule naming an absent type is dead weight, and the same silent-miss this
   * test class exists to catch.
   */
  public function testCompatibilityRulesReferenceDeclaredTypes(): void {
    $config = $this->portConfig();
    $ids = array_column($this->assertArrayPathList($config, 'dataTypes'), 'id');

    foreach ($this->assertArrayPathList($config, 'compatibilityRules') as $rule) {
      $this->assertContains($rule['from'] ?? NULL, $ids,
        'A rule must not name an undeclared source type.');
      $this->assertContains($rule['to'] ?? NULL, $ids,
        'A rule must not name an undeclared target type.');
    }
  }

  /**
   * No served type declares aliases.
   *
   * Guards the simplification in self::compatibilityMap(): the editor gives an
   * alias its own entry in the map, so the model here would drift the moment a
   * type gained one.
   */
  public function testNoTypeDeclaresAliases(): void {
    foreach ($this->assertArrayPathList($this->portConfig(), 'dataTypes') as $dataType) {
      $this->assertArrayNotHasKey('aliases', $dataType,
        'Teach self::compatibilityMap() about aliases before adding one.');
    }
  }

  /**
   * The `messages` type flows one-way into `array` and `json`, never back.
   *
   * Existing consumers typed `array`/`json` must keep accepting a message
   * list without being rewired, but an `array`/`json` port carries no
   * guarantee of provider-message shape, so it must not satisfy a `messages`
   * input — that is exactly the silent mistyping the type exists to catch.
   */
  public function testMessagesIsOneWayCompatibleWithArrayAndJson(): void {
    $map = self::compatibilityMap($this->portConfig());

    $this->assertContains('array', $map['messages'] ?? [],
      'A messages output must be wireable into an array input.');
    $this->assertContains('json', $map['messages'] ?? [],
      'A messages output must be wireable into a json input.');
    $this->assertNotContains('messages', $map['array'] ?? [],
      'An array output must not satisfy a messages input.');
    $this->assertNotContains('messages', $map['json'] ?? [],
      'A json output must not satisfy a messages input.');
  }

  /**
   * A stored port configuration overlays the shipped defaults, never replaces.
   *
   * The stored value used to be served wholesale, which turned it into a
   * snapshot: a site that had ever saved a port configuration kept serving the
   * type list it saved, and every type added afterwards was simply missing from
   * its payload. Missing is not cosmetic here — the editor seeds compatibility
   * from the served `dataTypes` alone, so a missing type is compatible with
   * nothing, not even itself, and `messages` ports would refuse every edge on
   * exactly the sites that customised port colours.
   *
   * The fixture is such a site: a pre-`messages` snapshot with one type
   * recoloured, one type of its own, and its own rule list.
   *
   * Covers spec-registry: SCH-10.a (stored port config overlays the defaults)
   * and spec-registry: SCH-45 (`port_config` is typed config — this save
   * runs the overlay through the strict config schema checker, which the
   * class no longer excludes, so a shape the schema does not describe
   * fails here rather than at render).
   */
  public function testStoredConfigOverlaysTheShippedDefaults(): void {
    $this->config('flowdrop_node_type.port_config')->set('config', [
      'version' => '0.9.0',
      'dataTypes' => [
        [
          'id' => 'string',
          'name' => 'Text',
          'description' => 'Recoloured by the site.',
          'color' => 'rebeccapurple',
          'category' => 'basic',
          'enabled' => TRUE,
        ],
        [
          'id' => 'site_custom',
          'name' => 'Site Custom',
          'description' => 'A type only this site declares.',
          'color' => 'var(--fd-node-slate)',
          'category' => 'basic',
          'enabled' => TRUE,
        ],
      ],
      'compatibilityRules' => [
        ['from' => 'site_custom', 'to' => 'string'],
      ],
    ])->save();

    $config = $this->portConfig();
    $byId = array_column($this->assertArrayPathList($config, 'dataTypes'), NULL, 'id');
    $map = self::compatibilityMap($config);

    // Stored keys win outright.
    $this->assertSame('0.9.0', $config['version']);
    $this->assertSame('rebeccapurple', $byId['string']['color'],
      "The site's recoloured type must survive the merge.");
    $this->assertArrayHasKey('site_custom', $byId,
      'A type only the site declares must keep being served.');
    $this->assertContains('string', $map['site_custom'] ?? [],
      "The site's own rule must survive.");

    // Shipped entries the stored value never mentions fill the gaps.
    $this->assertArrayHasKey('messages', $byId,
      'A data type added after the site saved its config must still be served, '
      . 'or every port carrying it is compatible with nothing.');
    $this->assertContains('array', $map['messages'] ?? [],
      "The new type's one-way rules must arrive with it.");
    $this->assertContains('json', $map['messages'] ?? []);
    $this->assertNotContains('messages', $map['array'] ?? [],
      'Filling gaps must not invent the reverse rule.');
    $this->assertSame(PortDataType::SINK->value, $config['defaultDataType'],
      'A scalar key the stored value omits falls back to the shipped one.');
  }

}
