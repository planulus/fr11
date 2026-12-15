<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_chat\Unit\Plugin\FlowDropNodeProcessor;

use Symfony\Component\DependencyInjection\ContainerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop_chat\Plugin\FlowDropNodeProcessor\GetNodeTypes;
use Drupal\flowdrop_chat\Service\SystemPromptBuilderInterface;
use PHPUnit\Framework\TestCase;

/**
 * Tests the GetNodeTypes node processor.
 *
 * GetNodeTypes never throws: it normalizes the "exclude" parameter and
 * delegates to SystemPromptBuilderInterface::getSlimNodeTypesJson(). There is
 * no error-edge contract to pin here — the tests instead pin the "exclude"
 * normalization rules process() applies before delegating.
 *
 * @group flowdrop_chat
 */
#[Group('flowdrop_chat')]
#[CoversClass(GetNodeTypes::class)]
class GetNodeTypesTest extends TestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Creates a GetNodeTypes processor wired to the given builder mock.
   *
   * @param \Drupal\flowdrop_chat\Service\SystemPromptBuilderInterface $builder
   *   The system prompt builder mock.
   *
   * @return \Drupal\flowdrop_chat\Plugin\FlowDropNodeProcessor\GetNodeTypes
   *   The processor instance.
   */
  private function createProcessor(SystemPromptBuilderInterface $builder): GetNodeTypes {
    return new GetNodeTypes([], 'get_node_types', ['id' => 'get_node_types'], $builder);
  }

  /**
   * Tests the static factory constructs a processor from the container.
   */
  public function testCreateFactoryBuildsWorkingInstance(): void {
    $builder = $this->createMock(SystemPromptBuilderInterface::class);
    $builder->method('getSlimNodeTypesJson')->willReturn('[]');

    $container = $this->createMock(ContainerInterface::class);
    $container->method('get')->with('flowdrop_chat.system_prompt_builder')->willReturn($builder);

    $processor = GetNodeTypes::create($container, [], 'get_node_types', ['id' => 'get_node_types']);

    $this->assertInstanceOf(GetNodeTypes::class, $processor);
    $result = $processor->process(new ParameterBag([]));
    $this->assertSame('[]', $result['node_types']);
  }

  /**
   * Tests a missing "exclude" parameter delegates an empty exclude list.
   */
  public function testMissingExcludeDefaultsToEmptyArray(): void {
    $builder = $this->createMock(SystemPromptBuilderInterface::class);
    $builder->expects($this->once())
      ->method('getSlimNodeTypesJson')
      ->with([])
      ->willReturn('[{"id":"llm_node"}]');

    $processor = $this->createProcessor($builder);
    $result = $processor->process(new ParameterBag([]));

    $this->assertSame('[{"id":"llm_node"}]', $result['node_types']);
  }

  /**
   * Tests a list of string ids is forwarded verbatim.
   */
  public function testStringExcludeListForwarded(): void {
    $builder = $this->createMock(SystemPromptBuilderInterface::class);
    $builder->expects($this->once())
      ->method('getSlimNodeTypesJson')
      ->with(['llm_node', 'api_node'])
      ->willReturn('[]');

    $processor = $this->createProcessor($builder);
    $processor->process(new ParameterBag(['exclude' => ['llm_node', 'api_node']]));
  }

  /**
   * Tests non-string entries are dropped and the list is re-indexed.
   *
   * `in_array()` under strict comparison in the builder's downstream filter
   * can never match a non-string node type ID, so dropping non-string
   * entries here is behavior-preserving. `array_values()` also guarantees a
   * clean list even when a filtered-out entry sat in the middle.
   */
  public function testNonStringExcludeEntriesAreDroppedAndReindexed(): void {
    $builder = $this->createMock(SystemPromptBuilderInterface::class);
    $builder->expects($this->once())
      ->method('getSlimNodeTypesJson')
      ->with(['llm_node', 'api_node']);

    $processor = $this->createProcessor($builder);
    $processor->process(new ParameterBag([
      'exclude' => ['llm_node', 42, NULL, ['nested' => 'array'], TRUE, 'api_node'],
    ]));
  }

  /**
   * Tests a non-array "exclude" value is treated as none configured.
   */
  public function testNonArrayExcludeTreatedAsEmpty(): void {
    $builder = $this->createMock(SystemPromptBuilderInterface::class);
    $builder->expects($this->once())
      ->method('getSlimNodeTypesJson')
      ->with([]);

    $processor = $this->createProcessor($builder);
    $processor->process(new ParameterBag(['exclude' => 'not_an_array']));
  }

  /**
   * Tests an all-non-string exclude list collapses to an empty array.
   */
  public function testExcludeListOfOnlyNonStringsCollapsesToEmpty(): void {
    $builder = $this->createMock(SystemPromptBuilderInterface::class);
    $builder->expects($this->once())
      ->method('getSlimNodeTypesJson')
      ->with([]);

    $processor = $this->createProcessor($builder);
    $processor->process(new ParameterBag(['exclude' => [1, 2, FALSE]]));
  }

  /**
   * Tests the result exposes exactly the node_types key.
   */
  public function testProcessReturnsNodeTypesKeyOnly(): void {
    $builder = $this->createMock(SystemPromptBuilderInterface::class);
    $builder->method('getSlimNodeTypesJson')->willReturn('[{"id":"a"}]');

    $processor = $this->createProcessor($builder);
    $result = $processor->process(new ParameterBag([]));

    $this->assertSame(['node_types' => '[{"id":"a"}]'], $result);
  }

  /**
   * Tests the parameter schema shape.
   *
   * Covers spec-registry: SCH-1 (input surface is exposed only via
   * getParameterSchema(), never via the plugin attribute).
   */
  public function testParameterSchemaShape(): void {
    $builder = $this->createMock(SystemPromptBuilderInterface::class);
    $processor = $this->createProcessor($builder);
    $schema = $processor->getParameterSchema();

    $this->assertSame('object', $this->assertArrayPath($schema, 'type'));
    $this->assertSame('array', $this->assertArrayPath($schema, 'properties.exclude.type'));
    $this->assertSame([], $this->assertArrayPath($schema, 'properties.exclude.default'));
    $this->assertSame('string', $this->assertArrayPath($schema, 'properties.exclude.items.type'));
  }

  /**
   * Tests the output schema shape.
   *
   * Covers spec-registry: SCH-1 (output surface is exposed only via
   * getOutputSchema()).
   */
  public function testOutputSchemaShape(): void {
    $builder = $this->createMock(SystemPromptBuilderInterface::class);
    $processor = $this->createProcessor($builder);
    $schema = $processor->getOutputSchema();

    $properties = $this->assertArrayPathArray($schema, 'properties');
    $this->assertArrayHasKey('node_types', $properties);
    $this->assertSame('string', $this->assertArrayPath($schema, 'properties.node_types.type'));
  }

}
