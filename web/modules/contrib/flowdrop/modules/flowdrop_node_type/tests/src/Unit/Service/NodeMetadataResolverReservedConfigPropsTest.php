<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_type\Unit\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Drupal\flowdrop_node_type\Service\UiSchemaGenerator;
use PHPUnit\Framework\TestCase;

/**
 * Pins the reserved config properties injected into every config schema.
 *
 * InjectReservedConfigProperties() is the single home for the reserved-name
 * config props the config form groups into fieldsets: instance title and
 * description (General) on every node, plus — for executable nodes only —
 * the retry budget (Execution) and the ports order/exposure widget (Ports).
 * Each is skipped when the schema already declares that property, so a
 * plugin can define its own.
 *
 * The method uses no injected services, so it is exercised on an instance
 * built without the constructor, mirroring
 * NodeMetadataResolverDeriveSchemasTest.
 *
 * Covers spec-registry: SCH-21 (reserved config prop injection).
 *
 * @group flowdrop_node_type
 */
#[Group('flowdrop_node_type')]
#[CoversClass(NodeMetadataResolver::class)]
class NodeMetadataResolverReservedConfigPropsTest extends TestCase {

  /**
   * Invokes injectReservedConfigProperties() on a constructor-less instance.
   *
   * @param array<string, mixed> $configSchema
   *   The config schema to hydrate.
   * @param bool $executable
   *   Whether the node executes at runtime.
   *
   * @return array<string, mixed>
   *   The hydrated config schema.
   */
  private function inject(array $configSchema, bool $executable): array {
    $resolver = (new \ReflectionClass(NodeMetadataResolver::class))
      ->newInstanceWithoutConstructor();
    return $resolver->injectReservedConfigProperties($configSchema, $executable);
  }

  /**
   * The `properties` map of a hydrated schema, each property narrowed.
   *
   * @param array<string, mixed> $schema
   *   The hydrated config schema.
   *
   * @return array<string, array<string, mixed>>
   *   The property schemas keyed by property name.
   */
  private function properties(array $schema): array {
    $properties = $schema['properties'] ?? NULL;
    $this->assertIsArray($properties);
    $map = [];
    foreach ($properties as $name => $property) {
      $this->assertIsArray($property, "Property '{$name}' is a schema array.");
      $propertySchema = [];
      foreach ($property as $key => $value) {
        $propertySchema[(string) $key] = $value;
      }
      $map[(string) $name] = $propertySchema;
    }
    return $map;
  }

  /**
   * An executable node gets all four reserved props, correctly grouped.
   *
   * Covers spec-registry: SCH-21 (title/description + maxRetries + ports on
   * executable nodes).
   */
  public function testExecutableNodeGetsAllReservedProps(): void {
    $schema = $this->inject(['type' => 'object', 'properties' => []], TRUE);
    $properties = $this->properties($schema);

    // Instance display overrides land in the General group, ordered first.
    $this->assertSame('string', $properties[ReservedName::INSTANCE_TITLE]['type']);
    $this->assertSame(UiSchemaGenerator::GROUP_GENERAL, $properties[ReservedName::INSTANCE_TITLE]['x-group']);
    $this->assertSame(-2, $properties[ReservedName::INSTANCE_TITLE]['x-config-order']);
    $this->assertSame('string', $properties[ReservedName::INSTANCE_DESCRIPTION]['type']);
    $this->assertSame(UiSchemaGenerator::GROUP_GENERAL, $properties[ReservedName::INSTANCE_DESCRIPTION]['x-group']);
    $this->assertSame(-1, $properties[ReservedName::INSTANCE_DESCRIPTION]['x-config-order']);

    // The retry budget is an integer with a floor of 0 retries by default.
    $this->assertSame('integer', $properties[ReservedName::MAX_RETRIES]['type']);
    $this->assertSame(0, $properties[ReservedName::MAX_RETRIES]['minimum']);
    $this->assertSame(0, $properties[ReservedName::MAX_RETRIES]['default']);
    $this->assertSame(UiSchemaGenerator::GROUP_EXECUTION, $properties[ReservedName::MAX_RETRIES]['x-group']);

    // The ports widget is signalled by its `ports` format.
    $this->assertSame('object', $properties[ReservedName::PORTS]['type']);
    $this->assertSame('ports', $properties[ReservedName::PORTS]['format']);
    $this->assertSame(UiSchemaGenerator::GROUP_PORTS, $properties[ReservedName::PORTS]['x-group']);
  }

  /**
   * A non-executable node gets only the General props.
   *
   * A node that never runs has no retry budget and no runtime port exposure
   * to manage, so the Execution and Ports props are skipped for it.
   *
   * Covers spec-registry: SCH-21 (maxRetries/ports skipped when not
   * executable).
   */
  public function testNonExecutableNodeGetsOnlyGeneralProps(): void {
    $schema = $this->inject(['type' => 'object', 'properties' => []], FALSE);
    $properties = $this->properties($schema);

    $this->assertArrayHasKey(ReservedName::INSTANCE_TITLE, $properties);
    $this->assertArrayHasKey(ReservedName::INSTANCE_DESCRIPTION, $properties);
    $this->assertArrayNotHasKey(ReservedName::MAX_RETRIES, $properties);
    $this->assertArrayNotHasKey(ReservedName::PORTS, $properties);
  }

  /**
   * A schema-declared reserved prop is kept; the injection never overwrites.
   *
   * Covers spec-registry: SCH-21 (skipped if already declared).
   */
  public function testDeclaredReservedPropsAreNotOverwritten(): void {
    $declaredTitle = [
      'type' => 'string',
      'title' => 'Custom Title',
      'x-group' => UiSchemaGenerator::GROUP_EXECUTION,
    ];
    $declaredRetries = [
      'type' => 'integer',
      'title' => 'Custom Retries',
      'default' => 5,
    ];
    $schema = $this->inject([
      'type' => 'object',
      'properties' => [
        ReservedName::INSTANCE_TITLE => $declaredTitle,
        ReservedName::MAX_RETRIES => $declaredRetries,
      ],
    ], TRUE);
    $properties = $this->properties($schema);

    $this->assertSame($declaredTitle, $properties[ReservedName::INSTANCE_TITLE]);
    $this->assertSame($declaredRetries, $properties[ReservedName::MAX_RETRIES]);
    // The undeclared reserved props are still injected alongside.
    $this->assertArrayHasKey(ReservedName::INSTANCE_DESCRIPTION, $properties);
    $this->assertArrayHasKey(ReservedName::PORTS, $properties);
  }

  /**
   * A schema without a properties member is normalized before injection.
   *
   * Dynamic-schema endpoints may hand over a bare schema; the injection must
   * not fatal on it and must still deliver the reserved props.
   *
   * Covers spec-registry: SCH-21 (injection on every served config schema).
   */
  public function testMissingPropertiesMemberIsNormalized(): void {
    $schema = $this->inject(['type' => 'object'], TRUE);

    $properties = $this->properties($schema);
    $this->assertArrayHasKey(ReservedName::INSTANCE_TITLE, $properties);
    $this->assertArrayHasKey(ReservedName::PORTS, $properties);
  }

}
