<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop_workflow\FlowDropWorkflowInterface;

/**
 * Covers the loopback-edge legalization post_update on stored workflows.
 *
 * Injecting the reserved `loop_back` input on every re-enterable node type
 * moved the port out of R7.d (metadata-undeclared, out of scope) and into
 * declared-and-hidden, so R7.a now rejects an edge landing on it. That is a
 * regression against stored data: a workflow nobody touched stops validating
 * at save AND at launch, where the validator re-runs. The hook writes the
 * instance-level exposure override R7.c accepts.
 *
 * Covers spec-registry: R7.c (an instance override legalizes the edge).
 * Covers spec-registry: SCH-32 (the injection's stored-workflow consequence).
 * Covers spec-registry: EXPO-19 (stored loopback edges stay legal on upgrade).
 *
 * @group flowdrop_workflow
 */
#[Group('flowdrop_workflow')]
#[RunTestsInSeparateProcesses]
class LoopBackEdgeLegalizationUpdateTest extends EntityKernelTestBase {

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
    'flowdrop_workflow',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('flowdrop_node_type');
    $this->installEntitySchema('flowdrop_workflow');
    $this->installConfig(['flowdrop_node_processor']);
    $this->container->get('module_handler')->loadInclude('flowdrop_workflow', 'post_update.php');
  }

  /**
   * Builds a stored node anchored to a node type.
   *
   * @param string $id
   *   The node id.
   * @param string $nodeTypeId
   *   The node type id the node anchors to.
   * @param array<string, mixed> $config
   *   The node's `data.config` value.
   *
   * @return array<string, mixed>
   *   The stored node.
   */
  private static function node(string $id, string $nodeTypeId, array $config = []): array {
    return [
      'id' => $id,
      'data' => [
        'metadata' => ['node_type_id' => $nodeTypeId],
        'config' => $config,
      ],
    ];
  }

  /**
   * Builds a stored loopback edge landing on a node.
   *
   * @param string $id
   *   The edge id.
   * @param string $source
   *   The source node id.
   * @param string $target
   *   The target node id whose loopback input the edge re-enters.
   *
   * @return array<string, mixed>
   *   The stored edge.
   */
  private static function loopBackEdge(string $id, string $source, string $target): array {
    return [
      'id' => $id,
      'source' => $source,
      'sourceHandle' => $source . '-output-result',
      'target' => $target,
      'targetHandle' => $target . '-input-' . ReservedName::PORT_LOOPBACK,
    ];
  }

  /**
   * Saves a workflow with the given nodes and edges.
   *
   * @param string $id
   *   The workflow id.
   * @param array<int, array<string, mixed>> $nodes
   *   The stored nodes.
   * @param array<int, array<string, mixed>> $edges
   *   The stored edges.
   */
  private function saveWorkflow(string $id, array $nodes, array $edges): void {
    $workflow = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_workflow')
      ->create(['id' => $id, 'label' => $id]);
    $this->assertInstanceOf(FlowDropWorkflowInterface::class, $workflow);
    $workflow->setNodes($nodes)->setEdges($edges);
    $workflow->save();
  }

  /**
   * Returns a stored node's `data.config.ports` value.
   *
   * @param string $workflowId
   *   The workflow id.
   * @param string $nodeId
   *   The node id.
   *
   * @return mixed
   *   The stored ports value, or NULL when the node stores none.
   */
  private function storedPorts(string $workflowId, string $nodeId): mixed {
    $workflow = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_workflow')->load($workflowId);
    $this->assertInstanceOf(FlowDropWorkflowInterface::class, $workflow);
    foreach ($workflow->getNodes() as $node) {
      if (($node['id'] ?? NULL) === $nodeId) {
        $data = $node['data'] ?? NULL;
        $config = is_array($data) ? ($data['config'] ?? NULL) : NULL;
        return is_array($config) ? ($config[ReservedName::PORTS] ?? NULL) : NULL;
      }
    }
    $this->fail(sprintf('Node "%s" is not in workflow "%s".', $nodeId, $workflowId));
  }

  /**
   * Drives the batched hook to completion, as update.php would.
   *
   * @return array<string, mixed>
   *   The final sandbox, for assertions on the pass bookkeeping.
   */
  private function runUpdateHook(): array {
    $sandbox = [];
    do {
      flowdrop_workflow_post_update_legalize_loopback_edges($sandbox);
    } while (($sandbox['#finished'] ?? 1) !== 1);
    return $sandbox;
  }

  /**
   * The hook exposes the loopback input only where the edge needs it.
   */
  public function testOnlyNodesWhoseLoopbackPortIsHiddenAreRepaired(): void {
    $this->saveWorkflow(
      'loops',
      [
        // Ordinary processor: the port is injected and ships hidden.
        self::node('calc1', 'calculator'),
        // Hand-declares `loop_back`, so it resolves to exposed already.
        self::node('reason1', 'reason'),
        // Non-executable: no loopback port at all, R7.d keeps the edge legal.
        self::node('note1', 'note'),
        self::node('src', 'calculator'),
      ],
      [
        self::loopBackEdge('e1', 'src', 'calc1'),
        self::loopBackEdge('e2', 'src', 'reason1'),
        self::loopBackEdge('e3', 'src', 'note1'),
      ],
    );

    $this->runUpdateHook();

    $this->assertSame(
      [
        'inputs' => [['id' => ReservedName::PORT_LOOPBACK, 'exposed' => TRUE]],
        'outputs' => [],
      ],
      $this->storedPorts('loops', 'calc1'),
    );
    $this->assertNull($this->storedPorts('loops', 'reason1'),
      'A hand-declared loopback port is already exposed; no override is needed.');
    $this->assertNull($this->storedPorts('loops', 'note1'),
      'A node type with no loopback port leaves the edge out of R7 scope.');
    $this->assertNull($this->storedPorts('loops', 'src'),
      'A node no loopback edge lands on is untouched.');
  }

  /**
   * The repaired workflow stops earning the R7 rejection.
   *
   * The shape assertions above are only worth anything if the validator agrees,
   * so this drives the real rule end to end.
   */
  public function testTheRejectedEdgeValidatesAfterTheRepair(): void {
    $nodes = [self::node('calc1', 'calculator'), self::node('src', 'calculator')];
    $edges = [self::loopBackEdge('e1', 'src', 'calc1')];
    $this->saveWorkflow('loops', $nodes, $edges);

    $this->assertSame(['R7_EDGE_TARGET_NOT_EXPOSED'], $this->exposureErrorCodes($nodes, $edges),
      'The fixture must reproduce the regression before the hook runs.');

    $this->runUpdateHook();

    $workflow = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_workflow')->load('loops');
    $this->assertInstanceOf(FlowDropWorkflowInterface::class, $workflow);
    $this->assertSame([], $this->exposureErrorCodes($workflow->getNodes(), $workflow->getEdges()));
  }

  /**
   * Runs the validator and returns the R7 target-exposure error codes.
   *
   * @param array<int, array<string, mixed>> $nodes
   *   The stored nodes.
   * @param array<int, array<string, mixed>> $edges
   *   The stored edges.
   *
   * @return list<string>
   *   The R7 target-exposure codes reported, in order.
   */
  private function exposureErrorCodes(array $nodes, array $edges): array {
    $result = $this->container->get('flowdrop_workflow.validator')
      ->validate($nodes, $edges, [], []);
    $codes = [];
    foreach ($result->getErrors() as $error) {
      if ($error->getCode() === 'R7_EDGE_TARGET_NOT_EXPOSED') {
        $codes[] = $error->getCode();
      }
    }
    return $codes;
  }

  /**
   * An author who exposed the port keeps their entry untouched.
   */
  public function testAnExistingExposedOverrideIsLeftAlone(): void {
    $node = self::node('calc1', 'calculator', [
      ReservedName::PORTS => [
        'inputs' => [
          ['id' => 'a', 'exposed' => FALSE],
          ['id' => ReservedName::PORT_LOOPBACK, 'exposed' => TRUE],
        ],
        'outputs' => [['id' => 'result', 'exposed' => TRUE]],
      ],
    ]);
    $this->saveWorkflow('loops', [$node, self::node('src', 'calculator')], [self::loopBackEdge('e1', 'src', 'calc1')]);
    $before = $this->storedPorts('loops', 'calc1');

    $this->runUpdateHook();

    $this->assertSame($before, $this->storedPorts('loops', 'calc1'));
  }

  /**
   * Re-running the hook changes nothing.
   */
  public function testRepairIsIdempotent(): void {
    $this->saveWorkflow(
      'loops',
      [self::node('calc1', 'calculator'), self::node('src', 'calculator')],
      [self::loopBackEdge('e1', 'src', 'calc1')],
    );

    $this->runUpdateHook();
    $after = $this->storedPorts('loops', 'calc1');

    $this->runUpdateHook();
    $this->assertSame($after, $this->storedPorts('loops', 'calc1'));
  }

  /**
   * The walk is batched: one pass handles 25 workflows, then yields.
   *
   * Workflow entities are large; an unbatched loadMultiple() over all of them
   * is exactly what this module's post_update walks already refuse to do.
   */
  public function testTheWalkIsBatchedAcrossPasses(): void {
    for ($i = 1; $i <= 26; $i++) {
      $this->saveWorkflow(
        'loops' . $i,
        [self::node('calc1', 'calculator'), self::node('src', 'calculator')],
        [self::loopBackEdge('e1', 'src', 'calc1')],
      );
    }

    $sandbox = [];
    flowdrop_workflow_post_update_legalize_loopback_edges($sandbox);
    $this->assertSame(25, $sandbox['progress'],
      'The first pass stops at the batch size.');
    $this->assertLessThan(1, $sandbox['#finished']);

    flowdrop_workflow_post_update_legalize_loopback_edges($sandbox);
    $this->assertSame(26, $sandbox['progress']);
    $this->assertSame(26, $sandbox['updated']);
    $this->assertSame(1, $sandbox['#finished']);

    $expected = [
      'inputs' => [['id' => ReservedName::PORT_LOOPBACK, 'exposed' => TRUE]],
      'outputs' => [],
    ];
    $this->assertSame($expected, $this->storedPorts('loops1', 'calc1'));
    $this->assertSame($expected, $this->storedPorts('loops26', 'calc1'));
  }

}
