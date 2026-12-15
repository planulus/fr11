<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_stategraph\Kernel;

use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;

/**
 * Pins `edge.data.condition` as a removed feature that still stores and warns.
 *
 * The key was an expression evaluated against the graph state that could keep
 * an edge from being followed. That mechanism is gone. Three guarantees have
 * to hold together, or a stored workflow either breaks on save or silently
 * changes meaning:
 *
 * - The config schema still declares the key, so a workflow carrying one keeps
 *   passing strict config-schema validation and round-trips unchanged (this
 *   class runs with KernelTestBase's strict config schema, so merely saving
 *   the fixture is half of that assertion).
 * - The edge always routes; nothing consults the expression.
 * - Each conditioned edge is announced, so the silent semantic change is
 *   visible in the log instead of only in a commit.
 *
 * "Always routes" is only observable where routing is actually decidable.
 * A node's FIRST execution is not decided here at all — every node is given an
 * IDLE job when the pipeline is generated and readiness decides when it runs
 * (see StateGraphEdgeGranularityTest) — so the loop test below carries the
 * real weight: loop re-entry is minted by the dispatch loop, and a condition
 * that still gated anything would show up there as a loop that never repeats.
 *
 * @group flowdrop_stategraph
 */
#[Group('flowdrop_stategraph')]
class StateGraphRemovedEdgeConditionTest extends WorkflowExecutionTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_memory'];

  /**
   * The per-node loop cap for the loop fixture.
   */
  private const MAX_ITERATIONS = 5;

  /**
   * Warnings captured off the stategraph channel, placeholders substituted.
   *
   * @var list<string>
   */
  private array $warnings = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('flowdrop_memory_record');
    $this->installConfig(['flowdrop_memory']);
    $this->captureStateGraphWarnings();
  }

  /**
   * A conditioned edge is stored verbatim, warned about once, and followed.
   *
   * Covers spec-registry: EDGE-8 (condition is schema-tolerated, warned, and
   * always routes)
   * Covers spec-registry: SG-9 (condition never routes; warned per edge)
   */
  public function testConditionedEdgeIsStoredWarnedAndFollowed(): void {
    $workflow = $this->createStateGraphWorkflow('sg_removed_condition', [
      $this->textInputNode('src', 'payload'),
      $this->loggerNode('sink', 'fallback'),
    ], [
      [
        'id' => 'e_conditioned',
        'source' => 'src',
        'target' => 'sink',
        'sourceHandle' => 'src-output-text',
        'targetHandle' => 'sink-input-message',
        // An expression that, before removal, would have suppressed the edge.
        'data' => ['condition' => 'false'],
      ],
    ]);

    // Schema-tolerated: the key survives the save untouched. Nothing strips
    // it, so a workflow authored before the removal keeps its shape.
    $edges = $workflow->getGraphData()['edges'];
    $this->assertSame('false', $edges[0]['data']['condition'] ?? NULL);

    $result = $this->launchAndWait($workflow);
    $pipeline = $this->loadPipeline($result->pipelineId);

    $this->assertSame('completed', $this->jobStatusForNode($pipeline, 'sink'),
      'A conditioned edge must not keep its target from running: '
      . $this->jobTrail($pipeline));
    $this->assertSame('payload', $this->jobOutputForNode($pipeline, 'sink')['message'] ?? NULL,
      'The edge must still deliver its payload: ' . $this->jobTrail($pipeline));

    // One dispatch pass over one conditioned edge: exactly one warning, and it
    // names both the edge and the ignored expression so the author can find it.
    $warnings = $this->conditionWarnings();
    $this->assertCount(1, $warnings, implode(' | ', $warnings));
    $this->assertStringContainsString('e_conditioned', $warnings[0]);
    $this->assertStringContainsString("'false'", $warnings[0]);
  }

  /**
   * An edge without a usable condition is not warned about.
   *
   * The warning is scoped to a non-empty string: an absent key and an empty
   * one are the ordinary case and must stay silent, or every workflow would
   * log the notice on every dispatch pass.
   *
   * Covers spec-registry: EDGE-8 (only a non-empty condition warns)
   */
  public function testAbsentOrEmptyConditionIsSilent(): void {
    $workflow = $this->createStateGraphWorkflow('sg_no_condition', [
      $this->textInputNode('src', 'payload'),
      $this->loggerNode('plain', 'fallback'),
      $this->loggerNode('empty', 'fallback'),
    ], [
      [
        'id' => 'e_plain',
        'source' => 'src',
        'target' => 'plain',
        'sourceHandle' => 'src-output-text',
        'targetHandle' => 'plain-input-message',
      ],
      [
        'id' => 'e_empty',
        'source' => 'src',
        'target' => 'empty',
        'sourceHandle' => 'src-output-text',
        'targetHandle' => 'empty-input-message',
        'data' => ['condition' => ''],
      ],
    ]);

    $this->launchAndWait($workflow);

    $this->assertSame([], $this->conditionWarnings());
  }

  /**
   * A condition on a loopback edge does not stop loop re-entry.
   *
   * This is where routing is genuinely decided: a loop iteration exists only
   * because the dispatch loop minted a fresh job for the target. The gateway's
   * live branch carries the loopback edge, and that edge carries a condition
   * that would have evaluated FALSE. Re-entry must happen anyway — one pass
   * only would mean the removed expression still gates something.
   *
   * It also shows what "once per edge" means in practice: the warning is
   * emitted where a source node's outgoing edges are resolved, so a source
   * that runs again warns again. Documented, not asserted as desirable.
   *
   * Covers spec-registry: EDGE-8 (a conditioned edge routes even where
   * routing is decidable)
   * Covers spec-registry: SG-9 (warning is per resolution of the source's
   * outgoing edges)
   */
  public function testConditionDoesNotGateLoopReentry(): void {
    $workflow = $this->createStateGraphWorkflow('sg_condition_loop', [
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
      // Never written, so the gateway resolves FALSE on every pass and the
      // `False` branch below is the live one.
      [
        'id' => 'e1',
        'source' => 'reader',
        'target' => 'gateway',
        'sourceHandle' => 'reader-output-found',
        'targetHandle' => 'gateway-input-value',
      ],
      [
        'id' => 'e_loop',
        'source' => 'gateway',
        'target' => 'reader',
        'sourceHandle' => 'gateway-output-False',
        'targetHandle' => 'reader-input-loop_back',
        'data' => ['condition' => 'false'],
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
      'The conditioned loopback edge must still re-enter the loop: '
      . $this->jobTrail($pipeline));

    $warnings = $this->conditionWarnings();
    $this->assertGreaterThan(1, count($warnings),
      'Every resolution of the gateway\'s outgoing edges warns again.');
    foreach ($warnings as $warning) {
      $this->assertStringContainsString('e_loop', $warning);
    }
  }

  /**
   * Replaces the stategraph logger channel with a warning-capturing spy.
   */
  private function captureStateGraphWarnings(): void {
    $warnings = &$this->warnings;
    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger->method('warning')->willReturnCallback(
      static function (string|\Stringable $message, array $context = []) use (&$warnings): void {
        $replacements = [];
        foreach ($context as $key => $value) {
          if (is_scalar($value)) {
            $replacements[(string) $key] = (string) $value;
          }
        }
        $warnings[] = strtr((string) $message, $replacements);
      }
    );
    $this->container->set('logger.channel.flowdrop_stategraph', $logger);
  }

  /**
   * The captured warnings that announce a removed condition.
   *
   * @return list<string>
   *   The matching warning messages, placeholders substituted.
   */
  private function conditionWarnings(): array {
    return array_values(array_filter(
      $this->warnings,
      static fn (string $message): bool => str_contains($message, 'removed data.condition'),
    ));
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
