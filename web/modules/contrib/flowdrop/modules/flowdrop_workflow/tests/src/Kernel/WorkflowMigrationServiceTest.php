<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Kernel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\flowdrop_workflow\FlowDropWorkflowInterface;
use Drupal\flowdrop_workflow\Service\WorkflowMigrationService;
use Drupal\flowdrop_workflow\Service\WorkflowMigrationServiceInterface;
use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;

/**
 * Tests WorkflowMigrationService against real storage and real node types.
 *
 * Covers the deploy-time, all-or-nothing contract: happy paths save; a
 * preflight refusal leaves the STORED workflow byte-identical; a
 * post-mutation validation failure restores the stored shape; idempotent
 * re-runs are detected noops; and a batch is all-or-nothing.
 *
 * @group flowdrop_workflow
 */
#[Group('flowdrop_workflow')]
#[RunTestsInSeparateProcesses]
#[CoversClass(WorkflowMigrationService::class)]
class WorkflowMigrationServiceTest extends EntityKernelTestBase {

  use FlowDropKernelTestTrait;

  /**
   * A processor plugin id known to be provided by flowdrop_node_processor.
   */
  private const CALCULATOR_PLUGIN = 'flowdrop_node_processor:calculator';

  /**
   * A second processor plugin id, with different port names, for retyping.
   */
  private const EXTRACTOR_PLUGIN = 'flowdrop_node_processor:data_extractor';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'entity_test',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_node_processor',
    'flowdrop_workflow',
    'flowdrop',
  ];

  /**
   * The service under test.
   */
  private WorkflowMigrationServiceInterface $migrator;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system']);
    $this->installEntitySchema('flowdrop_node_category');
    $this->installEntitySchema('flowdrop_node_type');
    $this->installEntitySchema('flowdrop_workflow');
    $this->config('system.logging')->set('error_level', 'hide')->save();

    $this->createCalculatorType('calc_type');
    $this->createExtractorType('extractor_type');

    $migrator = $this->container->get('flowdrop_workflow.migrator');
    $this->assertInstanceOf(WorkflowMigrationServiceInterface::class, $migrator);
    $this->migrator = $migrator;
  }

  /**
   * ReplaceNodeType's happy path: edges and exposure follow the map, saved.
   */
  public function testReplaceNodeTypeHappyPath(): void {
    $workflow = $this->createWorkflow('wf_replace', [
      $this->calcNode('src'),
      $this->calcNode('converter'),
      $this->calcNode('dst'),
    ], [
      $this->edge('e_in', 'src', 'output', 'values', 'converter', 'input', 'values'),
      $this->edge('e_out', 'converter', 'output', 'result', 'dst', 'input', 'values'),
    ], [
      ['name' => 'wf_in', 'node_id' => 'converter', 'port' => 'values'],
    ], [
      ['name' => 'wf_out', 'node_id' => 'converter', 'port' => 'result'],
    ]);

    $report = $this->migrator->replaceNodeType($workflow, 'converter', 'extractor_type', [
      'inputs' => ['values' => 'data'],
      'outputs' => ['result' => 'data'],
    ]);

    $this->assertTrue($report->isApplied(), implode(', ', $report->refusalCodes()));

    $stored = $this->reload('wf_replace');
    $convertedNode = $this->findNode($stored->getNodes(), 'converter');
    $this->assertNotNull($convertedNode);
    $this->assertSame('extractor_type', $this->nodeTypeId($convertedNode));

    $inEdge = $this->findEdge($stored->getEdges(), 'e_in');
    $this->assertSame('converter-input-data', $inEdge['targetHandle'] ?? NULL);
    $outEdge = $this->findEdge($stored->getEdges(), 'e_out');
    $this->assertSame('converter-output-data', $outEdge['sourceHandle'] ?? NULL);

    $inputPort = $this->findExposure($stored->getInputPorts(), 'wf_in');
    $this->assertSame('data', $inputPort['port'] ?? NULL);
    $outputPort = $this->findExposure($stored->getOutputPorts(), 'wf_out');
    $this->assertSame('data', $outputPort['port'] ?? NULL);

    // Re-running is a detected noop.
    $again = $this->migrator->replaceNodeType($this->reload('wf_replace'), 'converter', 'extractor_type', [
      'inputs' => ['values' => 'data'],
      'outputs' => ['result' => 'data'],
    ]);
    $this->assertTrue($again->isNoop());
  }

  /**
   * A wired-but-unmapped port refusal leaves the stored workflow untouched.
   *
   * Covers spec-registry: MIG-4 (the unmapped-wired-port refusal) and
   * spec-registry: MIG-2 (the refusal leaves the stored workflow
   * byte-identical).
   */
  public function testReplaceNodeTypeRefusalLeavesStoredWorkflowByteIdentical(): void {
    $workflow = $this->createWorkflow('wf_refuse', [
      $this->calcNode('src'),
      $this->calcNode('converter'),
    ], [
      $this->edge('e_in', 'src', 'output', 'values', 'converter', 'input', 'values'),
    ]);

    $before = $this->reload('wf_refuse');
    $beforeNodes = $before->getNodes();
    $beforeEdges = $before->getEdges();
    $beforeInputPorts = $before->getInputPorts();
    $beforeOutputPorts = $before->getOutputPorts();

    // extractor_type does not declare a "values" port, and it is not mapped.
    $report = $this->migrator->replaceNodeType($workflow, 'converter', 'extractor_type', []);

    $this->assertTrue($report->isRefused());
    $this->assertSame([WorkflowMigrationServiceInterface::UNMAPPED_WIRED_PORT], $report->refusalCodes());

    $after = $this->reload('wf_refuse');
    $this->assertSame($beforeNodes, $after->getNodes());
    $this->assertSame($beforeEdges, $after->getEdges());
    $this->assertSame($beforeInputPorts, $after->getInputPorts());
    $this->assertSame($beforeOutputPorts, $after->getOutputPorts());
  }

  /**
   * InsertNodeBetween's happy path, then a re-run is a detected noop.
   */
  public function testInsertNodeBetweenHappyPathAndNoop(): void {
    $workflow = $this->createWorkflow('wf_insert', [
      $this->calcNode('n1'),
      $this->calcNode('n2'),
    ], [
      $this->edge('e1', 'n1', 'output', 'values', 'n2', 'input', 'values'),
    ]);

    $report = $this->migrator->insertNodeBetween($workflow, 'e1', $this->calcNode('mid'), 'values', 'values');
    $this->assertTrue($report->isApplied(), implode(', ', $report->refusalCodes()));

    $stored = $this->reload('wf_insert');
    $this->assertNotNull($this->findNode($stored->getNodes(), 'mid'));

    $originalEdge = $this->findEdge($stored->getEdges(), 'e1');
    $this->assertSame('mid', $originalEdge['target'] ?? NULL);
    $this->assertSame('mid-input-values', $originalEdge['targetHandle'] ?? NULL);

    $newEdge = $this->findEdge($stored->getEdges(), 'e1__mid__out');
    $this->assertNotNull($newEdge);
    $this->assertSame('mid', $newEdge['source'] ?? NULL);
    $this->assertSame('mid-output-values', $newEdge['sourceHandle'] ?? NULL);
    $this->assertSame('n2', $newEdge['target'] ?? NULL);
    $this->assertSame('n2-input-values', $newEdge['targetHandle'] ?? NULL);

    // Re-running with the same deterministic node id is a detected noop.
    $again = $this->migrator->insertNodeBetween($this->reload('wf_insert'), 'e1', $this->calcNode('mid'), 'values', 'values');
    $this->assertTrue($again->isNoop());
  }

  /**
   * RemoveNodeReconnect's happy path: the removed node's neighbours bridge.
   *
   * `$throughMap` carries BARE port names (both key and value are the
   * node's own port name, not a qualified handle). The applied report also
   * discloses the two edges the removal took with it, not only the bridge
   * that replaces them.
   */
  public function testRemoveNodeReconnectHappyPath(): void {
    $workflow = $this->createWorkflow('wf_remove', [
      $this->calcNode('n1'),
      $this->calcNode('mid'),
      $this->calcNode('n2'),
    ], [
      $this->edge('e_in', 'n1', 'output', 'values', 'mid', 'input', 'values'),
      $this->edge('e_out', 'mid', 'output', 'values', 'n2', 'input', 'values'),
    ]);

    $report = $this->migrator->removeNodeReconnect($workflow, 'mid', [
      'values' => 'values',
    ]);
    $this->assertTrue($report->isApplied(), implode(', ', $report->refusalCodes()));

    // The report discloses every edge the removal took with it, not just the
    // bridging edge and the node itself.
    $this->assertContains('Remove edge "e_in".', $report->changes);
    $this->assertContains('Remove edge "e_out".', $report->changes);
    $this->assertContains('Remove node "mid" and its connected edges.', $report->changes);

    $stored = $this->reload('wf_remove');
    $this->assertNull($this->findNode($stored->getNodes(), 'mid'));
    $this->assertNull($this->findEdge($stored->getEdges(), 'e_in'));
    $this->assertNull($this->findEdge($stored->getEdges(), 'e_out'));

    $bridging = NULL;
    foreach ($stored->getEdges() as $edge) {
      if (($edge['source'] ?? NULL) === 'n1' && ($edge['target'] ?? NULL) === 'n2') {
        $bridging = $edge;
      }
    }
    $this->assertNotNull($bridging, 'Expected a bridging edge from n1 to n2.');
    $this->assertSame('n1-output-values', $bridging['sourceHandle'] ?? NULL);
    $this->assertSame('n2-input-values', $bridging['targetHandle'] ?? NULL);

    // Idempotent: the node is already gone.
    $again = $this->migrator->removeNodeReconnect($this->reload('wf_remove'), 'mid', ['values' => 'values']);
    $this->assertTrue($again->isNoop());
  }

  /**
   * A post-mutation validation failure restores the stored shape.
   *
   * RewireEdge's own preflight only checks that referenced nodes exist; it
   * does not check for the R13 duplicate-edge rule, so re-anchoring an edge
   * onto an already-occupied source/target/handle tuple passes preflight but
   * fails the full validator.
   *
   * Covers spec-registry: MIG-1 (the full mutated graph is validated before
   * any save) and spec-registry: MIG-2 (a refusal — here a post-mutation
   * validation failure — leaves the stored workflow byte-identical).
   */
  public function testValidationFailedRefusalRestoresStoredShape(): void {
    $workflow = $this->createWorkflow('wf_invalid', [
      $this->calcNode('n1'),
      $this->calcNode('n2'),
      $this->calcNode('n3'),
    ], [
      $this->edge('e1', 'n1', 'output', 'values', 'n2', 'input', 'values'),
      $this->edge('e2', 'n1', 'output', 'values', 'n3', 'input', 'values'),
    ]);

    $before = $this->reload('wf_invalid');
    $beforeNodes = $before->getNodes();
    $beforeEdges = $before->getEdges();

    // Rewiring e2 onto n2 duplicates e1 (same source/sourceHandle/target/
    // targetHandle) — invalid per R13, but rewireEdge's preflight does not
    // check for it.
    $report = $this->migrator->rewireEdge($workflow, 'e2', newTarget: 'n2', newTargetHandle: 'n2-input-values');

    $this->assertTrue($report->isRefused());
    $this->assertSame([WorkflowMigrationServiceInterface::VALIDATION_FAILED], $report->refusalCodes());
    $this->assertNotEmpty($report->validatorErrors);

    $after = $this->reload('wf_invalid');
    $this->assertSame($beforeNodes, $after->getNodes());
    $this->assertSame($beforeEdges, $after->getEdges());
  }

  /**
   * Migrate() is all-or-nothing: a refusal drops earlier ops' changes too.
   *
   * Covers spec-registry: MIG-6 (batch all-or-nothing).
   */
  public function testMigrateBatchAllOrNothing(): void {
    $workflow = $this->createWorkflow('wf_batch', [
      $this->calcNode('n1'),
      $this->calcNode('n2'),
    ], [
      $this->edge('e1', 'n1', 'output', 'values', 'n2', 'input', 'values'),
    ]);

    $report = $this->migrator->migrate($workflow, function (WorkflowMigrationServiceInterface $svc, $wf): void {
      // A real change: renames n1's output port.
      $svc->renamePort($wf, 'n1', 'output', 'values', 'renamed');
      // Refuses: the node does not exist.
      $svc->renamePort($wf, 'no_such_node', 'output', 'a', 'b');
    });

    $this->assertTrue($report->isRefused());
    $this->assertSame([WorkflowMigrationServiceInterface::UNKNOWN_NODE], $report->refusalCodes());

    $stored = $this->reload('wf_batch');
    $edge = $this->findEdge($stored->getEdges(), 'e1');
    // The first op's rename must not have survived the aborted batch.
    $this->assertSame('n1-output-values', $edge['sourceHandle'] ?? NULL);
  }

  /**
   * The service never routes a node through the DTO's config-default merge.
   *
   * `WorkflowNodeDTO::fromArray()` (the read/execution-path normalizer) fills
   * absent `data.config` keys from the node type's declared parameter
   * defaults — "calc_type" declares `operation` (default `"add"`) and
   * `precision` (default `2`). If the migration service read or wrote
   * through that DTO at any point, a save following a migration would bake
   * those defaults permanently into the stored config. A node saved with NO
   * `data.config` at all must still have none after a real (Applied)
   * migration touches an unrelated part of the same node.
   *
   * Covers spec-registry: MIG-7 (raw stored shape, no DTO merge).
   */
  public function testMigrationOperatesOnRawStoredShapeWithoutMergingConfigDefaults(): void {
    $workflow = $this->createWorkflow('wf_raw_shape', [
      $this->calcNode('a'),
      $this->calcNode('b'),
    ], [
      $this->edge('e1', 'a', 'output', 'values', 'b', 'input', 'values'),
    ]);

    $node = $this->findNode($workflow->getNodes(), 'a');
    $this->assertNotNull($node);
    $this->assertArrayNotHasKey('config', $this->nodeData($node), 'Fixture must start with no data.config to detect a spurious merge.');

    // A genuine, Applied change unrelated to node "a"'s config: renaming its
    // output port. Requires a real save, so any DTO round trip would show up
    // here.
    $report = $this->migrator->renamePort($workflow, 'a', 'output', 'values', 'renamed');
    $this->assertTrue($report->isApplied(), implode(', ', $report->refusalCodes()));

    $stored = $this->reload('wf_raw_shape');
    $storedNode = $this->findNode($stored->getNodes(), 'a');
    $this->assertNotNull($storedNode);
    $this->assertArrayNotHasKey(
      'config',
      $this->nodeData($storedNode),
      'The raw-shape migration must not have merged the node type\'s "operation"/"precision" config defaults in.',
    );
  }

  /**
   * Reads a raw-shape node's `data` array.
   *
   * @param array<string, mixed> $node
   *   The node.
   *
   * @return array<array-key, mixed>
   *   The node's `data` value, or an empty array when absent/malformed.
   */
  private function nodeData(array $node): array {
    $data = $node['data'] ?? NULL;
    return is_array($data) ? $data : [];
  }

  /**
   * Creates and saves a workflow with the given nodes/edges/exposure.
   *
   * @param string $id
   *   The workflow id.
   * @param array<int, array<string, mixed>> $nodes
   *   The nodes.
   * @param array<int, array<string, mixed>> $edges
   *   The edges.
   * @param list<array{name: string, node_id: string, port: string, title?: string, description?: string, examples?: list<mixed>}> $inputPorts
   *   The input exposure map.
   * @param list<array{name: string, node_id: string, port: string}> $outputPorts
   *   The output exposure map.
   *
   * @return \Drupal\flowdrop_workflow\FlowDropWorkflowInterface
   *   The saved workflow.
   */
  private function createWorkflow(string $id, array $nodes, array $edges, array $inputPorts = [], array $outputPorts = []): FlowDropWorkflowInterface {
    $storage = $this->entityTypeManager->getStorage('flowdrop_workflow');
    $entity = $storage->create(['id' => $id, 'label' => $id]);
    if (!$entity instanceof FlowDropWorkflowInterface) {
      throw new \RuntimeException('Failed to create workflow test entity.');
    }
    $entity->setNodes($nodes);
    $entity->setEdges($edges);
    $entity->setInputPorts($inputPorts);
    $entity->setOutputPorts($outputPorts);
    $entity->save();
    return $entity;
  }

  /**
   * Reloads a workflow fresh from storage.
   *
   * @param string $id
   *   The workflow id.
   *
   * @return \Drupal\flowdrop_workflow\FlowDropWorkflowInterface
   *   The reloaded entity.
   */
  private function reload(string $id): FlowDropWorkflowInterface {
    $entity = $this->entityTypeManager->getStorage('flowdrop_workflow')->loadUnchanged($id);
    if (!$entity instanceof FlowDropWorkflowInterface) {
      throw new \RuntimeException(sprintf('Workflow "%s" did not reload.', $id));
    }
    return $entity;
  }

  /**
   * Builds a raw-shape calculator node, anchored to the "calc_type" type.
   *
   * @param string $id
   *   The node id.
   *
   * @return array<string, mixed>
   *   The node.
   */
  private function calcNode(string $id): array {
    return [
      'id' => $id,
      'data' => ['metadata' => ['node_type_id' => 'calc_type']],
    ];
  }

  /**
   * Builds a raw-shape edge with the codebase's qualified handle convention.
   *
   * @param string $id
   *   The edge id.
   * @param string $source
   *   The source node id.
   * @param string $sourceDirection
   *   The source direction, always 'output'.
   * @param string $sourcePort
   *   The source port name.
   * @param string $target
   *   The target node id.
   * @param string $targetDirection
   *   The target direction, always 'input'.
   * @param string $targetPort
   *   The target port name.
   *
   * @return array<string, mixed>
   *   The edge.
   */
  private function edge(string $id, string $source, string $sourceDirection, string $sourcePort, string $target, string $targetDirection, string $targetPort): array {
    return [
      'id' => $id,
      'source' => $source,
      'sourceHandle' => sprintf('%s-%s-%s', $source, $sourceDirection, $sourcePort),
      'target' => $target,
      'targetHandle' => sprintf('%s-%s-%s', $target, $targetDirection, $targetPort),
    ];
  }

  /**
   * Reads a raw-shape node's `data.metadata.node_type_id` anchor.
   *
   * @param array<string, mixed> $node
   *   The node.
   *
   * @return string|null
   *   The node type id, or NULL when absent/malformed.
   */
  private function nodeTypeId(array $node): ?string {
    $data = $node['data'] ?? NULL;
    $metadata = is_array($data) ? ($data['metadata'] ?? NULL) : NULL;
    $nodeTypeId = is_array($metadata) ? ($metadata['node_type_id'] ?? NULL) : NULL;
    return is_string($nodeTypeId) ? $nodeTypeId : NULL;
  }

  /**
   * Finds a node by id in a raw-shape node list.
   *
   * @param array<int, array<string, mixed>> $nodes
   *   The nodes.
   * @param string $id
   *   The node id.
   *
   * @return array<string, mixed>|null
   *   The node, or NULL.
   */
  private function findNode(array $nodes, string $id): ?array {
    foreach ($nodes as $node) {
      if (($node['id'] ?? NULL) === $id) {
        return $node;
      }
    }
    return NULL;
  }

  /**
   * Finds an edge by id in a raw-shape edge list.
   *
   * @param array<int, array<string, mixed>> $edges
   *   The edges.
   * @param string $id
   *   The edge id.
   *
   * @return array<string, mixed>|null
   *   The edge, or NULL.
   */
  private function findEdge(array $edges, string $id): ?array {
    foreach ($edges as $edge) {
      if (($edge['id'] ?? NULL) === $id) {
        return $edge;
      }
    }
    return NULL;
  }

  /**
   * Finds an exposure entry by exposed name.
   *
   * @param array<int, array<string, mixed>> $entries
   *   The exposure entries.
   * @param string $name
   *   The exposed name.
   *
   * @return array<string, mixed>|null
   *   The entry, or NULL.
   */
  private function findExposure(array $entries, string $name): ?array {
    foreach ($entries as $entry) {
      if (($entry['name'] ?? NULL) === $name) {
        return $entry;
      }
    }
    return NULL;
  }

  /**
   * Creates a 'calculator' node type with only "values" as an input port.
   *
   * @param string $id
   *   The node type id.
   */
  private function createCalculatorType(string $id): void {
    $this->entityTypeManager->getStorage('flowdrop_node_type')->create([
      'id' => $id,
      'label' => 'Calculator',
      'enabled' => TRUE,
      'executor_plugin' => self::CALCULATOR_PLUGIN,
      'parameters' => [
        'operation' => ['configurable' => TRUE],
        'precision' => ['configurable' => TRUE],
      ],
    ])->save();
  }

  /**
   * Creates a 'data_extractor' node type with only "data" as an input port.
   *
   * @param string $id
   *   The node type id.
   */
  private function createExtractorType(string $id): void {
    $this->entityTypeManager->getStorage('flowdrop_node_type')->create([
      'id' => $id,
      'label' => 'Data Extractor',
      'enabled' => TRUE,
      'executor_plugin' => self::EXTRACTOR_PLUGIN,
      'parameters' => [
        'path' => ['configurable' => TRUE],
        'default' => ['configurable' => TRUE],
        'extract_all' => ['configurable' => TRUE],
        'engine' => ['configurable' => TRUE],
      ],
    ])->save();
  }

}
