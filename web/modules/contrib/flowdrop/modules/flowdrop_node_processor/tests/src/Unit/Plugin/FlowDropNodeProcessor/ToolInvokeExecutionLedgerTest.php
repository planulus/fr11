<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop\DTO\Tool\ToolBinding;
use Drupal\flowdrop\DTO\Tool\ToolCollection;
use Drupal\flowdrop\DTO\Tool\ToolResult;
use Drupal\flowdrop\DTO\Tool\ToolResultInterface;
use Drupal\flowdrop\Service\Tool\ExecutionLedgerInterface;
use Drupal\flowdrop\Service\Tool\ToolInvokerInterface;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\ToolInvoke;
use Drupal\flowdrop_orchestration\Exception\InterruptExceptionInterface;

/**
 * Tests ToolInvoke's at-most-once ledger consultation/claim ordering.
 *
 * Uses a stubbed {@see ExecutionLedgerInterface} — a real integration proof
 * (the real ledger, real memory backend) lives in the Kernel
 * `ToolInvokeExecutionLedgerTest`; this file pins the node's OWN logic, incl.
 * the interrupt/resume edges the injected ledger alone cannot exercise.
 *
 * Covers spec-registry: RT-TOOL-9 (at-most-once execution; the
 * claim-after-return-not-before ordering that keeps a gated tool's
 * HITL-approval resume reachable; a suppressed repeat re-emits its stored
 * tool-role message so a batch paused mid-way never leaves an executed
 * call's declared id unanswered) and RT-TOOL-10 (the positive `executed_any`/
 * `executed` counterpart to `skipped`, which is what loop control gates on).
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(ToolInvoke::class)]
final class ToolInvokeExecutionLedgerTest extends TestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Invocations the counting invoker has recorded, by tool name.
   *
   * @var array<int, string>
   */
  private array $invocations = [];

  /**
   * An in-memory stand-in for the ledger, recording every claim it saw.
   */
  private function fakeLedger(): ExecutionLedgerInterface {
    return new class() implements ExecutionLedgerInterface {
      /**
       * @var array<string, array{content: string, success: bool}>
       */
      public array $executed = [];

      /**
       * {@inheritdoc}
       */
      public function getExecuted(string $scopeId, string $toolCallId): ?array {
        return $this->executed[$toolCallId] ?? NULL;
      }

      /**
       * {@inheritdoc}
       */
      public function markExecuted(string $scopeId, string $toolCallId, string $content, bool $success): void {
        $this->executed[$toolCallId] = ['content' => $content, 'success' => $success];
      }

    };
  }

  /**
   * An invoker that counts its invocations and returns a fixed success.
   */
  private function countingInvoker(string $label): ToolInvokerInterface {
    return new class($label, $this->invocations) implements ToolInvokerInterface {

      /**
       * @param string $label
       *   The tool label recorded per invocation.
       * @param array<int, string> $invocations
       *   The by-ref bucket recording each invocation.
       */
      public function __construct(
        private readonly string $label,
        // @phpstan-ignore property.onlyWritten (read by the test through the shared by-ref variable)
        private array &$invocations,
      ) {}

      /**
       * {@inheritdoc}
       */
      public function invokeTool(string $nodeId, array $args): ToolResultInterface {
        $this->invocations[] = $this->label;
        return ToolResult::success(['result' => 'done']);
      }

    };
  }

  /**
   * An invoker that pauses the node, as a gated tool awaiting approval does.
   */
  private function pausingInvoker(): ToolInvokerInterface {
    return new class() implements ToolInvokerInterface {

      /**
       * {@inheritdoc}
       */
      public function invokeTool(string $nodeId, array $args): ToolResultInterface {
        throw new class('paused for approval') extends \Exception implements InterruptExceptionInterface {

          /**
           * {@inheritdoc}
           */
          public function getInterruptId(): string {
            return 'int-1';
          }

          /**
           * {@inheritdoc}
           */
          public function getInterruptType(): string {
            return 'confirmation';
          }

          /**
           * {@inheritdoc}
           */
          public function getExecutionContext(): array {
            return [];
          }

          /**
           * {@inheritdoc}
           */
          public function toArray(): array {
            return [];
          }

        };
      }

    };
  }

  /**
   * A binding for one named tool over the given invoker.
   */
  private function binding(string $name, ToolInvokerInterface $invoker): ToolBinding {
    return new ToolBinding(
      $name,
      'cap_' . $name,
      $name,
      ['type' => 'object', 'properties' => []],
      $name . ' (cap_' . $name . ')',
      $invoker,
    );
  }

  /**
   * A repeat is not re-invoked; its stored message is re-emitted.
   */
  public function testRepeatIdIsNotReInvokedAndReEmitsStoredMessage(): void {
    $ledger = $this->fakeLedger();
    $node = new ToolInvoke([], 'flowdrop_node_processor:tool_invoke', [], NULL, $ledger, NULL);
    $node->setTools(new ToolCollection([$this->binding('do_thing', $this->countingInvoker('do_thing'))]));

    $batch = new ParameterBag([
      'tool_calls' => [['name' => 'do_thing', 'args' => [], 'tool_call_id' => 'call_a']],
    ]);

    $first = $node->process($batch);
    $second = $node->process($batch);

    $this->assertSame(['do_thing'], $this->invocations, 'The tool ran exactly once across both executions.');
    $this->assertSame([], $first['skipped']);
    $this->assertCount(1, $this->assertArrayPathList($first, 'tool_messages'));

    // The repeat re-emits the STORED first-execution message under the same
    // id — the buffer dedupes appends by tool_call_id, so a completed first
    // execution never duplicates, and a discarded one finally gets paired.
    $this->assertSame(['call_a'], $second['skipped']);
    $secondMessages = $this->assertArrayPathList($second, 'tool_messages');
    $this->assertCount(1, $secondMessages);
    $this->assertSame('call_a', $secondMessages[0]['tool_call_id']);
    $this->assertSame('done', $secondMessages[0]['content']);
    $this->assertTrue($second['ok']);
  }

  /**
   * A tool call that PAUSES the node must NOT claim the id.
   *
   * A gated tool's `InterruptExceptionInterface` (RT-GATE-6) must not claim
   * the id — otherwise the post-approval resume (a fresh call to this same
   * process() with the identical batch, since ToolInvoke is not Resumable)
   * would find the id already "executed" and silently drop the very call a
   * human just approved.
   */
  public function testAnInterruptingCallIsNotClaimed(): void {
    $ledger = $this->fakeLedger();
    $node = new ToolInvoke([], 'flowdrop_node_processor:tool_invoke', [], NULL, $ledger, NULL);
    $node->setTools(new ToolCollection([$this->binding('gated_thing', $this->pausingInvoker())]));
    $batch = new ParameterBag([
      'tool_calls' => [['name' => 'gated_thing', 'args' => [], 'tool_call_id' => 'call_gate']],
    ]);

    try {
      $node->process($batch);
      $this->fail('Expected the interrupt to propagate out of process().');
    }
    catch (InterruptExceptionInterface) {
      // Expected: the pause must reach the orchestrator, not be swallowed.
    }

    $this->assertNull($ledger->getExecuted('', 'call_gate'), 'A call that only paused must not be claimed as executed.');
  }

  /**
   * A resume after a mid-batch pause re-emits the executed call's pairing.
   *
   * Batch [A (ungated), B (gated)]: the first execution runs A, claims it,
   * then B pauses the node — discarding the execution's outputs, so A's
   * tool-role message never reached the buffer. The post-approval re-ask
   * must NOT re-run A's side effect, but MUST still emit A's stored message,
   * or A's declared call would dangle and the model — told A never ran —
   * would retry it under a fresh, unguardable id.
   */
  public function testMidBatchPauseResumeReEmitsExecutedCallWithoutReRunning(): void {
    $ledger = $this->fakeLedger();
    $tools = new ToolCollection([
      $this->binding('do_thing', $this->countingInvoker('do_thing')),
      $this->binding('gated_thing', $this->pausingInvoker()),
    ]);
    $batch = new ParameterBag([
      'tool_calls' => [
        ['name' => 'do_thing', 'args' => [], 'tool_call_id' => 'call_a'],
        ['name' => 'gated_thing', 'args' => [], 'tool_call_id' => 'call_gate'],
      ],
    ]);

    $first = new ToolInvoke([], 'flowdrop_node_processor:tool_invoke', [], NULL, $ledger, NULL);
    $first->setTools($tools);
    try {
      $first->process($batch);
      $this->fail('Expected the gated call to pause the node.');
    }
    catch (InterruptExceptionInterface) {
      // The pause discards this execution's outputs; only the ledger claim
      // for call_a survives.
    }

    // Post-approval resume: a fresh instance, the identical batch, a now
    // approving gate.
    $resume = new ToolInvoke([], 'flowdrop_node_processor:tool_invoke', [], NULL, $ledger, NULL);
    $resume->setTools(new ToolCollection([
      $this->binding('do_thing', $this->countingInvoker('do_thing')),
      $this->binding('gated_thing', $this->countingInvoker('gated_thing')),
    ]));
    $output = $resume->process($batch);

    $this->assertSame(['do_thing', 'gated_thing'], $this->invocations, 'A ran exactly once; the approved gate ran on resume.');
    $this->assertSame(['call_a'], $output['skipped']);
    $messages = $this->assertArrayPathList($output, 'tool_messages');
    $this->assertCount(2, $messages, 'Both declared ids are paired on resume.');
    $this->assertSame('call_a', $messages[0]['tool_call_id']);
    $this->assertSame('done', $messages[0]['content']);
    $this->assertSame('call_gate', $messages[1]['tool_call_id']);
    $this->assertTrue($output['ok']);
    $this->assertTrue($output['executed_any'], 'The approved gate ran, so the resume pass did work.');
    $this->assertSame(['call_gate'], $output['executed'], 'Only the newly-run call is named; call_a was re-emitted from the ledger.');
  }

  /**
   * An all-repeat pass reports no work, while every other port says otherwise.
   *
   * The trap RT-TOOL-10 exists to close: a batch of nothing but suppressed
   * repeats returns a FULL tool_messages list (each repeat re-emits its
   * stored message) and `ok` TRUE (it reports the recorded first-execution
   * outcome), having invoked nothing. A loop gated on "messages non-empty"
   * therefore re-enters forever.
   */
  public function testAnAllRepeatPassReportsNoWorkDespiteMessagesAndOk(): void {
    $ledger = $this->fakeLedger();
    $node = new ToolInvoke([], 'flowdrop_node_processor:tool_invoke', [], NULL, $ledger, NULL);
    $node->setTools(new ToolCollection([$this->binding('do_thing', $this->countingInvoker('do_thing'))]));
    $batch = new ParameterBag([
      'tool_calls' => [['name' => 'do_thing', 'args' => [], 'tool_call_id' => 'call_a']],
    ]);

    $first = $node->process($batch);
    $this->assertTrue($first['executed_any'], 'The first pass really invoked the tool.');
    $this->assertSame(['call_a'], $first['executed']);

    $second = $node->process($batch);
    $this->assertFalse($second['executed_any'], 'Nothing was invoked on the repeat pass.');
    $this->assertSame([], $second['executed']);

    // The ports that would otherwise be read as "work happened", pinned as
    // the misleading answers they are — this is why the boolean is needed.
    $this->assertNotEmpty($second['tool_messages']);
    $this->assertTrue($second['ok']);
    $this->assertSame(['call_a'], $second['skipped']);
  }

  /**
   * One new call among repeats is enough: executed names only the new one.
   */
  public function testMixedBatchReportsOnlyTheNewlyExecutedCall(): void {
    $ledger = $this->fakeLedger();
    $tools = new ToolCollection([
      $this->binding('do_thing', $this->countingInvoker('do_thing')),
      $this->binding('other_thing', $this->countingInvoker('other_thing')),
    ]);
    $node = new ToolInvoke([], 'flowdrop_node_processor:tool_invoke', [], NULL, $ledger, NULL);
    $node->setTools($tools);

    $node->process(new ParameterBag([
      'tool_calls' => [['name' => 'do_thing', 'args' => [], 'tool_call_id' => 'call_a']],
    ]));

    $output = $node->process(new ParameterBag([
      'tool_calls' => [
        ['name' => 'do_thing', 'args' => [], 'tool_call_id' => 'call_a'],
        ['name' => 'other_thing', 'args' => [], 'tool_call_id' => 'call_b'],
      ],
    ]));

    $this->assertTrue($output['executed_any']);
    $this->assertSame(['call_b'], $output['executed']);
    $this->assertSame(['call_a'], $output['skipped'], 'executed and skipped are complements over the batch.');
  }

  /**
   * An unwired tool name is still work: the model gets a result to re-plan on.
   *
   * Nothing is invoked, but the recoverable "not an available tool" message is
   * a NEW result the model has not seen — a loop that did not re-enter here
   * would strand the run instead of letting it correct itself.
   */
  public function testAnUnwiredToolNameStillCountsAsWork(): void {
    $node = new ToolInvoke([], 'flowdrop_node_processor:tool_invoke', [], NULL, $this->fakeLedger(), NULL);
    $node->setTools(new ToolCollection([]));

    $output = $node->process(new ParameterBag([
      'tool_calls' => [['name' => 'no_such_tool', 'args' => [], 'tool_call_id' => 'call_x']],
    ]));

    $this->assertTrue($output['executed_any']);
    $this->assertSame(['call_x'], $output['executed']);
    $this->assertFalse($output['ok']);
    $this->assertSame([], $this->invocations, 'Nothing was actually invoked.');
  }

  /**
   * An id-less call is unguardable: it always runs, named in neither list.
   */
  public function testAnIdLessCallCountsAsWorkWithoutAnId(): void {
    $node = new ToolInvoke([], 'flowdrop_node_processor:tool_invoke', [], NULL, $this->fakeLedger(), NULL);
    $node->setTools(new ToolCollection([$this->binding('do_thing', $this->countingInvoker('do_thing'))]));

    $output = $node->process(new ParameterBag([
      'tool_calls' => [['name' => 'do_thing', 'args' => []]],
    ]));

    $this->assertTrue($output['executed_any']);
    $this->assertSame([], $output['executed'], 'A call with no id cannot be named.');
    $this->assertSame([], $output['skipped']);
  }

  /**
   * An empty batch did no work — the loop must not re-enter on it.
   */
  public function testAnEmptyBatchReportsNoWork(): void {
    $node = new ToolInvoke([], 'flowdrop_node_processor:tool_invoke', [], NULL, $this->fakeLedger(), NULL);
    $node->setTools(new ToolCollection([]));

    $output = $node->process(new ParameterBag(['tool_calls' => []]));

    $this->assertFalse($output['executed_any']);
    $this->assertSame([], $output['executed']);
  }

  /**
   * A malformed call is dropped before the guard: neither list, and no work.
   *
   * The documented exception to "executed and skipped are complements". A
   * nameless call never reaches the ledger, so it lands in neither list AND
   * leaves executed_any FALSE — and if it declared a tool_call_id, that id
   * gets no tool message either. Pinned so the partition's real boundary is a
   * test rather than a claim: a batch of nothing but these ends the turn on a
   * dangling declared id, which is the pre-existing drop the port inherits.
   */
  public function testMalformedCallIsInNeitherListAndCountsAsNoWork(): void {
    $node = new ToolInvoke([], 'flowdrop_node_processor:tool_invoke', [], NULL, $this->fakeLedger(), NULL);
    $node->setTools(new ToolCollection([$this->binding('do_thing', $this->countingInvoker('do_thing'))]));

    $output = $node->process(new ParameterBag([
      'tool_calls' => [
        ['name' => '', 'args' => [], 'tool_call_id' => 'call_nameless'],
        'not-an-array',
      ],
    ]));

    $this->assertFalse($output['executed_any'], 'Nothing reached the guard, so nothing was work.');
    $this->assertSame([], $output['executed']);
    $this->assertSame([], $output['skipped'], 'Not a suppressed repeat either — it never got that far.');
    $this->assertSame([], $output['tool_messages'],
      'The declared tool_call_id goes unanswered — the drop this port does not fix.');
    $this->assertSame([], $this->invocations);
  }

}
