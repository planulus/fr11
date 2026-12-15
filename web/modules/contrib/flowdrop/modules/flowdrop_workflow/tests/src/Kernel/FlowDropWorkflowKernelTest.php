<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Kernel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\flowdrop_workflow\Entity\FlowDropWorkflow;
use Drupal\flowdrop_workflow\FlowDropWorkflowInterface;
use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;
use Drupal\Tests\SchemaCheckTestTrait;

/**
 * Tests the FlowDropWorkflow entity creation and storage.
 *
 * @group flowdrop_workflow
 */
#[Group('flowdrop_workflow')]
#[RunTestsInSeparateProcesses]
#[CoversClass(FlowDropWorkflow::class)]
class FlowDropWorkflowKernelTest extends EntityKernelTestBase {

  use FlowDropKernelTestTrait;
  use SchemaCheckTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    "system",
    "user",
    "entity_test",
    "flowdrop_node_category",
    "flowdrop_node_type",
    "flowdrop_workflow",
    "flowdrop",
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(["system"]);

    $this->installEntitySchema('flowdrop_node_category');
    $this->installEntitySchema('flowdrop_node_type');
    $this->installEntitySchema('flowdrop_workflow');

    // Disable schema checking for tests to avoid validation errors.
    $this->config('system.logging')->set('error_level', 'hide')->save();
  }

  /**
   * Tests entity property setters and getters.
   */
  public function testEntityPropertySettersAndGetters(): void {
    // Create a real entity using the entity storage system.
    $entity = $this->createTestEntity();

    // Test all setters and getters.
    $entity->setLabel("Updated Workflow Label");
    $this->assertEquals("Updated Workflow Label", $entity->getLabel());

    $entity->setDescription("Updated workflow description");
    $this->assertEquals("Updated workflow description", $entity->getDescription());

    $nodes = [
      "node1" => [
        "id" => "node1",
        "type" => "input",
        "position" => ["x" => 100, "y" => 100],
      ],
      "node2" => [
        "id" => "node2",
        "type" => "output",
        "position" => ["x" => 200, "y" => 200],
      ],
    ];
    $entity->setNodes($nodes);
    $this->assertEquals($nodes, $entity->getNodes());

    $edges = [
      "edge1" => [
        "id" => "edge1",
        "source" => "node1",
        "target" => "node2",
        "type" => "default",
      ],
    ];
    $entity->setEdges($edges);
    $this->assertEquals($edges, $entity->getEdges());

    $metadata = [
      "version" => "1.0.0",
      "author" => "Test User",
      "tags" => ["test", "workflow"],
    ];
    $entity->setMetadata($metadata);
    $this->assertEquals($metadata, $entity->getMetadata());

    $created = time();
    $entity->setCreated($created);
    $this->assertEquals($created, $entity->getCreated());

    $changed = time() + 3600;
    $entity->setChanged($changed);
    $this->assertEquals($changed, $entity->getChanged());

    $uid = 1;
    $entity->setUid($uid);
    $this->assertEquals($uid, $entity->getUid());
  }

  /**
   * Tests entity property type handling.
   */
  public function testEntityPropertyTypeHandling(): void {
    $entity = $this->createTestEntity();

    // Test with different data types.
    $complex_nodes = [
      "string" => "value",
      "number" => 42,
      "boolean" => TRUE,
      "null" => NULL,
      "array" => [1, 2, 3],
      "nested" => [
        "key" => "value",
        "numbers" => [1, 2, 3],
      ],
    ];

    $entity->setNodes($complex_nodes);
    $this->assertEquals($complex_nodes, $entity->getNodes());

    $complex_edges = [
      "edge1" => [
        "source" => "node1",
        "target" => "node2",
        "data" => ["weight" => 1.5, "enabled" => TRUE],
      ],
    ];

    $entity->setEdges($complex_edges);
    $this->assertEquals($complex_edges, $entity->getEdges());

    $complex_metadata = [
      "string" => "value",
      "number" => 42,
      "boolean" => TRUE,
      "null" => NULL,
      "array" => [1, 2, 3],
      "nested" => [
        "key" => "value",
        "numbers" => [1, 2, 3],
      ],
    ];

    $entity->setMetadata($complex_metadata);
    $this->assertEquals($complex_metadata, $entity->getMetadata());
  }

  /**
   * Tests default values are set correctly.
   */
  public function testDefaultValues(): void {
    $entity = $this->createTestEntity();

    // Test default values.
    $this->assertEquals("", $entity->getDescription());
    $this->assertEquals([], $entity->getNodes());
    $this->assertEquals([], $entity->getEdges());
    $this->assertEquals([], $entity->getMetadata());
    $this->assertEquals(0, $entity->getCreated());
    $this->assertEquals(0, $entity->getChanged());
    $this->assertEquals(0, $entity->getUid());
  }

  /**
   * Tests entity property validation.
   */
  public function testEntityPropertyValidation(): void {
    $entity = $this->createTestEntity();

    // Test that properties can handle various input types.
    $entity->setLabel("Test Workflow Label");
    $this->assertEquals("Test Workflow Label", $entity->getLabel());

    $entity->setDescription("Test workflow description");
    $this->assertEquals("Test workflow description", $entity->getDescription());

    $entity->setNodes(["test" => "node"]);
    $this->assertEquals(["test" => "node"], $entity->getNodes());

    $entity->setEdges(["test" => "edge"]);
    $this->assertEquals(["test" => "edge"], $entity->getEdges());

    $entity->setMetadata(["test" => "metadata"]);
    $this->assertEquals(["test" => "metadata"], $entity->getMetadata());

    $entity->setCreated(1234567890);
    $this->assertEquals(1234567890, $entity->getCreated());

    $entity->setChanged(1234567890);
    $this->assertEquals(1234567890, $entity->getChanged());

    $entity->setUid(42);
    $this->assertEquals(42, $entity->getUid());
  }

  /**
   * Tests entity property chaining.
   */
  public function testEntityPropertyChaining(): void {
    $entity = $this->createTestEntity();

    // Test that setters return the entity instance for chaining.
    $result = $entity->setLabel("Chained Workflow Label");
    $this->assertSame($entity, $result);

    $result = $entity->setDescription("Chained workflow description");
    $this->assertSame($entity, $result);

    $result = $entity->setNodes(["chained" => "nodes"]);
    $this->assertSame($entity, $result);

    $result = $entity->setEdges(["chained" => "edges"]);
    $this->assertSame($entity, $result);

    $result = $entity->setMetadata(["chained" => "metadata"]);
    $this->assertSame($entity, $result);

    $result = $entity->setCreated(1234567890);
    $this->assertSame($entity, $result);

    $result = $entity->setChanged(1234567890);
    $this->assertSame($entity, $result);

    $result = $entity->setUid(42);
    $this->assertSame($entity, $result);
  }

  /**
   * Tests entity property edge cases.
   */
  public function testEntityPropertyEdgeCases(): void {
    $entity = $this->createTestEntity();

    // Test empty strings.
    $entity->setLabel("");
    $this->assertEquals("", $entity->getLabel());

    $entity->setDescription("");
    $this->assertEquals("", $entity->getDescription());

    // Test empty arrays.
    $entity->setNodes([]);
    $this->assertEquals([], $entity->getNodes());

    $entity->setEdges([]);
    $this->assertEquals([], $entity->getEdges());

    $entity->setMetadata([]);
    $this->assertEquals([], $entity->getMetadata());

    // Test zero values.
    $entity->setCreated(0);
    $this->assertEquals(0, $entity->getCreated());

    $entity->setChanged(0);
    $this->assertEquals(0, $entity->getChanged());

    $entity->setUid(0);
    $this->assertEquals(0, $entity->getUid());
  }

  /**
   * Tests entity creation and storage.
   */
  public function testEntityCreationAndStorage(): void {
    $entity = $this->createTestEntity();

    // Save the entity.
    $entity->save();
    $this->assertNotEmpty($entity->uuid());

    // Load the entity from storage.
    $loaded_entity = FlowDropWorkflow::load("test_workflow");
    $this->assertInstanceOf(FlowDropWorkflow::class, $loaded_entity);
    $this->assertEquals("test_workflow", $loaded_entity->id());
    $this->assertEquals("Test Workflow", $loaded_entity->label());
  }

  /**
   * Tests entity update functionality.
   */
  public function testEntityUpdate(): void {
    $entity = $this->createTestEntity();
    $entity->save();

    // Update the entity.
    $entity->setLabel("Updated Workflow Label");
    $entity->setDescription("Updated workflow description");
    $entity->setNodes([]);
    $entity->setEdges([]);
    // Use valid metadata structure matching the schema.
    $updatedMetadata = [
      "version" => "2.0.0",
      "createdAt" => "2024-01-01T00:00:00Z",
      "updatedAt" => "2024-06-01T12:00:00Z",
    ];
    $entity->setMetadata($updatedMetadata);
    $entity->setUid(42);

    $entity->save();

    // Load and verify updates.
    $updated_entity = $this->loadWorkflow("test_workflow");
    $this->assertEquals("Updated Workflow Label", $updated_entity->label());
    $this->assertEquals("Updated workflow description", $updated_entity->getDescription());
    $this->assertEquals([], $updated_entity->getNodes());
    $this->assertEquals([], $updated_entity->getEdges());
    $this->assertEquals($updatedMetadata, $updated_entity->getMetadata());
    $this->assertEquals(42, $updated_entity->getUid());
  }

  /**
   * Tests entity deletion.
   */
  public function testEntityDeletion(): void {
    $entity = $this->createTestEntity();
    $entity->save();
    $this->assertInstanceOf(FlowDropWorkflow::class, FlowDropWorkflow::load("test_workflow"));

    $entity->delete();
    $this->assertNull(FlowDropWorkflow::load("test_workflow"));
  }

  /**
   * Tests entity timestamp handling.
   */
  public function testEntityTimestampHandling(): void {
    $entity = $this->createTestEntity();

    // Test that timestamps are set on save.
    $before_save = time();
    $entity->save();
    $after_save = time();

    $this->assertGreaterThanOrEqual($before_save, $entity->getCreated());
    $this->assertLessThanOrEqual($after_save, $entity->getCreated());
    $this->assertGreaterThanOrEqual($before_save, $entity->getChanged());
    $this->assertLessThanOrEqual($after_save, $entity->getChanged());

    // Test that changed timestamp is updated on subsequent saves.
    $original_changed = $entity->getChanged();
    // Ensure time difference.
    sleep(1);
    $entity->setLabel("Updated Label");
    $entity->save();

    $this->assertGreaterThan($original_changed, $entity->getChanged());
  }

  /**
   * Tests that config sync preserves imported timestamps verbatim.
   *
   * During a config import the `created`/`changed` values carried in the YAML
   * are authoritative. Re-stamping them in preSave() would make every import
   * re-stamp `changed`, producing a phantom diff on the next export.
   */
  public function testTimestampsPreservedDuringConfigSync(): void {
    $entity = $this->createTestEntity();
    $entity->setCreated(1000000);
    $entity->setChanged(1000000);

    // Mark the entity as syncing, mirroring Drupal's config import path.
    $entity->setSyncing(TRUE);
    sleep(1);
    $entity->save();

    $this->assertEquals(1000000, $entity->getCreated());
    $this->assertEquals(1000000, $entity->getChanged());
  }

  /**
   * Tests workflow structure with nodes and edges.
   */
  public function testWorkflowStructure(): void {
    $entity = $this->createTestEntity();

    // Create a simple workflow structure with minimal data.
    $nodes = [
      "start" => [
        "id" => "start",
        "type" => "input",
      ],
      "process" => [
        "id" => "process",
        "type" => "processing",
      ],
      "end" => [
        "id" => "end",
        "type" => "output",
      ],
    ];

    $edges = [
      "edge1" => [
        "id" => "edge1",
        "source" => "start",
        "target" => "process",
      ],
      "edge2" => [
        "id" => "edge2",
        "source" => "process",
        "target" => "end",
      ],
    ];

    $entity->setNodes($nodes);
    $entity->setEdges($edges);

    $this->assertEquals($nodes, $entity->getNodes());
    $this->assertEquals($edges, $entity->getEdges());

    // Test that the structure is preserved after save/load.
    $entity->save();
    $loaded_entity = $this->loadWorkflow("test_workflow");
    $this->assertEquals($nodes, $loaded_entity->getNodes());
    $this->assertEquals($edges, $loaded_entity->getEdges());
  }

  /**
   * Tests that preSave drops transient canvas state but keeps the layout cache.
   *
   * `selected`/`dragging`/`deletable` and `data.nodeId` are editor-owned (or
   * duplicate the top-level id) and re-supplied on load, so they must not
   * survive a user-driven save. `measured` is a layout cache and must be
   * preserved. Standard nodes also slim their data.metadata to the node-type
   * anchor, renaming a legacy `metadata.id` to `metadata.node_type_id`.
   *
   * Covers spec-registry: STORE-6 (preSave node slimming).
   */
  public function testCanvasStateStrippedOnSave(): void {
    $entity = $this->createTestEntity();

    $entity->setNodes([
      [
        'id' => 'calculator.1',
        'type' => 'universalNode',
        'position' => ['x' => 900, 'y' => 200],
        'data' => [
          'label' => 'E2E Calculator',
          'config' => ['operation' => 'add'],
          'metadata' => ['id' => 'calculator', 'name' => 'Derived Name'],
          'nodeId' => 'calculator.1',
        ],
        'deletable' => TRUE,
        'measured' => ['width' => 290, 'height' => 647],
        'selected' => TRUE,
        'dragging' => FALSE,
      ],
    ]);
    $entity->save();

    $node = $entity->getNodes()[0];

    // Transient canvas state is gone.
    $this->assertArrayNotHasKey('selected', $node);
    $this->assertArrayNotHasKey('dragging', $node);
    $this->assertArrayNotHasKey('deletable', $node);

    // The redundant data.nodeId duplicate is dropped.
    $this->assertArrayHasKey('data', $node);
    $this->assertArrayNotHasKey('nodeId', $node['data']);

    // Layout cache is preserved.
    $this->assertSame(['width' => 290, 'height' => 647], $node['measured'] ?? NULL);

    // Standard node slimmed to the node-type anchor, with the legacy
    // `metadata.id` renamed to `metadata.node_type_id`; user input kept.
    $this->assertSame(['node_type_id' => 'calculator'], $node['data']['metadata'] ?? NULL);
    $this->assertSame(['operation' => 'add'], $node['data']['config'] ?? NULL);
    $this->assertArrayNotHasKey('type', $node);

    // Survives a reload unchanged.
    $loaded = $this->loadWorkflow("test_workflow")->getNodes()[0];
    $this->assertArrayNotHasKey('selected', $loaded);
    $this->assertArrayNotHasKey('dragging', $loaded);
    $this->assertArrayNotHasKey('deletable', $loaded);
    $this->assertSame(['width' => 290, 'height' => 647], $loaded['measured'] ?? NULL);
  }

  /**
   * Config sync skips slimming: an imported fat node round-trips verbatim.
   *
   * `!isSyncing()` gates the whole slimming block, not just the timestamps:
   * imported config is authoritative and must survive a config import
   * byte-for-byte, or every import would produce a phantom diff on the next
   * export. The node re-slims on its next user-driven save.
   *
   * preSave() is invoked directly rather than through save(): a fat node is by
   * definition outside the strict config schema (STORE-7 allows only
   * `node_type_id` under `data.metadata`), and the dev-only
   * ConfigSchemaChecker that kernel tests enable would reject the write before
   * the round-trip could be observed. The gate under test lives entirely in
   * preSave(), so this calls it where it is.
   *
   * Covers spec-registry: STORE-6 (slimming is skipped during config sync).
   */
  public function testSlimmingIsSkippedDuringConfigSync(): void {
    $fat = [
      'id' => 'calculator.1',
      'type' => 'universalNode',
      'position' => ['x' => 10, 'y' => 20],
      'data' => [
        'config' => ['operation' => 'add'],
        'metadata' => ['node_type_id' => 'calculator', 'name' => 'Derived Name'],
        'nodeId' => 'calculator.1',
      ],
      'selected' => TRUE,
    ];

    $storage = $this->entityTypeManager->getStorage('flowdrop_workflow');
    $entity = $this->createTestEntity();
    $entity->setNodes([$fat]);

    $entity->setSyncing(TRUE);
    $entity->preSave($storage);
    $this->assertSame([$fat], $entity->getNodes(), 'A syncing save must not slim.');

    // The next user-driven save slims it.
    $entity->setSyncing(FALSE);
    $entity->preSave($storage);
    $node = $entity->getNodes()[0];
    $this->assertArrayHasKey('data', $node);
    $this->assertSame(['node_type_id' => 'calculator'], $node['data']['metadata'] ?? NULL);
    $this->assertArrayNotHasKey('selected', $node);
    $this->assertArrayNotHasKey('nodeId', $node['data']);
  }

  /**
   * An unanchored node keeps its metadata verbatim (pass 2 needs an anchor).
   *
   * Pass 1 (transient canvas state) applies to every node, but the derived
   * fields are only droppable when enrich-on-read can rebuild them — which
   * needs a node-type anchor. Without one, dropping them would lose them
   * irrecoverably, so the rest of the node is left alone, node-level `type`
   * included.
   *
   * As above, preSave() is invoked directly: the metadata that survives is
   * outside the strict config schema, so the dev-only checker would refuse the
   * write.
   *
   * Covers spec-registry: STORE-6 (pass 2 requires a resolvable anchor).
   */
  public function testUnanchoredNodeKeepsItsMetadata(): void {
    $entity = $this->createTestEntity();
    $entity->setNodes([
      [
        'id' => 'mystery.1',
        'type' => 'universalNode',
        'data' => [
          // No node_type_id and no legacy id: nothing to re-resolve from.
          'metadata' => ['name' => 'Hand written', 'inputs' => []],
          'nodeId' => 'mystery.1',
        ],
        'selected' => TRUE,
      ],
    ]);
    $entity->preSave($this->entityTypeManager->getStorage('flowdrop_workflow'));

    $node = $entity->getNodes()[0];
    // Pass 1 still ran.
    $this->assertArrayNotHasKey('selected', $node);
    $this->assertArrayHasKey('data', $node);
    $this->assertArrayNotHasKey('nodeId', $node['data']);
    // Pass 2 did not.
    $this->assertSame(['name' => 'Hand written', 'inputs' => []], $node['data']['metadata'] ?? NULL);
    $this->assertSame('universalNode', $node['type'] ?? NULL);
  }

  /**
   * Re-saving an already-slim entity changes nothing (idempotence).
   *
   * Covers spec-registry: STORE-6 (slimming is idempotent).
   */
  public function testSlimmingIsIdempotent(): void {
    $entity = $this->createTestEntity();
    $entity->setNodes([
      [
        'id' => 'calculator.1',
        'type' => 'universalNode',
        'position' => ['x' => 900, 'y' => 200],
        'data' => [
          'label' => 'Calc',
          'config' => ['operation' => 'add'],
          'metadata' => ['node_type_id' => 'calculator'],
        ],
        'measured' => ['width' => 290, 'height' => 647],
        'selected' => TRUE,
      ],
    ]);
    $entity->save();
    $afterFirst = $entity->getNodes();

    $entity->save();

    $this->assertSame($afterFirst, $entity->getNodes());
    $this->assertSame($afterFirst, $this->loadWorkflow('test_workflow')->getNodes());
  }

  /**
   * Tests that preSave drops the transient selection flag from edges.
   *
   * Edges carry the same xyflow `selected` flag as nodes and must be slimmed
   * the same way. Authored graph semantics on the edge must survive
   * untouched — including `data.condition`, which no longer routes anything
   * but must not be silently dropped from a workflow that carries it.
   *
   * Covers spec-registry: STORE-6 (preSave edge slimming).
   */
  public function testEdgeCanvasStateStrippedOnSave(): void {
    $entity = $this->createTestEntity();

    $entity->setEdges([
      [
        'id' => 'edge-1',
        'source' => 'a',
        'target' => 'b',
        'selected' => TRUE,
        'data' => [
          'condition' => 'state.data.done == true',
          'isToolConnection' => FALSE,
        ],
      ],
    ]);
    $entity->save();

    $edge = $entity->getEdges()[0];
    $this->assertArrayNotHasKey('selected', $edge);

    // Authored routing semantics are untouched.
    $this->assertSame('state.data.done == true', $edge['data']['condition'] ?? NULL);
    $this->assertFalse($edge['data']['isToolConnection'] ?? NULL);

    // Survives a reload unchanged.
    $loaded = $this->loadWorkflow("test_workflow")->getEdges()[0];
    $this->assertArrayNotHasKey('selected', $loaded);
    $this->assertSame('state.data.done == true', $loaded['data']['condition'] ?? NULL);
  }

  /**
   * Tests that preSave drops editor bookkeeping from workflow metadata.
   *
   * The six editor-written keys are not read by Drupal and must not persist.
   * Metadata slimming is a denylist, so author-supplied keys survive.
   *
   * Covers spec-registry: STORE-6 (preSave metadata slimming).
   */
  public function testEditorMetadataStrippedOnSave(): void {
    $entity = $this->createTestEntity();

    $entity->setMetadata([
      'version' => '1.0.0',
      'createdAt' => '2026-04-07T00:00:00.000Z',
      'updatedAt' => '2026-04-07T00:00:00.000Z',
      'format' => 'flowdrop',
      'schemaVersion' => '1.0.0',
      'versionId' => '1744070400000-abc123',
      'updateNumber' => 7,
      'created' => 1744070400,
      'changed' => 1744070400,
      'author' => 'Ada',
    ]);
    $entity->save();

    $metadata = $entity->getMetadata();

    foreach (['format', 'schemaVersion', 'versionId', 'updateNumber', 'created', 'changed'] as $key) {
      $this->assertArrayNotHasKey($key, $metadata, "Editor key '$key' must not persist.");
    }

    // Author-supplied and declared keys survive — this is a denylist.
    $this->assertSame('1.0.0', $metadata['version']);
    $this->assertSame('2026-04-07T00:00:00.000Z', $metadata['createdAt']);
    $this->assertSame('Ada', $metadata['author']);

    // The top-level timestamps remain the single source of truth.
    $this->assertIsInt($entity->getCreated());
    $this->assertIsInt($entity->getChanged());

    // Read enrichment re-supplies the editor document defaults.
    $client = $entity->getClientMetadata();
    $this->assertSame('flowdrop', $client['format']);
    $this->assertSame('1.0.0', $client['schemaVersion']);
    $this->assertSame('Ada', $client['author']);
  }

  /**
   * Tests configuration export and import.
   */
  public function testConfigurationExportAndImport(): void {
    $original_entity = $this->createTestEntity();

    // Set up the entity with test data.
    $original_entity->setLabel("Config Test Workflow");
    $original_entity->setDescription("Testing config export/import");
    $original_entity->setNodes(["test" => "nodes"]);
    $original_entity->setEdges(["test" => "edges"]);
    $original_entity->setMetadata(["test" => "metadata"]);
    $original_entity->setUid(42);

    // Export configuration.
    $exported_config = $original_entity->toArray();

    // Import configuration.
    $imported_entity = FlowDropWorkflow::create($exported_config);

    // Verify imported entity matches original.
    $this->assertEquals("test_workflow", $imported_entity->id());
    $this->assertEquals("Config Test Workflow", $imported_entity->label());
    $this->assertEquals("Testing config export/import", $imported_entity->getDescription());
    $this->assertEquals(["test" => "nodes"], $imported_entity->getNodes());
    $this->assertEquals(["test" => "edges"], $imported_entity->getEdges());
    $this->assertEquals(["test" => "metadata"], $imported_entity->getMetadata());
    $this->assertEquals(42, $imported_entity->getUid());
  }

  /**
   * Tests duplicating a workflow via createDuplicate().
   *
   * Covers the entity-level semantics the duplicate form relies on: the
   * graph is carried over, identity is cleared, and timestamps re-stamp on
   * save because the duplicate is new.
   */
  public function testCreateDuplicate(): void {
    $entity = $this->createTestEntity();
    $entity->setDescription("Source description");
    $nodes = [
      "start" => ["id" => "start", "type" => "input"],
      "end" => ["id" => "end", "type" => "output"],
    ];
    $edges = [
      "edge1" => ["id" => "edge1", "source" => "start", "target" => "end"],
    ];
    $entity->setNodes($nodes);
    $entity->setEdges($edges);
    $entity->setMetadata(["version" => "1.0.0"]);
    $entity->setUid(42);
    $entity->save();

    // Backdate the source so the re-stamped timestamps are distinguishable.
    $entity->setCreated(1000000);
    $entity->setChanged(1000000);

    /** @var \Drupal\flowdrop_workflow\FlowDropWorkflowInterface $duplicate */
    $duplicate = $entity->createDuplicate();

    // Identity is cleared; everything else is carried over.
    $this->assertTrue($duplicate->isNew());
    $this->assertNull($duplicate->id());
    $this->assertNotEquals($entity->uuid(), $duplicate->uuid());
    $this->assertEquals($nodes, $duplicate->getNodes());
    $this->assertEquals($edges, $duplicate->getEdges());
    $this->assertEquals(["version" => "1.0.0"], $duplicate->getMetadata());
    $this->assertEquals("Source description", $duplicate->getDescription());

    $duplicate->set("id", "test_workflow_copy");
    $duplicate->setLabel("Test Workflow (copy)");
    $duplicate->save();

    $loaded = FlowDropWorkflow::load("test_workflow_copy");
    $this->assertInstanceOf(FlowDropWorkflowInterface::class, $loaded);
    $this->assertEquals($nodes, $loaded->getNodes());
    $this->assertEquals($edges, $loaded->getEdges());
    // The duplicate is new, so preSave() re-stamps created/changed instead
    // of keeping the source's values.
    $this->assertGreaterThan(1000000, $loaded->getCreated());
    $this->assertGreaterThan(1000000, $loaded->getChanged());

    // The source workflow is untouched.
    $this->assertNotNull(FlowDropWorkflow::load("test_workflow"));
  }

  /**
   * Author metadata on an exposed input round-trips through save under schema.
   *
   * Kernel tests run with strict config schema checking, so a successful save
   * and reload proves the port_exposure mapping accepts the optional
   * title/description/examples keys.
   */
  public function testAuthorMetadataRoundTripsThroughSave(): void {
    $entity = $this->createTestEntity();
    $entity->setInputPorts([
      [
        'name' => 'customer_email',
        'node_id' => 'n1',
        'port' => 'key',
        'title' => 'Customer email',
        'description' => 'Email to look up their support history.',
        'examples' => ['a@b.com', 'c@d.com'],
      ],
    ]);
    $entity->save();

    $reloaded = FlowDropWorkflow::load('test_workflow');
    $this->assertInstanceOf(FlowDropWorkflowInterface::class, $reloaded);
    $ports = $reloaded->getInputPorts();
    $this->assertCount(1, $ports);
    // The annotation keys are optional on an exposure entry, so assert they
    // survived the round-trip before reading them.
    $this->assertArrayHasKey('title', $ports[0]);
    $this->assertArrayHasKey('description', $ports[0]);
    $this->assertArrayHasKey('examples', $ports[0]);
    $this->assertSame('Customer email', $ports[0]['title']);
    $this->assertSame('Email to look up their support history.', $ports[0]['description']);
    $this->assertSame(['a@b.com', 'c@d.com'], $ports[0]['examples']);
  }

  /**
   * A derived snapshot carrying annotation keys passes config schema.
   *
   * Validates the schema_fragment mapping additions directly, since the
   * builder emits title/description/examples onto the stored parameter_schema
   * when the input author supplied them.
   *
   * Covers spec-registry: STORE-7 (strict config schema).
   */
  public function testAnnotatedSnapshotPassesConfigSchema(): void {
    $data = [
      'id' => 'annotated_wf',
      'label' => 'Annotated workflow',
      'input_ports' => [
        [
          'name' => 'customer_email',
          'node_id' => 'n1',
          'port' => 'key',
          'title' => 'Customer email',
          'description' => 'Email to look up their support history.',
          'examples' => ['a@b.com', 'c@d.com'],
        ],
      ],
      'parameter_schema' => [
        'type' => 'object',
        'properties' => [
          'customer_email' => [
            'type' => 'string',
            'title' => 'Customer email',
            'description' => 'Email to look up their support history.',
            'examples' => ['a@b.com', 'c@d.com'],
          ],
          // Also exercises the polymorphic enum/default leaves, which share the
          // same ignore-typed schema as examples.
          'scope' => [
            'type' => 'string',
            'enum' => ['global', 'workflow', 'session'],
            'default' => 'global',
          ],
        ],
      ],
      'schema_version' => '1.0.1',
    ];

    $typed = \Drupal::service('config.typed');
    $this->assertConfigSchema($typed, 'flowdrop_workflow.flowdrop_workflow.annotated_wf', $data);
  }

  /**
   * An entry's `required` flag round-trips through save under schema.
   *
   * Kernel tests run with strict config schema checking, so a successful save
   * and reload proves the port_exposure mapping accepts the new `required`
   * key (OPEN-16 / MAN-15).
   *
   * Covers spec-registry: MAN-15 (required is a first-class exposure key).
   */
  public function testRequiredEntryRoundTripsThroughSave(): void {
    $entity = $this->createTestEntity();
    $entity->setInputPorts([
      [
        'name' => 'customer_email',
        'node_id' => 'n1',
        'port' => 'key',
        'required' => TRUE,
      ],
    ]);
    $entity->save();

    $reloaded = FlowDropWorkflow::load('test_workflow');
    $this->assertInstanceOf(FlowDropWorkflowInterface::class, $reloaded);
    $ports = $reloaded->getInputPorts();
    $this->assertCount(1, $ports);
    $this->assertArrayHasKey('required', $ports[0]);
    $this->assertTrue($ports[0]['required']);
  }

  /**
   * A derived snapshot carrying a top-level `required` list passes schema.
   *
   * Validates the schema_fragment mapping's polymorphic `required` key
   * (object-level list form) against a snapshot the builder would emit once
   * an author flags an exposed input required (OPEN-16).
   *
   * Covers spec-registry: MAN-16 (published snapshot `required` is enforced).
   */
  public function testSnapshotWithTopLevelRequiredPassesConfigSchema(): void {
    $data = [
      'id' => 'required_snapshot_wf',
      'label' => 'Required snapshot workflow',
      'input_ports' => [
        [
          'name' => 'customer_email',
          'node_id' => 'n1',
          'port' => 'key',
          'required' => TRUE,
        ],
      ],
      'parameter_schema' => [
        'type' => 'object',
        'properties' => [
          'customer_email' => ['type' => 'string'],
        ],
        'required' => ['customer_email'],
      ],
      'schema_version' => '1.0.1',
    ];

    $typed = \Drupal::service('config.typed');
    $this->assertConfigSchema($typed, 'flowdrop_workflow.flowdrop_workflow.required_snapshot_wf', $data);
  }

  /**
   * The edit form renders author metadata as a per-input details panel.
   *
   * Exercises the form's render wiring (slice 2): stored title/description/
   * examples surface as widget defaults on a collapsible panel, independent of
   * whether the source port resolves.
   */
  public function testInputMetadataRendersInEditForm(): void {
    $entity = $this->createTestEntity();
    $entity->setNodes([
      ['id' => 'n1', 'data' => ['metadata' => ['node_type_id' => 'missing_type']]],
    ]);
    $entity->setInputPorts([
      [
        'name' => 'customer_email',
        'node_id' => 'n1',
        'port' => 'key',
        'title' => 'Customer email',
        'description' => 'Email to look up their support history.',
        'examples' => ['a@b.com'],
      ],
    ]);
    $entity->save();

    $form = \Drupal::service('entity.form_builder')->getForm($entity, 'edit');

    $this->assertArrayHasKey('schema', $form);
    $panel = $this->assertArrayPathArray($form, 'schema.input.wrapper.entries.rows.0');
    $this->assertSame('details', $panel['#type']);
    $this->assertSame('Customer email', $this->assertArrayPath($panel, 'title.#default_value'));
    $this->assertSame(
      'Email to look up their support history.',
      $this->assertArrayPath($panel, 'description.#default_value'),
    );
    $examplesDefault = $this->assertArrayPath($panel, 'examples.#default_value');
    $this->assertIsString($examplesDefault);
    $this->assertStringContainsString('a@b.com', $examplesDefault);
    $this->assertArrayHasKey('operations', $panel);
  }

  /**
   * Creates a test entity using the entity storage system.
   *
   * @return \Drupal\flowdrop_workflow\FlowDropWorkflowInterface
   *   A test entity instance.
   */
  private function createTestEntity(): FlowDropWorkflowInterface {
    $storage = $this->entityTypeManager->getStorage('flowdrop_workflow');
    $entity = $storage->create([
      'id' => 'test_workflow',
      'label' => 'Test Workflow',
    ]);
    if (!$entity instanceof FlowDropWorkflowInterface) {
      throw new \RuntimeException('Failed to create "FlowDrop Workflow" test entity.');
    }
    return $entity;
  }

  /**
   * Loads a workflow from storage, asserting it exists.
   *
   * @param string $id
   *   The workflow ID.
   *
   * @return \Drupal\flowdrop_workflow\Entity\FlowDropWorkflow
   *   The loaded workflow.
   */
  private function loadWorkflow(string $id): FlowDropWorkflow {
    $workflow = FlowDropWorkflow::load($id);
    $this->assertInstanceOf(FlowDropWorkflow::class, $workflow);
    return $workflow;
  }

}
