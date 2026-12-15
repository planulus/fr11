<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_stategraph\Unit;

use Drupal\flowdrop\DTO\JsApi\Edge as TransportEdge;
use Drupal\flowdrop_stategraph\Service\StateGraphOrchestrator;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests loop re-entry gating on gateway branches.
 *
 * Loop re-entry was the one routing decision with no branch gating: a
 * loopback edge leaving a gateway's inactive branch was followed anyway, so
 * termination could not be drawn on the canvas and had to be hidden in an
 * edge's `data.condition`. These pin the dispatch rule that replaces it.
 *
 * The gating helpers are private statics on the orchestrator, exercised here
 * by reflection — the same approach JobGenerationServiceTest takes for
 * isEdgeBranchActive().
 *
 * Covers spec-registry: SG-7 (loopback re-entry requires an active branch).
 *
 * @group flowdrop_stategraph
 */
#[CoversClass(StateGraphOrchestrator::class)]
class LoopbackBranchGatingTest extends UnitTestCase {

  /**
   * Invokes the private static loopback branch gate for one edge.
   *
   * @param string $branchName
   *   The branch name the loopback edge leaves its source by.
   * @param array<string, mixed> $sourceOutput
   *   Output of the node that just executed.
   *
   * @return bool
   *   Whether the loop should re-enter over that edge.
   */
  private function isLoopbackBranchActive(string $branchName, array $sourceOutput): bool {
    $method = (new \ReflectionClass(StateGraphOrchestrator::class))
      ->getMethod('isLoopbackBranchActive');
    $method->setAccessible(TRUE);

    return (bool) $method->invoke(NULL, $branchName, $sourceOutput);
  }

  /**
   * Invokes the private static branch-name extractor.
   */
  private function loopbackBranchName(string $sourceHandle): string {
    $edge = TransportEdge::fromArray([
      'id' => 'e1',
      'source' => 'gw.1',
      'target' => 'read.1',
      'sourceHandle' => $sourceHandle,
      'targetHandle' => 'read.1-input-loop_back',
    ]);

    $method = (new \ReflectionClass(StateGraphOrchestrator::class))
      ->getMethod('loopbackBranchName');
    $method->setAccessible(TRUE);

    $branchName = $method->invoke(NULL, $edge);
    $this->assertIsString($branchName);
    return $branchName;
  }

  /**
   * An ordinary loop is unaffected: no gateway, no gating.
   *
   * Covers spec-registry: BR-2 (no active_branches emitted means active).
   */
  public function testPlainLoopStillReEnters(): void {
    $this->assertTrue(
      $this->isLoopbackBranchActive('', ['item_result' => 'x']),
      'A loop whose source emits no active_branches must behave as before.',
    );
  }

  /**
   * A gateway's active branch re-enters the loop.
   *
   * Covers spec-registry: BR-1 (membership in active_branches decides).
   */
  public function testActiveBranchReEnters(): void {
    $this->assertTrue(
      $this->isLoopbackBranchActive('True', ['active_branches' => 'true']),
    );
  }

  /**
   * A gateway's inactive branch terminates the loop.
   *
   * Covers spec-registry: BR-1 (an untaken branch is never followed).
   */
  public function testInactiveBranchTerminatesLoop(): void {
    $this->assertFalse(
      $this->isLoopbackBranchActive('True', ['active_branches' => 'false']),
      'This is the whole point: the untaken branch must not re-enter.',
    );
  }

  /**
   * A branch the source did not take does not re-enter, whatever its name.
   *
   * The OR across parallel loopback edges reaching one target used to live
   * in this helper, which took a list. It now falls out of the dispatch
   * loop visiting each edge in turn, and is pinned end to end by
   * StateGraphEdgeGranularityTest.
   */
  public function testUnrelatedBranchDoesNotReEnter(): void {
    $this->assertFalse(
      $this->isLoopbackBranchActive('Other', ['active_branches' => 'true']),
    );
    $this->assertFalse(
      $this->isLoopbackBranchActive('False', ['active_branches' => 'true']),
    );
  }

  /**
   * A gateway's value port is not a branch and is never gated.
   *
   * Covers spec-registry: BR-2 (a value port is never branch-gated).
   */
  public function testValuePortIsNotGated(): void {
    $this->assertTrue(
      $this->isLoopbackBranchActive(
        'confirmed',
        ['active_branches' => 'true', 'confirmed' => FALSE],
      ),
    );
  }

  /**
   * Branch names come from the source port; trigger is a signal, not a branch.
   *
   * Covers spec-registry: SG-10 (trigger source port means "no branch").
   */
  public function testBranchNameExtraction(): void {
    $this->assertSame('False', $this->loopbackBranchName('gw.1-output-False'));
    $this->assertSame('', $this->loopbackBranchName('gw.1-output-trigger'));
    $this->assertSame('', $this->loopbackBranchName(''));
  }

}
