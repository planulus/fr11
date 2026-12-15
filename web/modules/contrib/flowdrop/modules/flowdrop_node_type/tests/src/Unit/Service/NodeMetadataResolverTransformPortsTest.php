<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_type\Unit\Service;

use Drupal\flowdrop\Enum\PortDataType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\DTO\NodeMetadata\NodePort;
use Drupal\flowdrop_memory\Plugin\FlowDropNodeProcessor\ConversationBuffer;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Drupal\flowdrop_node_type\Service\PortConfigurationInterface;
use PHPUnit\Framework\TestCase;

/**
 * Tests the schema→NodePort mapping in transformSchemaToPorts().
 *
 * This is the single point where a derived JSON schema becomes the NodePort
 * objects the editor renders, so every field mapping, the union-type
 * normalization and the closed dataType vocabulary are pinned here. The
 * methods under test use no injected services, so they are exercised via
 * reflection on an instance built without the constructor — the same
 * convention as NodeMetadataResolverDeriveSchemasTest.
 *
 * Covers spec-registry: SCH-8 (single schema→NodePort mapping).
 * Covers spec-registry: SCH-9 (union type normalization).
 * Covers spec-registry: SCH-10 (closed dataType map, unknown → string).
 *
 * @group flowdrop_node_type
 */
#[Group('flowdrop_node_type')]
#[CoversClass(NodeMetadataResolver::class)]
class NodeMetadataResolverTransformPortsTest extends TestCase {

  /**
   * Invokes a protected resolver method on a constructor-less instance.
   *
   * @param string $method
   *   The protected method name.
   * @param mixed ...$args
   *   The method arguments.
   *
   * @return mixed
   *   The method return value.
   */
  private function invoke(string $method, mixed ...$args): mixed {
    $resolver = (new \ReflectionClass(NodeMetadataResolver::class))
      ->newInstanceWithoutConstructor();
    return (new \ReflectionMethod($resolver, $method))
      ->invoke($resolver, ...$args);
  }

  /**
   * A resolver whose served vocabulary is exactly the given lane ids.
   *
   * The class is built without its constructor here, as everywhere else in
   * this file, and the vocabulary property is set directly — which is why that
   * property is declared plainly and defaults to NULL rather than being a
   * promoted readonly one.
   *
   * @param list<string> $lanes
   *   The lane ids the payload serves.
   *
   * @return \Drupal\flowdrop_node_type\Service\NodeMetadataResolver
   *   The resolver.
   */
  private function resolverWithVocabulary(array $lanes): NodeMetadataResolver {
    $vocabulary = new class($lanes) implements PortConfigurationInterface {

      /**
       * @param list<string> $lanes
       *   The served lane ids.
       */
      public function __construct(private readonly array $lanes) {}

      /**
       * {@inheritdoc}
       */
      public function build(): array {
        return [
          'dataTypes' => array_map(
            static fn(string $id): array => ['id' => $id],
            $this->lanes,
          ),
        ];
      }

      /**
       * {@inheritdoc}
       */
      public function laneIds(): array {
        return $this->lanes;
      }

      /**
       * {@inheritdoc}
       */
      public function hasLane(string $id): bool {
        return in_array($id, $this->lanes, TRUE);
      }

      /**
       * {@inheritdoc}
       */
      public function cacheTags(): array {
        return [];
      }

    };

    $resolver = (new \ReflectionClass(NodeMetadataResolver::class))
      ->newInstanceWithoutConstructor();
    $property = new \ReflectionProperty($resolver, 'portConfiguration');
    $property->setValue($resolver, $vocabulary);

    return $resolver;
  }

  /**
   * Invokes transformSchemaToPorts() and narrows the returned port list.
   *
   * @param array<string, mixed> $schema
   *   The derived JSON schema.
   * @param string $portType
   *   The port direction ('input' or 'output').
   *
   * @return list<\Drupal\flowdrop\DTO\NodeMetadata\NodePort>
   *   The built ports, each asserted to be a NodePort.
   */
  private function transformPorts(array $schema, string $portType): array {
    $result = $this->invoke('transformSchemaToPorts', $schema, $portType);
    $this->assertIsArray($result);
    $ports = [];
    foreach ($result as $port) {
      $this->assertInstanceOf(NodePort::class, $port);
      $ports[] = $port;
    }
    return $ports;
  }

  /**
   * Every declared field maps into the NodePort: the fully-divergent case.
   *
   * A property carrying a title, description, default, divergent exposure flag
   * and port order must surface each of those on the built port, with
   * `required` read from the schema-level required list and `type` set from
   * the caller's port direction.
   *
   * Covers spec-registry: SCH-8 (id/name/dataType/required/default/
   * exposedByDefault/displayOrder all map).
   */
  public function testAllFieldsMapOntoTheNodePort(): void {
    $schema = [
      'type' => 'object',
      'properties' => [
        'message' => [
          'type' => 'object',
          'title' => 'Message',
          'description' => 'The payload.',
          'default' => ['a' => 1],
          'x-exposed-by-default' => FALSE,
          'x-port-order' => 120,
        ],
      ],
      'required' => ['message'],
    ];

    $ports = $this->transformPorts($schema, 'input');

    $this->assertCount(1, $ports);
    $port = $ports[0];
    $this->assertInstanceOf(NodePort::class, $port);
    $this->assertSame('message', $port->id);
    $this->assertSame('Message', $port->name);
    $this->assertSame('input', $port->type);
    $this->assertSame('json', $port->dataType);
    $this->assertTrue($port->required);
    $this->assertSame('The payload.', $port->description);
    $this->assertSame(['a' => 1], $port->defaultValue);
    $this->assertFalse($port->exposedByDefault);
    $this->assertSame(120, $port->displayOrder);
  }

  /**
   * A bare property gets the documented fallbacks.
   *
   * No title → name falls back to the property name; **no type → the SINK,
   * not `string`** (SCH-35 — a property that declares no shape is not a
   * string port, and saying it was made this one of seven disagreeing
   * answers to the same question); no description → empty; no default →
   * NULL; no exposure flag → exposed; no port order → 0. Absence from the
   * required list means not required, and the output direction passes
   * through as the port type.
   *
   * Covers spec-registry: SCH-8 (fallbacks for every unmapped field),
   * SCH-35 (an absent type is the sink).
   */
  public function testBarePropertyGetsFallbackValues(): void {
    $schema = [
      'type' => 'object',
      'properties' => ['result' => []],
    ];

    $ports = $this->transformPorts($schema, 'output');

    $this->assertCount(1, $ports);
    $port = $ports[0];
    $this->assertSame('result', $port->id);
    $this->assertSame('result', $port->name);
    $this->assertSame('output', $port->type);
    $this->assertSame(PortDataType::SINK->value, $port->dataType);
    $this->assertFalse($port->required);
    $this->assertSame('', $port->description);
    $this->assertNull($port->defaultValue);
    $this->assertTrue($port->exposedByDefault);
    $this->assertSame(0, $port->displayOrder);
  }

  /**
   * The required flag is per-port: only listed names are required.
   *
   * Covers spec-registry: SCH-8 (required read from schema required list).
   */
  public function testRequiredListSelectsExactPorts(): void {
    $schema = [
      'type' => 'object',
      'properties' => [
        'needed' => ['type' => 'string'],
        'optional' => ['type' => 'string'],
      ],
      'required' => ['needed'],
    ];

    $ports = $this->transformPorts($schema, 'input');
    $byId = [];
    foreach ($ports as $port) {
      $byId[$port->id] = $port;
    }

    $this->assertArrayHasKey('needed', $byId);
    $this->assertTrue($byId['needed']->required);
    $this->assertArrayHasKey('optional', $byId);
    $this->assertFalse($byId['optional']->required);
  }

  /**
   * A schema without properties (or required) yields no ports and no error.
   *
   * Covers spec-registry: SCH-8 (missing properties/required fail soft).
   */
  public function testEmptySchemaYieldsNoPorts(): void {
    $this->assertSame([], $this->invoke('transformSchemaToPorts', [], 'input'));
  }

  /**
   * Only the trigger port is built with its exposure locked.
   *
   * Covers spec-registry: EXPO-20 (trigger ports always exposed).
   */
  public function testTriggerPortIsBuiltLocked(): void {
    $ports = $this->transformPorts([
      'properties' => [
        'value' => ['type' => 'string'],
        'trigger' => ['x-data-type' => 'trigger', 'title' => 'Trigger'],
        'loop_back' => ['x-data-type' => 'trigger'],
      ],
    ], 'input');

    $locked = [];
    foreach ($ports as $port) {
      $locked[$port->id] = $port->exposureLocked;
    }
    $this->assertSame(['value' => FALSE, 'trigger' => TRUE, 'loop_back' => FALSE], $locked);
  }

  /**
   * A nullable union normalizes to its first non-null member.
   *
   * `["string", "null"]` is the common nullable pattern; the null member is
   * skipped wherever it sits, and non-string members are skipped too.
   *
   * Covers spec-registry: SCH-9 (first non-null member wins).
   */
  public function testUnionTypeNormalizesToFirstNonNullMember(): void {
    $this->assertSame('string', $this->invoke('normalizeSchemaType', ['string', 'null']));
    $this->assertSame('number', $this->invoke('normalizeSchemaType', ['null', 'number']));
    $this->assertSame('boolean', $this->invoke('normalizeSchemaType', ['boolean', 'string']));
  }

  /**
   * All-null and empty unions declare no shape, which is NULL.
   *
   * It was `string`, and the caller could not then tell "the author said
   * string" from "the author said nothing" — the two must differ, because
   * only the second is the sink (SCH-35).
   *
   * Covers spec-registry: SCH-9 (all-null/empty → NULL, read as the sink).
   */
  public function testDegenerateUnionsDeclareNoShape(): void {
    $this->assertNull($this->invoke('normalizeSchemaType', ['null']));
    $this->assertNull($this->invoke('normalizeSchemaType', []));
    $this->assertNull($this->invoke('normalizeSchemaType', ['null', 'null']));
    // A plain string type is returned as-is, even unknown ones — the closed
    // map, not the normalizer, degrades those.
    $this->assertSame('object', $this->invoke('normalizeSchemaType', 'object'));
    $this->assertSame('custom', $this->invoke('normalizeSchemaType', 'custom'));
  }

  /**
   * The schema→dataType map is closed and its image is exactly the spec set.
   *
   * The DOMAIN is JSON Schema's seven words and nothing else. `tool`,
   * `mixed` and `trigger` used to have arms here, and that is precisely how
   * a lane name written into `type` produced a port of that lane and looked
   * correct: the map answered in the lane vocabulary for an input that was
   * never in the schema vocabulary. They are lanes, declared with
   * `x-data-type` (SCH-37), and the two words that name no lane — `null`,
   * and an absent type — resolve to the sink rather than to `string`.
   *
   * The kernel-side half of this rule (every value also served by
   * NodesController::getPortConfiguration()) is pinned by
   * NodesControllerPortConfigTest.
   *
   * Covers spec-registry: SCH-10 (closed map), SCH-35 (total, no `string`
   * fallback), SCH-37 (lanes are not schema types).
   */
  public function testDataTypeMapIsClosed(): void {
    $sink = PortDataType::SINK->value;
    $expected = [
      'string' => 'string',
      'number' => 'number',
      'integer' => 'number',
      'boolean' => 'boolean',
      'array' => 'array',
      'object' => 'json',
      'null' => $sink,
      // Lanes, not schema types: they degrade like any other non-type.
      'tool' => $sink,
      'mixed' => $sink,
      'trigger' => $sink,
    ];

    foreach ($expected as $schemaType => $dataType) {
      $this->assertSame(
        $dataType,
        $this->invoke('mapSchemaTypeToDataType', $schemaType),
        sprintf('Schema type %s must map to %s.', $schemaType, $dataType),
      );
    }
  }

  /**
   * Unknown schema types degrade to the sink, never pass through.
   *
   * Passing through is the whole defect: `type: 'json'` and `type: 'any'`
   * are lane names, and a map that returned them unchanged would have made
   * a mistyped port indistinguishable from a correct one.
   *
   * Covers spec-registry: SCH-10, SCH-35 (unknown or absent → the sink).
   */
  public function testUnknownSchemaTypeDegradesToTheSink(): void {
    $sink = PortDataType::SINK->value;
    $this->assertSame($sink, $this->invoke('mapSchemaTypeToDataType', 'branch'));
    $this->assertSame($sink, $this->invoke('mapSchemaTypeToDataType', 'no_such_type'));
    $this->assertSame($sink, $this->invoke('mapSchemaTypeToDataType', NULL));
  }

  /**
   * A declared `x-data-type` override wins over the schema-type mapping.
   *
   * `messages` is still JSON-schema `array` underneath, so the override is
   * what tells the port it carries a list of provider-shaped chat messages
   * rather than an arbitrary array.
   *
   * Covers spec-registry: SCH-10 (x-data-type override, closed allowlist).
   */
  public function testDataTypeOverrideWinsOverSchemaType(): void {
    $this->assertSame(
      'messages',
      $this->invoke('mapSchemaTypeToDataType', 'array', 'messages'),
    );
  }

  /**
   * An override naming an UNSERVED lane is ignored; the schema type wins.
   *
   * Not because the vocabulary is closed — it is not, a site may add a lane —
   * but because a lane the served payload never declares is compatible with
   * nothing in the editor, not even with another port of its own lane. Minting
   * it would trade a miscoloured port for an unwireable one.
   *
   * Covers spec-registry: SCH-41 (the served payload is the gate).
   */
  public function testUnservedDataTypeOverrideIsIgnored(): void {
    $this->assertSame(
      'array',
      $this->invoke('mapSchemaTypeToDataType', 'array', 'not_a_real_type'),
    );
  }

  /**
   * A lane only the SITE declares is honoured, because the payload serves it.
   *
   * This is the gap that made the "a site may add a lane" promise empty: the
   * gate asked the shipped enum, so a site could add `order` to the served
   * payload, colour it, write compatibility rules for it — and then find that
   * no port could declare it, the declaration silently replaced by whatever
   * the JSON Schema type mapped to. The port looked merely miscoloured.
   *
   * Covers spec-registry: SCH-41 (the vocabulary is the served payload:
   * shipped enum, declared shapes, and the site's overlay).
   */
  public function testSiteDeclaredLaneIsHonoured(): void {
    $resolver = $this->resolverWithVocabulary(['order']);
    $map = new \ReflectionMethod($resolver, 'mapSchemaTypeToDataType');

    $this->assertSame('order', $map->invoke($resolver, 'object', 'order'));
    $this->assertSame(
      'json',
      $map->invoke($resolver, 'object', 'not_served'),
      'A lane the payload does not declare still falls back to the schema '
      . 'type, whatever else it serves.',
    );
  }

  /**
   * An `x-data-type: messages` property surfaces as the port's dataType.
   *
   * Covers spec-registry: SCH-10 (override reaches transformSchemaToPorts()).
   */
  public function testMessagesOverrideSurfacesOnThePort(): void {
    $schema = [
      'type' => 'object',
      'properties' => [
        'history' => [
          'type' => 'array',
          'x-data-type' => 'messages',
        ],
      ],
    ];

    $ports = $this->transformPorts($schema, 'output');

    $this->assertCount(1, $ports);
    $this->assertSame('messages', $ports[0]->dataType);
  }

  /**
   * A shipped producer's message-list output really surfaces as `messages`.
   *
   * The override is only useful if a producer declares it: `conversation_
   * buffer`'s `messages` output is the one every agent-loop graph starts from,
   * and it must arrive at the editor as a `messages` port so it can be wired
   * into `conversation_normalize` / `message_assemble` (a plain `array` port
   * cannot be). Pinned against the plugin's own schema rather than a copy of
   * it, so dropping the override there fails here.
   *
   * Covers spec-registry: SCH-10 (override reaches a real producer's port).
   */
  public function testConversationBufferMessagesOutputIsMessagesTyped(): void {
    $plugin = (new \ReflectionClass(ConversationBuffer::class))
      ->newInstanceWithoutConstructor();
    $schema = $plugin->getOutputSchema();

    $ports = $this->transformPorts($schema, 'output');

    $messagesPort = NULL;
    foreach ($ports as $port) {
      if ($port->id === 'messages') {
        $messagesPort = $port;
      }
    }
    $this->assertInstanceOf(NodePort::class, $messagesPort);
    $this->assertSame('messages', $messagesPort->dataType);
  }

}
