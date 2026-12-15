<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Runtime;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop_runtime\Service\Logging\ExecutionLoggerInterface;
use Drupal\flowdrop_runtime\Service\ParameterResolverInterface;
use Drupal\flowdrop_runtime\Service\RealTime\RealTimeManagerInterface;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeService;
use Drupal\Tests\UnitTestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Pins output-port exposure enforcement at the node-execution chokepoint.
 *
 * In v2 exposure is semantic: a not-exposed output port's data must not leave
 * the node. filterUnexposedOutputs() runs at the production point so the value
 * is never serialized into the unified output, job records, checkpoints,
 * real-time updates, or a tool result handed back to a model. Effective
 * exposure is config-only: the instance's config.ports override, else the node
 * type config's exposed_by_default — read through PortExposure, mirroring the
 * input side.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(NodeRuntimeService::class)]
class NodeRuntimeServiceOutputExposureTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * Invokes the protected filterUnexposedOutputs() with a prepared fixture.
   *
   * @param array<string, mixed> $result
   *   The processor's raw output.
   * @param array<string, mixed> $outputSchema
   *   The processor's getOutputSchema() return.
   * @param array<string, mixed> $workflowValues
   *   The node instance config (carries the reserved `ports` key).
   * @param array<string, mixed> $entityOutputs
   *   The node type's output config map (carries `exposed_by_default`).
   *
   * @return array<mixed>
   *   The filtered output.
   */
  private function filterWith(array $result, array $outputSchema, array $workflowValues, array $entityOutputs = []): array {
    $processor = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $processor->getOutputSchema()->willReturn($outputSchema);

    $service = new NodeRuntimeService(
      $this->prophesize(ExecutionLoggerInterface::class)->reveal(),
      $this->prophesize(EventDispatcherInterface::class)->reveal(),
      $this->prophesize(FlowDropNodeProcessorPluginManager::class)->reveal(),
      $this->prophesize(RealTimeManagerInterface::class)->reveal(),
      $this->prophesize(ParameterResolverInterface::class)->reveal(),
      $this->prophesize(EntityTypeManagerInterface::class)->reveal(),
    );

    $method = new \ReflectionMethod(NodeRuntimeService::class, 'filterUnexposedOutputs');
    $filtered = $method->invoke($service, $result, $processor->reveal(), $workflowValues, $entityOutputs);
    $this->assertIsArray($filtered);
    return $filtered;
  }

  /**
   * Output schema declaring two ports exposed by default.
   *
   * @return array<string, mixed>
   *   The schema.
   */
  private function twoPortSchema(): array {
    return [
      'properties' => [
        'result' => ['type' => 'string'],
        'ssn' => ['type' => 'string'],
      ],
    ];
  }

  /**
   * Builds a config.ports value flipping one output port's exposure.
   *
   * @param string $portId
   *   The output port id.
   * @param bool $exposed
   *   The exposure flag to store.
   *
   * @return array<string, mixed>
   *   The workflow values carrying the override.
   */
  private function portsOverride(string $portId, bool $exposed): array {
    return [
      ReservedName::PORTS => [
        'outputs' => [
          ['id' => $portId, 'exposed' => $exposed],
        ],
      ],
    ];
  }

  /**
   * An untouched node (no overrides, default-exposed ports) strips nothing.
   *
   * Covers spec-registry: EXPO-13 (exposure falls back to TRUE).
   */
  public function testDefaultExposureKeepsEverything(): void {
    $result = ['result' => 'ok', 'ssn' => '123-45-6789'];
    $filtered = $this->filterWith($result, $this->twoPortSchema(), []);
    $this->assertSame($result, $filtered);
  }

  /**
   * An output port un-exposed via config.ports has its value stripped.
   *
   * Covers spec-registry: EXPO-13 (instance override decides stripping).
   */
  public function testUnexposedPortValueIsStripped(): void {
    $result = ['result' => 'ok', 'ssn' => '123-45-6789'];
    $filtered = $this->filterWith(
      $result,
      $this->twoPortSchema(),
      $this->portsOverride('ssn', FALSE),
    );
    $this->assertSame(['result' => 'ok'], $filtered);
  }

  /**
   * A port the node type does not expose at all is stripped.
   *
   * `exposed` is existence — "whether this output appears as an output port".
   * A port that does not exist reports no value.
   *
   * Covers spec-registry: EXPO-13 (entity exposed FALSE strips always).
   */
  public function testPortTheNodeTypeDoesNotExposeIsStripped(): void {
    $schema = [
      'properties' => [
        'result' => ['type' => 'string'],
        'debug' => ['type' => 'string'],
      ],
    ];
    $entityOutputs = ['debug' => ['exposed' => FALSE]];
    $result = ['result' => 'ok', 'debug' => 'internal trace'];
    $filtered = $this->filterWith($result, $schema, [], $entityOutputs);
    $this->assertSame(['result' => 'ok'], $filtered);
  }

  /**
   * A hidden port's value is stripped: hidden means hidden, both directions.
   *
   * Contract (decided 2026-07): `exposed_by_default` is nothing more than
   * the default value of the instance-level exposure toggle — one flag,
   * one meaning, and the canvas is the contract. A port whose resolved
   * exposure is FALSE does not exist on the instance, so it delivers no
   * data — symmetric with the input side (R7, ParameterResolver). This
   * re-establishes the strip rule 368cb47c backed out; it is safe now
   * because control channels are CONTROL_OUTPUTS-protected and R7 means
   * no valid workflow wires a hidden port without an instance reveal.
   *
   * Covers spec-registry: EXPO-13 (type default strips hidden port).
   */
  public function testCanvasHiddenPortValueIsStripped(): void {
    $schema = [
      'properties' => [
        'throttled' => ['type' => 'boolean'],
      ],
    ];
    // The port exists but ships hidden, and no instance override reveals it.
    $entityOutputs = ['throttled' => ['exposed' => TRUE, 'exposed_by_default' => FALSE]];
    $result = ['throttled' => TRUE];
    $filtered = $this->filterWith($result, $schema, [], $entityOutputs);
    $this->assertSame([], $filtered,
      'A hidden output port must not deliver a value: hidden means stripped.');
  }

  /**
   * An instance override re-exposing a canvas-hidden port keeps it.
   *
   * Covers spec-registry: EXPO-13 (instance override beats type default).
   */
  public function testOverrideReExposesDefaultNotExposedPort(): void {
    $schema = [
      'properties' => [
        'debug' => ['type' => 'string'],
      ],
    ];
    $entityOutputs = ['debug' => ['exposed_by_default' => FALSE]];
    $result = ['debug' => 'now wanted'];
    $filtered = $this->filterWith(
      $result,
      $schema,
      $this->portsOverride('debug', TRUE),
      $entityOutputs,
    );
    $this->assertSame(['debug' => 'now wanted'], $filtered);
  }

  /**
   * Control outputs survive exposure filtering, however they are configured.
   *
   * Regression guard: the config-only exposure sweep shipped ForEach's
   * `state_update` as `exposed_by_default: false`, so the engine's state
   * channel was stripped at the production point. The iterator never
   * advanced, `has_more` stayed TRUE, and every ForEach loop ran away to
   * max_iterations and ended PAUSED. Exposure governs wireable, persisted
   * data — never the engine's own control channel.
   *
   * Covers spec-registry: EXPO-12 (control outputs never stripped).
   */
  public function testControlOutputsAreNeverStripped(): void {
    $schema = [
      'properties' => [
        'state_update' => ['type' => 'object'],
        'active_branches' => ['type' => 'string'],
        'debug' => ['type' => 'string'],
      ],
    ];
    // Every lever that would strip an ordinary port, applied at once: the
    // node type declares them non-existent AND the instance un-exposes one
    // explicitly. `debug` is the control group — it must still be stripped.
    $entityOutputs = [
      'state_update' => ['exposed' => FALSE],
      'active_branches' => ['exposed' => FALSE],
      'debug' => ['exposed' => FALSE],
    ];
    $result = [
      'state_update' => ['iterator' => ['index' => 1]],
      'active_branches' => 'true',
      'debug' => 'internal trace',
    ];

    $filtered = $this->filterWith(
      $result,
      $schema,
      $this->portsOverride('state_update', FALSE),
      $entityOutputs,
    );

    $this->assertSame(
      ['state_update' => ['iterator' => ['index' => 1]], 'active_branches' => 'true'],
      $filtered,
      'Control outputs must reach the engine; only the ordinary port is stripped.',
    );
  }

  /**
   * Keys not declared as output ports pass through (deny-list semantics).
   *
   * Covers spec-registry: EXPO-11 (only declared schema keys filtered).
   * Covers spec-registry: DYN-6 (dynamic outputs pass the output filter).
   */
  public function testUndeclaredKeysPassThrough(): void {
    $result = ['result' => 'ok', 'dynamic_field' => 'kept', 'ssn' => 'secret'];
    $filtered = $this->filterWith(
      $result,
      $this->twoPortSchema(),
      $this->portsOverride('ssn', FALSE),
    );
    // 'dynamic_field' is not in the output schema, so exposure does not govern
    // it; only the declared, un-exposed 'ssn' is removed.
    $this->assertSame(['result' => 'ok', 'dynamic_field' => 'kept'], $filtered);
  }

  /**
   * An empty `properties` set does not bypass stripping (EXPO-11).
   *
   * The filter must not treat an empty or absent output schema as a licence
   * to leak: a hidden declared output is stripped whatever else
   * the result contains, including where the processor declares no output
   * ports at all. The node type's own output map and the instance override
   * are folded into the key set the filter walks, independent of what the
   * processor's schema declares, so `ssn` is still recognised and removed
   * here even though `properties` is empty.
   *
   * Covers spec-registry: EXPO-11 (hidden output stripped regardless of an
   * empty declared schema).
   */
  public function testEmptyPropertiesSchemaStillStripsHiddenOutput(): void {
    $filtered = $this->filterWith(
      ['ssn' => '123-45-6789'],
      ['type' => 'object', 'properties' => []],
      $this->portsOverride('ssn', FALSE),
      ['ssn' => ['exposed' => FALSE]],
    );

    $this->assertSame(
      [],
      $filtered,
      'A schema with no declared properties must not bypass stripping of an output the node type does not expose.',
    );
  }

}
