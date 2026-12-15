<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_type\Kernel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;

/**
 * Pins node enrichment anchoring and executor plugin authority.
 *
 * Enriching a stored workflow node anchors on `data.metadata.node_type_id`
 * exclusively: the React Flow `type` and the whole `data.metadata` block are
 * rebuilt from the live node type, while the user-owned fields (`id`,
 * `data.label`, `position`, `data.config`) pass through untouched, and the
 * pass is idempotent. The executor plugin id likewise resolves from the node
 * type entity alone — a stale executor claim persisted in stored metadata is
 * never trusted.
 *
 * Covers spec-registry: SCH-25 (enrichment anchoring and idempotency).
 * Covers spec-registry: SCH-28 (executor plugin from the entity only).
 *
 * @group flowdrop_node_type
 */
#[Group('flowdrop_node_type')]
#[RunTestsInSeparateProcesses]
#[CoversClass(NodeMetadataResolver::class)]
class NodeMetadataResolverEnrichAnchorTest extends KernelTestBase {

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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('flowdrop_node_category');
    $this->installEntitySchema('flowdrop_node_type');
  }

  /**
   * Creates a node type entity.
   *
   * @param string $id
   *   The node type ID.
   * @param string $executorPlugin
   *   The executor plugin ID.
   * @param array<string, mixed> $values
   *   Extra node type entity values.
   */
  private function createNodeType(string $id, string $executorPlugin, array $values = []): void {
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create($values + [
        'id' => $id,
        'label' => ucfirst($id),
        'enabled' => TRUE,
        'executor_plugin' => $executorPlugin,
      ])->save();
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
   * A stored node whose metadata carries stale, attacker-controllable claims.
   *
   * @return array<string, mixed>
   *   The stored node array.
   */
  private function staleStoredNode(): array {
    return [
      'id' => 'n1',
      'type' => 'legacyVisual',
      'position' => ['x' => 12, 'y' => 34],
      'data' => [
        'label' => 'My label',
        'config' => ['instanceTitle' => 'Custom'],
        'metadata' => [
          'node_type_id' => 'anchor_probe',
          'name' => 'Stale name',
          'executor_plugin' => 'flowdrop_node_processor:stale_bogus',
          'staleLeftover' => TRUE,
        ],
      ],
    ];
  }

  /**
   * Enrichment overwrites type + data.metadata, never the user-owned fields.
   *
   * The stored metadata block is replaced wholesale from the live node type:
   * the stale executor claim and any leftover keys vanish, the React Flow
   * `type` is re-injected as the constant `universalNode`, and `id`,
   * `data.label`, `position` and `data.config` come through byte-identical.
   *
   * Covers spec-registry: SCH-25 (overwrites type + data.metadata; never
   * touches data.config/id/label/position).
   * Covers spec-registry: SCH-28 (stored executor claim replaced by the
   * entity's plugin).
   */
  public function testEnrichRebuildsTypeAndMetadataOnly(): void {
    $this->createNodeType('anchor_probe', 'flowdrop_node_processor:nop');
    $stored = $this->staleStoredNode();

    $enriched = $this->resolver()->enrichNode($stored);

    $this->assertSame('universalNode', $enriched['type']);

    $metadata = $this->assertArrayPathArray($enriched, 'data.metadata');
    $this->assertSame('anchor_probe', $metadata['node_type_id']);
    $this->assertSame('flowdrop_node_processor:nop', $metadata['executor_plugin']);
    $this->assertSame('Anchor_probe', $metadata['name']);
    $this->assertArrayNotHasKey('staleLeftover', $metadata, 'The metadata block is replaced wholesale, not merged.');

    $this->assertSame($stored['id'], $enriched['id']);
    $this->assertSame($stored['position'], $enriched['position']);
    $this->assertSame($this->assertArrayPath($stored, 'data.label'), $this->assertArrayPath($enriched, 'data.label'));
    $this->assertSame($this->assertArrayPath($stored, 'data.config'), $this->assertArrayPath($enriched, 'data.config'));
  }

  /**
   * The anchor is data.metadata.node_type_id — nothing else.
   *
   * A node whose top-level `type` happens to name a real node type but which
   * carries no metadata anchor is returned unchanged: enrichment never falls
   * back to the UI type (or any other field) to locate the node type.
   *
   * Covers spec-registry: SCH-25 (anchors on node_type_id only).
   */
  public function testEnrichAnchorsOnNodeTypeIdOnly(): void {
    $this->createNodeType('anchor_probe', 'flowdrop_node_processor:nop');
    $anchorless = [
      'id' => 'n2',
      'type' => 'anchor_probe',
      'data' => ['config' => []],
    ];

    $this->assertSame($anchorless, $this->resolver()->enrichNode($anchorless));
  }

  /**
   * A node whose `data` is not an array is returned unchanged, not coerced.
   *
   * `enrichNode()` does normalize `data` to an array before writing metadata,
   * but that arm is unreachable: the anchor is read from
   * `data.metadata.node_type_id`, so a scalar or NULL `data` yields an empty
   * anchor and the node returns at the early guard — untouched, and without
   * raising on the illegal offset access.
   *
   * Covers spec-registry: SCH-25 (a node whose `data` cannot carry the anchor
   * is returned unchanged).
   */
  public function testEnrichLeavesNonArrayDataUntouched(): void {
    $this->createNodeType('anchor_probe', 'flowdrop_node_processor:nop');

    foreach (['scalar-data', 0, NULL] as $badData) {
      $stored = ['id' => 'n3', 'type' => 'legacyVisual', 'data' => $badData];
      $this->assertSame($stored, $this->resolver()->enrichNode($stored));
    }
  }

  /**
   * Enriching an already-enriched node is a no-op.
   *
   * Covers spec-registry: SCH-25 (idempotent).
   */
  public function testEnrichIsIdempotent(): void {
    $this->createNodeType('anchor_probe', 'flowdrop_node_processor:nop');

    $once = $this->resolver()->enrichNode($this->staleStoredNode());
    $twice = $this->resolver()->enrichNode($once);

    // assertEquals, not assertSame: each build mints fresh TranslatableMarkup
    // instances inside the uiSchema; the enrichment is value-idempotent.
    $this->assertEquals($once, $twice);
  }

  /**
   * The executor plugin id comes from the node type entity.
   *
   * The resolveExecutorPlugin() lookup takes only the persisted anchor — by
   * construction there is no stored-metadata input to trust — and answers
   * from the loaded entity.
   *
   * Covers spec-registry: SCH-28 (resolves from the node-type entity).
   */
  public function testResolveExecutorPluginResolvesFromEntity(): void {
    $this->createNodeType('anchor_probe', 'flowdrop_node_processor:nop');

    $this->assertSame(
      'flowdrop_node_processor:nop',
      $this->resolver()->resolveExecutorPlugin('anchor_probe'),
    );
  }

  /**
   * Empty anchor, unknown node type, and plugin-less node type resolve NULL.
   *
   * Covers spec-registry: SCH-28 (NULL when the entity is missing or
   * declares no executor plugin).
   */
  public function testResolveExecutorPluginNullCases(): void {
    $this->createNodeType('plugless', '');

    $this->assertNull($this->resolver()->resolveExecutorPlugin(''));
    $this->assertNull($this->resolver()->resolveExecutorPlugin('does_not_exist'));
    $this->assertNull($this->resolver()->resolveExecutorPlugin('plugless'));
  }

}
