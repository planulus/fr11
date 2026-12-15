<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Runtime;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext;
use Drupal\flowdrop_runtime\Service\Logging\ExecutionLoggerInterface;
use Drupal\flowdrop_runtime\Service\ParameterResolverInterface;
use Drupal\flowdrop_runtime\Service\RealTime\RealTimeManagerInterface;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeService;
use Drupal\Tests\UnitTestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Pins WHERE in executeNode() unexposed outputs are dropped.
 *
 * The sibling exposure test pins which ports get stripped; this one pins that
 * the stripping happens at the production point, before anything else in the
 * method observes the raw result. Everything downstream of that call —
 * unified-output composition, the json-faithfulness check, the Output wrapper
 * (and through it the job record, checkpoints, real-time payload and any tool
 * result) — must see the already-filtered array. Ordering is not observable
 * from the filtered set alone, so each case below is built so that the wrong
 * order produces a different, visible outcome: a leaked value in the unified
 * port, or an exception about a value that was supposed to be gone.
 *
 * Covers spec-registry: EXPO-14 (stripping precedes composition, the
 * serializability check and Output wrapping).
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(NodeRuntimeService::class)]
class NodeRuntimeServiceOutputExposureOrderTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The node type id used throughout.
   */
  private const NODE_TYPE = 'probe_type';

  /**
   * Runs executeNode() against a stub processor and node type.
   *
   * @param array<string, mixed> $processorResult
   *   What the processor's process() returns.
   * @param array<string, array<string, mixed>> $entityOutputs
   *   The node type's output config map.
   * @param bool $unifiedOutput
   *   Whether the node type exposes the unified `output` port.
   *
   * @return array<string, mixed>
   *   The Output payload the node execution produced.
   */
  private function execute(array $processorResult, array $entityOutputs, bool $unifiedOutput): array {
    $outputSchema = [
      'type' => 'object',
      'properties' => array_map(
        static fn (): array => ['type' => 'string'],
        $entityOutputs,
      ),
    ];

    $processor = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $processor->getOutputSchema()->willReturn($outputSchema);
    $processor->getParameterSchema()->willReturn(['type' => 'object', 'properties' => []]);
    $processor->process(Argument::any())->willReturn($processorResult);

    $nodeType = $this->prophesize(FlowDropNodeTypeInterface::class);
    $nodeType->getExecutorPlugin()->willReturn('probe_plugin');
    $nodeType->getParameters()->willReturn([]);
    $nodeType->getOutputs()->willReturn($entityOutputs);
    $nodeType->isUnifiedOutputExposed()->willReturn($unifiedOutput);

    $storage = $this->prophesize(EntityStorageInterface::class);
    $storage->load(self::NODE_TYPE)->willReturn($nodeType->reveal());
    $entityTypeManager = $this->prophesize(EntityTypeManagerInterface::class);
    $entityTypeManager->getStorage('flowdrop_node_type')->willReturn($storage->reveal());

    $pluginManager = $this->prophesize(FlowDropNodeProcessorPluginManager::class);
    $pluginManager->createInstance('probe_plugin')->willReturn($processor->reveal());

    $parameterResolver = $this->prophesize(ParameterResolverInterface::class);
    $parameterResolver->resolve(['type' => 'object', 'properties' => []], [], [], [])
      ->willReturn(new ParameterBag());

    // The completion event is dispatched after the Output is built; the
    // dispatcher must hand the event object back.
    $dispatcher = $this->prophesize(EventDispatcherInterface::class);
    $dispatcher->dispatch(Argument::any(), Argument::any())
      ->will(static function (array $arguments): object {
        $event = $arguments[0];
        Assert::assertIsObject($event);
        return $event;
      });

    $service = new NodeRuntimeService(
      $this->prophesize(ExecutionLoggerInterface::class)->reveal(),
      $dispatcher->reveal(),
      $pluginManager->reveal(),
      $this->prophesize(RealTimeManagerInterface::class)->reveal(),
      $parameterResolver->reveal(),
      $entityTypeManager->reveal(),
    );

    $result = $service->executeNode(
      'execution-1',
      'producer',
      self::NODE_TYPE,
      [],
      [],
      new NodeExecutionContext('workflow-1', 'pipeline-1', []),
    );

    return $result->getOutput()->getAllOutput();
  }

  /**
   * A hidden output never reaches the unified `output` port.
   *
   * The unified port is composed from whatever the result array holds at that
   * moment, and it filters on the node type's `exposed` flag only — it knows
   * nothing about `exposed_by_default` or instance overrides. So if the
   * stripping ran after composition, the hidden value would be republished
   * inside `output` while its own port stayed empty: the leak the ordering
   * exists to prevent.
   */
  public function testHiddenOutputIsNotRepublishedInTheUnifiedPort(): void {
    $payload = $this->execute(
      ['result' => 'ok', 'ssn' => '123-45-6789'],
      [
        'result' => ['exposed' => TRUE],
        'ssn' => ['exposed' => TRUE, 'exposed_by_default' => FALSE],
      ],
      unifiedOutput: TRUE,
    );

    $this->assertArrayNotHasKey('ssn', $payload, 'The hidden port must deliver nothing.');
    $this->assertIsArray($payload['output'] ?? NULL, 'The unified output port must be composed.');
    $this->assertSame(['result' => 'ok'], $payload['output'],
      'The unified port must be composed from the filtered result, not the raw one.');
  }

  /**
   * A hidden output holding a json-hostile value is dropped, not policed.
   *
   * The serializability guard rejects anything json_encode cannot persist
   * faithfully. A stripped value is never persisted, so it is out of scope —
   * and its presence in the raw result must not fail the node. If the guard
   * ran first, this node would fail with an error Output instead of
   * succeeding.
   */
  public function testJsonHostileValueOnHiddenPortDoesNotFail(): void {
    $payload = $this->execute(
      // A plain object is exactly what json_encode mangles into `{}`; the
      // guard rejects it wherever it survives to the check.
      ['result' => 'ok', 'entity' => new class() {}],
      [
        'result' => ['exposed' => TRUE],
        // An entity-like object on a port the author hid: never persisted,
        // so never policed.
        'entity' => ['exposed' => FALSE],
      ],
      unifiedOutput: FALSE,
    );

    $statusMessage = $payload['status_message'] ?? '';
    $this->assertSame('success', $payload['status'] ?? NULL,
      'A stripped value must not reach the json-faithfulness guard: '
      . (is_scalar($statusMessage) ? (string) $statusMessage : ''));
    $this->assertSame('ok', $payload['result'] ?? NULL);
    $this->assertArrayNotHasKey('entity', $payload);
  }

  /**
   * The Output the orchestrator receives is already filtered.
   *
   * Everything persisted about the node — the job record, StateGraph
   * checkpoints, the real-time payload, a tool result — is built from this
   * Output, so the value has no route out of the node.
   */
  public function testTheWrappedOutputCarriesOnlyExposedPorts(): void {
    $payload = $this->execute(
      ['kept' => 'yes', 'hidden_by_type' => 'no', 'nonexistent' => 'no'],
      [
        'kept' => ['exposed' => TRUE],
        'hidden_by_type' => ['exposed' => TRUE, 'exposed_by_default' => FALSE],
        'nonexistent' => ['exposed' => FALSE],
      ],
      unifiedOutput: FALSE,
    );

    $this->assertSame('yes', $payload['kept'] ?? NULL);
    $this->assertArrayNotHasKey('hidden_by_type', $payload);
    $this->assertArrayNotHasKey('nonexistent', $payload);
  }

}
