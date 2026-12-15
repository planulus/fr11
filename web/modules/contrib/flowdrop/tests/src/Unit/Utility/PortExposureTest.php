<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\Utility;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\Utility\PortExposure;
use Drupal\Tests\UnitTestCase;

/**
 * Tests the single port-exposure accessor the engine reads through.
 *
 * Covers spec-registry: EXPO-1 (single effective-exposure accessor).
 * Covers spec-registry: EXPO-2 (config.ports entry wins, else default).
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
#[CoversClass(PortExposure::class)]
class PortExposureTest extends UnitTestCase {

  /**
   * With no config.ports, the metadata default decides.
   *
   * Covers spec-registry: EXPO-4 (no stored ports key, default applies).
   */
  public function testFallsBackToMetadataDefault(): void {
    $this->assertTrue(PortExposure::isExposed([], ReservedName::PORT_INPUT, 'value', TRUE));
    $this->assertFalse(PortExposure::isExposed([], ReservedName::PORT_OUTPUT, 'error', FALSE));
  }

  /**
   * An instance entry's explicit `exposed` flag overrides the default.
   */
  public function testInstanceOverrideWins(): void {
    $ports = [
      'inputs' => [['id' => 'value', 'exposed' => FALSE]],
      'outputs' => [['id' => 'error', 'exposed' => TRUE]],
    ];

    // Default-exposed input flipped off.
    $this->assertFalse(PortExposure::isExposed($ports, ReservedName::PORT_INPUT, 'value', TRUE));
    // Default-not-exposed output flipped on.
    $this->assertTrue(PortExposure::isExposed($ports, ReservedName::PORT_OUTPUT, 'error', FALSE));
  }

  /**
   * An entry without an `exposed` key leaves the metadata default in force.
   */
  public function testEntryWithoutFlagUsesDefault(): void {
    $ports = ['inputs' => [['id' => 'value']]];

    $this->assertTrue(PortExposure::isExposed($ports, ReservedName::PORT_INPUT, 'value', TRUE));
    $this->assertFalse(PortExposure::isExposed($ports, ReservedName::PORT_INPUT, 'value', FALSE));
  }

  /**
   * The schema default is FALSE only for an exactly-FALSE flag.
   *
   * The comparison is identity, not truthiness: the only way a port schema
   * declares "ships hidden" is the literal boolean FALSE. Every other value —
   * absent, NULL, 0, "false", "" — leaves the port exposed, so a
   * loosely-typed plugin schema (or a YAML round-trip that stringifies the
   * flag) can never accidentally hide a port.
   *
   * Covers spec-registry: EXPO-5 (FALSE only for an exact FALSE flag).
   */
  public function testIsExposedByDefaultIsFalseOnlyForAnExactFalse(): void {
    // The one hiding value.
    $this->assertFalse(PortExposure::isExposedByDefault(['x-exposed-by-default' => FALSE]));

    // A port the processor does not describe at all.
    $this->assertTrue(PortExposure::isExposedByDefault([]));
    // Declared, but not the hiding value.
    $this->assertTrue(PortExposure::isExposedByDefault(['x-exposed-by-default' => TRUE]));
    // Falsy near-misses stay exposed: `??` only replaces NULL, and the
    // comparison against FALSE is strict.
    $this->assertTrue(PortExposure::isExposedByDefault(['x-exposed-by-default' => NULL]));
    $this->assertTrue(PortExposure::isExposedByDefault(['x-exposed-by-default' => 0]));
    $this->assertTrue(PortExposure::isExposedByDefault(['x-exposed-by-default' => '']));
    $this->assertTrue(PortExposure::isExposedByDefault(['x-exposed-by-default' => 'false']));
    $this->assertTrue(PortExposure::isExposedByDefault(['x-exposed-by-default' => []]));
    // Another x-extension on the schema is not mistaken for this one.
    $this->assertTrue(PortExposure::isExposedByDefault(['x-port-order' => 120]));
  }

  /**
   * A port absent from the list falls back to its default; direction matters.
   *
   * Covers spec-registry: EXPO-3 (direction-scoped override lookup).
   */
  public function testAbsentPortAndDirectionScoping(): void {
    $ports = ['inputs' => [['id' => 'other', 'exposed' => FALSE]]];

    // 'value' is not listed -> default.
    $this->assertTrue(PortExposure::isExposed($ports, ReservedName::PORT_INPUT, 'value', TRUE));
    // The inputs entry must not leak into the outputs direction.
    $this->assertTrue(PortExposure::isExposed($ports, ReservedName::PORT_OUTPUT, 'other', TRUE));
  }

  /**
   * A trigger port is always exposed; overrides and defaults are ignored.
   *
   * Covers spec-registry: EXPO-20 (trigger ports always exposed).
   */
  public function testTriggerPortIgnoresInstanceOverride(): void {
    $this->assertTrue(PortExposure::isLocked(ReservedName::PORT_TRIGGER));
    $this->assertFalse(PortExposure::isLocked(ReservedName::PORT_LOOPBACK));
    $this->assertFalse(PortExposure::isLocked('value'));

    $hidden = [
      'inputs' => [['id' => ReservedName::PORT_TRIGGER, 'exposed' => FALSE]],
      'outputs' => [['id' => ReservedName::PORT_TRIGGER, 'exposed' => FALSE]],
    ];
    $this->assertTrue(PortExposure::isExposed($hidden, ReservedName::PORT_INPUT, ReservedName::PORT_TRIGGER, TRUE));
    $this->assertTrue(PortExposure::isExposed($hidden, ReservedName::PORT_OUTPUT, ReservedName::PORT_TRIGGER, TRUE));

    // Nor can the node type's default hide it.
    $this->assertTrue(PortExposure::isExposed([], ReservedName::PORT_OUTPUT, ReservedName::PORT_TRIGGER, FALSE));
    $this->assertTrue(PortExposure::isExposed($hidden, ReservedName::PORT_INPUT, ReservedName::PORT_TRIGGER, FALSE));

    // loop_back stays the author's to toggle.
    $loop = ['inputs' => [['id' => ReservedName::PORT_LOOPBACK, 'exposed' => TRUE]]];
    $this->assertTrue(PortExposure::isExposed($loop, ReservedName::PORT_INPUT, ReservedName::PORT_LOOPBACK, FALSE));
  }

}
