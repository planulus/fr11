<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Runtime;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop\Exception\NodeProcessingException;
use Drupal\flowdrop\Exception\RetryableNodeProcessingException;
use Drupal\flowdrop\Exception\WorkflowStopException;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use Drupal\flowdrop_orchestration\Exception\InterruptExceptionInterface;
use Drupal\flowdrop_runtime\Constants\ExecutionStatus;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionResult;
use Drupal\flowdrop_runtime\Event\JobInterruptCaughtEvent;
use Drupal\flowdrop_runtime\Exception\RuntimeException;
use Drupal\flowdrop_runtime\Service\Logging\ExecutionLoggerInterface;
use Drupal\flowdrop_runtime\Service\ParameterResolverInterface;
use Drupal\flowdrop_runtime\Service\RealTime\RealTimeManagerInterface;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeService;
use Drupal\Tests\UnitTestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Pins the exception-to-channel boundary inside executeNode().
 *
 * A processor signals failure by throwing, and the exception TYPE alone decides
 * which of four channels the failure takes. This is the load-bearing half of
 * the error-edge contract, and it is decided here — not in any orchestrator:
 *
 * - `\RuntimeException` (the family every FlowDrop domain exception belongs to)
 *   is converted to an error-status Output and does NOT propagate. That Output
 *   is the only thing error-edge routing keys on.
 * - The `RetryableExceptionInterface` marker does not survive the conversion,
 *   so it is preserved as `error_retryable` output metadata for the retry
 *   policy to read.
 * - A plain `\Exception` — anything outside the \RuntimeException family — is
 *   NOT converted. It escapes the inner handler, the node is broadcast FAILED,
 *   and it is re-thrown wrapped. No Output exists, so no error edge can fire:
 *   the run fails. This is the negative that gives the contract its teeth.
 * - `InterruptExceptionInterface` is re-thrown unchanged after the bridge event
 *   is dispatched and an `interrupted` status is broadcast.
 *
 * Every case below therefore drives the real executeNode() with a throwing
 * processor and observes what came out: an Output, a propagated exception, and
 * the real-time status trail.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(NodeRuntimeService::class)]
class NodeRuntimeServiceErrorChannelTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The node type id used throughout.
   */
  private const NODE_TYPE = 'probe_type';

  /**
   * The node instance id used throughout.
   */
  private const NODE_ID = 'probe_node';

  /**
   * Real-time status broadcasts recorded during the run under test.
   *
   * @var list<array{status: string, data: array<string, mixed>}>
   */
  private array $statuses = [];

  /**
   * Events dispatched during the run under test.
   *
   * @var list<object>
   */
  private array $events = [];

  /**
   * Runs executeNode() against a processor that throws.
   *
   * @param \Throwable $failure
   *   The exception the processor's process() throws.
   * @param array<string, mixed> $metadata
   *   Context metadata (carries `job_id` / `session_id`).
   *
   * @return \Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionResult
   *   The execution result, when the failure did not propagate.
   */
  private function execute(\Throwable $failure, array $metadata = []): NodeExecutionResult {
    return $this->drive($failure, [], [], [], $metadata);
  }

  /**
   * Runs executeNode() against a processor that RETURNS the given output.
   *
   * @param array<string, mixed> $output
   *   The array process() returns.
   * @param array<string, mixed> $outputSchema
   *   The plugin's declared output-schema properties. One source of the
   *   candidate port ids, not the gate: filtering runs whatever this holds
   *   (see EXPO-11).
   * @param array<string, mixed> $entityOutputs
   *   The node type's `outputs` config, e.g.
   *   ['secret' => ['exposed' => FALSE]].
   *
   * @return \Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionResult
   *   The execution result.
   */
  private function executeReturning(array $output, array $outputSchema = [], array $entityOutputs = []): NodeExecutionResult {
    return $this->drive(NULL, $output, $outputSchema, $entityOutputs);
  }

  /**
   * Drives the real executeNode() with a throwing or returning processor.
   *
   * @param \Throwable|null $failure
   *   The exception process() throws, or NULL to return $output instead.
   * @param array<string, mixed> $output
   *   The array process() returns when $failure is NULL.
   * @param array<string, mixed> $outputSchema
   *   The plugin's declared output-schema properties.
   * @param array<string, mixed> $entityOutputs
   *   The node type's `outputs` config.
   * @param array<string, mixed> $metadata
   *   Context metadata (carries `job_id` / `session_id`).
   *
   * @return \Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionResult
   *   The execution result, when nothing propagated.
   */
  private function drive(
    ?\Throwable $failure,
    array $output = [],
    array $outputSchema = [],
    array $entityOutputs = [],
    array $metadata = [],
  ): NodeExecutionResult {
    $this->statuses = [];
    $this->events = [];

    $processor = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $processor->getParameterSchema()->willReturn(['type' => 'object', 'properties' => []]);
    $processor->getOutputSchema()->willReturn(['type' => 'object', 'properties' => $outputSchema]);
    if ($failure !== NULL) {
      $processor->process(Argument::any())->willThrow($failure);
    }
    else {
      $processor->process(Argument::any())->willReturn($output);
    }

    $nodeType = $this->prophesize(FlowDropNodeTypeInterface::class);
    $nodeType->getExecutorPlugin()->willReturn('probe_plugin');
    $nodeType->getParameters()->willReturn([]);
    $nodeType->getOutputs()->willReturn($entityOutputs);
    $nodeType->isUnifiedOutputExposed()->willReturn(FALSE);

    $storage = $this->prophesize(EntityStorageInterface::class);
    $storage->load(self::NODE_TYPE)->willReturn($nodeType->reveal());
    $entityTypeManager = $this->prophesize(EntityTypeManagerInterface::class);
    $entityTypeManager->getStorage('flowdrop_node_type')->willReturn($storage->reveal());

    $pluginManager = $this->prophesize(FlowDropNodeProcessorPluginManager::class);
    $pluginManager->createInstance('probe_plugin')->willReturn($processor->reveal());

    $parameterResolver = $this->prophesize(ParameterResolverInterface::class);
    $parameterResolver->resolve(Argument::cetera())->willReturn(new ParameterBag());

    $statuses = &$this->statuses;
    $realTime = $this->prophesize(RealTimeManagerInterface::class);
    $realTime->updateNodeStatus(Argument::cetera())
      ->will(function (array $arguments) use (&$statuses): void {
        $status = $arguments[2];
        Assert::assertIsString($status);
        $statuses[] = [
          'status' => $status,
          'data' => (array) ($arguments[3] ?? []),
        ];
      });

    $events = &$this->events;
    $dispatcher = $this->prophesize(EventDispatcherInterface::class);
    $dispatcher->dispatch(Argument::any(), Argument::any())
      ->will(function (array $arguments) use (&$events): object {
        $event = $arguments[0];
        Assert::assertIsObject($event);
        $events[] = $event;
        return $event;
      });

    $service = new NodeRuntimeService(
      $this->prophesize(ExecutionLoggerInterface::class)->reveal(),
      $dispatcher->reveal(),
      $pluginManager->reveal(),
      $realTime->reveal(),
      $parameterResolver->reveal(),
      $entityTypeManager->reveal(),
    );

    return $service->executeNode(
      'execution-1',
      self::NODE_ID,
      self::NODE_TYPE,
      [],
      [],
      new NodeExecutionContext('workflow-1', 'pipeline-1', [], [], $metadata),
    );
  }

  /**
   * The statuses broadcast during the last run, in order.
   *
   * @return list<string>
   *   The status strings.
   */
  private function broadcastStatuses(): array {
    return array_column($this->statuses, 'status');
  }

  /**
   * A processor \RuntimeException becomes an error Output and never propagates.
   *
   * This is the entry to the error-edge channel: the orchestrator never sees
   * the exception, it sees an Output whose status is `error`. Whether that
   * Output takes an error edge (routing, run continues) or fails the run is a
   * separate, downstream decision — but nothing downstream can happen at all
   * unless this conversion does.
   *
   * Covers spec-registry: ERR-1 (RuntimeException becomes an error Output)
   */
  public function testRuntimeExceptionBecomesAnErrorOutput(): void {
    $result = $this->execute(new \RuntimeException('the processor gave up'));

    $output = $result->getOutput();
    $this->assertTrue($output->isError(), 'A RuntimeException must yield an error-status Output.');
    $this->assertSame('the processor gave up', $output->getErrorMessage(),
      'The failure message must survive into the Output the orchestrator reads.');
    $this->assertSame($output->getStatus(), $result->getStatus(),
      'The result status must mirror the Output status.');
  }

  /**
   * Every FlowDrop domain exception rides the same channel.
   *
   * `NodeProcessingException` — the exception a processor is documented to
   * throw — is a \RuntimeException through FlowDropException, so the
   * conversion is the normal path, not an edge case.
   *
   * Covers spec-registry: ERR-1 (the FlowDrop exception family converts)
   */
  public function testNodeProcessingExceptionBecomesAnErrorOutput(): void {
    $result = $this->execute(new NodeProcessingException('upstream API said no'));

    $this->assertTrue($result->getOutput()->isError());
    $this->assertSame('upstream API said no', $result->getOutput()->getErrorMessage());
  }

  /**
   * The retryable marker survives the conversion as output metadata.
   *
   * The exception object is discarded at the catch site, so the
   * `RetryableExceptionInterface` marker cannot be re-inspected later. The
   * retry policy reads the `error_retryable` metadata key instead — assert the
   * key, because by the time anything downstream looks, the type is gone.
   *
   * Covers spec-registry: ERR-2 (retryable marker becomes error_retryable)
   */
  public function testRetryableExceptionSurvivesAsErrorRetryableMetadata(): void {
    $result = $this->execute(new RetryableNodeProcessingException('save conflict'));

    $output = $result->getOutput();
    $this->assertTrue($output->isError());
    $this->assertTrue($output->getMetadata('error_retryable'),
      'A RetryableExceptionInterface failure must be flagged retryable on the Output.');
  }

  /**
   * An ordinary failure is not flagged retryable.
   *
   * The metadata key is the retry opt-in, so its ABSENCE on a plain failure is
   * as load-bearing as its presence on a retryable one: a node retried by
   * accident repeats side effects.
   *
   * Covers spec-registry: ERR-2 (no marker, no error_retryable metadata)
   */
  public function testNonRetryableFailureCarriesNoRetryableMetadata(): void {
    $result = $this->execute(new NodeProcessingException('malformed config'));

    $this->assertNull($result->getOutput()->getMetadata('error_retryable'),
      'Retry is opt-in by exception type; an ordinary failure must not be flagged.');
  }

  /**
   * A plain \Exception escapes, is re-thrown wrapped, and produces no Output.
   *
   * The inner handler catches \RuntimeException only. Anything outside that
   * family falls through to the outer handler: the node is broadcast FAILED,
   * the failure is logged, and a runtime RuntimeException is thrown with the
   * original as its cause. Because no Output ever exists, there is nothing for
   * error-edge routing to key on — the failure cannot take the error edge,
   * however the author wired the canvas, and the run fails.
   *
   * Covers spec-registry: ERR-3 (non-RuntimeException escapes and fails the
   * run)
   */
  public function testPlainExceptionEscapesWrappedAndFailsTheNode(): void {
    $cause = new \Exception('a library blew up');

    try {
      $this->execute($cause);
      $this->fail('A non-RuntimeException failure must not be converted to an Output.');
    }
    catch (RuntimeException $thrown) {
      $this->assertStringContainsString(self::NODE_ID, $thrown->getMessage(),
        'The wrapper must name the node that failed.');
      $this->assertStringContainsString('a library blew up', $thrown->getMessage());
      $this->assertSame($cause, $thrown->getPrevious(),
        'The original failure must be preserved as the cause.');
    }

    $this->assertSame(
      [ExecutionStatus::RUNNING, ExecutionStatus::FAILED],
      $this->broadcastStatuses(),
      'An escaping failure must broadcast FAILED, never COMPLETED.',
    );
  }

  /**
   * A converted failure is broadcast COMPLETED, not FAILED.
   *
   * Contrast with the escaping case above, and the reason the distinction is
   * worth pinning: the real-time channel reports FAILED only for failures that
   * fail the RUN. A node whose error became an Output has, from the runtime's
   * point of view, finished its execution — the verdict on it belongs to the
   * orchestrator, which decides between error-edge routing and failing the
   * run. The node-level `error` truth travels in the Output, not in the
   * broadcast status.
   *
   * Covers spec-registry: ERR-1 (a converted failure does not propagate)
   * Covers spec-registry: ERR-3 (only an escaping failure broadcasts FAILED)
   */
  public function testConvertedFailureIsNotBroadcastAsFailed(): void {
    $this->execute(new NodeProcessingException('handled'));

    $this->assertSame(
      [ExecutionStatus::RUNNING, ExecutionStatus::COMPLETED],
      $this->broadcastStatuses(),
      'The runtime finished the node; the error verdict rides the Output.',
    );
  }

  /**
   * An interrupt is re-thrown unchanged after the bridge event is dispatched.
   *
   * Interrupts are neither failures nor completions: the exception must reach
   * the orchestrator as the SAME object so the pause carries its interrupt
   * identity, and the bridge event must have been dispatched first so
   * flowdrop_interrupt could persist the descriptor without the runtime
   * depending on that module. An `interrupted` status is broadcast — never
   * FAILED, which would show a paused node as broken on the canvas.
   *
   * Covers spec-registry: ERR-4 (interrupt re-thrown unchanged after dispatch)
   */
  public function testInterruptExceptionIsRethrownUnchangedAfterDispatch(): void {
    $interrupt = $this->interruptException();

    try {
      $this->execute($interrupt, ['job_id' => 7, 'session_id' => 3]);
      $this->fail('An interrupt must not be swallowed into an Output.');
    }
    catch (\Throwable $thrown) {
      $this->assertSame($interrupt, $thrown,
        'The interrupt must be re-thrown unchanged, not wrapped or replaced.');
    }

    $this->assertCount(1, $this->events, 'Exactly one bridge event must be dispatched.');
    $event = $this->events[0];
    $this->assertInstanceOf(JobInterruptCaughtEvent::class, $event);
    $this->assertSame($interrupt, $event->exception);
    $this->assertSame(self::NODE_ID, $event->nodeId);
    $this->assertSame('workflow-1', $event->workflowId);
    $this->assertSame('pipeline-1', $event->pipelineId);
    $this->assertSame(7, $event->jobId, 'The executing job id comes from context metadata.');
    $this->assertSame(3, $event->sessionId);

    $this->assertSame(
      [ExecutionStatus::RUNNING, ExecutionStatus::INTERRUPTED],
      $this->broadcastStatuses(),
      'A paused node is interrupted, not failed and not completed.',
    );
  }

  /**
   * An interrupt no subscriber persisted still pauses, with empty identity.
   *
   * The catch site reads the interrupt entity from the event, not from the
   * exception. With flowdrop_interrupt absent nothing attaches one, and the
   * broadcast carries empty identity strings rather than crashing — the pause
   * itself must not depend on the optional module.
   *
   * Covers spec-registry: ERR-4 (the entity is read from the event, if any)
   */
  public function testInterruptWithoutSubscriberStillBroadcastsInterrupted(): void {
    try {
      $this->execute($this->interruptException());
      $this->fail('An interrupt must propagate.');
    }
    catch (InterruptExceptionInterface) {
      // Expected — the assertions are on the broadcast below.
    }

    $last = $this->statuses[count($this->statuses) - 1];
    $this->assertSame(ExecutionStatus::INTERRUPTED, $last['status']);
    $this->assertSame('', $last['data']['interrupt_id']);
    $this->assertSame('', $last['data']['interrupt_type']);
  }

  /**
   * A clean stop escapes as the SAME instance, broadcast as completed.
   *
   * `WorkflowStopException` extends \Exception, not \RuntimeException, so it
   * skips the inner error-Output catch. Its own catch clause sits BEFORE the
   * generic \Exception clause: reverse the two and the stop is re-wrapped into
   * a runtime RuntimeException, the node broadcasts FAILED, and a deliberate
   * terminal stop fails the run instead of completing it. Both halves are
   * asserted here — the identity of the escaping object and the broadcast.
   *
   * Covers spec-registry: ERR-5 (stop re-thrown unchanged, node completed)
   */
  public function testWorkflowStopExceptionEscapesUnwrappedAndCompletesTheNode(): void {
    $stop = new WorkflowStopException(['answer' => 42], 'reached the terminal node');

    try {
      $this->execute($stop);
      $this->fail('A stop signal must not be swallowed into an Output.');
    }
    catch (\Throwable $thrown) {
      $this->assertSame($stop, $thrown,
        'The stop must reach the orchestrator as the same instance, not wrapped '
        . 'into a RuntimeException by the generic catch.');
      $this->assertNotInstanceOf(RuntimeException::class, $thrown);
    }

    $this->assertSame(
      [ExecutionStatus::RUNNING, ExecutionStatus::COMPLETED],
      $this->broadcastStatuses(),
      'A clean stop is a completion, never a failure.',
    );
  }

  /**
   * A non-serializable value on an EXPOSED output becomes an error Output.
   *
   * The `json_encode()` call every engine persists through does not throw on
   * a value it cannot represent — it silently emits `{}` — so this check is
   * what turns silent corruption into a node failure. It throws a
   * \RuntimeException from inside the processor try block, so the failure
   * converts to an error Output; and because the
   * exception is deliberately NOT RetryableExceptionInterface, the Output must
   * carry no `error_retryable` marker: re-running a deterministic output bug
   * would just repeat it.
   *
   * Covers spec-registry: ERR-6 (unserializable output fails the node)
   *
   * Covers spec-registry: ERR-2 (the failure is non-retryable by absence)
   */
  public function testUnserializableExposedOutputBecomesNonRetryableError(): void {
    $result = $this->executeReturning(
      ['payload' => new \DateTimeImmutable('2026-07-30')],
      ['payload' => ['type' => 'object']],
      ['payload' => ['exposed' => TRUE]],
    );

    $output = $result->getOutput();
    $this->assertTrue($output->isError(),
      'A value json_encode cannot persist must fail the node.');
    $message = (string) $output->getErrorMessage();
    $this->assertStringContainsString(self::NODE_ID, $message);
    $this->assertStringContainsString('probe_plugin', $message);
    $this->assertStringContainsString('output.payload', $message,
      'The dotted path locates the offending leaf.');
    $this->assertStringContainsString(\DateTimeImmutable::class, $message,
      'The offending type is named.');
    $this->assertNull($output->getMetadata('error_retryable'),
      'A deterministic output bug must never be retried.');
  }

  /**
   * ⚠ The same value on an UNEXPOSED output is dropped, never policed.
   *
   * The serializability check runs AFTER filterUnexposedOutputs(), so a
   * hidden port's non-serializable value is discarded before anything looks
   * at it and the node succeeds. That is a real gap in the guarantee — the
   * value is unreachable, so nothing is corrupted today, but the ordering is
   * what makes it so. This test pins current behaviour; if the check ever
   * moves ahead of filtering, it must change deliberately.
   *
   * Covers spec-registry: ERR-6 (the check runs after stripping)
   */
  public function testUnserializableUnexposedOutputIsDroppedNotPoliced(): void {
    $result = $this->executeReturning(
      ['payload' => 'fine', 'secret' => new \DateTimeImmutable('2026-07-30')],
      ['payload' => ['type' => 'string'], 'secret' => ['type' => 'object']],
      ['payload' => ['exposed' => TRUE], 'secret' => ['exposed' => FALSE]],
    );

    $output = $result->getOutput();
    $this->assertFalse($output->isError(),
      'A hidden port is dropped before the check, so the node still succeeds.');
    $this->assertSame('fine', $output->get('payload'));
    $this->assertNull($output->get('secret'),
      'The unexposed value must not leave the node.');
  }

  /**
   * Builds a minimal interrupt exception.
   *
   * Mirrors the real hierarchy in the one respect that decides routing: it
   * extends \Exception, NOT \RuntimeException, so it is not swallowed by the
   * inner error-Output handler.
   *
   * @return \Drupal\flowdrop_orchestration\Exception\InterruptExceptionInterface
   *   The exception to throw from the processor.
   */
  private function interruptException(): InterruptExceptionInterface {
    return new class('waiting for a human') extends \Exception implements InterruptExceptionInterface {

      /**
       * {@inheritdoc}
       */
      public function getInterruptId(): string {
        return 'interrupt-uuid-1';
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
        return ['interrupt_id' => 'interrupt-uuid-1'];
      }

    };
  }

}
