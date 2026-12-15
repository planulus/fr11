<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Unit\Service;

use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\flowdrop\Enum\PortDataType;
use Drupal\flowdrop\DTO\NodeMetadata\NodeMetadata;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Drupal\flowdrop_workflow\FlowDropWorkflowInterface;
use Drupal\flowdrop_workflow\Service\WorkflowSchemaBuilder;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests the WorkflowSchemaBuilder author-metadata overlay.
 *
 * Covers the exposed-input metadata feature: author title/description/examples
 * on an exposure entry are overlaid on top of the stripped contract fragment,
 * author values win over the source plugin's annotations, blank fields inherit
 * nothing at build time, and the overlay is scoped to the input side.
 *
 * @group flowdrop_workflow
 */
#[CoversClass(WorkflowSchemaBuilder::class)]
class WorkflowSchemaBuilderTest extends UnitTestCase {

  use FlowDropArrayAssertionsTrait;
  use ProphecyTrait;

  /**
   * The mocked plugin manager.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<FlowDropNodeProcessorPluginManager>
   */
  private $pluginManager;

  /**
   * The mocked metadata resolver.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<NodeMetadataResolver>
   */
  private $metadataResolver;

  /**
   * The mocked logger.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<LoggerChannelInterface>
   */
  private $logger;

  /**
   * The builder under test.
   */
  private WorkflowSchemaBuilder $builder;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->pluginManager = $this->prophesize(FlowDropNodeProcessorPluginManager::class);
    $this->metadataResolver = $this->prophesize(NodeMetadataResolver::class);
    // The builder stamps the resolved lane onto every fragment (MAN-21). The
    // real resolver settles a declared `x-data-type` against the SERVED
    // vocabulary; with no vocabulary to consult it falls back to the shipped
    // enum, and that is exactly the answer a unit double can give — narrower
    // than the truth, never wider, and the same rule the resolver applies to
    // a constructor-less instance.
    $this->metadataResolver->resolvePortLane(Argument::type('array'))->will(
      static function (array $args): string {
        $fragment = is_array($args[0]) ? $args[0] : [];
        $declared = $fragment['x-data-type'] ?? NULL;
        if (is_string($declared) && PortDataType::isShipped($declared)) {
          return $declared;
        }
        $type = $fragment['type'] ?? NULL;
        return PortDataType::fromSchemaType(is_string($type) ? $type : NULL);
      }
    );
    $this->logger = $this->prophesize(LoggerChannelInterface::class);
    $this->builder = new WorkflowSchemaBuilder(
      $this->pluginManager->reveal(),
      $this->logger->reveal(),
      $this->metadataResolver->reveal(),
    );
  }

  /**
   * Wires a single node whose plugin exposes the given parameter schema.
   *
   * @param array<string, mixed> $parameterSchema
   *   The source plugin's parameter schema.
   *
   * @return \Drupal\flowdrop_workflow\FlowDropWorkflowInterface
   *   A workflow whose sole node resolves to the wired plugin.
   */
  private function workflowWithPort(array $parameterSchema): FlowDropWorkflowInterface {
    $plugin = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $plugin->getParameterSchema()->willReturn($parameterSchema);
    $plugin->getOutputSchema()->willReturn(['type' => 'object', 'properties' => []]);

    $this->metadataResolver->resolveExecutorPlugin('mem_read')->willReturn('mem.read');
    $this->pluginManager->createInstance('mem.read')->willReturn($plugin->reveal());

    $workflow = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflow->id()->willReturn('wf');
    $workflow->getNodes()->willReturn([
      ['id' => 'n1', 'data' => ['metadata' => ['node_type_id' => 'mem_read']]],
    ]);
    return $workflow->reveal();
  }

  /**
   * The source plugin's key parameter schema fragment used across tests.
   *
   * @return array<string, mixed>
   *   A parameter schema with a single annotated "key" property.
   */
  private function sourceSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'key' => [
          'type' => 'string',
          'title' => 'Key',
          'description' => 'The memory key to read.',
        ],
      ],
    ];
  }

  /**
   * Author metadata is overlaid onto the exposed input property.
   *
   * Covers spec-registry: MAN-2 (entry shape with author metadata).
   */
  public function testAuthorMetadataOverlaid(): void {
    $workflow = $this->workflowWithPort($this->sourceSchema());
    $ports = [[
      'name' => 'customer_email',
      'node_id' => 'n1',
      'port' => 'key',
      'title' => 'Customer email',
      'description' => 'Email to look up their support history.',
      'examples' => ['a@b.com', 'c@d.com'],
    ],
    ];

    $result = $this->builder->build($workflow, $ports, 'input');
    $property = $this->assertArrayPathArray($result, 'properties.customer_email');

    $this->assertSame('string', $property['type']);
    $this->assertSame('Customer email', $property['title']);
    $this->assertSame('Email to look up their support history.', $property['description']);
    $this->assertSame(['a@b.com', 'c@d.com'], $property['examples']);
  }

  /**
   * Author values win over the source plugin's own annotations.
   *
   * Covers spec-registry: MAN-6 (overlay wins over annotations).
   */
  public function testAuthorOverridesPluginAnnotations(): void {
    $workflow = $this->workflowWithPort($this->sourceSchema());
    $ports = [[
      'name' => 'customer_email',
      'node_id' => 'n1',
      'port' => 'key',
      'title' => 'Customer email',
    ],
    ];

    $result = $this->builder->build($workflow, $ports, 'input');

    $this->assertSame('Customer email', $this->assertArrayPath($result, 'properties.customer_email.title'));
  }

  /**
   * Blank author fields leave the built property free of plugin annotations.
   *
   * The plugin's title/description are stripped by pickContractKeys and NOT
   * baked in; inheritance is a read-time concern (reattachAnnotations), so the
   * stored snapshot stays annotation-free unless the author supplied a value.
   *
   * Covers spec-registry: MAN-5 (snapshot stripped to contract keys).
   */
  public function testBlankAuthorFieldsInheritNothingAtBuildTime(): void {
    $workflow = $this->workflowWithPort($this->sourceSchema());
    $ports = [['name' => 'customer_email', 'node_id' => 'n1', 'port' => 'key']];

    $result = $this->builder->build($workflow, $ports, 'input');
    $property = $this->assertArrayPathArray($result, 'properties.customer_email');

    $this->assertSame(['type' => 'string', 'x-data-type' => 'string'], $property);
    $this->assertArrayNotHasKey('title', $property);
    $this->assertArrayNotHasKey('description', $property);
    $this->assertArrayNotHasKey('examples', $property);
  }

  /**
   * Empty-string and empty-list author fields are not persisted.
   *
   * Covers spec-registry: MAN-6 (empty author fields dropped).
   */
  public function testEmptyAuthorFieldsAreDropped(): void {
    $workflow = $this->workflowWithPort($this->sourceSchema());
    $ports = [[
      'name' => 'customer_email',
      'node_id' => 'n1',
      'port' => 'key',
      'title' => '',
      'description' => '',
      'examples' => [],
    ],
    ];

    $result = $this->builder->build($workflow, $ports, 'input');

    $this->assertSame(
      ['type' => 'string', 'x-data-type' => 'string'],
      $this->assertArrayPath($result, 'properties.customer_email'),
    );
  }

  /**
   * The overlay never runs on the output side, even if an entry carries it.
   *
   * Covers spec-registry: MAN-6 (overlay is input-direction only).
   */
  public function testOutputDirectionIgnoresAuthorMetadata(): void {
    $plugin = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $plugin->getParameterSchema()->willReturn(['type' => 'object', 'properties' => []]);
    $plugin->getOutputSchema()->willReturn([
      'type' => 'object',
      'properties' => ['value' => ['type' => 'string']],
    ]);
    $this->metadataResolver->resolveExecutorPlugin('mem_read')->willReturn('mem.read');
    $this->pluginManager->createInstance('mem.read')->willReturn($plugin->reveal());
    $workflow = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflow->id()->willReturn('wf');
    $workflow->getNodes()->willReturn([
      ['id' => 'n1', 'data' => ['metadata' => ['node_type_id' => 'mem_read']]],
    ]);

    $ports = [[
      'name' => 'result',
      'node_id' => 'n1',
      'port' => 'value',
      'title' => 'Should be ignored',
      'examples' => ['nope'],
    ],
    ];

    $result = $this->builder->build($workflow->reveal(), $ports, 'output');

    $this->assertSame(
      ['type' => 'string', 'x-data-type' => 'string'],
      $this->assertArrayPath($result, 'properties.result'),
    );
  }

  /**
   * The built manifest follows the declared entries, not the exposure cascade.
   *
   * The plugin declares two parameters. The node instance hides one of them
   * ("key", `exposed: FALSE`) and exposes the other ("other"), yet the
   * manifest declares only "key". The snapshot must contain exactly the
   * declared entry: a hidden port still reaches the launch surface once
   * declared, and an exposed-but-undeclared parameter never does. A plugin
   * gaining a parameter therefore cannot widen the launch surface.
   *
   * Covers spec-registry: MAN-1 (declared manifest, not the exposure cascade)
   */
  public function testManifestIsIndependentOfExposureCascade(): void {
    $plugin = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $plugin->getParameterSchema()->willReturn([
      'type' => 'object',
      'properties' => [
        'key' => ['type' => 'string'],
        'other' => ['type' => 'number'],
      ],
    ]);
    $plugin->getOutputSchema()->willReturn(['type' => 'object', 'properties' => []]);
    $this->metadataResolver->resolveExecutorPlugin('mem_read')->willReturn('mem.read');
    $this->pluginManager->createInstance('mem.read')->willReturn($plugin->reveal());

    $workflow = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflow->id()->willReturn('wf');
    $workflow->getNodes()->willReturn([
      [
        'id' => 'n1',
        'data' => [
          'metadata' => ['node_type_id' => 'mem_read'],
          'config' => [
            'ports' => [
              ['name' => 'key', 'direction' => 'input', 'exposed' => FALSE],
              ['name' => 'other', 'direction' => 'input', 'exposed' => TRUE],
            ],
          ],
        ],
      ],
    ]);

    $result = $this->builder->build(
      $workflow->reveal(),
      [['name' => 'lookup_key', 'node_id' => 'n1', 'port' => 'key']],
      'input',
    );

    $properties = $this->assertArrayPathArray($result, 'properties');
    $this->assertSame(['lookup_key'], array_keys($properties));
    $this->assertSame(['type' => 'string', 'x-data-type' => 'string'], $properties['lookup_key']);
  }

  /**
   * A non-scalar-ish default is dropped from the snapshot with a warning.
   *
   * Scalars and one-level arrays of scalars survive; anything deeper is not
   * safely JSON-serialisable as a contract default, so it is stripped rather
   * than stored.
   *
   * Covers spec-registry: MAN-7 (non-scalar default dropped with warning)
   */
  public function testNonScalarDefaultDroppedWithWarning(): void {
    $workflow = $this->workflowWithPort([
      'type' => 'object',
      'properties' => [
        'key' => [
          'type' => 'array',
          'default' => ['nested' => ['too' => 'deep']],
        ],
      ],
    ]);
    $this->logger
      ->warning(Argument::containingString('Default value dropped from schema snapshot'))
      ->shouldBeCalledOnce();

    $result = $this->builder->build(
      $workflow,
      [['name' => 'thing', 'node_id' => 'n1', 'port' => 'key']],
      'input',
    );

    $this->assertSame(
      ['type' => 'array', 'x-data-type' => 'array'],
      $this->assertArrayPath($result, 'properties.thing'),
    );
  }

  /**
   * The contract-key strip recurses into properties and items.
   *
   * The closed key set is not a top-level filter: a nested annotation or an
   * `x-*` extension buried under `properties` / `items` would otherwise be
   * published as part of the workflow's contract. Non-annotation contract keys
   * (maxLength, pattern) must survive at the same depth, so this pins the
   * strip as key-set-based rather than "drop the three annotation keys".
   *
   * Covers spec-registry: MAN-5 (recursive strip to the closed key set)
   */
  public function testContractStripRecursesIntoPropertiesAndItems(): void {
    $workflow = $this->workflowWithPort([
      'type' => 'object',
      'properties' => [
        'key' => [
          'type' => 'object',
          'title' => 'Payload',
          'x-exposed-by-default' => FALSE,
          'properties' => [
            'inner' => [
              'type' => 'string',
              'title' => 'Inner',
              'x-config-order' => 3,
              'maxLength' => 10,
            ],
          ],
          'items' => [
            'type' => 'string',
            'description' => 'An item.',
            'x-port-order' => 2,
            'pattern' => '^a',
          ],
        ],
      ],
    ]);

    $result = $this->builder->build(
      $workflow,
      [['name' => 'payload', 'node_id' => 'n1', 'port' => 'key']],
      'input',
    );

    // The lane is stamped on the PORT-level fragment only: `inner` and the
    // array's `items` are sub-properties of one port's value, not ports, and
    // nothing draws a handle for them.
    $this->assertSame([
      'type' => 'object',
      'properties' => ['inner' => ['type' => 'string', 'maxLength' => 10]],
      'items' => ['type' => 'string', 'pattern' => '^a'],
      'x-data-type' => 'json',
    ], $this->assertArrayPath($result, 'properties.payload'));
  }

  /**
   * An object default with public vars is stored as an array.
   *
   * The sanitiser accepts it but coerces it — the snapshot is config, and
   * config holds no objects — so the published contract's default is an
   * array even though the plugin declared an object.
   *
   * Covers spec-registry: MAN-7 (object default coerced via get_object_vars)
   */
  public function testObjectDefaultIsCoercedToAnArray(): void {
    $default = new \stdClass();
    $default->a = 1;
    $default->b = NULL;
    $workflow = $this->workflowWithPort([
      'type' => 'object',
      'properties' => ['key' => ['type' => 'object', 'default' => $default]],
    ]);
    $this->logger->warning(Argument::cetera())->shouldNotBeCalled();

    $result = $this->builder->build(
      $workflow,
      [['name' => 'thing', 'node_id' => 'n1', 'port' => 'key']],
      'input',
    );

    $this->assertSame(['a' => 1, 'b' => NULL], $this->assertArrayPath($result, 'properties.thing.default'));
  }

  /**
   * An empty object default is retained rather than dropped.
   *
   * Covers spec-registry: MAN-7 (a default survives into the published
   * contract when it is null, a scalar, or a collection one level deep whose
   * every member is null or a scalar, an empty collection included). It is
   * retained as [] because the snapshot is config-stored and YAML carries no
   * objects; an empty object and an empty array default therefore publish
   * alike. What MAN-7 requires here is survival, and no warning.
   */
  public function testEmptyObjectDefaultIsRetained(): void {
    $workflow = $this->workflowWithPort([
      'type' => 'object',
      'properties' => [
        'key' => [
          'type' => 'object',
          'default' => new \stdClass(),
          'maxLength' => 4,
        ],
      ],
    ]);
    $this->logger->warning(Argument::cetera())->shouldNotBeCalled();

    $result = $this->builder->build(
      $workflow,
      [['name' => 'thing', 'node_id' => 'n1', 'port' => 'key']],
      'input',
    );

    $this->assertSame([], $this->assertArrayPath($result, 'properties.thing.default'));
  }

  /**
   * The stamped lane is the resolved one, not the JSON Schema type.
   *
   * Nothing else carries it: pickContractKeys() strips the plugin's
   * `x-data-type` with every other annotation, so without the stamp the
   * snapshot would carry no lane at all and the workflow's public contract
   * could only answer with the JSON Schema word — `array` for a conversation
   * list, `object` for an error payload.
   *
   * Covers spec-registry: MAN-21 (the lane is resolved at build time and
   * pinned into the fragment).
   */
  public function testDeclaredLaneIsStampedOntoTheFragment(): void {
    $workflow = $this->workflowWithPort([
      'type' => 'object',
      'properties' => [
        'key' => [
          'type' => 'array',
          'title' => 'Messages',
          'x-data-type' => 'messages',
        ],
      ],
    ]);

    $result = $this->builder->build(
      $workflow,
      [['name' => 'history', 'node_id' => 'n1', 'port' => 'key']],
      'input',
    );

    $this->assertSame(
      ['type' => 'array', 'x-data-type' => 'messages'],
      $this->assertArrayPath($result, 'properties.history'),
      'The declared lane survives as the stamp; the plugin title does not.',
    );
  }

  /**
   * A flat array default and a scalar default both survive the sanitiser.
   *
   * Covers spec-registry: MAN-7 (scalar-ish defaults retained)
   */
  public function testScalarishDefaultsAreRetained(): void {
    $workflow = $this->workflowWithPort([
      'type' => 'object',
      'properties' => [
        'key' => ['type' => 'string', 'default' => 'abc'],
        'list' => ['type' => 'array', 'default' => ['a', 'b']],
      ],
    ]);
    $this->logger->warning(Argument::cetera())->shouldNotBeCalled();

    $result = $this->builder->build(
      $workflow,
      [
        ['name' => 'one', 'node_id' => 'n1', 'port' => 'key'],
        ['name' => 'two', 'node_id' => 'n1', 'port' => 'list'],
      ],
      'input',
    );

    $this->assertSame('abc', $this->assertArrayPath($result, 'properties.one.default'));
    $this->assertSame(['a', 'b'], $this->assertArrayPath($result, 'properties.two.default'));
  }

  /**
   * An entry pointing at a node that is not in the graph is dropped + warned.
   *
   * Covers spec-registry: MAN-8 (unresolvable entry skipped with warning)
   */
  public function testEntryForMissingNodeDroppedWithWarning(): void {
    $workflow = $this->workflowWithPort($this->sourceSchema());
    $this->logger
      ->warning(
        Argument::containingString('Exposure entry dropped (node missing)'),
        Argument::withEntry('@node', 'ghost'),
      )
      ->shouldBeCalledOnce();

    $result = $this->builder->build(
      $workflow,
      [['name' => 'gone', 'node_id' => 'ghost', 'port' => 'key']],
      'input',
    );

    $this->assertSame([], $result['properties']);
  }

  /**
   * An entry naming a port the plugin does not declare is dropped + warned.
   *
   * Covers spec-registry: MAN-8 (port not declared by plugin)
   */
  public function testEntryForUndeclaredPortDroppedWithWarning(): void {
    $workflow = $this->workflowWithPort($this->sourceSchema());
    $this->logger
      ->warning(
        Argument::containingString('port @port not declared by plugin'),
        Argument::withEntry('@port', 'nope'),
      )
      ->shouldBeCalledOnce();

    $result = $this->builder->build(
      $workflow,
      [['name' => 'gone', 'node_id' => 'n1', 'port' => 'nope']],
      'input',
    );

    $this->assertSame([], $result['properties']);
  }

  /**
   * A port the plugin does not declare but the instance defines is kept.
   *
   * The node type opts in to dynamic inputs (DYN-7), so the entry stands for
   * its definition's fragment: a lane, annotations, no JSON type. Without the
   * opt-in it is dropped and warned, exactly as before.
   *
   * Covers spec-registry: MAN-8 (an instance-defined dynamic port is kept
   * when the node type opts in; otherwise dropped with a warning)
   */
  public function testDynamicPortOnAnOptingInTypeIsKept(): void {
    $workflow = $this->dynamicWorkflow(['properties' => ['dynamicInputs' => ['type' => 'array']]]);
    $this->logger->warning(Argument::cetera())->shouldNotBeCalled();

    $result = $this->builder->build(
      $workflow,
      [['name' => 'topic_in', 'node_id' => 'n1', 'port' => 'topic', 'required' => TRUE]],
      'input',
    );

    $this->assertSame('number', $this->assertArrayPath($result, 'properties.topic_in.x-data-type'));
    $this->assertArrayNotHasKey('type', $this->assertArrayPathArray($result, 'properties.topic_in'));
    $this->assertSame(['topic_in'], $result['required'] ?? NULL);
  }

  /**
   * Without the opt-in the same dynamic definition is dropped and warned.
   *
   * Covers spec-registry: MAN-8 (dropped when the type does not opt in)
   */
  public function testDynamicPortWithoutOptInIsDroppedWithWarning(): void {
    $workflow = $this->dynamicWorkflow([]);
    $this->logger
      ->warning(
        Argument::containingString('port @port not declared by plugin'),
        Argument::withEntry('@port', 'topic'),
      )
      ->shouldBeCalledOnce();

    $result = $this->builder->build(
      $workflow,
      [['name' => 'topic_in', 'node_id' => 'n1', 'port' => 'topic']],
      'input',
    );

    $this->assertSame([], $result['properties']);
  }

  /**
   * A workflow with one node defining the dynamic input `topic`.
   *
   * @param array<string, mixed> $configSchema
   *   The config schema the node type resolves to.
   */
  private function dynamicWorkflow(array $configSchema): FlowDropWorkflowInterface {
    $plugin = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $plugin->getParameterSchema()->willReturn(['properties' => ['template' => ['type' => 'string']]]);
    $plugin->getOutputSchema()->willReturn(['type' => 'object', 'properties' => []]);
    $this->metadataResolver->resolveExecutorPlugin('mem_read')->willReturn('mem.read');
    $this->pluginManager->createInstance('mem.read')->willReturn($plugin->reveal());
    $this->metadataResolver->buildForNodeTypeId('mem_read')->willReturn(NodeMetadata::fromArray([
      'node_type_id' => 'mem_read',
      'executor_plugin' => 'mem.read',
      'configSchema' => $configSchema,
    ]));
    $workflow = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflow->id()->willReturn('wf');
    $workflow->getNodes()->willReturn([
      [
        'id' => 'n1',
        'data' => [
          'metadata' => ['node_type_id' => 'mem_read'],
          'config' => ['dynamicInputs' => [['name' => 'topic', 'label' => 'Topic', 'dataType' => 'number']]],
        ],
      ],
    ]);
    return $workflow->reveal();
  }

  /**
   * A node with no resolvable executor plugin drops the entry with a warning.
   *
   * Covers spec-registry: MAN-8 (node without executor_plugin)
   */
  public function testEntryForNodeWithoutExecutorPluginDroppedWithWarning(): void {
    $this->metadataResolver->resolveExecutorPlugin('mem_read')->willReturn(NULL);
    $workflow = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflow->id()->willReturn('wf');
    $workflow->getNodes()->willReturn([
      ['id' => 'n1', 'data' => ['metadata' => ['node_type_id' => 'mem_read']]],
    ]);
    $this->logger
      ->warning(
        Argument::containingString('node has no executor_plugin'),
        Argument::any(),
      )
      ->shouldBeCalledOnce();

    $result = $this->builder->build(
      $workflow->reveal(),
      [['name' => 'gone', 'node_id' => 'n1', 'port' => 'key']],
      'input',
    );

    $this->assertSame([], $result['properties']);
  }

  /**
   * A structurally malformed entry is skipped — silently, today.
   *
   * Documented divergence: MAN-8's sentence promises a log warning for
   * "malformed/unresolvable" entries, but the shape guard (missing or empty
   * name / node_id / port) drops the entry with no log line at all. Only the
   * *unresolvable* cases — node missing, plugin missing, port undeclared —
   * warn. This test pins today's silent behaviour.
   *
   * Covers spec-registry: MAN-8 (malformed shape skipped, silently today)
   */
  public function testMalformedEntryIsSkippedSilently(): void {
    $workflow = $this->workflowWithPort($this->sourceSchema());
    $this->logger->warning(Argument::cetera())->shouldNotBeCalled();

    // The last entry omits "name" entirely, which the ?? guard also catches.
    /** @var list<array{name: string, node_id: string, port: string}> $entries */
    $entries = [
      ['name' => '', 'node_id' => 'n1', 'port' => 'key'],
      ['name' => 'x', 'node_id' => '', 'port' => 'key'],
      ['name' => 'y', 'node_id' => 'n1', 'port' => ''],
      ['node_id' => 'n1', 'port' => 'key'],
    ];

    $result = $this->builder->build($workflow, $entries, 'input');

    $this->assertSame([], $result['properties']);
  }

  /**
   * An entry's `required` flag lands in the top-level `required` list.
   *
   * OPEN-16: the author-declared `required` flag is entry-level, not part of
   * the port's own schema fragment, so it is folded into the built object
   * schema's top-level `required` list rather than surviving on the
   * property fragment itself. Only the flagged entry's name is listed; an
   * unflagged sibling is exposed but not required.
   *
   * Covers spec-registry: MAN-16 (snapshot `required` reflects the author
   * flag).
   */
  public function testRequiredEntryLandsInTopLevelRequiredList(): void {
    $plugin = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $plugin->getParameterSchema()->willReturn([
      'type' => 'object',
      'properties' => [
        'key' => ['type' => 'string'],
        'other' => ['type' => 'string'],
      ],
    ]);
    $plugin->getOutputSchema()->willReturn(['type' => 'object', 'properties' => []]);
    $this->metadataResolver->resolveExecutorPlugin('mem_read')->willReturn('mem.read');
    $this->pluginManager->createInstance('mem.read')->willReturn($plugin->reveal());

    $workflow = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflow->id()->willReturn('wf');
    $workflow->getNodes()->willReturn([
      ['id' => 'n1', 'data' => ['metadata' => ['node_type_id' => 'mem_read']]],
    ]);

    $result = $this->builder->build(
      $workflow->reveal(),
      [
        ['name' => 'customer_email', 'node_id' => 'n1', 'port' => 'key', 'required' => TRUE],
        ['name' => 'nickname', 'node_id' => 'n1', 'port' => 'other', 'required' => FALSE],
      ],
      'input',
    );

    $this->assertSame(['customer_email'], $result['required']);
  }

  /**
   * No entry flagged required means no top-level `required` key at all.
   *
   * Matches the existing empty-object-schema shape asserted elsewhere in
   * this file (`['type' => 'object', 'properties' => [...]]` with no
   * `required` key) rather than publishing an empty `required: []` list.
   *
   * Covers spec-registry: MAN-16 (no `required` key when nothing is flagged).
   */
  public function testNoRequiredEntriesOmitsTopLevelRequiredKey(): void {
    $workflow = $this->workflowWithPort($this->sourceSchema());

    $result = $this->builder->build(
      $workflow,
      [['name' => 'customer_email', 'node_id' => 'n1', 'port' => 'key']],
      'input',
    );

    $this->assertArrayNotHasKey('required', $result);
  }

  /**
   * The output side never carries the `required` flag, even if present.
   *
   * Author metadata (including `required`) is authored on the input side
   * only; an output entry that somehow carries the key must not surface it
   * in the built schema.
   *
   * Covers spec-registry: MAN-16 (required is input-side only).
   */
  public function testOutputDirectionIgnoresRequiredFlag(): void {
    $plugin = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $plugin->getParameterSchema()->willReturn(['type' => 'object', 'properties' => []]);
    $plugin->getOutputSchema()->willReturn([
      'type' => 'object',
      'properties' => ['value' => ['type' => 'string']],
    ]);
    $this->metadataResolver->resolveExecutorPlugin('mem_read')->willReturn('mem.read');
    $this->pluginManager->createInstance('mem.read')->willReturn($plugin->reveal());
    $workflow = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflow->id()->willReturn('wf');
    $workflow->getNodes()->willReturn([
      ['id' => 'n1', 'data' => ['metadata' => ['node_type_id' => 'mem_read']]],
    ]);

    $result = $this->builder->build(
      $workflow->reveal(),
      [['name' => 'result', 'node_id' => 'n1', 'port' => 'value', 'required' => TRUE]],
      'output',
    );

    $this->assertArrayNotHasKey('required', $result);
  }

  /**
   * Re-entering a workflow already on the visited path yields an empty object.
   *
   * Covers spec-registry: MAN-9 (cycle guard returns empty object + warning)
   */
  public function testCycleGuardReturnsEmptyObjectWithWarning(): void {
    $workflow = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflow->id()->willReturn('wf');
    $workflow->getNodes()->shouldNotBeCalled();
    $this->logger
      ->warning(
        Argument::containingString('cycle detected'),
        Argument::withEntry('@path', 'outer -> wf -> wf'),
      )
      ->shouldBeCalledOnce();

    $visited = ['outer' => TRUE, 'wf' => TRUE];
    $result = $this->builder->build(
      $workflow->reveal(),
      [['name' => 'in', 'node_id' => 'n1', 'port' => 'key']],
      'input',
      $visited,
    );

    $this->assertSame(['type' => 'object', 'properties' => []], $result);
  }

  /**
   * A completed build pops itself off the visited path, so siblings re-enter.
   *
   * Covers spec-registry: MAN-9 (sibling re-entry allowed)
   */
  public function testSiblingReEntryIsAllowed(): void {
    $workflow = $this->workflowWithPort($this->sourceSchema());
    $ports = [['name' => 'in', 'node_id' => 'n1', 'port' => 'key']];
    $visited = ['outer' => TRUE];

    $first = $this->builder->build($workflow, $ports, 'input', $visited);
    $this->assertSame(['outer' => TRUE], $visited, 'The workflow must be popped off the visited path.');

    $second = $this->builder->build($workflow, $ports, 'input', $visited);
    $this->assertSame($first, $second, 'A sibling branch must be able to re-enter the same workflow.');
  }

}
