<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\Constants;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop\Constants\EdgeKeys;
use Drupal\flowdrop\Constants\PortDirection;
use Drupal\flowdrop\Constants\ReservedName;

/**
 * Tests that constant values remain stable across releases.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
#[CoversClass(EdgeKeys::class)]
#[CoversClass(PortDirection::class)]
#[CoversClass(ReservedName::class)]
class ConstantsContractTest extends UnitTestCase {

  /**
   * Asserts EdgeKeys constant values are stable.
   *
   * Covers spec-registry: EDGE-9
   */
  public function testEdgeKeysValues(): void {
    $this->assertEquals('sourceHandle', EdgeKeys::SOURCE_HANDLE);
    $this->assertEquals('targetHandle', EdgeKeys::TARGET_HANDLE);
    $this->assertEquals('source', EdgeKeys::SOURCE);
    $this->assertEquals('target', EdgeKeys::TARGET);
  }

  /**
   * Asserts EdgeKeys carries transport keys only.
   *
   * The snake_case job-metadata edge keys belong to ExecutionEdge; constants
   * for them here had no reader and made a camelCase handle key look like the
   * right thing to persist into job metadata.
   *
   * Covers spec-registry: EDGE-9
   */
  public function testEdgeKeysHasNoJobMetadataConstants(): void {
    $constants = (new \ReflectionClass(EdgeKeys::class))->getConstants();

    $this->assertSame(
      ['SOURCE_HANDLE', 'TARGET_HANDLE', 'SOURCE', 'TARGET'],
      array_keys($constants)
    );
    foreach (['IS_TRIGGER', 'IS_LOOPBACK', 'BRANCH_NAME', 'EDGE_ID'] as $removed) {
      $this->assertArrayNotHasKey($removed, $constants);
    }
  }

  /**
   * Asserts PortDirection constant values are stable.
   */
  public function testPortDirectionValues(): void {
    $this->assertEquals('input', PortDirection::INPUT);
    $this->assertEquals('output', PortDirection::OUTPUT);
    $this->assertEquals('inputs', PortDirection::INPUTS);
    $this->assertEquals('outputs', PortDirection::OUTPUTS);
  }

  /**
   * Asserts ReservedName constant values are stable.
   *
   * These values are part of the API contract with the frontend
   * and must not change without a migration.
   */
  public function testReservedNameValues(): void {
    // Config keys.
    $this->assertEquals('dynamicInputs', ReservedName::DYNAMIC_INPUTS);
    $this->assertEquals('dynamicOutputs', ReservedName::DYNAMIC_OUTPUTS);
    $this->assertEquals('branches', ReservedName::BRANCHES);
    $this->assertEquals('instanceTitle', ReservedName::INSTANCE_TITLE);
    $this->assertEquals('instanceDescription', ReservedName::INSTANCE_DESCRIPTION);
    $this->assertEquals('nodeType', ReservedName::NODE_TYPE);

    // Port names.
    $this->assertEquals('input', ReservedName::PORT_INPUT);
    $this->assertEquals('output', ReservedName::PORT_OUTPUT);
    $this->assertEquals('trigger', ReservedName::PORT_TRIGGER);
    $this->assertEquals('active_branches', ReservedName::ACTIVE_BRANCHES);
  }

  /**
   * Asserts configSchemaOnlyParams() returns params routed to configSchema.
   */
  public function testConfigSchemaOnlyParams(): void {
    $keys = ReservedName::configSchemaOnlyParams();
    $this->assertContains('dynamicInputs', $keys);
    $this->assertContains('dynamicOutputs', $keys);
    $this->assertContains('branches', $keys);
    $this->assertCount(3, $keys);
  }

  /**
   * Asserts forbiddenPortNames() includes all names banned for dynamic ports.
   */
  public function testForbiddenPortNames(): void {
    $forbidden = ReservedName::forbiddenPortNames();
    $this->assertContains('dynamicInputs', $forbidden);
    $this->assertContains('dynamicOutputs', $forbidden);
    $this->assertContains('branches', $forbidden);
    $this->assertContains('input', $forbidden);
    $this->assertContains('output', $forbidden);
    $this->assertContains('trigger', $forbidden);
    $this->assertContains('active_branches', $forbidden);
    $this->assertContains('instanceTitle', $forbidden);
    $this->assertContains('instanceDescription', $forbidden);
    $this->assertContains('nodeType', $forbidden);
  }

}
