<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\Plugin\FlowDropNodeProcessor;

use Drupal\flowdrop\Enum\PortDataType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\DTO\ParameterBag;

/**
 * Tests the DynamicPortTrait contract.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
#[CoversClass(\Drupal\flowdrop\Plugin\FlowDropNodeProcessor\DynamicPortTrait::class)]
class DynamicPortTraitTest extends UnitTestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * The set of data types a dynamic port may declare.
   *
   * Derived, not restated — restating it here is what let the shipped list
   * be a hand-written NINE out of a twenty-four-member vocabulary, with the
   * fifteen missing lanes missing for no stated reason. The control lanes
   * are the only genuine exclusion: a dynamic port carries a value by
   * definition, and `carriesValue()` says so at the single declaration site.
   *
   * @return list<string>
   *   Every shipped lane a dynamic port may declare.
   */
  private static function expectedDataTypes(): array {
    return array_values(array_map(
      static fn (PortDataType $lane): string => $lane->value,
      array_filter(
        PortDataType::cases(),
        static fn (PortDataType $lane): bool => $lane->carriesValue(),
      ),
    ));
  }

  /**
   * A processor-like object exposing the trait's protected helpers.
   *
   * @return \Drupal\Tests\flowdrop\Unit\Plugin\FlowDropNodeProcessor\DynamicPortTraitConsumer
   *   A fresh consumer.
   */
  private function subject(): DynamicPortTraitConsumer {
    return new DynamicPortTraitConsumer();
  }

  /**
   * Dynamic ports exist only where the schema builders are spread in.
   *
   * Covers spec-registry: DYN-1 (opt-in by spreading the schema builders)
   */
  public function testDynamicPortsAreOptIn(): void {
    $subject = $this->subject();

    $optedIn = $this->assertArrayPathArray($subject->schemaWithDynamicPorts(), "properties");
    $this->assertArrayHasKey(ReservedName::DYNAMIC_INPUTS, $optedIn);
    $this->assertArrayHasKey(ReservedName::DYNAMIC_OUTPUTS, $optedIn);
    // Spreading adds to, and does not displace, the static parameters.
    $this->assertArrayHasKey("static_param", $optedIn);

    $optedOut = $this->assertArrayPathArray($subject->schemaWithoutDynamicPorts(), "properties");
    $this->assertArrayNotHasKey(ReservedName::DYNAMIC_INPUTS, $optedOut);
    $this->assertArrayNotHasKey(ReservedName::DYNAMIC_OUTPUTS, $optedOut);
  }

  /**
   * Each builder contributes exactly one reserved array property, default [].
   *
   * Covers spec-registry: DYN-1 (reserved array params, default [])
   */
  public function testSchemaBuildersDeclareOneReservedArrayParam(): void {
    $subject = $this->subject();

    $inputs = $this->assertArrayPathArray($subject->schemaWithDynamicPorts(), "properties." . ReservedName::DYNAMIC_INPUTS);
    $outputs = $this->assertArrayPathArray($subject->schemaWithDynamicPorts(), "properties." . ReservedName::DYNAMIC_OUTPUTS);

    foreach ([$inputs, $outputs] as $schema) {
      $this->assertSame("array", $schema["type"]);
      $this->assertSame([], $schema["default"]);
      $this->assertSame("object", $this->assertArrayPath($schema, "items.type"));
    }

    // The two property names are reserved, so an author cannot shadow them
    // with a dynamic port of the same name.
    $this->assertContains(ReservedName::DYNAMIC_INPUTS, ReservedName::forbiddenPortNames());
    $this->assertContains(ReservedName::DYNAMIC_OUTPUTS, ReservedName::forbiddenPortNames());
  }

  /**
   * Absent definitions read as empty arrays, and non-arrays are coerced.
   *
   * Covers spec-registry: DYN-1 (default [] on read)
   */
  public function testExtractDefsDefaultsToEmptyArrays(): void {
    $subject = $this->subject();

    $this->assertSame([[], []], $subject->extractDefs(new ParameterBag([])));

    $garbage = new ParameterBag([
      ReservedName::DYNAMIC_INPUTS => "not-an-array",
      ReservedName::DYNAMIC_OUTPUTS => 42,
    ]);
    $this->assertSame([[], []], $subject->extractDefs($garbage));
  }

  /**
   * Port items require name, label and dataType; dataType defaults to mixed.
   *
   * Covers spec-registry: DYN-2 (port item shape)
   */
  public function testPortItemShape(): void {
    $properties = $this->assertArrayPathArray($this->subject()->schemaWithDynamicPorts(), "properties");

    foreach ([ReservedName::DYNAMIC_INPUTS, ReservedName::DYNAMIC_OUTPUTS] as $key) {
      $items = $this->assertArrayPathArray($properties, $key . ".items");
      $this->assertSame(["name", "label", "dataType"], $items["required"]);
      $itemProperties = $this->assertArrayPathArray($items, "properties");
      $this->assertSame("mixed", $this->assertArrayPath($itemProperties, "dataType.default"));
      $this->assertSame("string", $this->assertArrayPath($itemProperties, "dataType.type"));
      // Optional per-item properties.
      $this->assertArrayHasKey("description", $itemProperties);
      $this->assertFalse($this->assertArrayPath($itemProperties, "required.default"));
    }
  }

  /**
   * The dataType enum is exactly the value-carrying half of the vocabulary.
   *
   * Covers spec-registry: DYN-2 (the enum is derived from SCH-36's single
   * declaration site), SCH-36.
   */
  #[DataProvider('portCollectionKeys')]
  public function testDataTypeEnumIsClosed(string $key): void {
    $items = $this->assertArrayPathArray($this->subject()->schemaWithDynamicPorts(), "properties." . $key . ".items");
    $enum = $this->assertArrayPath($items, "properties.dataType.enum");
    $this->assertIsArray($enum);

    $this->assertSame(self::expectedDataTypes(), $enum);
    // Closure: plausible-but-absent values are outside the set. `object`,
    // `integer` and `float` are JSON Schema words, not lanes — the confusion
    // this whole area exists to undo; `any` is the retired second spelling
    // of the sink; `trigger` and `tool` are lanes that carry no value.
    foreach (["object", "integer", "float", "any", "trigger", "tool", "MIXED", "", "text"] as $outsider) {
      $this->assertNotContains($outsider, $enum);
    }
  }

  /**
   * Provides the two dynamic port collection keys.
   *
   * @return array<string, array{0: string}>
   *   Test cases keyed by collection name.
   */
  public static function portCollectionKeys(): array {
    return [
      "inputs" => [ReservedName::DYNAMIC_INPUTS],
      "outputs" => [ReservedName::DYNAMIC_OUTPUTS],
    ];
  }

  /**
   * A dataType outside the enum is not rejected by any PHP path today.
   *
   * The closure is declarative: it constrains the port editor's choices, but
   * the schema sits on an array parameter and per-item constraints are never
   * validated at resolution or execution time.
   *
   * Covers spec-registry: DYN-2 (enum closure is declarative only)
   */
  public function testOutOfEnumDataTypeIsNotRejectedAtRuntime(): void {
    $subject = $this->subject();
    $defs = [["name" => "alpha", "label" => "Alpha", "dataType" => "object"]];

    $subject->validateNames($defs, []);

    $params = new ParameterBag([
      ReservedName::DYNAMIC_INPUTS => $defs,
      "alpha" => "a value",
    ]);
    $this->assertSame(["alpha" => "a value"], $subject->collectValues($params));
  }

  /**
   * The output builder merges consumer-supplied extra item properties.
   *
   * Covers spec-registry: DYN-2 (port item shape, extra properties)
   */
  public function testOutputBuilderMergesExtraProperties(): void {
    $extra = ["value" => ["type" => "string", "format" => "template"]];
    $properties = $this->assertArrayPathArray($this->subject()->schemaWithDynamicPorts($extra), "properties");

    $outputItems = $this->assertArrayPathArray($properties, ReservedName::DYNAMIC_OUTPUTS . ".items.properties");
    $this->assertSame($extra["value"], $outputItems["value"]);
    // Extras do not leak into the input side.
    $inputItems = $this->assertArrayPathArray($properties, ReservedName::DYNAMIC_INPUTS . ".items.properties");
    $this->assertArrayNotHasKey("value", $inputItems);
  }

  /**
   * Names failing the identifier pattern are rejected.
   *
   * Covers spec-registry: DYN-3 (identifier pattern)
   */
  #[DataProvider('malformedNames')]
  public function testMalformedNameThrows(string $name): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage("must start with a letter");
    $this->subject()->validateNames([["name" => $name]], []);
  }

  /**
   * Provides names that violate /^[a-zA-Z][a-zA-Z0-9_]*$/.
   *
   * @return array<string, array{0: string}>
   *   Test cases keyed by a description of the violation.
   */
  public static function malformedNames(): array {
    return [
      "leading digit" => ["1port"],
      "leading underscore" => ["_port"],
      "hyphen" => ["my-port"],
      "dot" => ["my.port"],
      "space" => ["my port"],
      "unicode" => ["pörtchen"],
      "double underscore prefix" => ["__internal"],
    ];
  }

  /**
   * A trailing newline no longer slips through the identifier pattern.
   *
   * The pattern is anchored with `\z`, the true end of the subject, so a
   * trailing "\n" no longer satisfies it the way a bare `$` anchor would.
   *
   * Covers spec-registry: DYN-3 (trailing newline refused by the pattern)
   */
  public function testTrailingNewlineNameIsRefused(): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage("must start with a letter");
    $this->subject()->validateNames([["name" => "port\n"]], []);
  }

  /**
   * A leading newline is refused as well.
   *
   * Covers spec-registry: DYN-3 (leading newline refused by the pattern)
   */
  public function testLeadingNewlineNameIsRefused(): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage("must start with a letter");
    $this->subject()->validateNames([["name" => "\nport"]], []);
  }

  /**
   * A newline embedded within the name is refused as well.
   *
   * Covers spec-registry: DYN-3 (embedded newline refused by the pattern)
   */
  public function testEmbeddedNewlineNameIsRefused(): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage("must start with a letter");
    $this->subject()->validateNames([["name" => "po\nrt"]], []);
  }

  /**
   * Every forbidden port name is rejected as reserved.
   *
   * Covers spec-registry: DYN-3 (forbidden names)
   */
  #[DataProvider('reservedNames')]
  public function testReservedNameThrows(string $name): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage("is reserved and cannot be used");
    $this->subject()->validateNames([["name" => $name]], []);
  }

  /**
   * Provides the forbidden port names.
   *
   * @return array<string, array{0: string}>
   *   Test cases keyed by the rejected name.
   */
  public static function reservedNames(): array {
    $cases = [];
    foreach (ReservedName::forbiddenPortNames() as $name) {
      $cases[$name] = [$name];
    }
    return $cases;
  }

  /**
   * A `__`-prefixed name is rejected by the pattern rule, not as reserved.
   *
   * A leading underscore already fails the identifier pattern, so the `__`
   * branch is unreachable and the caller sees the pattern message.
   *
   * Covers spec-registry: DYN-3 (__ prefix rejected via the pattern rule)
   */
  public function testInternalPrefixIsRejectedByThePatternRule(): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage(
      "Dynamic port name '__internal' must start with a letter"
    );
    $this->subject()->validateNames([["name" => "__internal"]], []);
  }

  /**
   * A name on the output side is rejected just like one on the input side.
   *
   * Covers spec-registry: DYN-3 (both collections validated)
   */
  public function testOutputSideNameIsValidatedToo(): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage("is reserved");
    $this->subject()->validateNames([], [["name" => ReservedName::PORT_OUTPUT]]);
  }

  /**
   * Duplicates are rejected across the input and output union.
   *
   * Covers spec-registry: DYN-3 (cross-collection duplicates)
   */
  public function testCrossCollectionDuplicateThrows(): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage("Duplicate dynamic port name 'shared'");
    $this->subject()->validateNames(
      [["name" => "shared"]],
      [["name" => "shared"]],
    );
  }

  /**
   * Duplicates within a single collection are rejected as well.
   *
   * Covers spec-registry: DYN-3 (duplicates)
   */
  public function testWithinCollectionDuplicateThrows(): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage("Duplicate dynamic port name 'alpha'");
    $this->subject()->validateNames(
      [["name" => "alpha"], ["name" => "alpha"]],
      [],
    );
  }

  /**
   * Distinct valid names across both collections validate.
   *
   * Covers spec-registry: DYN-3 (valid names pass)
   */
  public function testDistinctValidNamesPass(): void {
    $this->expectNotToPerformAssertions();
    $this->subject()->validateNames(
      [["name" => "in_1"], ["name" => "Alpha2"], ["name" => "a"]],
      [["name" => "out_1"]],
    );
  }

  /**
   * Empty, malformed and non-array definitions are skipped silently.
   *
   * Covers spec-registry: DYN-3 (empty/non-array defs skipped)
   */
  public function testEmptyAndNonArrayDefsAreSkipped(): void {
    $this->expectNotToPerformAssertions();
    $subject = $this->subject();

    $subject->validateNames([], []);
    /** @phpstan-ignore argument.type (deliberately malformed definitions) */
    $subject->validateNames([
      "not-an-array",
      NULL,
      ["label" => "no name key"],
      ["name" => ""],
    ], []);
  }

  /**
   * An unconnected dynamic port yields NULL with its key still present.
   *
   * Covers spec-registry: DYN-4 (unconnected port yields NULL, key present)
   */
  public function testUnconnectedPortYieldsNullWithKeyPresent(): void {
    $params = new ParameterBag([
      ReservedName::DYNAMIC_INPUTS => [
        ["name" => "connected", "label" => "C", "dataType" => "string"],
        ["name" => "unconnected", "label" => "U", "dataType" => "string"],
      ],
      "connected" => "value",
    ]);

    $values = $this->subject()->collectValues($params);

    $this->assertSame(["connected" => "value", "unconnected" => NULL], $values);
    $this->assertArrayHasKey("unconnected", $values);
    $this->assertNull($values["unconnected"]);
  }

  /**
   * Nameless, non-array and non-array-container definitions collect nothing.
   *
   * Covers spec-registry: DYN-4 (collector skips unusable definitions)
   */
  public function testCollectorSkipsUnusableDefinitions(): void {
    $subject = $this->subject();

    $this->assertSame([], $subject->collectValues(new ParameterBag([
      ReservedName::DYNAMIC_INPUTS => "not-an-array",
    ])));

    $this->assertSame([], $subject->collectValues(new ParameterBag([
      ReservedName::DYNAMIC_INPUTS => ["scalar-def", ["label" => "no name"], ["name" => ""]],
    ])));
  }

}
