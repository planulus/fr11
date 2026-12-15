<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Kernel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\flowdrop\Utility\NodeAnchor;
use Drupal\flowdrop_workflow\FlowDropWorkflowInterface;
use Drupal\flowdrop_workflow\Service\WorkflowMigrationService;
use Drupal\flowdrop_workflow\Service\WorkflowMigrationServiceInterface;
use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;

/**
 * Dogfoods WorkflowMigrationService the way a real post-update hook would.
 *
 * This is deliberately NOT a rewrite of an existing config-healing update
 * hook (the shipped 2.3 hooks heal node-type CONFIG entities, not placed
 * workflow instances — there is no real production instance-migration to
 * ship this release). Instead this demonstrates the consumer pattern
 * end to end: a function shaped exactly like a `hook_post_update_NAME`
 * body, `$sandbox`-batched at 25 workflows per pass (the same batching
 * `flowdrop_workflow_post_update_legalize_loopback_edges` uses),
 * migrating every instance of one node type to another via
 * `replaceNodeType()`, tolerant of per-workflow refusals (collected,
 * never fatal to the batch), and safe to re-run.
 *
 * @group flowdrop_workflow
 */
#[Group('flowdrop_workflow')]
#[RunTestsInSeparateProcesses]
#[CoversClass(WorkflowMigrationService::class)]
class WorkflowMigrationUpdateHookTest extends EntityKernelTestBase {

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
   * How many workflows the hook-shaped pass walks before yielding.
   *
   * Mirrors
   * `flowdrop_workflow_post_update_legalize_loopback_edges`'s batch size.
   */
  private const BATCH_SIZE = 25;

  /**
   * The number of workflows carrying a migratable "calc_type" instance.
   */
  private const MIGRATABLE_COUNT = 18;

  /**
   * The number of workflows carrying no "calc_type" instance at all.
   */
  private const NO_TARGET_COUNT = 4;

  /**
   * The number of workflows carrying a "calc_type" instance the map refuses.
   */
  private const REFUSAL_COUNT = 4;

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
   * The service under test, fetched exactly as a real post-update hook would.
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
   * End-to-end: batched migration across many workflows, then a rerun.
   *
   * Builds the fixture set (migratable / untouched / refused workflows,
   * more than one batch's worth), drives the hook-shaped pass to
   * completion, asserts the per-workflow outcomes and the batching
   * progression, then runs the WHOLE thing a second time and asserts it is
   * byte-identical — safe to re-run in a real `updatedb`.
   *
   * Covers spec-registry: MIG-3 (the second full run applies nothing new
   * and every workflow's stored shape is byte-identical to the first run,
   * at the scale a real `hook_post_update_NAME` re-run would see).
   */
  public function testHookMigratesEveryInstanceBatchedAndTolerantOfRefusals(): void {
    $migratableIds = [];
    for ($i = 0; $i < self::MIGRATABLE_COUNT; $i++) {
      $id = sprintf('wf_migrate_%d', $i);
      $migratableIds[] = $id;
      $this->createMigratableWorkflow($id);
    }

    $noTargetIds = [];
    for ($i = 0; $i < self::NO_TARGET_COUNT; $i++) {
      $id = sprintf('wf_notarget_%d', $i);
      $noTargetIds[] = $id;
      $this->createNoTargetWorkflow($id);
    }

    $refusalIds = [];
    for ($i = 0; $i < self::REFUSAL_COUNT; $i++) {
      $id = sprintf('wf_refuse_%d', $i);
      $refusalIds[] = $id;
      $this->createRefusalWorkflow($id);
    }

    $total = self::MIGRATABLE_COUNT + self::NO_TARGET_COUNT + self::REFUSAL_COUNT;
    $this->assertGreaterThan(self::BATCH_SIZE, $total, 'Fixture must exceed one batch to prove multi-pass progression.');

    $run1 = $this->driveHookToCompletion();

    // More than one pass was needed — the batching actually batches.
    $this->assertGreaterThan(1, $run1['passes'], 'Expected the hook to need more than one batch pass.');
    $this->assertSame($total, end($run1['progressHistory']), 'Final cumulative progress must cover every workflow.');

    // Every migratable workflow's node followed the map.
    foreach ($migratableIds as $id) {
      $stored = $this->reload($id);
      $node = $this->findNode($stored->getNodes(), 'x');
      $this->assertNotNull($node);
      $this->assertSame('extractor_type', $this->nodeTypeId($node));
      $edge = $this->findEdge($stored->getEdges(), 'e_in');
      $this->assertSame('x-output-data', $edge['sourceHandle'] ?? NULL);
      $this->assertArrayHasKey($id . ':x', array_flip($run1['migrated']));
    }

    // Untouched workflows carried no calc_type instance and stay exactly so.
    foreach ($noTargetIds as $id) {
      $stored = $this->reload($id);
      $node = $this->findNode($stored->getNodes(), 'solo');
      $this->assertNotNull($node);
      $this->assertSame('extractor_type', $this->nodeTypeId($node));
    }

    // Refused workflows keep their calc_type node, and the refusal was
    // collected rather than aborting the whole run.
    foreach ($refusalIds as $id) {
      $stored = $this->reload($id);
      $node = $this->findNode($stored->getNodes(), 'x');
      $this->assertNotNull($node);
      $this->assertSame('calc_type', $this->nodeTypeId($node));
      $this->assertArrayHasKey($id, $run1['refused']);
      $this->assertSame(
        [WorkflowMigrationServiceInterface::UNMAPPED_WIRED_PORT],
        $run1['refused'][$id],
      );
    }

    // Snapshot every workflow's raw stored shape after run 1.
    $allIds = [...$migratableIds, ...$noTargetIds, ...$refusalIds];
    $before = [];
    foreach ($allIds as $id) {
      $before[$id] = $this->rawShape($this->reload($id));
    }

    // Re-running the whole hook is safe: every workflow is now either
    // already-migrated (Noop) or refused identically (still nothing saved).
    $run2 = $this->driveHookToCompletion();
    $this->assertSame([], $run2['migrated'], 'A second run must apply nothing new.');

    foreach ($allIds as $id) {
      $after = $this->rawShape($this->reload($id));
      $this->assertSame($before[$id], $after, sprintf('Workflow "%s" must be byte-identical after the idempotent rerun.', $id));
    }

    // The one refusal reproduces identically, rather than escalating.
    foreach ($refusalIds as $id) {
      $this->assertArrayHasKey($id, $run2['refused']);
      $this->assertSame($run1['refused'][$id], $run2['refused'][$id]);
    }
  }

  /**
   * Drives {@see self::runMigrationHookPass()} to `#finished === 1`.
   *
   * @return array{migrated: list<string>, refused: array<string, list<string>>, passes: int, progressHistory: list<int>}
   *   The aggregated outcome across every pass.
   */
  private function driveHookToCompletion(): array {
    $sandbox = NULL;
    $migrated = [];
    $refused = [];
    $passes = 0;
    $progressHistory = [];

    do {
      $pass = $this->runMigrationHookPass($sandbox);
      $passes++;
      $migrated = [...$migrated, ...$pass['migrated']];
      foreach ($pass['refused'] as $id => $codes) {
        $refused[$id] = $codes;
      }
      $progressHistory[] = is_int($sandbox['progress'] ?? NULL) ? $sandbox['progress'] : 0;
    } while (($sandbox['#finished'] ?? 1) !== 1);

    return [
      'migrated' => $migrated,
      'refused' => $refused,
      'passes' => $passes,
      'progressHistory' => $progressHistory,
    ];
  }

  /**
   * One `$sandbox`-batched pass, shaped exactly like a post-update hook body.
   *
   * Every "calc_type" instance on every workflow in the batch becomes
   * "extractor_type" via
   * {@see WorkflowMigrationServiceInterface::replaceNodeType()} with a fixed
   * port map. A refusal is collected and the walk continues —
   * one broken workflow must not abort the deploy. A workflow that carries
   * no "calc_type" instance, or whose instance is already migrated, costs
   * nothing beyond the lookup: `replaceNodeType()`'s own idempotency
   * detects the already-migrated case as a `Noop`.
   *
   * @param array<string, mixed>|null $sandbox
   *   The batch sandbox, by reference — `NULL` starts a fresh run.
   *
   * @param-out array<string, mixed> $sandbox
   *
   * @return array{migrated: list<string>, refused: array<string, list<string>>}
   *   The workflow:node ids migrated this pass, and refusal codes keyed by
   *   workflow id.
   */
  private function runMigrationHookPass(?array &$sandbox): array {
    $storage = $this->entityTypeManager->getStorage('flowdrop_workflow');

    if (!isset($sandbox['ids'])) {
      $sandbox['ids'] = $storage->getQuery()->accessCheck(FALSE)->execute();
      $sandbox['total'] = count($sandbox['ids']);
      $sandbox['progress'] = 0;
    }

    $ids = is_array($sandbox['ids']) ? $sandbox['ids'] : [];
    $progress = is_int($sandbox['progress'] ?? NULL) ? $sandbox['progress'] : 0;
    $total = is_int($sandbox['total'] ?? NULL) ? $sandbox['total'] : 0;

    $migrated = [];
    $refused = [];

    $batch = array_splice($ids, 0, self::BATCH_SIZE);
    $sandbox['ids'] = $ids;
    foreach ($batch as $id) {
      $progress++;
      $workflow = is_string($id) ? $storage->load($id) : NULL;
      if (!$workflow instanceof FlowDropWorkflowInterface) {
        continue;
      }

      $targetNodeIds = [];
      foreach ($workflow->getNodes() as $node) {
        if (is_array($node) && NodeAnchor::read($node) === 'calc_type') {
          $nodeId = $node['id'] ?? NULL;
          if (is_string($nodeId)) {
            $targetNodeIds[] = $nodeId;
          }
        }
      }

      foreach ($targetNodeIds as $nodeId) {
        $report = $this->migrator->replaceNodeType($workflow, $nodeId, 'extractor_type', [
          'inputs' => ['values' => 'data'],
          'outputs' => ['values' => 'data'],
        ]);
        if ($report->isApplied()) {
          $migrated[] = $id . ':' . $nodeId;
        }
        elseif ($report->isRefused()) {
          $refused[$id] = $report->refusalCodes();
        }
      }
    }

    $sandbox['progress'] = $progress;
    $sandbox['#finished'] = ($ids === [] || $total === 0) ? 1 : $progress / $total;

    return ['migrated' => $migrated, 'refused' => $refused];
  }

  /**
   * Creates a workflow with one cleanly migratable "calc_type" instance.
   *
   * @param string $id
   *   The workflow id.
   */
  private function createMigratableWorkflow(string $id): void {
    $this->createWorkflow($id, [
      $this->calcNode('x'),
      $this->calcNode('y'),
    ], [
      $this->edge('e_in', 'x', 'output', 'values', 'y', 'input', 'values'),
    ]);
  }

  /**
   * Creates a workflow carrying no "calc_type" instance at all.
   *
   * @param string $id
   *   The workflow id.
   */
  private function createNoTargetWorkflow(string $id): void {
    $this->createWorkflow($id, [
      ['id' => 'solo', 'data' => ['metadata' => ['node_type_id' => 'extractor_type']]],
    ], []);
  }

  /**
   * Creates a workflow whose "calc_type" instance the port map refuses.
   *
   * Wires the "result" output — not covered by the migration's port map —
   * so `replaceNodeType()`'s preflight refuses with
   * {@see WorkflowMigrationServiceInterface::UNMAPPED_WIRED_PORT} rather
   * than mutating anything.
   *
   * @param string $id
   *   The workflow id.
   */
  private function createRefusalWorkflow(string $id): void {
    $this->createWorkflow($id, [
      $this->calcNode('x'),
      $this->calcNode('z'),
    ], [
      $this->edge('e_unmapped', 'x', 'output', 'result', 'z', 'input', 'values'),
    ]);
  }

  /**
   * Creates and saves a workflow with the given nodes/edges.
   *
   * @param string $id
   *   The workflow id.
   * @param array<int, array<string, mixed>> $nodes
   *   The nodes.
   * @param array<int, array<string, mixed>> $edges
   *   The edges.
   */
  private function createWorkflow(string $id, array $nodes, array $edges): void {
    $storage = $this->entityTypeManager->getStorage('flowdrop_workflow');
    $entity = $storage->create(['id' => $id, 'label' => $id]);
    if (!$entity instanceof FlowDropWorkflowInterface) {
      throw new \RuntimeException('Failed to create workflow test entity.');
    }
    $entity->setNodes($nodes);
    $entity->setEdges($edges);
    $entity->save();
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
   * Captures a workflow's raw stored shape, for byte-identical comparison.
   *
   * @param \Drupal\flowdrop_workflow\FlowDropWorkflowInterface $workflow
   *   The workflow.
   *
   * @return array{nodes: array<int, array<string, mixed>>, edges: array<int, array<string, mixed>>, inputPorts: array<int, array<string, mixed>>, outputPorts: array<int, array<string, mixed>>}
   *   The raw shape.
   */
  private function rawShape(FlowDropWorkflowInterface $workflow): array {
    return [
      'nodes' => $workflow->getNodes(),
      'edges' => $workflow->getEdges(),
      'inputPorts' => $workflow->getInputPorts(),
      'outputPorts' => $workflow->getOutputPorts(),
    ];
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
