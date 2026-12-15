<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_type\Unit\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop_node_type\Service\UiSchemaGenerator;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;

/**
 * Tests the UiSchemaGenerator.
 *
 * Two responsibilities: build the static node-type uiSchema from configSchema
 * `x-group` hints, and patch a stored instance's group open-state from its
 * saved config. Both are pure array transforms.
 *
 * @group flowdrop_node_type
 */
#[Group('flowdrop_node_type')]
#[CoversClass(UiSchemaGenerator::class)]
class UiSchemaGeneratorTest extends UnitTestCase {

  use FlowDropArrayAssertionsTrait;
  /**
   * The generator under test.
   *
   * @var \Drupal\flowdrop_node_type\Service\UiSchemaGenerator
   */
  private UiSchemaGenerator $generator;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->generator = new UiSchemaGenerator();
    $this->generator->setStringTranslation($this->getStringTranslationStub());
  }

  /**
   * A configSchema mirroring what the resolver produces for a typical node.
   *
   * @return array<string, mixed>
   *   Two ungrouped params plus the four injected reserved props.
   */
  private function sampleConfigSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'model' => ['type' => 'string', 'title' => 'Model', 'x-config-order' => 10],
        'temperature' => ['type' => 'number', 'title' => 'Temperature', 'x-config-order' => 20],
        'instanceTitle' => ['type' => 'string', 'x-config-order' => -2, 'x-group' => 'general'],
        'instanceDescription' => ['type' => 'string', 'x-config-order' => -1, 'x-group' => 'general'],
        'nodeType' => ['type' => 'string', 'default' => 'basic', 'x-group' => 'general'],
        'maxRetries' => ['type' => 'integer', 'default' => 0, 'x-config-order' => 50, 'x-group' => 'execution'],
      ],
    ];
  }

  /**
   * Tests generate().
   *
   * Covers spec-registry: SCH-23 (uiSchema is NULL exactly when no property
   * carries a registered x-group).
   */
  public function testReturnsNullWhenEverythingUngrouped(): void {
    $configSchema = [
      'type' => 'object',
      'properties' => [
        'model' => ['type' => 'string'],
        'temperature' => ['type' => 'number'],
      ],
    ];
    $this->assertNull($this->generator->generate($configSchema));
  }

  /**
   * Tests generate().
   */
  public function testReturnsNullForEmptySchema(): void {
    $this->assertNull($this->generator->generate([]));
    $this->assertNull($this->generator->generate(['type' => 'object', 'properties' => []]));
  }

  /**
   * Tests generate().
   *
   * Covers spec-registry: SCH-23 (an unknown group falls into the default
   * bucket, so a schema tagged only with unknown groups is NULL too).
   */
  public function testUnknownGroupFallsBackToDefault(): void {
    $configSchema = [
      'type' => 'object',
      'properties' => [
        'a' => ['type' => 'string', 'x-group' => 'not-a-real-group'],
      ],
    ];
    // The only tagged prop falls back to default, so nothing is grouped.
    $this->assertNull($this->generator->generate($configSchema));
  }

  /**
   * Tests generate().
   */
  public function testGroupsTaggedPropsAndKeepsDefaultsInline(): void {
    $uiSchema = $this->generator->generate($this->sampleConfigSchema());

    $this->assertIsArray($uiSchema);
    $this->assertSame('VerticalLayout', $uiSchema['type']);

    $elements = $this->assertArrayPathList($uiSchema, 'elements');
    // Inline defaults first (model, temperature by order), then the
    // General group (order 80), then Execution (order 100).
    $this->assertCount(4, $elements);

    $this->assertSame(['type' => 'Control', 'scope' => '#/properties/model'], $elements[0]);
    $this->assertSame(['type' => 'Control', 'scope' => '#/properties/temperature'], $elements[1]);

    $general = $elements[2];
    $this->assertSame('Group', $general['type']);
    $generalLabel = $general['label'] ?? '';
    $this->assertTrue(is_string($generalLabel) || $generalLabel instanceof \Stringable, 'The group label is stringable.');
    $this->assertSame('General', (string) $generalLabel);
    $this->assertTrue($general['collapsible']);
    $this->assertFalse($general['defaultOpen']);
    // Members sorted by x-config-order: title(-2), desc(-1), nodeType(0).
    $this->assertSame([
      ['type' => 'Control', 'scope' => '#/properties/instanceTitle'],
      ['type' => 'Control', 'scope' => '#/properties/instanceDescription'],
      ['type' => 'Control', 'scope' => '#/properties/nodeType'],
    ], $general['elements']);

    $execution = $elements[3];
    $this->assertSame('Group', $execution['type']);
    $executionLabel = $execution['label'] ?? '';
    $this->assertTrue(is_string($executionLabel) || $executionLabel instanceof \Stringable, 'The group label is stringable.');
    $this->assertSame('Execution', (string) $executionLabel);
    $this->assertFalse($execution['defaultOpen']);
    $this->assertSame([
      ['type' => 'Control', 'scope' => '#/properties/maxRetries'],
    ], $execution['elements']);
  }

  /**
   * Group members are ordered by `x-config-order`.
   *
   * Covers spec-registry: SCH-31 (the new key orders fields, no deprecation).
   */
  public function testConfigOrderKeyOrdersGroupMembers(): void {
    $uiSchema = $this->generator->generate($this->orderedConfigSchema('x-config-order'));

    $this->assertNotNull($uiSchema);
    $this->assertSame(
      ['#/properties/second', '#/properties/first'],
      array_column($this->assertArrayPathList($this->group($uiSchema, 'General'), 'elements'), 'scope')
    );
  }

  /**
   * The legacy `x-display-order` key no longer orders.
   *
   * It was honoured for one release behind a deprecation warning that named
   * the offending property and promised removal in the next release. This is
   * that removal: a schema carrying only the old spelling orders at 0, so the
   * two properties keep schema definition order instead of being swapped.
   *
   * Covers spec-registry: SCH-31 (the old spelling is retired).
   */
  public function testLegacyDisplayOrderKeyIsNoLongerRead(): void {
    $uiSchema = $this->generator->generate($this->orderedConfigSchema('x-display-order'));

    $this->assertNotNull($uiSchema);
    $this->assertSame(
      ['#/properties/first', '#/properties/second'],
      array_column($this->assertArrayPathList($this->group($uiSchema, 'General'), 'elements'), 'scope')
    );
  }

  /**
   * Ordering is inert when nothing carries a registered `x-group`.
   *
   * Ordering only exists inside a generated layout; with every property
   * ungrouped, generate() returns NULL and the form stays on its flat path,
   * where the order key is inert.
   *
   * Covers spec-registry: SCH-31 (ordering applies inside the uiSchema only).
   */
  public function testConfigOrderIsInertWhenNothingIsGrouped(): void {
    $configSchema = [
      'type' => 'object',
      'properties' => [
        'first' => ['type' => 'string', 'x-config-order' => 20],
        'second' => ['type' => 'string', 'x-config-order' => 10, 'x-group' => 'not-a-real-group'],
      ],
    ];

    $this->assertNull($this->generator->generate($configSchema));
  }

  /**
   * A non-numeric order value falls back to 0, like an absent key.
   *
   * Covers spec-registry: SCH-31 (non-numeric = 0).
   */
  public function testNonNumericConfigOrderFallsBackToZero(): void {
    $configSchema = [
      'type' => 'object',
      'properties' => [
        // Unusable value, so `first` keeps weight 0 and its declaration
        // position; `second` sorts after it on its positive weight.
        'first' => ['type' => 'string', 'x-group' => 'general', 'x-config-order' => 'last'],
        'second' => ['type' => 'string', 'x-group' => 'general', 'x-config-order' => 5],
      ],
    ];

    $uiSchema = $this->generator->generate($configSchema);

    $this->assertNotNull($uiSchema);
    $this->assertSame(
      ['#/properties/first', '#/properties/second'],
      array_column($this->assertArrayPathList($this->group($uiSchema, 'General'), 'elements'), 'scope')
    );
  }

  /**
   * With both keys present, `x-config-order` wins.
   *
   * Covers spec-registry: SCH-31 (the new key orders; the old one is inert).
   */
  public function testConfigOrderKeyWinsOverLegacyKey(): void {
    $configSchema = [
      'type' => 'object',
      'properties' => [
        // The retired key would have put `first` last had anything still read
        // it; the resulting order proves only the new key is read.
        'first' => [
          'type' => 'string',
          'x-group' => 'general',
          'x-config-order' => 1,
          'x-display-order' => 99,
        ],
        'second' => [
          'type' => 'string',
          'x-group' => 'general',
          'x-config-order' => 2,
          'x-display-order' => 1,
        ],
      ],
    ];

    $uiSchema = $this->generator->generate($configSchema);

    $this->assertNotNull($uiSchema);
    $this->assertSame(
      ['#/properties/first', '#/properties/second'],
      array_column($this->assertArrayPathList($this->group($uiSchema, 'General'), 'elements'), 'scope')
    );
  }

  /**
   * A two-property grouped schema whose order is set by the given key.
   *
   * @param string $orderKey
   *   The ordering key to write (`x-config-order` or `x-display-order`).
   *
   * @return array<string, mixed>
   *   A configSchema whose `general` members are declared out of order.
   */
  private function orderedConfigSchema(string $orderKey): array {
    return [
      'type' => 'object',
      'properties' => [
        'first' => ['type' => 'string', 'x-group' => 'general', $orderKey => 20],
        'second' => ['type' => 'string', 'x-group' => 'general', $orderKey => 10],
      ],
    ];
  }

  /**
   * Tests applyInstanceOpenState().
   */
  public function testInstanceOpenStateOpensCustomisedExecutionGroup(): void {
    $configSchema = $this->sampleConfigSchema();
    $uiSchema = $this->generator->generate($configSchema);
    $this->assertNotNull($uiSchema);

    // maxRetries set to a non-default value opens the Execution group.
    $patched = $this->generator->applyInstanceOpenState($uiSchema, ['maxRetries' => 3], $configSchema);
    $this->assertTrue($this->group($patched, 'Execution')['defaultOpen']);
    // General has no customised member, so it stays collapsed.
    $this->assertFalse($this->group($patched, 'General')['defaultOpen']);
  }

  /**
   * Tests applyInstanceOpenState().
   */
  public function testInstanceOpenStateKeepsDefaultValueCollapsed(): void {
    $configSchema = $this->sampleConfigSchema();
    $uiSchema = $this->generator->generate($configSchema);
    $this->assertNotNull($uiSchema);

    // maxRetries explicitly at its default (0) is not a customisation.
    $patched = $this->generator->applyInstanceOpenState($uiSchema, ['maxRetries' => 0], $configSchema);
    $this->assertFalse($this->group($patched, 'Execution')['defaultOpen']);

    // Empty string / missing are likewise not customisations.
    $patched = $this->generator->applyInstanceOpenState($uiSchema, ['instanceTitle' => ''], $configSchema);
    $this->assertFalse($this->group($patched, 'General')['defaultOpen']);

    $patched = $this->generator->applyInstanceOpenState($uiSchema, [], $configSchema);
    $this->assertFalse($this->group($patched, 'General')['defaultOpen']);
  }

  /**
   * Tests applyInstanceOpenState().
   */
  public function testInstanceOpenStateOpensGeneralOnTitle(): void {
    $configSchema = $this->sampleConfigSchema();
    $uiSchema = $this->generator->generate($configSchema);
    $this->assertNotNull($uiSchema);

    $patched = $this->generator->applyInstanceOpenState(
      $uiSchema,
      ['instanceTitle' => 'My renamed node'],
      $configSchema
    );
    $this->assertTrue($this->group($patched, 'General')['defaultOpen']);
    $this->assertFalse($this->group($patched, 'Execution')['defaultOpen']);
  }

  /**
   * Find a Group element by its (stringified) label.
   *
   * @param array<string, mixed> $uiSchema
   *   The uiSchema to search.
   * @param string $label
   *   The group label.
   *
   * @return array<string, mixed>
   *   The matching Group element.
   */
  private function group(array $uiSchema, string $label): array {
    foreach ($this->assertArrayPathList($uiSchema, 'elements') as $element) {
      $elementLabel = $element['label'] ?? '';
      if (!is_string($elementLabel) && !$elementLabel instanceof \Stringable) {
        continue;
      }
      if (($element['type'] ?? NULL) === 'Group' && (string) $elementLabel === $label) {
        return $element;
      }
    }
    $this->fail("No group labelled {$label}");
  }

}
