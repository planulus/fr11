<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_type\Kernel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\DTO\ConfigEdit\ConfigEdit;
use Drupal\flowdrop\DTO\NodeMetadata\NodeMetadata;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Drupal\flowdrop_node_type_test\Plugin\FlowDropNodeProcessor\ConfigEditProbe;
use Drupal\flowdrop_node_type_test\Plugin\FlowDropNodeProcessor\VisualTypeClaimProbe;
use Psr\Log\AbstractLogger;

/**
 * Pins how NodeMetadataResolver builds visual type, configEdit and uiSchema.
 *
 * The visual type is derived from what the node is — gateway for branching
 * processors, default (plus a per-instance tool toggle via a reserved
 * `nodeType` enum) otherwise, the stored shape for non-executable
 * annotations — and the entity's visual type settings are ignored. The
 * `configEdit` block exists only for plugins implementing
 * ConfigEditProviderInterface.
 * The uiSchema is derived from the final configSchema (after reserved-prop
 * injection) shipping every group collapsed; the per-instance open state is
 * applied at enrich time. A metadata build failure is swallowed: logged,
 * NULL returned, and the stored node served unchanged.
 *
 * Covers spec-registry: SCH-20 (derived visual type + injected type enum).
 * Covers spec-registry: SCH-22 (configEdit for providers only).
 * Covers spec-registry: SCH-23 (uiSchema derivation + instance open state).
 * Covers spec-registry: SCH-24 (build failure swallowed; \Error is not).
 *
 * @group flowdrop_node_type
 */
#[Group('flowdrop_node_type')]
#[RunTestsInSeparateProcesses]
#[CoversClass(NodeMetadataResolver::class)]
class NodeMetadataBuildTest extends KernelTestBase {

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
    'flowdrop_node_type_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('flowdrop_node_category');
    $this->installEntitySchema('flowdrop_node_type');
  }

  /**
   * Creates a node type and builds its metadata.
   *
   * @param string $id
   *   The node type ID.
   * @param string $executorPlugin
   *   The executor plugin ID.
   * @param array<string, mixed> $values
   *   Extra node type entity values.
   *
   * @return \Drupal\flowdrop\DTO\NodeMetadata\NodeMetadata|null
   *   The built metadata, or NULL when the build failed.
   */
  private function buildMetadataFor(string $id, string $executorPlugin, array $values = []): ?NodeMetadata {
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create($values + [
        'id' => $id,
        'label' => ucfirst($id),
        'enabled' => TRUE,
        'executor_plugin' => $executorPlugin,
      ])->save();

    return $this->resolver()->buildForNodeTypeId($id);
  }

  /**
   * The metadata resolver service under test.
   */
  private function resolver(): NodeMetadataResolver {
    $resolver = $this->container->get('flowdrop_node_type.metadata_resolver');
    assert($resolver instanceof NodeMetadataResolver);
    return $resolver;
  }

  /**
   * The entity's visual type settings are ignored for an ordinary node.
   *
   * A node that neither branches nor has a tool output renders as "default",
   * whatever the entity stores, and gets no reserved `nodeType` selector.
   *
   * Covers spec-registry: SCH-20 (stored visual type settings ignored).
   */
  public function testEntityVisualTypeSettingsAreIgnored(): void {
    $metadata = $this->buildMetadataFor('plainshape', 'flowdrop_node_processor:nop', [
      'visual_type' => 'gateway',
      'supported_visual_types' => ['gateway', 'simple'],
    ]);

    $this->assertNotNull($metadata);
    $this->assertSame('default', $metadata->type);
    $this->assertSame(['default'], $metadata->supportedTypes);
    $this->assertArrayNotHasKey(ReservedName::NODE_TYPE, $this->assertArrayPathArray($metadata->configSchema, 'properties'));
  }

  /**
   * A branching processor always renders as a gateway, with no selector.
   *
   * Covers spec-registry: SCH-20 (branching processor => gateway).
   */
  public function testBranchingProcessorIsGateway(): void {
    $metadata = $this->buildMetadataFor('branching', 'flowdrop_node_processor:if_else', [
      'visual_type' => 'default',
      'supported_visual_types' => ['default', 'tool'],
    ]);

    $this->assertNotNull($metadata);
    $this->assertSame('gateway', $metadata->type);
    $this->assertSame(['gateway'], $metadata->supportedTypes);
    $this->assertArrayNotHasKey(ReservedName::NODE_TYPE, $this->assertArrayPathArray($metadata->configSchema, 'properties'));
  }

  /**
   * A tool output injects the reserved `nodeType` default/tool selector.
   *
   * The enum carries default and tool with default as the default. The config
   * defaults entry rides the same reserved key as the configSchema property:
   * `nodeType` (ReservedName::NODE_TYPE).
   *
   * Covers spec-registry: SCH-20 (tool output => default/tool type enum).
   */
  public function testToolOutputInjectsToolToggle(): void {
    $metadata = $this->buildMetadataFor('toolish', 'flowdrop_node_processor:nop', [
      'tool_exposed' => TRUE,
      'visual_type' => 'gateway',
      'supported_visual_types' => ['gateway'],
    ]);

    $this->assertNotNull($metadata);
    $this->assertSame('default', $metadata->type);
    $this->assertSame(['default', 'tool'], $metadata->supportedTypes);

    $typeProp = $this->assertArrayPathArray($metadata->configSchema, 'properties.' . ReservedName::NODE_TYPE);
    $this->assertSame(['default', 'tool'], $typeProp['enum']);
    $this->assertSame('default', $typeProp['default']);
    // The config default rides the same `nodeType` key as the schema entry.
    $this->assertSame('default', $metadata->config[ReservedName::NODE_TYPE]);
    $this->assertArrayNotHasKey('type', $metadata->config);
  }

  /**
   * A non-executable annotation keeps its node type's single stored shape.
   *
   * Covers spec-registry: SCH-20 (annotations keep their shape).
   */
  public function testAnnotationKeepsStoredShape(): void {
    $metadata = $this->buildMetadataFor('sticky', 'flowdrop_node_processor:note', [
      'visual_type' => 'note',
      'supported_visual_types' => ['note', 'default'],
    ]);

    $this->assertNotNull($metadata);
    $this->assertSame('note', $metadata->type);
    $this->assertSame(['note'], $metadata->supportedTypes);
  }

  /**
   * The injected `nodeType` selector overwrites a plugin-declared property.
   *
   * Unlike the reserved config props of SCH-21 (each skipped when the schema
   * already declares that key), the visual-type selector is written
   * unconditionally: a plugin that declares its own `nodeType` param loses it.
   *
   * Covers spec-registry: SCH-20 (the reserved write is unconditional).
   */
  public function testInjectedTypeEnumOverwritesPluginDeclaredProperty(): void {
    $metadata = $this->buildMetadataFor('claimed', 'flowdrop_node_type_test:visual_type_claim_probe', [
      'tool_exposed' => TRUE,
      // The entity surfaces the plugin's own nodeType param into configSchema,
      // so the reserved injection has something to collide with.
      'parameters' => [
        ReservedName::NODE_TYPE => ['configurable' => TRUE, 'connectable' => FALSE],
      ],
    ]);

    $this->assertNotNull($metadata);
    $typeProp = $this->assertArrayPathArray($metadata->configSchema, 'properties.' . ReservedName::NODE_TYPE);
    $title = $typeProp['title'] ?? '';
    $this->assertTrue(is_string($title) || $title instanceof \Stringable, 'The title is stringable.');
    $this->assertSame('Visual Type', (string) $title);
    $this->assertSame(['default', 'tool'], $typeProp['enum']);
    $this->assertSame('default', $typeProp['default']);
    $this->assertNotSame(VisualTypeClaimProbe::CLAIMED_TITLE, (string) $title);
  }

  /**
   * A stored per-instance visual type outside the derived set is dropped.
   *
   * The editor gives `data.config.nodeType` priority over `metadata.type`, so
   * enrichment removes a retired or off-set value instead of passing it on; a
   * value inside the set survives.
   *
   * Covers spec-registry: SCH-20 (off-set instance value ignored on read).
   */
  public function testStoredNodeTypeOutsideDerivedSetIsDropped(): void {
    $this->buildMetadataFor('offset', 'flowdrop_node_processor:nop', [
      'tool_exposed' => TRUE,
    ]);

    $node = static fn(string $type): array => [
      'id' => 'n1',
      'data' => [
        'metadata' => ['node_type_id' => 'offset'],
        'config' => [ReservedName::NODE_TYPE => $type, 'other' => 'kept'],
      ],
    ];

    $dropped = $this->resolver()->enrichNode($node('simple'));
    $this->assertSame('universalNode', $dropped['type']);
    $config = $this->assertArrayPathArray($dropped, 'data.config');
    $this->assertArrayNotHasKey(ReservedName::NODE_TYPE, $config);
    $this->assertSame('kept', $config['other']);

    $kept = $this->resolver()->enrichNode($node('tool'));
    $this->assertSame('tool', $this->assertArrayPath($kept, 'data.config.' . ReservedName::NODE_TYPE));
  }

  /**
   * A plugin without ConfigEditProviderInterface yields no configEdit block.
   *
   * Covers spec-registry: SCH-22 (configEdit for providers only).
   */
  public function testConfigEditNullForNonProvider(): void {
    $metadata = $this->buildMetadataFor('plain', 'flowdrop_node_processor:nop');

    $this->assertNotNull($metadata);
    $this->assertNull($metadata->configEdit);
    $this->assertArrayNotHasKey('configEdit', $metadata->toArray());
  }

  /**
   * A ConfigEditProviderInterface plugin populates configEdit verbatim.
   *
   * Covers spec-registry: SCH-22 (provider's getConfigEdit() carried over).
   */
  public function testConfigEditPopulatedForProvider(): void {
    $metadata = $this->buildMetadataFor('editable', 'flowdrop_node_type_test:config_edit_probe');

    $this->assertNotNull($metadata);
    $this->assertInstanceOf(ConfigEdit::class, $metadata->configEdit);
    $this->assertSame(ConfigEditProbe::EDIT_URL, $metadata->configEdit->externalEditLink?->url);
  }

  /**
   * The uiSchema is derived from the final, reserved-prop-hydrated schema.
   *
   * Because generate() runs after injectReservedConfigProperties(), an
   * executable node's baseline uiSchema always groups the General, Execution
   * and Ports fieldsets — every group shipping collapsed. The per-instance
   * open state is applied later, at enrich time (see the enrich test below).
   *
   * Covers spec-registry: SCH-23 (uiSchema from final configSchema, groups
   * ship collapsed).
   */
  public function testUiSchemaDerivedFromFinalConfigSchema(): void {
    $metadata = $this->buildMetadataFor('grouped', 'flowdrop_node_processor:nop');

    $this->assertNotNull($metadata);
    $this->assertNotNull($metadata->uiSchema);
    $this->assertSame('VerticalLayout', $metadata->uiSchema['type']);

    $groups = [];
    foreach ($this->assertArrayPathList($metadata->uiSchema, 'elements') as $element) {
      if (($element['type'] ?? NULL) === 'Group') {
        $label = $element['label'] ?? '';
        $this->assertTrue(is_string($label) || $label instanceof \Stringable, 'The group label is stringable.');
        $groups[(string) $label] = $element;
      }
    }
    $this->assertSame(['General', 'Execution', 'Ports'], array_keys($groups));
    foreach ($groups as $label => $group) {
      $this->assertFalse($group['defaultOpen'], "The baseline $label group ships collapsed.");
    }

    // The Execution group controls reference the injected reserved prop —
    // proof the uiSchema saw the schema after reserved-prop injection.
    $scopes = array_column($this->assertArrayPathList($groups['Execution'], 'elements'), 'scope');
    $this->assertContains('#/properties/' . ReservedName::MAX_RETRIES, $scopes);
  }

  /**
   * Enriching a stored node opens the groups its saved config customised.
   *
   * The instance open state is the only per-instance part of the uiSchema:
   * a group whose member the author has set to a non-default value opens
   * (here Execution, via maxRetries), while untouched groups stay collapsed.
   *
   * Covers spec-registry: SCH-23 (instance open-state applied per instance).
   */
  public function testEnrichAppliesInstanceOpenState(): void {
    $this->buildMetadataFor('stored', 'flowdrop_node_processor:nop');

    $enriched = $this->resolver()->enrichNode([
      'id' => 'n1',
      'data' => [
        'metadata' => ['node_type_id' => 'stored'],
        'config' => [ReservedName::MAX_RETRIES => 3],
      ],
    ]);

    $uiSchema = $this->assertArrayPathArray($enriched, 'data.metadata.uiSchema');
    $open = [];
    foreach ($this->assertArrayPathList($uiSchema, 'elements') as $element) {
      if (($element['type'] ?? NULL) === 'Group') {
        $label = $element['label'] ?? '';
        $this->assertTrue(is_string($label) || $label instanceof \Stringable, 'The group label is stringable.');
        $open[(string) $label] = $element['defaultOpen'];
      }
    }
    $this->assertSame(
      ['General' => FALSE, 'Execution' => TRUE, 'Ports' => FALSE],
      $open,
      'Only the group holding the customised value opens for this instance.',
    );
  }

  /**
   * A metadata build failure is swallowed, never propagated.
   *
   * The throwing probe fails schema discovery inside the build; the resolver
   * logs it, returns NULL, and the enrich path serves the stored node
   * unchanged — no re-injected React Flow type, no fresh metadata block.
   *
   * Covers spec-registry: SCH-24 (failure logged, NULL returned, node served
   * unchanged).
   */
  public function testBuildFailureIsSwallowed(): void {
    $logger = $this->captureLogs();

    $metadata = $this->buildMetadataFor('broken', 'flowdrop_node_type_test:throwing_probe');
    $this->assertNull($metadata);

    $storedNode = [
      'id' => 'n1',
      'type' => 'legacyType',
      'position' => ['x' => 1, 'y' => 2],
      'data' => [
        'metadata' => ['node_type_id' => 'broken'],
        'config' => ['instanceTitle' => 'Kept'],
      ],
    ];
    $enriched = $this->resolver()->enrichNode($storedNode);
    $this->assertSame($storedNode, $enriched);
    // No metadata block was written, not even an empty one.
    $this->assertSame(['node_type_id' => 'broken'], $enriched['data']['metadata']);

    // The swallow is observable on the `flowdrop` channel at error severity.
    $records = array_values(array_filter(
      $logger->getArrayCopy(),
      static function (array $record): bool {
        $message = $record['message'] ?? '';
        return is_string($message) && str_starts_with($message, 'Failed to build node data for');
      },
    ));
    $this->assertNotEmpty($records, 'The build failure was logged.');
    $context = $this->assertArrayPathArray($records[0], 'context');
    $this->assertSame('flowdrop', $context['channel']);
    $this->assertSame(RfcLogLevel::ERROR, $records[0]['level']);
    $this->assertSame('broken', $context['@id']);
  }

  /**
   * An \Error from a plugin is NOT swallowed — the catch names \Exception.
   *
   * The other side of SCH-24: an engine-level failure (a TypeError from a
   * broken plugin, here an \Error) is outside the caught family, so it
   * propagates out of buildForNodeType() and fails the request.
   *
   * Covers spec-registry: SCH-24 (a non-Exception Throwable is not caught).
   */
  public function testNonExceptionThrowablePropagates(): void {
    $this->expectException(\Error::class);
    $this->buildMetadataFor('fatal', 'flowdrop_node_type_test:fatal_probe');
  }

  /**
   * Registers a recording logger on the factory and returns its record sink.
   *
   * @return \ArrayObject<int, array<string, mixed>>
   *   The live sink; each appended entry is
   *   ['level' => int, 'message' => string, 'context' => array].
   */
  private function captureLogs(): \ArrayObject {
    /** @var \ArrayObject<int, array<string, mixed>> $records */
    $records = new \ArrayObject();

    $recorder = new class($records) extends AbstractLogger {

      /**
       * Constructs the recorder.
       *
       * @param \ArrayObject<int, array<string, mixed>> $records
       *   The sink to append every record to.
       */
      public function __construct(private readonly \ArrayObject $records) {
      }

      /**
       * {@inheritdoc}
       */
      public function log(mixed $level, string|\Stringable $message, array $context = []): void {
        $this->records->append([
          'level' => $level,
          'message' => (string) $message,
          'context' => $context,
        ]);
      }

    };

    $factory = $this->container->get('logger.factory');
    assert($factory instanceof LoggerChannelFactoryInterface);
    $factory->addLogger($recorder);

    return $records;
  }

}
