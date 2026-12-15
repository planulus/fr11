<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Runtime;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeService;
use Drupal\Tests\UnitTestCase;

/**
 * Pins what the unified `output` port is composed of.
 *
 * A node type that exposes the reserved unified I/O `output` port publishes one
 * JSON object holding its own output values, so a consumer can wire a single
 * edge instead of one per port. The composition is a filter, and the filter is
 * the contract: internal keys (`_`-prefixed) and the reserved `trigger` port
 * are structural plumbing rather than data and never appear, and a port the
 * node type marks `exposed: false` is not part of the node's published surface
 * so it is not republished here either. An unconfigured key defaults to
 * exposed, which is what keeps a plugin that emits more than its node type
 * declares from silently losing data.
 *
 * Ports the AUTHOR hid on the instance (or through `exposed_by_default`) never
 * reach this method at all: they are stripped at the production point before
 * composition runs, which is pinned by the sibling
 * NodeRuntimeServiceOutputExposureOrderTest. This test is only the composition
 * filter.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(NodeRuntimeService::class)]
class NodeRuntimeServiceUnifiedOutputCompositionTest extends UnitTestCase {

  /**
   * The unified port composes the exposed, non-reserved output keys.
   *
   * Covers spec-registry: DATA-9 (unified `output` composes exposed outputs
   * only, excluding `_`-prefixed keys and `trigger`).
   *
   * @param array<string, mixed> $outputData
   *   The node's (already exposure-filtered) output data.
   * @param array<string, array<string, mixed>> $entityOutputs
   *   The node type's output configuration.
   * @param array<string, mixed> $expected
   *   The expected unified payload.
   * @param string $case
   *   What the row pins.
   *
   * @dataProvider compositionProvider
   */
  #[DataProvider('compositionProvider')]
  public function testCompose(array $outputData, array $entityOutputs, array $expected, string $case): void {
    $this->assertSame($expected, $this->compose($outputData, $entityOutputs), $case);
  }

  /**
   * Provides composition rows.
   *
   * @return array<string, array{array<string, mixed>, array<string, array<string, mixed>>, array<string, mixed>, string}>
   *   Output data, node-type outputs, expected unified payload, description.
   */
  public static function compositionProvider(): array {
    return [
      'exposed ports compose, order preserved' => [
        ['first' => 1, 'second' => 'two'],
        ['first' => ['exposed' => TRUE], 'second' => ['exposed' => TRUE]],
        ['first' => 1, 'second' => 'two'],
        'Every exposed port is republished, value for value.',
      ],
      'underscore-prefixed keys are internal' => [
        ['result' => 'ok', '_debug' => 'trace'],
        ['result' => ['exposed' => TRUE], '_debug' => ['exposed' => TRUE]],
        ['result' => 'ok'],
        'A leading underscore marks plumbing, not data — even when the node '
        . 'type declares the key exposed.',
      ],
      'double-underscore keys are internal too' => [
        ['result' => 'ok', '__meta' => ['x' => 1]],
        ['result' => ['exposed' => TRUE]],
        ['result' => 'ok'],
        'The prefix check is one underscore, so dunder keys are covered.',
      ],
      'the reserved trigger port is excluded' => [
        ['result' => 'ok', 'trigger' => TRUE],
        ['result' => ['exposed' => TRUE], 'trigger' => ['exposed' => TRUE]],
        ['result' => 'ok'],
        'Trigger has its own port; it is control flow, not payload.',
      ],
      'a port the node type hides is not republished' => [
        ['result' => 'ok', 'secret' => 'hidden'],
        ['result' => ['exposed' => TRUE], 'secret' => ['exposed' => FALSE]],
        ['result' => 'ok'],
        'exposed: false keeps the key out of the node surface entirely.',
      ],
      'an unconfigured key defaults to exposed' => [
        ['result' => 'ok', 'extra' => 'bonus'],
        ['result' => ['exposed' => TRUE]],
        ['result' => 'ok', 'extra' => 'bonus'],
        'A plugin emitting more than its node type declares must not lose the '
        . 'value; absent config means exposed.',
      ],
      'a NULL value is a value' => [
        ['result' => NULL],
        ['result' => ['exposed' => TRUE]],
        ['result' => NULL],
        'Presence decides, not truthiness — an explicit NULL is data.',
      ],
      'nested structures are carried verbatim' => [
        ['payload' => ['a' => [1, 2], 'b' => NULL]],
        ['payload' => ['exposed' => TRUE]],
        ['payload' => ['a' => [1, 2], 'b' => NULL]],
        'Composition copies values; it never reshapes them.',
      ],
      'nothing exposed composes an empty object' => [
        ['trigger' => TRUE, '_internal' => 'x', 'secret' => 'y'],
        ['secret' => ['exposed' => FALSE]],
        [],
        'The port still exists and is still composed; it is simply empty.',
      ],
    ];
  }

  /**
   * Invokes the protected composeUnifiedOutput().
   *
   * The method reads only its arguments and the node type's output config, so a
   * constructor-less instance exercises the real implementation without the
   * six runtime services executeNode() needs.
   *
   * @param array<string, mixed> $outputData
   *   The node's output data.
   * @param array<string, array<string, mixed>> $entityOutputs
   *   The node type's output configuration.
   *
   * @return array<mixed>
   *   The composed unified payload.
   */
  private function compose(array $outputData, array $entityOutputs): array {
    $nodeType = $this->createMock(FlowDropNodeTypeInterface::class);
    $nodeType->method('getOutputs')->willReturn($entityOutputs);

    $reflection = new \ReflectionClass(NodeRuntimeService::class);
    $service = $reflection->newInstanceWithoutConstructor();
    $composed = $reflection->getMethod('composeUnifiedOutput')
      ->invoke($service, $outputData, $nodeType);
    $this->assertIsArray($composed);

    return $composed;
  }

}
