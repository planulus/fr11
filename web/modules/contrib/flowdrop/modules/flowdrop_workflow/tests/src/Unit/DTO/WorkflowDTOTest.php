<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Unit\DTO;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop_workflow\DTO\WorkflowDTO;
use Drupal\Tests\UnitTestCase;

/**
 * Tests WorkflowDTO's repair-on-read pruning of dangling edges.
 *
 * The editor cannot persist an edge that references a missing node, so an
 * orphan only arises from hand-edited JSON, an import, or a migration. The DTO
 * is the normalization point the orchestrator and compiler read through, so it
 * prunes such edges to keep that graph consistent (the save path rejects the
 * same condition via WorkflowValidator R8). Pruned edges remain observable via
 * getDroppedEdges() so a caller can surface them.
 *
 * Covers spec-registry: STORE-10 (read-path edge pruning, config-merge
 * precedence, duplicate-id collapse).
 *
 * @group flowdrop_workflow
 */
#[Group('flowdrop_workflow')]
#[CoversClass(WorkflowDTO::class)]
class WorkflowDTOTest extends UnitTestCase {

  /**
   * Builds raw workflow data with the given nodes and edges.
   *
   * @param list<string> $nodeIds
   *   The node ids to include.
   * @param list<array<string, mixed>> $edges
   *   The raw edges.
   *
   * @return array<string, mixed>
   *   The raw workflow data.
   */
  private function workflowData(array $nodeIds, array $edges): array {
    return [
      'id' => 'wf',
      'nodes' => array_map(static fn (string $id): array => ['id' => $id], $nodeIds),
      'edges' => $edges,
    ];
  }

  /**
   * An edge whose target node is absent is pruned and recorded as dropped.
   */
  public function testPrunesEdgeWithMissingTarget(): void {
    $dto = WorkflowDTO::fromArray($this->workflowData(['a', 'b'], [
      ['id' => 'e1', 'source' => 'a', 'target' => 'b'],
      ['id' => 'e2', 'source' => 'a', 'target' => 'gone'],
    ]));

    $this->assertSame(['e1'], array_keys($dto->getEdges()));
    $this->assertSame(['e2'], array_keys($dto->getDroppedEdges()));
  }

  /**
   * An edge whose source node is absent is pruned.
   */
  public function testPrunesEdgeWithMissingSource(): void {
    $dto = WorkflowDTO::fromArray($this->workflowData(['b'], [
      ['id' => 'e1', 'source' => 'gone', 'target' => 'b'],
    ]));

    $this->assertSame([], array_keys($dto->getEdges()));
    $this->assertSame(['e1'], array_keys($dto->getDroppedEdges()));
  }

  /**
   * A clean graph prunes nothing.
   */
  public function testCleanGraphDropsNothing(): void {
    $dto = WorkflowDTO::fromArray($this->workflowData(['a', 'b'], [
      ['id' => 'e1', 'source' => 'a', 'target' => 'b'],
    ]));

    $this->assertCount(1, $dto->getEdges());
    $this->assertSame([], $dto->getDroppedEdges());
  }

  /**
   * A pruned edge is absent from the edge index, not just the edge list.
   *
   * Guards the previously latent inconsistency where a dangling edge stayed in
   * the edge list while being silently excluded from the index.
   */
  public function testPrunedEdgeIsAbsentFromIndex(): void {
    $dto = WorkflowDTO::fromArray($this->workflowData(['a'], [
      ['id' => 'e1', 'source' => 'a', 'target' => 'gone'],
    ]));

    $this->assertSame([], $dto->getOutgoingEdges('a'));
    $this->assertSame([], $dto->getDependents('a'));
  }

  /**
   * The stored `data.config` value wins over a `metadata.config` default.
   *
   * The merge is array_merge(metadata.config, data.config), so the node-type
   * defaults carried in the metadata cache only FILL keys the author never
   * set. Reading the direction the other way round would let a stale (and
   * attacker-controllable) metadata cache override real user input.
   */
  public function testStoredConfigWinsOverMetadataDefaultsOnCollision(): void {
    $dto = WorkflowDTO::fromArray([
      'id' => 'wf',
      'nodes' => [
        [
          'id' => 'n1',
          'data' => [
            'metadata' => [
              'node_type_id' => 'calculator',
              'config' => ['operation' => 'add', 'precision' => 2],
            ],
            'config' => ['operation' => 'multiply'],
          ],
        ],
      ],
      'edges' => [],
    ]);

    $node = $dto->getNode('n1');
    $this->assertNotNull($node);
    // Collision resolves to the stored value; the untouched default fills in.
    $this->assertSame(
      ['operation' => 'multiply', 'precision' => 2],
      $node->getConfig(),
    );
  }

  /**
   * Duplicate node/edge ids collapse to the LAST occurrence.
   *
   * Nodes and edges are re-keyed by id while being parsed, so a payload
   * carrying the same id twice silently loses every earlier copy. This is
   * exactly why the factory must not sit on the save/validate path: the
   * validator has to see both copies to report the collision.
   */
  public function testDuplicateIdsCollapseToTheLastOccurrence(): void {
    $dto = WorkflowDTO::fromArray([
      'id' => 'wf',
      'nodes' => [
        ['id' => 'a', 'data' => ['label' => 'first']],
        ['id' => 'b', 'data' => ['label' => 'second']],
        ['id' => 'a', 'data' => ['label' => 'third']],
      ],
      'edges' => [
        ['id' => 'e1', 'source' => 'a', 'target' => 'b'],
        ['id' => 'e1', 'source' => 'b', 'target' => 'a'],
      ],
    ]);

    $this->assertSame(['a', 'b'], array_keys($dto->getNodes()));
    $this->assertSame('third', $dto->getNode('a')?->getLabel());

    $this->assertSame(['e1'], array_keys($dto->getEdges()));
    $this->assertSame('b', $dto->getEdges()['e1']->getSource());
  }

}
