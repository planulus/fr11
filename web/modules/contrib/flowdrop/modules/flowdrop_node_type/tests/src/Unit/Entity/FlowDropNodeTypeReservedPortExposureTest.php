<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_type\Unit\Entity;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop_node_type\Entity\FlowDropNodeType;
use PHPUnit\Framework\TestCase;

/**
 * Pins the reserved-port exposure defaults table and its per-key override.
 *
 * Reserved ports are not declared in plugin schemas, so their default canvas
 * exposure lives on the node type entity: the RESERVED_PORT_EXPOSURE_DEFAULTS
 * table supplies each port's shipped default (plumbing ports hidden, trigger
 * ports exposed), and `reserved_port_exposure` stores only the keys a node
 * type flips away from that default — isReservedPortExposedByDefault() layers
 * the override over the table.
 *
 * Covers spec-registry: SCH-16 (reserved-port exposure defaults table).
 *
 * @group flowdrop_node_type
 */
#[Group('flowdrop_node_type')]
#[CoversClass(FlowDropNodeType::class)]
class FlowDropNodeTypeReservedPortExposureTest extends TestCase {

  /**
   * Builds a bare node type entity without a container.
   *
   * @param array<string, mixed> $values
   *   The entity values.
   *
   * @return \Drupal\flowdrop_node_type\Entity\FlowDropNodeType
   *   The node type.
   */
  private function nodeType(array $values = []): FlowDropNodeType {
    return new FlowDropNodeType($values + ['id' => 'probe'], 'flowdrop_node_type');
  }

  /**
   * The defaults table: plumbing ports hidden, trigger ports exposed.
   *
   * Covers spec-registry: SCH-16 (input/output/tool/error/loop_back_input=F,
   * triggers=T).
   */
  public function testDefaultsTable(): void {
    $this->assertSame(
      [
        'input' => FALSE,
        'output' => FALSE,
        'tool' => FALSE,
        'error' => FALSE,
        'trigger_input' => TRUE,
        'trigger_output' => TRUE,
        'loop_back_input' => FALSE,
      ],
      FlowDropNodeType::RESERVED_PORT_EXPOSURE_DEFAULTS,
    );
  }

  /**
   * With nothing stored, each key resolves to its table default.
   *
   * Covers spec-registry: SCH-16 (fallback to the defaults table).
   */
  public function testFallbackToDefaultsWhenNothingStored(): void {
    $nodeType = $this->nodeType();

    foreach (FlowDropNodeType::RESERVED_PORT_EXPOSURE_DEFAULTS as $key => $default) {
      $this->assertSame(
        $default,
        $nodeType->isReservedPortExposedByDefault($key),
        "Key '$key' must fall back to its table default.",
      );
    }
  }

  /**
   * A stored key overrides its default; unstored keys keep theirs.
   *
   * Covers spec-registry: SCH-16 (per-key override, divergent keys only).
   */
  public function testStoredKeyOverridesItsDefaultOnly(): void {
    $nodeType = $this->nodeType([
      'reserved_port_exposure' => [
        'error' => TRUE,
        'trigger_input' => FALSE,
      ],
    ]);

    $this->assertTrue($nodeType->isReservedPortExposedByDefault('error'));
    // Unstored keys are untouched by the overrides.
    $this->assertFalse($nodeType->isReservedPortExposedByDefault('tool'));
    // The stored map holds exactly the divergent keys, never a backfilled
    // copy of the defaults table.
    $this->assertSame(
      ['error' => TRUE, 'trigger_input' => FALSE],
      $nodeType->getReservedPortExposure(),
    );
  }

  /**
   * The trigger ports are locked: a stored FALSE is kept but never read.
   */
  public function testStoredFalseForTriggerPortIsIgnored(): void {
    $nodeType = $this->nodeType([
      'reserved_port_exposure' => [
        'trigger_input' => FALSE,
        'trigger_output' => FALSE,
      ],
    ]);

    $this->assertTrue($nodeType->isReservedPortExposedByDefault('trigger_input'));
    $this->assertTrue($nodeType->isReservedPortExposedByDefault('trigger_output'));
    $this->assertSame(
      ['trigger_input' => FALSE, 'trigger_output' => FALSE],
      $nodeType->getReservedPortExposure(),
    );
  }

  /**
   * A key absent from the defaults table resolves exposed (fail-open).
   *
   * Covers spec-registry: SCH-16 (unknown key falls through to TRUE).
   */
  public function testUnknownKeyResolvesExposed(): void {
    $this->assertTrue(
      $this->nodeType()->isReservedPortExposedByDefault('no_such_port'),
    );
  }

}
