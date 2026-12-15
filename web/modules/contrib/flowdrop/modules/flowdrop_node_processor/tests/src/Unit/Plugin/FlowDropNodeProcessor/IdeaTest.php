<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use Symfony\Component\DependencyInjection\ContainerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\Idea;
use PHPUnit\Framework\TestCase;

/**
 * Tests the Idea node processor.
 *
 * Idea is a pure passthrough: process() only ever reads back whatever was
 * given (or its own hardcoded defaults) with no branching and no throw
 * path — there is no error-edge contract to bind to RT-ERR here.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(Idea::class)]
class IdeaTest extends TestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Creates an Idea processor instance.
   *
   * @return \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\Idea
   *   The processor instance.
   */
  private function createProcessor(): Idea {
    return new Idea([], 'idea', ['id' => 'idea']);
  }

  /**
   * Tests the static factory constructs a processor.
   */
  public function testCreateReturnsInstance(): void {
    $container = $this->createMock(ContainerInterface::class);
    $processor = Idea::create($container, [], 'idea', ['id' => 'idea']);
    $this->assertInstanceOf(Idea::class, $processor);
  }

  /**
   * Tests every output falls back to its hardcoded default when omitted.
   */
  public function testDefaultsAppliedWhenParametersOmitted(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([]));

    $this->assertSame('New Idea', $result['instanceTitle']);
    $this->assertSame('', $result['instanceDescription']);
    $this->assertSame('mdi:lightbulb-outline', $result['icon']);
    $this->assertSame('#6366f1', $result['color']);
    $this->assertTrue($result['enableLeftPort']);
    $this->assertTrue($result['enableRightPort']);
    $this->assertFalse($result['enableTopPort']);
    $this->assertFalse($result['enableBottomPort']);
    $this->assertSame('Idea node content available for reference', $result['message']);
  }

  /**
   * Tests every value is echoed back verbatim when supplied.
   */
  public function testSuppliedValuesAreEchoedBackVerbatim(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'instanceTitle' => 'Ship the feature',
      'instanceDescription' => 'A longer plan.',
      'icon' => 'mdi:rocket',
      'color' => '#ff0000',
      'enableLeftPort' => FALSE,
      'enableRightPort' => FALSE,
      'enableTopPort' => TRUE,
      'enableBottomPort' => TRUE,
    ]));

    $this->assertSame('Ship the feature', $result['instanceTitle']);
    $this->assertSame('A longer plan.', $result['instanceDescription']);
    $this->assertSame('mdi:rocket', $result['icon']);
    $this->assertSame('#ff0000', $result['color']);
    $this->assertFalse($result['enableLeftPort']);
    $this->assertFalse($result['enableRightPort']);
    $this->assertTrue($result['enableTopPort']);
    $this->assertTrue($result['enableBottomPort']);
  }

  /**
   * Tests the "message" output is a constant, independent of input.
   */
  public function testMessageIsAlwaysTheSameConstant(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag(['instanceTitle' => 'Whatever']));

    $this->assertSame('Idea node content available for reference', $result['message']);
  }

  /**
   * Tests the parameter schema declares the title/description config order.
   */
  public function testParameterSchemaShape(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getParameterSchema();

    $this->assertSame('object', $this->assertArrayPath($schema, 'type'));
    $this->assertSame('New Idea', $this->assertArrayPath($schema, 'properties.instanceTitle.default'));
    $this->assertSame(-2, $this->assertArrayPath($schema, 'properties.instanceTitle.x-config-order'));
    $this->assertSame(-1, $this->assertArrayPath($schema, 'properties.instanceDescription.x-config-order'));
    $this->assertTrue($this->assertArrayPath($schema, 'properties.enableLeftPort.default'));
    $this->assertFalse($this->assertArrayPath($schema, 'properties.enableTopPort.default'));
  }

  /**
   * Tests the output schema declares every non-reserved key process() emits.
   *
   * The schema used to declare no properties at all while process() returned
   * nine keys. That is an exposure hole rather than a documentation gap:
   * output filtering iterates these properties and short-circuits on an
   * empty list, so the node type's `outputs` — which mark every one of them
   * `exposed: false` — governed nothing and all nine were delivered.
   *
   * instanceTitle and instanceDescription stay undeclared on purpose: they
   * are reserved config names and must never become ports.
   *
   * spec-registry: EXPO-11
   */
  public function testOutputSchemaDeclaresEveryNonReservedProcessKey(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getOutputSchema();

    $this->assertSame('object', $this->assertArrayPath($schema, 'type'));
    $properties = $this->assertArrayPathArray($schema, 'properties');

    $emitted = array_keys($processor->process(new ParameterBag([])));
    $reserved = ['instanceTitle', 'instanceDescription'];
    $this->assertSame(
      array_values(array_diff($emitted, $reserved)),
      array_keys($properties),
    );
    foreach ($reserved as $key) {
      $this->assertArrayNotHasKey($key, $properties);
    }
    $this->assertSame('boolean', $this->assertArrayPath($schema, 'properties.enableLeftPort.type'));
  }

}
