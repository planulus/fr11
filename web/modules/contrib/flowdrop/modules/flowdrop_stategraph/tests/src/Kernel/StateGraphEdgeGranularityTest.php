<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_stategraph\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;

/**
 * Pins that routing decisions are made per edge, not per target node.
 *
 * Dispatch used to reduce a node's outgoing edges to a set of target node
 * ids and then decide about each TARGET, which loses which edge carried the
 * decision. Rejecting one edge into a node rejected the node, so in
 * principle a live forward edge could be dropped because a loopback edge
 * beside it was gated off — a shape the loop-gating feature invites people
 * to draw.
 *
 * Read these as pins on the intended semantics, not as regression guards:
 * BOTH pass against the old per-target dispatch as well. The reason is that
 * the dispatch loop does not control a node's FIRST execution at all. Every
 * node is given an IDLE job when the pipeline is generated, and readiness
 * decides when it runs; dispatch only mints extra jobs for loop iterations.
 * Refusing a target there therefore costs nothing until that target already
 * has a completed job and needs a fresh clone, and no fixture here reaches
 * that state. Whether the difference is observable at all is open.
 *
 * The fixtures use the branch-driven loop shape — no ForEach, hence no
 * iterator, so the gateway's branch is what decides re-entry. See
 * StateGraphBranchDrivenLoopTest for why that matters.
 *
 * @group flowdrop_stategraph
 */
class StateGraphEdgeGranularityTest extends WorkflowExecutionTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_memory'];

  /**
   * The per-node loop cap for these fixtures.
   */
  private const MAX_ITERATIONS = 5;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('flowdrop_memory_record');
    $this->installConfig(['flowdrop_memory']);
  }

  /**
   * A gated loopback edge does not suppress a forward edge to the same node.
   *
   * The gateway reaches `sink` twice: once over a loopback edge on the
   * branch that never fires, and once over an ordinary forward edge on the
   * branch that does. The loopback must be refused and the forward edge must
   * still deliver — two independent decisions about two independent edges.
   *
   * See the class docblock: this passes under the old per-target dispatch
   * too, because `sink` runs off the IDLE job it was given at generation
   * time rather than off this decision.
   *
   * Covers spec-registry: SG-6 (routing decides per edge).
   */
  public function testGatedLoopbackDoesNotSuppressForwardEdgeToSameTarget(): void {
    // `sink` is a ForEach: it owns a loop_back port to receive the loopback
    // edge, and — unlike memory_read — has no required input, so the gateway
    // can be its ONLY dispatcher. That isolation is the point. Give it a
    // second dispatcher and it runs either way, and the fixture proves
    // nothing about which edge delivered it.
    //
    // Neither gateway edge carries a payload: a branch port's signal is its
    // name, and the gateway's output holds no key so named. Dispatch is what
    // is under test here, not data.
    $workflow = $this->createStateGraphWorkflow('sg_edge_grain', [
      $this->textInputNode('key_src', 'never_written'),
      $this->memoryReadNode('reader'),
      $this->gatewayNode('gateway'),
      $this->forEachNode('sink'),
    ], [
      [
        'id' => 'e0',
        'source' => 'key_src',
        'target' => 'reader',
        'sourceHandle' => 'key_src-output-text',
        'targetHandle' => 'reader-input-key',
      ],
      // Never written, so the gateway resolves FALSE on every pass.
      [
        'id' => 'e1',
        'source' => 'reader',
        'target' => 'gateway',
        'sourceHandle' => 'reader-output-found',
        'targetHandle' => 'gateway-input-value',
      ],
      // Edge 1 of 2 from gateway into `sink`: loopback on the branch that
      // never fires. This one must be refused.
      [
        'id' => 'e2',
        'source' => 'gateway',
        'target' => 'sink',
        'sourceHandle' => 'gateway-output-True',
        'targetHandle' => 'sink-input-loop_back',
      ],
      // Edge 2 of 2: an ordinary forward edge on the branch that DOES fire.
      // This one must still deliver.
      [
        'id' => 'e3',
        'source' => 'gateway',
        'target' => 'sink',
        'sourceHandle' => 'gateway-output-False',
        'targetHandle' => 'sink-input-items',
      ],
    ], [
      'stategraph' => [
        'checkpointer_type' => 'memory',
        'create_checkpoints' => TRUE,
        'max_iterations' => self::MAX_ITERATIONS,
      ],
    ]);

    $result = $this->launchAndWait($workflow);
    $pipeline = $this->loadPipeline($result->pipelineId);

    $this->assertSame(1, $this->completedRunsOf($pipeline, 'sink'),
      'The forward edge on the active branch must still reach sink. Zero '
      . 'runs means the gated loopback edge beside it suppressed the whole '
      . 'target: ' . $this->jobTrail($pipeline));
    $this->assertSame(1, $this->completedRunsOf($pipeline, 'reader'),
      'The reader must not re-enter: its own loop is not part of this.');
  }

  /**
   * Parallel loopback edges to one target are OR'd, not AND'd.
   *
   * Two loopback edges from the same gateway land on the same node, one on
   * the branch that fires and one on the branch that does not. One active
   * branch is enough to re-enter.
   *
   * This is the guarantee that used to live inside isLoopbackBranchActive(),
   * which took the whole list of branch names reaching a target. Per-edge
   * dispatch means the OR now falls out of the loop visiting each edge, so
   * it needs pinning here rather than in a unit test — the behaviour is
   * unchanged, but nothing else would notice if the new loop dropped it.
   *
   * Covers spec-registry: SG-6 (edges to one target are OR'd into one
   * dispatch).
   */
  public function testParallelLoopbackEdgesAreOred(): void {
    $workflow = $this->createStateGraphWorkflow('sg_edge_grain_or', [
      $this->textInputNode('key_src', 'never_written'),
      $this->memoryReadNode('reader'),
      $this->gatewayNode('gateway'),
    ], [
      [
        'id' => 'e0',
        'source' => 'key_src',
        'target' => 'reader',
        'sourceHandle' => 'key_src-output-text',
        'targetHandle' => 'reader-input-key',
      ],
      [
        'id' => 'e1',
        'source' => 'reader',
        'target' => 'gateway',
        'sourceHandle' => 'reader-output-found',
        'targetHandle' => 'gateway-input-value',
      ],
      // The dead branch, listed first so a first-edge-wins bug would show.
      [
        'id' => 'e2',
        'source' => 'gateway',
        'target' => 'reader',
        'sourceHandle' => 'gateway-output-True',
        'targetHandle' => 'reader-input-loop_back',
      ],
      // The live branch, reaching the same target by a second edge.
      [
        'id' => 'e3',
        'source' => 'gateway',
        'target' => 'reader',
        'sourceHandle' => 'gateway-output-False',
        'targetHandle' => 'reader-input-loop_back',
      ],
    ], [
      'stategraph' => [
        'checkpointer_type' => 'memory',
        'create_checkpoints' => TRUE,
        'max_iterations' => self::MAX_ITERATIONS,
      ],
    ]);

    $result = $this->launchAndWait($workflow);
    $pipeline = $this->loadPipeline($result->pipelineId);

    $this->assertGreaterThan(1, $this->completedRunsOf($pipeline, 'reader'),
      'One active branch among parallel loopback edges must re-enter the '
      . 'loop: ' . $this->jobTrail($pipeline));
  }

  /**
   * Counts the COMPLETED jobs a node produced across a run.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The finished pipeline.
   * @param string $nodeId
   *   The node id to count.
   *
   * @return int
   *   The number of completed jobs for that node.
   */
  private function completedRunsOf(FlowDropPipelineRuntimeInterface $pipeline, string $nodeId): int {
    $runs = 0;
    foreach ($pipeline->getJobsByStatus(JobStatus::Completed->value) as $job) {
      if ($job->getNodeId() === $nodeId) {
        $runs++;
      }
    }
    return $runs;
  }

  /**
   * Builds a text_input node emitting a fixed string.
   *
   * @param string $id
   *   The node id.
   * @param string $text
   *   The value its `text` output carries.
   *
   * @return array<string, mixed>
   *   The node definition.
   */
  private function textInputNode(string $id, string $text): array {
    return $this->node($id, 'text_input', ['defaultValue' => $text], [
      'name' => 'Text Input',
      'category' => 'inputs',
    ]);
  }

  /**
   * Builds a memory_read node with its `found` output revealed.
   *
   * @param string $id
   *   The node id.
   *
   * @return array<string, mixed>
   *   The node definition.
   */
  private function memoryReadNode(string $id): array {
    return $this->node($id, 'memory_read', [
      'default_value' => NULL,
      'ports' => ['outputs' => [['id' => 'found', 'exposed' => TRUE]]],
    ], [
      'name' => 'Memory Read',
      'category' => 'memory',
    ]);
  }

}
