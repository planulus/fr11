<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Unit\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\WorkflowMutationInterface;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\AddEdge;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\AddExposureEntry;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\ClearExposureTurn;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\InsertNode;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\RemoveEdge;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\RemoveExposureEntry;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\RemoveNode;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\RemoveNodeConfigKey;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\RenamePortHandles;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\ReplaceNodeType;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\RewireEdge;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\RewriteExposureEntry;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\SetExposureTurn;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\SetNodeConfig;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\SetThirdPartySetting;
use Drupal\Core\Config\Entity\ThirdPartySettingsInterface;
use Drupal\flowdrop_workflow\Service\WorkflowMutator;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\Tests\UnitTestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests the WorkflowMutator — the single applier of mutation primitives.
 *
 * Covers each primitive, the node-removal → edge cascade, and the precedence
 * rule that a node removal supersedes config edits on the same node.
 *
 * @group flowdrop_workflow
 */
#[Group('flowdrop_workflow')]
#[CoversClass(WorkflowMutator::class)]
class WorkflowMutatorTest extends UnitTestCase {

  use FlowDropArrayAssertionsTrait;
  use ProphecyTrait;

  /**
   * The captured node list passed to setNodes().
   *
   * @var array<int, mixed>|null
   */
  private ?array $capturedNodes = NULL;

  /**
   * The captured edge list passed to setEdges().
   *
   * @var array<int, mixed>|null
   */
  private ?array $capturedEdges = NULL;

  /**
   * The captured exposure map passed to setInputPorts().
   *
   * @var array<int, mixed>|null
   */
  private ?array $capturedInputPorts = NULL;

  /**
   * The captured exposure map passed to setOutputPorts().
   *
   * @var array<int, mixed>|null
   */
  private ?array $capturedOutputPorts = NULL;

  /**
   * Applies the mutations to a workflow seeded with the given nodes/edges.
   *
   * @param array<int, array<string, mixed>> $nodes
   *   The seed nodes.
   * @param array<int, array<string, mixed>> $edges
   *   The seed edges.
   * @param list<\Drupal\flowdrop_workflow\Diagnostic\Mutation\WorkflowMutationInterface> $mutations
   *   The mutations to apply.
   * @param array<int, array<string, mixed>> $inputPorts
   *   The seed input exposure map.
   * @param array<int, array<string, mixed>> $outputPorts
   *   The seed output exposure map.
   */
  private function apply(array $nodes, array $edges, array $mutations, array $inputPorts = [], array $outputPorts = []): void {
    $workflow = $this->prophesize(WorkflowDefinitionInterface::class);
    $workflow->getNodes()->willReturn($nodes);
    $workflow->getEdges()->willReturn($edges);
    $workflow->getInputPorts()->willReturn($inputPorts);
    $workflow->getOutputPorts()->willReturn($outputPorts);

    // The setters return $this (typed `static`), so the capture closures must
    // return the revealed double. $double is filled by reference before apply()
    // triggers them.
    $capturedNodes = NULL;
    $capturedEdges = NULL;
    $capturedInputPorts = NULL;
    $capturedOutputPorts = NULL;
    $double = NULL;
    $workflow->setNodes(Argument::any())->will(function (array $args) use (&$capturedNodes, &$double) {
      $capturedNodes = $args[0];
      return $double;
    });
    $workflow->setEdges(Argument::any())->will(function (array $args) use (&$capturedEdges, &$double) {
      $capturedEdges = $args[0];
      return $double;
    });
    $workflow->setInputPorts(Argument::any())->will(function (array $args) use (&$capturedInputPorts, &$double) {
      $capturedInputPorts = $args[0];
      return $double;
    });
    $workflow->setOutputPorts(Argument::any())->will(function (array $args) use (&$capturedOutputPorts, &$double) {
      $capturedOutputPorts = $args[0];
      return $double;
    });

    $double = $workflow->reveal();
    (new WorkflowMutator())->apply($double, $mutations);

    $this->capturedNodes = self::capturedList($capturedNodes);
    $this->capturedEdges = self::capturedList($capturedEdges);
    $this->capturedInputPorts = self::capturedList($capturedInputPorts);
    $this->capturedOutputPorts = self::capturedList($capturedOutputPorts);
  }

  /**
   * Narrows a captured setter argument to the list shape the setters take.
   *
   * @param mixed $value
   *   The captured argument.
   *
   * @return array<int, mixed>|null
   *   The captured list, or NULL when the setter never ran.
   */
  private static function capturedList(mixed $value): ?array {
    return is_array($value) ? array_values($value) : NULL;
  }

  /**
   * A minimal node array.
   *
   * @param string $id
   *   The node id.
   * @param array<string, mixed> $config
   *   The user config.
   * @param string $typeId
   *   The node-type anchor.
   *
   * @return array<string, mixed>
   *   The node.
   */
  private function node(string $id, array $config = [], string $typeId = 'calc'): array {
    return [
      'id' => $id,
      'data' => [
        'config' => $config,
        'metadata' => ['node_type_id' => $typeId],
      ],
    ];
  }

  /**
   * A minimal edge array.
   *
   * @param string $id
   *   The edge id.
   * @param string $source
   *   The source node id.
   * @param string $target
   *   The target node id.
   *
   * @return array<string, mixed>
   *   The edge.
   */
  private function edge(string $id, string $source, string $target): array {
    return ['id' => $id, 'source' => $source, 'target' => $target];
  }

  /**
   * A minimal edge array with explicit source/target handles.
   *
   * @param string $id
   *   The edge id.
   * @param string $source
   *   The source node id.
   * @param string $sourceHandle
   *   The source handle.
   * @param string $target
   *   The target node id.
   * @param string $targetHandle
   *   The target handle.
   *
   * @return array<string, mixed>
   *   The edge.
   */
  private function edgeH(string $id, string $source, string $sourceHandle, string $target, string $targetHandle): array {
    return [
      'id' => $id,
      'source' => $source,
      'sourceHandle' => $sourceHandle,
      'target' => $target,
      'targetHandle' => $targetHandle,
    ];
  }

  /**
   * Returns the captured node ids in order.
   *
   * @return list<string>
   *   The ids.
   */
  private function nodeIds(): array {
    return self::capturedIds($this->capturedNodes);
  }

  /**
   * Returns the captured edge ids in order.
   *
   * @return list<string>
   *   The ids.
   */
  private function edgeIds(): array {
    return self::capturedIds($this->capturedEdges);
  }

  /**
   * Extracts the `id` of every captured item, in order.
   *
   * @param array<int, mixed>|null $captured
   *   The captured list, or NULL when the setter never ran.
   *
   * @return list<string>
   *   The ids.
   */
  private static function capturedIds(?array $captured): array {
    $ids = [];
    foreach ($captured ?? [] as $item) {
      $id = is_array($item) ? ($item['id'] ?? '') : '';
      $ids[] = is_scalar($id) ? (string) $id : '';
    }
    return $ids;
  }

  /**
   * Returns one captured node, asserted into an array shape.
   *
   * @param int $index
   *   The node index in the captured list.
   *
   * @return array<string, mixed>
   *   The captured node.
   */
  private function capturedNode(int $index): array {
    $this->assertNotNull($this->capturedNodes);
    $node = $this->capturedNodes[$index] ?? NULL;
    $this->assertIsArray($node);
    $shaped = [];
    foreach ($node as $key => $value) {
      $shaped[(string) $key] = $value;
    }
    return $shaped;
  }

  /**
   * Returns one captured edge, asserted into an array shape.
   *
   * @param int $index
   *   The edge index in the captured list.
   *
   * @return array<string, mixed>
   *   The captured edge.
   */
  private function capturedEdge(int $index): array {
    $this->assertNotNull($this->capturedEdges);
    $edge = $this->capturedEdges[$index] ?? NULL;
    $this->assertIsArray($edge);
    $shaped = [];
    foreach ($edge as $key => $value) {
      $shaped[(string) $key] = $value;
    }
    return $shaped;
  }

  /**
   * RemoveEdge drops only the named edge.
   */
  public function testRemoveEdge(): void {
    $this->apply(
      [$this->node('a'), $this->node('b')],
      [$this->edge('e1', 'a', 'b'), $this->edge('e2', 'a', 'b')],
      [new RemoveEdge('e1')],
    );
    $this->assertSame(['a', 'b'], $this->nodeIds());
    $this->assertSame(['e2'], $this->edgeIds());
  }

  /**
   * RemoveNode drops the node and cascades to its connected edges.
   */
  public function testRemoveNodeCascadesEdges(): void {
    $this->apply(
      [$this->node('a'), $this->node('b'), $this->node('c')],
      [$this->edge('e1', 'a', 'b'), $this->edge('e2', 'b', 'c'), $this->edge('e3', 'a', 'c')],
      [new RemoveNode('b')],
    );
    $this->assertSame(['a', 'c'], $this->nodeIds());
    // e1 (a→b) and e2 (b→c) both touch b; only e3 (a→c) survives.
    $this->assertSame(['e3'], $this->edgeIds());
  }

  /**
   * SetNodeConfig sets a single key without disturbing others.
   */
  public function testSetNodeConfig(): void {
    $this->apply(
      [$this->node('a', ['keep' => 1])],
      [],
      [new SetNodeConfig('a', 'added', 'v', 'set added')],
    );
    $this->assertSame(['keep' => 1, 'added' => 'v'], $this->assertArrayPath($this->capturedNode(0), 'data.config'));
  }

  /**
   * RemoveNodeConfigKey deletes only the named key.
   */
  public function testRemoveNodeConfigKey(): void {
    $this->apply(
      [$this->node('a', ['drop' => 1, 'keep' => 2])],
      [],
      [new RemoveNodeConfigKey('a', 'drop')],
    );
    $this->assertSame(['keep' => 2], $this->assertArrayPath($this->capturedNode(0), 'data.config'));
  }

  /**
   * ReplaceNodeType re-anchors only the node_type_id.
   */
  public function testReplaceNodeType(): void {
    $this->apply(
      [$this->node('a', ['k' => 1], 'old_type')],
      [],
      [new ReplaceNodeType('a', 'new_type')],
    );
    $node = $this->capturedNode(0);
    $this->assertSame('new_type', $this->assertArrayPath($node, 'data.metadata.node_type_id'));
    // Config untouched.
    $this->assertSame(['k' => 1], $this->assertArrayPath($node, 'data.config'));
  }

  /**
   * A node removal supersedes a config edit queued on the same node.
   */
  public function testRemoveNodeSupersedesConfigEdit(): void {
    $this->apply(
      [$this->node('a', ['k' => 1]), $this->node('b')],
      [],
      [new SetNodeConfig('a', 'k', 99, 'set k'), new RemoveNode('a')],
    );
    $this->assertSame(['b'], $this->nodeIds());
  }

  /**
   * An id-less edge can be removed by its numeric index fallback.
   */
  public function testRemoveIdlessEdgeByIndex(): void {
    $this->apply(
      [$this->node('a'), $this->node('b')],
      // The second edge has no id — the diagnostic falls back to its index.
      [$this->edge('e1', 'a', 'b'), ['source' => 'a', 'target' => 'b']],
      [new RemoveEdge('1')],
    );
    $this->assertSame(['e1'], $this->edgeIds());
  }

  /**
   * RemoveExposureEntry drops one named entry from one side only.
   *
   * Nodes, edges and the other side's map are untouched — the mutation edits
   * the workflow's public manifest, never the graph.
   *
   * Covers spec-registry: R10 (remove-the-exposure-entry mutation).
   */
  public function testRemoveExposureEntry(): void {
    $this->apply(
      [$this->node('a')],
      [],
      [new RemoveExposureEntry('input', 'gone')],
      [
        ['name' => 'gone', 'node_id' => 'a', 'port' => 'x'],
        ['name' => 'kept', 'node_id' => 'a', 'port' => 'y'],
      ],
      [['name' => 'out', 'node_id' => 'a', 'port' => 'z']],
    );
    $this->assertSame(['a'], $this->nodeIds());
    $this->assertSame(
      [['name' => 'kept', 'node_id' => 'a', 'port' => 'y']],
      $this->capturedInputPorts,
    );
    // No output-side removal was requested, so the map is never rewritten.
    $this->assertNull($this->capturedOutputPorts);
  }

  /**
   * An unknown mutation type is rejected — the vocabulary stays closed.
   */
  public function testUnknownMutationThrows(): void {
    $bogus = new class implements WorkflowMutationInterface {

      /**
       * {@inheritdoc}
       */
      public function summary(): string {
        return 'bogus';
      }

    };
    $this->expectException(\InvalidArgumentException::class);
    $this->apply([$this->node('a')], [], [$bogus]);
  }

  /**
   * RewireEdge re-anchors every supplied field.
   */
  public function testRewireEdgeFull(): void {
    $this->apply(
      [$this->node('a'), $this->node('b'), $this->node('c'), $this->node('d')],
      [$this->edgeH('e1', 'a', 'out', 'b', 'in')],
      [new RewireEdge('e1', newSource: 'c', newSourceHandle: 'out2', newTarget: 'd', newTargetHandle: 'in2')],
    );
    $edge = $this->capturedEdge(0);
    $this->assertSame('c', $edge['source']);
    $this->assertSame('out2', $edge['sourceHandle']);
    $this->assertSame('d', $edge['target']);
    $this->assertSame('in2', $edge['targetHandle']);
  }

  /**
   * RewireEdge with only a handle set leaves the anchors untouched.
   */
  public function testRewireEdgePartial(): void {
    $this->apply(
      [$this->node('a'), $this->node('b')],
      [$this->edgeH('e1', 'a', 'out', 'b', 'in')],
      [new RewireEdge('e1', newTargetHandle: 'in2')],
    );
    $edge = $this->capturedEdge(0);
    $this->assertSame('a', $edge['source']);
    $this->assertSame('out', $edge['sourceHandle']);
    $this->assertSame('b', $edge['target']);
    $this->assertSame('in2', $edge['targetHandle']);
  }

  /**
   * RenamePortHandles ('output') rewrites only matching edges and exposure.
   *
   * `$from`/`$to` are bare port names; the mutator parses each edge handle
   * (via `EdgePortClassifier::portName()`) to find the bare port name for
   * comparison, and rebuilds the canonical qualified handle for the match.
   * The output exposure side is rewritten; the input side and non-matching
   * edges are left untouched.
   */
  public function testRenamePortHandlesOutputSide(): void {
    $this->apply(
      [$this->node('a'), $this->node('b'), $this->node('c')],
      [
        // Matches: source is 'a', sourceHandle's bare port is 'result'.
        $this->edgeH('e1', 'a', 'a-output-result', 'b', 'b-input-in'),
        // Does not match: different port name on the same node.
        $this->edgeH('e2', 'a', 'a-output-other', 'c', 'c-input-in'),
        // Does not match: different node, same port name.
        $this->edgeH('e3', 'b', 'b-output-result', 'c', 'c-input-in'),
      ],
      [new RenamePortHandles('a', 'output', 'result', 'renamed')],
      [['name' => 'in_exposed', 'node_id' => 'a', 'port' => 'result']],
      [
        ['name' => 'out_exposed', 'node_id' => 'a', 'port' => 'result'],
        ['name' => 'unrelated', 'node_id' => 'b', 'port' => 'result'],
      ],
    );
    $this->assertSame('a-output-renamed', $this->capturedEdge(0)['sourceHandle']);
    $this->assertSame('a-output-other', $this->capturedEdge(1)['sourceHandle']);
    $this->assertSame('b-output-result', $this->capturedEdge(2)['sourceHandle']);

    // Only the output exposure side is touched, and only the matching entry.
    $this->assertSame(
      [
        ['name' => 'out_exposed', 'node_id' => 'a', 'port' => 'renamed'],
        ['name' => 'unrelated', 'node_id' => 'b', 'port' => 'result'],
      ],
      $this->capturedOutputPorts,
    );
    // The input side was not part of this rename, so it is never rewritten.
    $this->assertNull($this->capturedInputPorts);
  }

  /**
   * RenamePortHandles ('input') matches on target/targetHandle.
   *
   * Only the input exposure side is rewritten.
   */
  public function testRenamePortHandlesInputSide(): void {
    $this->apply(
      [$this->node('a'), $this->node('b')],
      [
        $this->edgeH('e1', 'b', 'b-output-out', 'a', 'a-input-payload'),
        $this->edgeH('e2', 'b', 'b-output-out', 'a', 'a-input-other'),
      ],
      [new RenamePortHandles('a', 'input', 'payload', 'body')],
      [['name' => 'in_exposed', 'node_id' => 'a', 'port' => 'payload']],
      [['name' => 'out_exposed', 'node_id' => 'a', 'port' => 'payload']],
    );
    $this->assertSame('a-input-body', $this->capturedEdge(0)['targetHandle']);
    $this->assertSame('a-input-other', $this->capturedEdge(1)['targetHandle']);
    $this->assertSame(
      [['name' => 'in_exposed', 'node_id' => 'a', 'port' => 'body']],
      $this->capturedInputPorts,
    );
    // Output side untouched: the rename was on the input side.
    $this->assertNull($this->capturedOutputPorts);
  }

  /**
   * A single bare-name RenamePortHandles renames both domains, side-scoped.
   *
   * An edge for the same node's OTHER side, sharing the same bare port name,
   * is untouched. This is the canonical proof for the fix that made
   * RenamePortHandles own both the edge-handle and exposure-entry domains
   * from one record: taking bare port names lets it match either kind of
   * reference (previously the mutator compared the whole handle string, so
   * it never matched a bare name at all).
   */
  public function testRenamePortHandlesBareNameOwnsBothDomainsSideScoped(): void {
    $this->apply(
      [$this->node('a'), $this->node('b')],
      [
        // Output side of 'a', port 'result': matches and is renamed.
        $this->edgeH('e_out', 'a', 'a-output-result', 'b', 'b-input-in'),
        // Input side of 'a', SAME bare port name 'result': untouched, since
        // the rename is scoped to the output side only.
        $this->edgeH('e_in', 'b', 'b-output-x', 'a', 'a-input-result'),
      ],
      [new RenamePortHandles('a', 'output', 'result', 'renamed')],
      [],
      [['name' => 'wf_out', 'node_id' => 'a', 'port' => 'result']],
    );

    $this->assertSame('a-output-renamed', $this->capturedEdge(0)['sourceHandle']);
    $this->assertSame('a-input-result', $this->capturedEdge(1)['targetHandle']);

    $this->assertSame(
      [['name' => 'wf_out', 'node_id' => 'a', 'port' => 'renamed']],
      $this->capturedOutputPorts,
    );
    // The input exposure map was never part of this (output-side) rename.
    $this->assertNull($this->capturedInputPorts);
  }

  /**
   * InsertNode appends the supplied raw node.
   */
  public function testInsertNodeAppends(): void {
    $newNode = $this->node('new', ['k' => 1], 'a_type');
    $this->apply(
      [$this->node('a')],
      [],
      [new InsertNode($newNode)],
    );
    $this->assertSame(['a', 'new'], $this->nodeIds());
    $this->assertSame(['k' => 1], $this->assertArrayPath($this->capturedNode(1), 'data.config'));
  }

  /**
   * InsertNode is a no-op when a node with that id already exists.
   */
  public function testInsertNodeNoOpWhenIdExists(): void {
    $this->apply(
      [$this->node('a', ['original' => TRUE])],
      [],
      [new InsertNode($this->node('a', ['clobbered' => TRUE]))],
    );
    $this->assertSame(['a'], $this->nodeIds());
    $this->assertSame(['original' => TRUE], $this->assertArrayPath($this->capturedNode(0), 'data.config'));
  }

  /**
   * AddEdge appends the supplied raw edge.
   */
  public function testAddEdgeAppends(): void {
    $this->apply(
      [$this->node('a'), $this->node('b')],
      [$this->edge('e1', 'a', 'b')],
      [new AddEdge($this->edge('e2', 'a', 'b'))],
    );
    $this->assertSame(['e1', 'e2'], $this->edgeIds());
  }

  /**
   * AddEdge is a no-op when an edge with that id already exists.
   */
  public function testAddEdgeNoOpWhenIdExists(): void {
    $this->apply(
      [$this->node('a'), $this->node('b')],
      [$this->edge('e1', 'a', 'b')],
      [new AddEdge($this->edge('e1', 'a', 'a'))],
    );
    $this->assertSame(['e1'], $this->edgeIds());
    // The original edge survives untouched — the add did not clobber it.
    $this->assertSame('b', $this->capturedEdge(0)['target']);
  }

  /**
   * An added edge whose endpoint is removed in the same call does not survive.
   *
   * AddEdge is subject to the same node-removal cascade as any other edge.
   */
  public function testAddEdgeCascadesWhenEndpointRemoved(): void {
    $this->apply(
      [$this->node('a'), $this->node('b')],
      [],
      [new RemoveNode('b'), new AddEdge($this->edge('e1', 'a', 'b'))],
    );
    $this->assertSame(['a'], $this->nodeIds());
    $this->assertSame([], $this->edgeIds());
  }

  /**
   * RewriteExposureEntry sets a new node_id/port on the matching entry.
   */
  public function testRewriteExposureEntry(): void {
    $this->apply(
      [$this->node('a')],
      [],
      [new RewriteExposureEntry('input', 'exposed', newNodeId: 'b', newPort: 'newport')],
      [
        ['name' => 'exposed', 'node_id' => 'a', 'port' => 'oldport'],
        ['name' => 'other', 'node_id' => 'a', 'port' => 'x'],
      ],
    );
    $this->assertSame(
      [
        ['name' => 'exposed', 'node_id' => 'b', 'port' => 'newport'],
        ['name' => 'other', 'node_id' => 'a', 'port' => 'x'],
      ],
      $this->capturedInputPorts,
    );
    $this->assertNull($this->capturedOutputPorts);
  }

  /**
   * AddExposureEntry appends, idempotent by exposed name.
   *
   * Covers spec-registry: TURN-5 (the doctor's remedy primitives).
   */
  public function testAddExposureEntryAppendsOncePerName(): void {
    $entry = ['name' => 'reply', 'node_id' => 'out', 'port' => 'message', 'turn' => 'reply'];
    $this->apply(
      [$this->node('out')],
      [],
      [
        new AddExposureEntry('output', $entry),
        new AddExposureEntry('output', ['name' => 'reply', 'node_id' => 'other', 'port' => 'x']),
        new AddExposureEntry('output', ['name' => 'taken', 'node_id' => 'other', 'port' => 'x']),
      ],
      [],
      [['name' => 'taken', 'node_id' => 'out', 'port' => 'format']],
    );
    $this->assertSame([
      ['name' => 'taken', 'node_id' => 'out', 'port' => 'format'],
      $entry,
    ], $this->capturedOutputPorts);
    $this->assertNull($this->capturedInputPorts);
  }

  /**
   * SetExposureTurn writes the turn and adds only missing meta keys.
   *
   * Covers spec-registry: TURN-5 (the doctor's remedy primitives).
   */
  public function testSetExposureTurnKeepsTheAuthorsMeta(): void {
    $this->apply(
      [$this->node('in')],
      [],
      [new SetExposureTurn('input', 'past', 'history', ['limit' => 10, 'source' => 'derived'])],
      [
        ['name' => 'past', 'node_id' => 'in', 'port' => 'history', 'meta' => ['limit' => 3]],
        ['name' => 'other', 'node_id' => 'in', 'port' => 'message'],
      ],
    );
    $this->assertSame([
      [
        'name' => 'past',
        'node_id' => 'in',
        'port' => 'history',
        'meta' => ['limit' => 3, 'source' => 'derived'],
        'turn' => 'history',
      ],
      ['name' => 'other', 'node_id' => 'in', 'port' => 'message'],
    ], $this->capturedInputPorts);
  }

  /**
   * ClearExposureTurn removes the turn and the meta keys it owned, no more.
   *
   * Covers spec-registry: TURN-5 (the doctor's remedy primitives).
   */
  public function testClearExposureTurnKeepsTheAuthorsMeta(): void {
    $this->apply(
      [$this->node('in')],
      [],
      [
        new ClearExposureTurn('input', 'past', ['limit']),
        new ClearExposureTurn('input', 'message'),
        new ClearExposureTurn('input', 'gone'),
      ],
      [
        [
          'name' => 'past',
          'node_id' => 'in',
          'port' => 'history',
          'turn' => 'history',
          'meta' => ['limit' => 3, 'note' => 'mine'],
        ],
        ['name' => 'message', 'node_id' => 'in', 'port' => 'message', 'turn' => 'message', 'meta' => ['limit' => 7]],
        ['name' => 'plain', 'node_id' => 'in', 'port' => 'other', 'meta' => ['limit' => 1]],
      ],
    );
    $this->assertSame([
      ['name' => 'past', 'node_id' => 'in', 'port' => 'history', 'meta' => ['note' => 'mine']],
      // `limit` is the turn's only on a history entry: here it was not listed.
      ['name' => 'message', 'node_id' => 'in', 'port' => 'message', 'meta' => ['limit' => 7]],
      ['name' => 'plain', 'node_id' => 'in', 'port' => 'other', 'meta' => ['limit' => 1]],
    ], $this->capturedInputPorts);
  }

  /**
   * SetThirdPartySetting stores a value, and a NULL value removes the key.
   */
  public function testSetThirdPartySettingStoresAndRemoves(): void {
    $workflow = $this->prophesize(WorkflowDefinitionInterface::class);
    $workflow->willImplement(ThirdPartySettingsInterface::class);
    $workflow->getNodes()->willReturn([]);
    $workflow->getEdges()->willReturn([]);
    $workflow->getInputPorts()->willReturn([]);
    $workflow->getOutputPorts()->willReturn([]);
    $workflow->setNodes(Argument::any())->willReturn($workflow);
    $workflow->setEdges(Argument::any())->willReturn($workflow);
    $workflow->setThirdPartySetting('flowdrop_playground', 'chat', ['message' => 'q'])->shouldBeCalledOnce()->willReturn($workflow);
    $workflow->unsetThirdPartySetting('flowdrop_playground', 'old')->shouldBeCalledOnce()->willReturn($workflow);

    (new WorkflowMutator())->apply($workflow->reveal(), [
      new SetThirdPartySetting('flowdrop_playground', 'chat', ['message' => 'q']),
      new SetThirdPartySetting('flowdrop_playground', 'old', NULL),
    ]);
  }

  /**
   * RewriteExposureEntry is a no-op when no entry matches the given name.
   */
  public function testRewriteExposureEntryNoOpWhenNoMatch(): void {
    $this->apply(
      [$this->node('a')],
      [],
      [new RewriteExposureEntry('input', 'gone', newNodeId: 'b')],
      [['name' => 'kept', 'node_id' => 'a', 'port' => 'x']],
    );
    // The exposure setter still runs (a rewrite was requested on this side),
    // but the stored entries are unchanged since none matched.
    $this->assertSame(
      [['name' => 'kept', 'node_id' => 'a', 'port' => 'x']],
      $this->capturedInputPorts,
    );
  }

  /**
   * Precedence: a RewireEdge onto a node removed in the same call cascades.
   *
   * The cascade rule is checked against the edge's final (post-rewire)
   * endpoints, not its original ones.
   */
  public function testRewireEdgeOntoRemovedNodeCascades(): void {
    $this->apply(
      [$this->node('a'), $this->node('b'), $this->node('c')],
      [$this->edge('e1', 'a', 'b')],
      [new RemoveNode('c'), new RewireEdge('e1', newTarget: 'c')],
    );
    $this->assertSame(['a', 'b'], $this->nodeIds());
    $this->assertSame([], $this->edgeIds());
  }

}
