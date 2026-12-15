<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Kernel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\DTO\ExecutionContextDTO;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop\DTO\Tool\ToolBinding;
use Drupal\flowdrop\DTO\Tool\ToolCollection;
use Drupal\flowdrop\DTO\Tool\ToolResult;
use Drupal\flowdrop\DTO\Tool\ToolResultInterface;
use Drupal\flowdrop\Service\Tool\ToolInvokerInterface;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\ToolInvoke;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the at-most-once execution guarantee ToolInvoke gains from memory.
 *
 * `flowdrop_node_processor` never depends on `flowdrop_memory` (siblings on
 * `node_type` per the module layering rule) — the two modules are enabled
 * together HERE only as a test fixture, to prove the real seam end to end:
 * `flowdrop.execution_ledger` resolves to `flowdrop_memory`'s persisted
 * `MemoryExecutionLedger` (overriding core's always-allowing
 * `NullExecutionLedger`) once the module is present, and `ToolInvoke` uses
 * whatever the container hands it without knowing which one that is.
 *
 * The stategraph schedules a fan-in node (like this one) once per
 * predecessor that routes to it, so the SAME batch of tool_calls can reach
 * `process()` twice for one run — a fresh `ToolInvoke` instance each time
 * (a re-scheduled node is a new job, a new plugin instance). Without the
 * ledger the tool ran twice.
 *
 * Covers spec-registry: RT-TOOL-9 (at-most-once execution, real
 * `MemoryExecutionLedger` end to end; pipeline-scoped).
 *
 * @group flowdrop_node_processor
 */
#[RunTestsInSeparateProcesses]
#[Group('flowdrop_node_processor')]
#[CoversClass(ToolInvoke::class)]
final class ToolInvokeExecutionLedgerTest extends KernelTestBase {

  use FlowDropArrayAssertionsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop', 'flowdrop_node_processor', 'flowdrop_memory'];

  /**
   * Invocations the stub tool has recorded.
   *
   * @var array<int, array<string, mixed>>
   */
  private array $invocations = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('flowdrop_memory_record');
  }

  /**
   * A fresh ToolInvoke instance bound to the given pipeline (ledger scope).
   *
   * As a re-scheduled node execution would be — a NEW instance, the same
   * execution/pipeline id.
   *
   * @param string $pipelineId
   *   The pipeline/execution id to bind.
   */
  private function node(string $pipelineId = 'p1'): ToolInvoke {
    $node = ToolInvoke::create($this->container, [], 'flowdrop_node_processor:tool_invoke', []);
    $node->setExecutionContext(new ExecutionContextDTO(
      initialData: [],
      workflowId: 'wf',
      pipelineId: $pipelineId,
      executionId: $pipelineId,
      nodeId: 'invoke.1',
      metadata: [],
    ));
    $node->setTools($this->tools());
    return $node;
  }

  /**
   * One wired tool that records every invocation it receives.
   */
  private function tools(): ToolCollection {
    $invoker = new class($this->invocations) implements ToolInvokerInterface {

      /**
       * @param array<int, array<string, mixed>> $invocations
       *   The by-ref bucket recording each invocation.
       *
       * @phpstan-ignore-next-line property.onlyWritten (read by the test
       *   through the shared by-ref variable)
       */
      public function __construct(private array &$invocations) {}

      /**
       * {@inheritdoc}
       */
      public function invokeTool(string $nodeId, array $args): ToolResultInterface {
        $this->invocations[] = ['nodeId' => $nodeId, 'args' => $args];
        return ToolResult::success(['result' => 'done']);
      }

    };
    return new ToolCollection([
      new ToolBinding(
        'do_thing',
        'cap_do_thing',
        'Do a thing',
        ['type' => 'object', 'properties' => []],
        'Do a thing (cap_do_thing)',
        $invoker,
      ),
    ]);
  }

  /**
   * A re-scheduled node never re-runs a call it already ran this pipeline.
   */
  public function testRepeatedToolCallIdIsExecutedOnceAndSecondIsSuppressed(): void {
    $batch = new ParameterBag([
      'tool_calls' => [
        ['name' => 'do_thing', 'args' => [], 'tool_call_id' => 'call_a'],
      ],
    ]);

    $first = $this->node('p1')->process($batch);
    $second = $this->node('p1')->process($batch);

    $this->assertCount(1, $this->invocations, 'The tool ran exactly once.');
    $this->assertTrue($first['ok']);
    $this->assertSame([], $first['skipped']);
    $firstMessages = $this->assertArrayPathList($first, 'tool_messages');
    $this->assertCount(1, $firstMessages);
    $this->assertSame('call_a', $firstMessages[0]['tool_call_id']);

    // The repeat is not re-invoked; its STORED first-execution message is
    // re-emitted under the same id (the buffer dedupes appends by
    // tool_call_id, so a completed first execution never duplicates — and a
    // paused-mid-batch one finally gets its pairing).
    $this->assertSame(['call_a'], $second['skipped']);
    $secondMessages = $this->assertArrayPathList($second, 'tool_messages');
    $this->assertCount(1, $secondMessages);
    $this->assertSame('call_a', $secondMessages[0]['tool_call_id']);
    $this->assertSame($firstMessages[0]['content'], $secondMessages[0]['content']);
    $this->assertTrue($second['ok']);

    // Against the real ledger and memory backend: the positive signal is the
    // only port that separates the two passes.
    $this->assertTrue($first['executed_any']);
    $this->assertSame(['call_a'], $first['executed']);
    $this->assertFalse($second['executed_any']);
    $this->assertSame([], $second['executed']);
  }

  /**
   * The ledger is scoped per pipeline: a different run is not silenced.
   */
  public function testDifferentPipelineIsNotSuppressed(): void {
    $batch = new ParameterBag([
      'tool_calls' => [
        ['name' => 'do_thing', 'args' => [], 'tool_call_id' => 'call_a'],
      ],
    ]);

    $this->node('p1')->process($batch);
    $result = $this->node('p2')->process($batch);

    $this->assertCount(2, $this->invocations);
    $this->assertSame([], $result['skipped']);
  }

}
