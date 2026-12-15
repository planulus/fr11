<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Unit\Service;

use Drupal\flowdrop_workflow\FlowDropWorkflowInterface;
use Drupal\flowdrop_workflow\Service\WorkflowDriftDetector;
use Drupal\flowdrop_workflow\Service\WorkflowSchemaBuilderInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests the WorkflowDriftDetector service.
 *
 * @group flowdrop_workflow
 */
#[Group('flowdrop_workflow')]
#[CoversClass(WorkflowDriftDetector::class)]
class WorkflowDriftDetectorTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * Builds a detector for one exposed input with the given fragments.
   *
   * @param array<string, mixed> $stored
   *   The stored fragment.
   * @param array<string, mixed> $live
   *   The live fragment.
   *
   * @return list<array<string, mixed>>
   *   The drift entries.
   */
  private function drift(array $stored, array $live): array {
    $ports = [['name' => 'message', 'node_id' => 'n1', 'port' => 'p']];
    $workflow = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflow->getInputPorts()->willReturn($ports);
    $workflow->getOutputPorts()->willReturn([]);
    $workflow->getParameterSchema()->willReturn(['properties' => ['message' => $stored]]);
    $workflow->getOutputSchema()->willReturn([]);

    $builder = $this->prophesize(WorkflowSchemaBuilderInterface::class);
    $builder->build(Argument::cetera())->willReturn(['properties' => ['message' => $live]]);

    return (new WorkflowDriftDetector($builder->reveal()))->detectDrift($workflow->reveal());
  }

  /**
   * Key order alone is not drift (#3592469).
   */
  public function testKeyOrderAloneIsNotDrift(): void {
    $stored = ['type' => 'string', 'x-data-type' => 'string', 'default' => ''];
    $live = ['type' => 'string', 'default' => '', 'x-data-type' => 'string'];
    $this->assertSame([], $this->drift($stored, $live));

    $this->assertSame([], $this->drift(
      ['x-data-type' => 'mixed', 'default' => []],
      ['default' => [], 'x-data-type' => 'mixed'],
    ));
  }

  /**
   * Nested associative arrays are normalized too.
   */
  public function testNestedKeyOrderIsNotDrift(): void {
    $stored = [
      'type' => 'object',
      'properties' => [
        'b' => ['type' => 'string', 'default' => 'x'],
        'a' => ['type' => 'int'],
      ],
    ];
    $live = [
      'properties' => [
        'a' => ['type' => 'int'],
        'b' => ['default' => 'x', 'type' => 'string'],
      ],
      'type' => 'object',
    ];
    $this->assertSame([], $this->drift($stored, $live));
  }

  /**
   * List order stays significant.
   */
  public function testListOrderIsStillDrift(): void {
    $drift = $this->drift(
      ['type' => 'string', 'enum' => ['a', 'b']],
      ['type' => 'string', 'enum' => ['b', 'a']],
    );
    $this->assertCount(1, $drift);
    $this->assertSame('message', $drift[0]['name']);
  }

  /**
   * The `required` list is a set: its order is not drift (#3592469).
   */
  public function testRequiredOrderIsNotDrift(): void {
    $this->assertSame([], $this->drift(
      ['type' => 'object', 'required' => ['a', 'b'], 'properties' => ['a' => ['type' => 'string']]],
      ['type' => 'object', 'required' => ['b', 'a'], 'properties' => ['a' => ['type' => 'string']]],
    ));
  }

  /**
   * A different `required` member is still drift.
   */
  public function testRequiredMemberChangeIsDrift(): void {
    $drift = $this->drift(
      ['type' => 'object', 'required' => ['a', 'b']],
      ['type' => 'object', 'required' => ['a', 'c']],
    );
    $this->assertCount(1, $drift);
  }

  /**
   * Enum order still counts next to a reordered `required`.
   */
  public function testEnumOrderStillDriftBesideRequired(): void {
    $drift = $this->drift(
      ['type' => 'object', 'required' => ['a', 'b'], 'enum' => ['x', 'y']],
      ['type' => 'object', 'required' => ['b', 'a'], 'enum' => ['y', 'x']],
    );
    $this->assertCount(1, $drift);
  }

  /**
   * A port named "required" is not mangled.
   */
  public function testPortNamedRequiredIsNotMangled(): void {
    $stored = ['type' => 'object', 'properties' => ['required' => ['type' => 'string', 'enum' => ['b', 'a']]]];
    $this->assertSame([], $this->drift($stored, $stored));
    $drift = $this->drift(
      $stored,
      ['type' => 'object', 'properties' => ['required' => ['type' => 'string', 'enum' => ['a', 'b']]]],
    );
    $this->assertCount(1, $drift);
  }

  /**
   * Real differences are still reported.
   */
  public function testRealDifferenceIsDrift(): void {
    $drift = $this->drift(
      ['type' => 'string'],
      ['type' => 'string', 'x-data-type' => 'string'],
    );
    $this->assertCount(1, $drift);
    $this->assertSame('input', $drift[0]['side']);
  }

}
