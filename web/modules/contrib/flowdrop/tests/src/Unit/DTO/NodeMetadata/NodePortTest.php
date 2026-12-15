<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\DTO\NodeMetadata;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop\DTO\NodeMetadata\NodePort;

/**
 * Tests the NodePort DTO.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
#[CoversClass(NodePort::class)]
class NodePortTest extends UnitTestCase {

  /**
   * Tests input() and isInput() and isOutput().
   */
  public function testInputFactory(): void {
    $port = NodePort::input("data_in", "Data In", "json", TRUE, "Required data input");
    $this->assertEquals("data_in", $port->id);
    $this->assertEquals("Data In", $port->name);
    $this->assertEquals(NodePort::TYPE_INPUT, $port->type);
    $this->assertEquals("json", $port->dataType);
    $this->assertTrue($port->required);
    $this->assertTrue($port->isInput());
    $this->assertFalse($port->isOutput());
  }

  /**
   * Tests output() and isOutput().
   */
  public function testOutputFactory(): void {
    $port = NodePort::output("result", "Result", "string", "Output result");
    $this->assertEquals(NodePort::TYPE_OUTPUT, $port->type);
    $this->assertFalse($port->required);
    $this->assertTrue($port->isOutput());
    $this->assertFalse($port->isInput());
  }

  /**
   * Tests hasDefaultValue().
   */
  public function testHasDefaultValue(): void {
    $withDefault = NodePort::input("in", "In", "string", FALSE, "", "default_val");
    $withoutDefault = NodePort::input("in", "In", "string");
    $this->assertTrue($withDefault->hasDefaultValue());
    $this->assertFalse($withoutDefault->hasDefaultValue());
  }

  /**
   * Tests fromArray() and toArray().
   */
  public function testRoundTrip(): void {
    $port = NodePort::input("test_port", "Test Port", "number", TRUE, "A test port", 42);
    $restored = NodePort::fromArray($port->toArray());
    $this->assertEquals($port->toArray(), $restored->toArray());
  }

  /**
   * Tests fromArray().
   */
  public function testFromArrayDefaults(): void {
    $port = NodePort::fromArray(["id" => "minimal"]);
    $this->assertEquals("minimal", $port->id);
    $this->assertEquals("minimal", $port->name);
    $this->assertEquals(NodePort::TYPE_INPUT, $port->type);
    $this->assertEquals("string", $port->dataType);
    $this->assertFalse($port->required);
  }

  /**
   * Tests constant values are stable.
   */
  public function testTypeConstants(): void {
    $this->assertEquals("input", NodePort::TYPE_INPUT);
    $this->assertEquals("output", NodePort::TYPE_OUTPUT);
  }

  /**
   * A default-valued port serializes lean: only the six core keys.
   *
   * The wire shape is lean-by-divergence: `defaultValue` is emitted only when
   * non-NULL, `exposedByDefault` only when FALSE, `displayOrder` only when
   * not 0 — the editor must read each absent key as NULL/exposed/0. A port
   * carrying only defaults therefore serializes to exactly the six core keys.
   *
   * Covers spec-registry: SCH-27 (defaults omitted from the wire shape).
   */
  public function testToArrayOmitsDefaultsFromWireShape(): void {
    $port = new NodePort(
      id: "plain",
      name: "Plain",
      type: NodePort::TYPE_INPUT,
      dataType: "string",
    );

    $this->assertSame([
      "id" => "plain",
      "name" => "Plain",
      "type" => "input",
      "dataType" => "string",
      "required" => FALSE,
      "description" => "",
    ], $port->toArray());
  }

  /**
   * Divergent values are emitted; falsy-but-divergent defaults still are.
   *
   * A non-NULL defaultValue, FALSE exposedByDefault and non-zero displayOrder
   * each earn their key. Falsy non-NULL defaults (FALSE, 0, "", []) are
   * "set" and must survive — only NULL means absent.
   *
   * Covers spec-registry: SCH-27 (divergent values emitted on the wire).
   */
  public function testToArrayEmitsDivergentValues(): void {
    $port = new NodePort(
      id: "error",
      name: "Error",
      type: NodePort::TYPE_OUTPUT,
      dataType: "json",
      defaultValue: FALSE,
      exposedByDefault: FALSE,
      displayOrder: 120,
    );

    $result = $port->toArray();
    $this->assertArrayHasKey("defaultValue", $result);
    $this->assertFalse($result["defaultValue"]);
    $this->assertArrayHasKey("exposedByDefault", $result);
    $this->assertFalse($result["exposedByDefault"]);
    $this->assertArrayHasKey("displayOrder", $result);
    $this->assertSame(120, $result["displayOrder"]);
  }

  /**
   * A locked port says so on the wire, and the flag survives a round trip.
   *
   * Covers spec-registry: EXPO-20 (exposureLocked served on the port).
   */
  public function testExposureLockedIsEmittedOnlyWhenTrue(): void {
    $locked = new NodePort(
      id: "trigger",
      name: "Trigger",
      type: NodePort::TYPE_OUTPUT,
      dataType: "trigger",
      exposureLocked: TRUE,
    );
    $result = $locked->toArray();
    $this->assertArrayHasKey("exposureLocked", $result);
    $this->assertTrue($result["exposureLocked"]);
    $this->assertTrue(NodePort::fromArray($result)->exposureLocked);

    $plain = new NodePort(id: "x", name: "X", type: NodePort::TYPE_INPUT, dataType: "string");
    $this->assertArrayNotHasKey("exposureLocked", $plain->toArray());
    $this->assertFalse(NodePort::fromArray(["id" => "x", "exposureLocked" => "yes"])->exposureLocked);
  }

  /**
   * A negative displayOrder diverges from 0 and is emitted.
   *
   * Covers spec-registry: SCH-27 (only exactly 0 is suppressed).
   */
  public function testToArrayEmitsNegativeDisplayOrder(): void {
    $port = new NodePort(
      id: "first",
      name: "First",
      type: NodePort::TYPE_INPUT,
      dataType: "string",
      displayOrder: -5,
    );

    $result = $port->toArray();
    $this->assertArrayHasKey("displayOrder", $result);
    $this->assertSame(-5, $result["displayOrder"]);
  }

}
