<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Unit\Service;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_pipeline\Service\WorkflowStamp;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins what makes a workflow "a new version" and which nodes count as edited.
 *
 * @group flowdrop_pipeline
 */
#[Group('flowdrop_pipeline')]
#[CoversClass(WorkflowStamp::class)]
class WorkflowStampTest extends UnitTestCase {

  /**
   * A node as the editor stores it.
   *
   * @param string $id
   *   The node id.
   * @param array<string, mixed> $config
   *   The node config.
   * @param string $label
   *   The node label.
   * @param int $x
   *   The node's horizontal position.
   *
   * @return array<string, mixed>
   *   The node.
   */
  private static function node(string $id, array $config = [], string $label = 'A node', int $x = 0): array {
    return [
      'id' => $id,
      'position' => ['x' => $x, 'y' => 0],
      'measured' => ['width' => 290, 'height' => 105],
      'data' => ['label' => $label, 'config' => $config, 'metadata' => ['node_type_id' => 'text_input']],
    ];
  }

  /**
   * The version is stable and sixteen hex characters.
   */
  public function testVersionIsStable(): void {
    $nodes = [self::node('a.1'), self::node('b.1')];
    $edges = [['source' => 'a.1', 'target' => 'b.1', 'sourceHandle' => 'out', 'targetHandle' => 'in']];
    $one = WorkflowStamp::fromParts($nodes, $edges);
    $two = WorkflowStamp::fromParts(array_reverse($nodes), $edges);
    $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $one['version']);
    $this->assertSame($one, $two, 'Node order does not matter.');
  }

  /**
   * Moving, resizing and renaming a node leave the version alone.
   */
  public function testCosmeticEditsAreNotNewVersion(): void {
    $before = WorkflowStamp::fromParts([self::node('a.1', ['k' => 1])], []);
    $after = WorkflowStamp::fromParts([self::node('a.1', ['k' => 1], 'Renamed', 500)], []);
    $this->assertSame($before, $after);
  }

  /**
   * Config, edges, interface ports and third-party settings each change it.
   */
  public function testRealEditsMakeNewVersion(): void {
    $edge = ['source' => 'a.1', 'target' => 'b.1', 'sourceHandle' => 'out', 'targetHandle' => 'in'];
    $base = WorkflowStamp::fromParts([self::node('a.1', ['k' => 1]), self::node('b.1')], [$edge]);
    $same = [self::node('a.1', ['k' => 1]), self::node('b.1')];
    $port = [['name' => 'x', 'node_id' => 'a.1', 'port' => 'p']];
    $versions = [
      'config' => WorkflowStamp::fromParts([self::node('a.1', ['k' => 2]), self::node('b.1')], [$edge]),
      'edge' => WorkflowStamp::fromParts($same, []),
      'in' => WorkflowStamp::fromParts($same, [$edge], $port),
      'out' => WorkflowStamp::fromParts($same, [$edge], [], $port),
      'third_party' => WorkflowStamp::fromParts(
        $same,
        [$edge],
        [],
        [],
        ['flowdrop_playground' => ['chat' => ['message' => 'm']]],
      ),
    ];
    foreach ($versions as $what => $stamp) {
      $this->assertNotSame($base['version'], $stamp['version'], "$what changes the version");
    }
    $this->assertCount(5, array_unique(array_column($versions, 'version')));
  }

  /**
   * Config key order is not an edit.
   */
  public function testConfigKeyOrderIsNotAnEdit(): void {
    $one = WorkflowStamp::fromParts([self::node('a.1', ['a' => 1, 'b' => ['x' => 1, 'y' => 2]])], []);
    $two = WorkflowStamp::fromParts([self::node('a.1', ['b' => ['y' => 2, 'x' => 1], 'a' => 1])], []);
    $this->assertSame($one, $two);
  }

  /**
   * The change list names edited, added and removed nodes.
   */
  public function testChanges(): void {
    $then = WorkflowStamp::fromParts([self::node('a.1', ['k' => 1]), self::node('b.1'), self::node('gone.1')], []);
    $now = WorkflowStamp::fromParts([self::node('a.1', ['k' => 2]), self::node('b.1'), self::node('new.1')], []);
    $this->assertSame(
      ['edited' => ['a.1'], 'added' => ['new.1'], 'removed' => ['gone.1']],
      WorkflowStamp::changes($then, $now),
    );
    $this->assertSame(['edited' => [], 'added' => [], 'removed' => []], WorkflowStamp::changes($then, $then));
  }

  /**
   * Malformed or missing stamps read as unknown, never as an error.
   */
  public function testFromContext(): void {
    $stamp = WorkflowStamp::fromParts([self::node('a.1')], []);
    $this->assertSame($stamp, WorkflowStamp::fromContext([WorkflowStamp::CONTEXT_KEY => $stamp]));
    $this->assertNull(WorkflowStamp::fromContext([]));
    $this->assertNull(WorkflowStamp::fromContext([WorkflowStamp::CONTEXT_KEY => 'x']));
    $this->assertNull(WorkflowStamp::fromContext([WorkflowStamp::CONTEXT_KEY => ['version' => 1, 'nodes' => []]]));
  }

  /**
   * Nodes without a usable id are skipped, not fatal.
   */
  public function testMalformedNodesAreSkipped(): void {
    $stamp = WorkflowStamp::fromParts(['junk', ['id' => ''], ['id' => 5], self::node('a.1')], ['junk']);
    $this->assertSame(['a.1'], array_keys($stamp['nodes']));
  }

}
