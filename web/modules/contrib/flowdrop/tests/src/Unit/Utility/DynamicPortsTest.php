<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\Utility;

use Drupal\flowdrop\Utility\DynamicPorts;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests how a node instance's dynamic port definitions are read.
 *
 * Covers spec-registry: DYN-6 (a dynamic port is a definition on the instance,
 * matched on its exact string name, per side)
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
#[CoversClass(DynamicPorts::class)]
final class DynamicPortsTest extends TestCase {

  /**
   * A node carrying the given definitions on both sides.
   *
   * @param mixed $inputs
   *   The raw `dynamicInputs` value.
   * @param mixed $outputs
   *   The raw `dynamicOutputs` value.
   *
   * @return array<string, mixed>
   *   The node.
   */
  private function node(mixed $inputs, mixed $outputs = NULL): array {
    return ['id' => 'n', 'data' => ['config' => ['dynamicInputs' => $inputs, 'dynamicOutputs' => $outputs]]];
  }

  /**
   * A definition is found by exact name, on its own side only.
   */
  public function testDefinitionMatchesOnNameAndSide(): void {
    $def = ['name' => 'topic', 'label' => 'Topic', 'dataType' => 'string'];
    $node = $this->node([$def], [['name' => 'summary']]);

    $this->assertSame($def, DynamicPorts::definition($node, 'input', 'topic'));
    $this->assertNull(DynamicPorts::definition($node, 'output', 'topic'));
    $this->assertSame(['name' => 'summary'], DynamicPorts::definition($node, 'output', 'summary'));
    $this->assertNull(DynamicPorts::definition($node, 'input', 'Topic'));
    $this->assertNull(DynamicPorts::definition($node, 'input', ''));
  }

  /**
   * Malformed shapes read as "no definition", never as an error.
   */
  public function testMalformedShapesAreNoDefinition(): void {
    $this->assertNull(DynamicPorts::definition([], 'input', 'topic'));
    $this->assertNull(DynamicPorts::definition(['data' => 'x'], 'input', 'topic'));
    $this->assertNull(DynamicPorts::definition($this->node('topic'), 'input', 'topic'));
    $this->assertNull(DynamicPorts::definition($this->node(['topic', 7, NULL]), 'input', 'topic'));
    $this->assertNull(DynamicPorts::definition($this->node([['name' => 7]]), 'input', '7'));
    $this->assertNull(DynamicPorts::definition($this->node([['name' => NULL]]), 'input', ''));
  }

  /**
   * The fragment is a lane plus annotations, and never a JSON type.
   */
  public function testSchemaFragmentCarriesLaneAndAnnotationsOnly(): void {
    $def = [
      'name' => 'c',
      'label' => 'Count',
      'description' => 'How many',
      'dataType' => 'number',
      'required' => TRUE,
    ];
    $this->assertSame(
      ['x-data-type' => 'number', 'title' => 'Count', 'description' => 'How many'],
      DynamicPorts::schemaFragment($def),
    );
    $this->assertSame(['x-data-type' => 'mixed'], DynamicPorts::schemaFragment(['name' => 'c']));
    $odd = ['name' => 'c', 'dataType' => '', 'label' => 7];
    $this->assertSame(['x-data-type' => 'mixed'], DynamicPorts::schemaFragment($odd));
  }

  /**
   * Opt-in is the reserved key being part of the config schema.
   */
  public function testOptsInReadsTheConfigSchema(): void {
    $schema = ['properties' => ['dynamicInputs' => ['type' => 'array']]];

    $this->assertTrue(DynamicPorts::optsIn($schema, 'input'));
    $this->assertFalse(DynamicPorts::optsIn($schema, 'output'));
    $this->assertFalse(DynamicPorts::optsIn([], 'input'));
    $this->assertFalse(DynamicPorts::optsIn(['properties' => 'x'], 'input'));
  }

}
